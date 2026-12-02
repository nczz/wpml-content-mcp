<?php

declare(strict_types=1);

namespace WpmlContentMcp;

use WP_Error;

final class ProposalService {
	public function __construct(
		private readonly PackageBuilder $packages,
		private readonly WpmlGateway $wpml,
		private readonly Policy $policy,
		private readonly AuditService $audit
	) {}

	/** @return array<string,mixed>|WP_Error */
	public function create( array $input ): array|WP_Error {
		global $wpdb;
		$mode = (string) ( $input['mode'] ?? '' );
		$post_id = (int) ( $input['post_id'] ?? 0 );
		$target = isset( $input['target_language'] ) ? (string) $input['target_language'] : null;
		$segments = is_array( $input['segments'] ?? null ) ? $input['segments'] : array();
		$request_key = (string) ( $input['idempotency_key'] ?? '' );
		if ( '' === $request_key || strlen( $request_key ) > 100 || preg_match( '/[\x00-\x1F\x7F]/', $request_key ) ) {
			return new WP_Error( 'invalid_idempotency_key', __( 'An idempotency key of at most 100 characters without control characters is required.', 'wpml-content-mcp' ) );
		}
		$idempotency_key = hash( 'sha256', get_current_user_id() . ':' . $request_key );
		$existing = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE idempotency_key=%s', Plugin::proposal_table(), $idempotency_key ), ARRAY_A );
		if ( $existing ) {
			return $this->get( (string) $existing['uuid'] );
		}
		$package = $this->packages->prepare( $mode, $post_id, $target );
		if ( is_wp_error( $package ) ) {
			return $package;
		}
		$validation = $this->packages->validate_segments( $package, $segments );
		if ( ! $validation['valid'] ) {
			return new WP_Error( 'proposal_invalid', __( 'The proposal failed validation.', 'wpml-content-mcp' ), $validation );
		}
		$uuid = wp_generate_uuid4();
		$inserted = $wpdb->insert(
			Plugin::proposal_table(),
			array(
				'uuid' => $uuid,
				'idempotency_key' => $idempotency_key,
				'mode' => $mode,
				'source_post_id' => $package['source_post_id'],
				'target_post_id' => $package['target_post_id'],
				'source_language' => $package['source_language'] ?: '',
				'target_language' => $package['target_language'],
				'source_hash' => $package['source_hash'],
				'target_hash' => $package['target_hash'],
				'payload' => wp_json_encode( array( 'segments' => $segments, 'protected' => $package['protected'] ) ),
				'validation' => wp_json_encode( $validation ),
				'status' => 'proposed',
				'created_by' => get_current_user_id(),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
		);
		if ( false === $inserted ) {
			$concurrent = $wpdb->get_var( $wpdb->prepare( 'SELECT uuid FROM %i WHERE idempotency_key=%s', Plugin::proposal_table(), $idempotency_key ) );
			return is_string( $concurrent )
				? $this->get( $concurrent )
				: new WP_Error( 'proposal_store_failed', __( 'The proposal could not be stored.', 'wpml-content-mcp' ) );
		}
		return $this->get( $uuid );
	}

	/** @return array<string,mixed>|WP_Error */
	public function get( string $uuid ): array|WP_Error {
		global $wpdb;
		if ( ! wp_is_uuid( $uuid ) ) {
			return new WP_Error( 'proposal_not_found', __( 'Proposal was not found.', 'wpml-content-mcp' ) );
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE uuid=%s', Plugin::proposal_table(), $uuid ), ARRAY_A );
		if ( ! $row ) {
			return new WP_Error( 'proposal_not_found', __( 'Proposal was not found.', 'wpml-content-mcp' ) );
		}
		$operation = 'translation' === $row['mode'] ? 'translate' : 'edit';
		if ( ! $this->policy->allows( $operation, (int) $row['source_post_id'] ) ) {
			return new WP_Error( 'proposal_not_allowed', __( 'The current user cannot access this proposal.', 'wpml-content-mcp' ) );
		}
		$proposal = $this->format( $row );
		if ( ! is_array( $proposal['payload'] ) || ! isset( $proposal['payload']['segments'] ) || ! is_array( $proposal['payload']['segments'] ) || ! is_array( $proposal['validation'] ) ) {
			return new WP_Error( 'proposal_corrupt', __( 'The stored proposal is invalid and cannot be used.', 'wpml-content-mcp' ) );
		}
		return $proposal;
	}

	/** @return array<string,mixed>|WP_Error */
	public function validate( string $uuid ): array|WP_Error {
		$proposal = $this->get( $uuid );
		if ( is_wp_error( $proposal ) ) {
			return $proposal;
		}
		$package = $this->packages->prepare( $proposal['mode'], $proposal['source_post_id'], $proposal['target_language'] );
		if ( is_wp_error( $package ) ) {
			return $package;
		}
		$validation = $this->packages->validate_segments( $package, $proposal['payload']['segments'] );
		if ( $package['source_hash'] !== $proposal['source_hash'] ) {
			$validation['valid'] = false;
			$validation['errors'][] = __( 'Source content changed after this proposal was created.', 'wpml-content-mcp' );
		}
		if ( $package['target_hash'] !== $proposal['target_hash'] ) {
			$validation['valid'] = false;
			$validation['errors'][] = __( 'Target content changed after this proposal was created.', 'wpml-content-mcp' );
		}
		return array( 'proposal_id' => $uuid, 'status' => $proposal['status'], 'validation' => $validation, 'package' => $package );
	}

	/** @return array<string,mixed>|WP_Error */
	public function apply( string $uuid ): array|WP_Error {
		$proposal = $this->get( $uuid );
		if ( is_wp_error( $proposal ) || 'applied' === ( $proposal['status'] ?? null ) ) {
			return $proposal;
		}
		return $this->with_content_lock(
			(int) $proposal['source_post_id'],
			fn(): array|WP_Error => $this->apply_locked( $uuid )
		);
	}

	/** @return array<string,mixed>|WP_Error */
	private function apply_locked( string $uuid ): array|WP_Error {
		global $wpdb;
		$proposal = $this->get( $uuid );
		if ( is_wp_error( $proposal ) ) {
			return $proposal;
		}
		$operation = 'translation' === $proposal['mode'] ? 'translate' : 'edit';
		if ( ! $this->policy->allows( $operation, $proposal['source_post_id'] ) ) {
			return new WP_Error( 'operation_not_allowed', __( 'The current user cannot apply this proposal.', 'wpml-content-mcp' ) );
		}
		if ( 'applied' === $proposal['status'] ) {
			return $proposal;
		}
		if ( 'proposed' !== $proposal['status'] ) {
			return new WP_Error( 'proposal_state_invalid', __( 'Only a proposed item can be applied.', 'wpml-content-mcp' ) );
		}
		$checked = $this->validate( $uuid );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		if ( ! $checked['validation']['valid'] ) {
			return new WP_Error( 'proposal_stale', __( 'The proposal is stale or invalid.', 'wpml-content-mcp' ), $checked['validation'] );
		}
		$taxonomy_plan = array( 'taxonomies' => array(), 'warnings' => array() );
		if ( 'translation' === $proposal['mode'] ) {
			$taxonomy_plan = $this->translated_taxonomies( $proposal['source_post_id'], (string) $proposal['target_language'] );
			if ( is_wp_error( $taxonomy_plan ) ) {
				return $taxonomy_plan;
			}
			$taxonomy_check = $this->packages->validate_taxonomies_raw( $proposal['source_post_id'], $taxonomy_plan['taxonomies'] );
			if ( is_wp_error( $taxonomy_check ) ) {
				return $taxonomy_check;
			}
		}
		$is_new = false;
		$target_post_id = (int) ( $proposal['target_post_id'] ?: $proposal['source_post_id'] );
		if ( 'translation' === $proposal['mode'] && ! $proposal['target_post_id'] ) {
			$created = $this->wpml->create_translation( $proposal['source_post_id'], (string) $proposal['target_language'] );
			if ( is_wp_error( $created ) ) {
				return $created;
			}
			$target_post_id = $created;
			$is_new = true;
		}
		if ( ! $this->policy->allows( $operation, $target_post_id ) ) {
			return new WP_Error( 'target_not_allowed', __( 'The current user cannot edit the translation target.', 'wpml-content-mcp' ) );
		}
		$before = $this->packages->capture_snapshot( $target_post_id );
		if ( is_wp_error( $before ) ) {
			return $before;
		}
		$audit_ready = $this->audit->begin_mutation( $target_post_id, $before, $uuid );
		if ( is_wp_error( $audit_ready ) ) {
			return $audit_ready;
		}
		if ( 'translation' === $proposal['mode'] ) {
			$independent = $this->wpml->make_independent( $target_post_id );
			if ( is_wp_error( $independent ) ) {
				$after = $this->packages->capture_snapshot( $target_post_id );
				if ( ! is_wp_error( $after ) ) {
					$this->audit->capture_mutation( $target_post_id, $before, $after, $uuid );
				}
				return $independent;
			}
		}
		$segments = $proposal['payload']['segments'];
		$status = $is_new ? 'draft' : ( get_post_status( $target_post_id ) ?: 'draft' );
		$updated = $this->packages->write_segments( $target_post_id, $segments, $status );
		if ( is_wp_error( $updated ) ) {
			$after = $this->packages->capture_snapshot( $target_post_id );
			if ( ! is_wp_error( $after ) ) {
				$this->audit->capture_mutation( $target_post_id, $before, $after, $uuid );
			}
			return $updated;
		}
		if ( 'translation' === $proposal['mode'] ) {
			$terms = $this->packages->set_taxonomies_raw( $target_post_id, $taxonomy_plan['taxonomies'] );
			if ( is_wp_error( $terms ) ) {
				$after = $this->packages->capture_snapshot( $target_post_id );
				if ( ! is_wp_error( $after ) ) {
					$this->audit->capture_mutation( $target_post_id, $before, $after, $uuid );
				}
				return $terms;
			}
		}
		$after = $this->packages->capture_snapshot( $target_post_id );
		if ( is_wp_error( $after ) ) {
			return $after;
		}
		$this->audit->capture_mutation( $target_post_id, $before, $after, $uuid );
		$stored = $wpdb->update(
			Plugin::proposal_table(),
			array( 'target_post_id' => $target_post_id, 'status' => 'applied', 'validation' => wp_json_encode( array_merge( $checked['validation'], array( 'taxonomy_warnings' => $taxonomy_plan['warnings'] ) ) ), 'applied_by' => get_current_user_id(), 'applied_at' => current_time( 'mysql', true ) ),
			array( 'uuid' => $uuid ),
			array( '%d', '%s', '%s', '%d', '%s' ),
			array( '%s' )
		);
		if ( false === $stored ) {
			return new WP_Error( 'proposal_update_failed', __( 'Content changed, but the proposal status could not be stored.', 'wpml-content-mcp' ) );
		}
		$result = $this->get( $uuid );
		if ( is_array( $result ) ) {
			$result['warnings'] = array_values( array_unique( array_merge( $checked['validation']['warnings'], $taxonomy_plan['warnings'] ) ) );
		}
		return $result;
	}

	/** @return array<string,mixed>|WP_Error */
	public function set_status( int $post_id, string $status ): array|WP_Error {
		return $this->with_content_lock(
			$post_id,
			fn(): array|WP_Error => $this->set_status_locked( $post_id, $status )
		);
	}

	/** @return array<string,mixed>|WP_Error */
	private function set_status_locked( int $post_id, string $status ): array|WP_Error {
		if ( ! in_array( $status, array( 'draft', 'pending', 'private', 'publish' ), true ) ) {
			return new WP_Error( 'status_not_allowed', __( 'Status must be draft, pending, private, or publish.', 'wpml-content-mcp' ) );
		}
		$operation = in_array( $status, array( 'private', 'publish' ), true ) ? 'publish' : 'edit';
		if ( ! $this->policy->allows( $operation, $post_id ) ) {
			return new WP_Error( 'operation_not_allowed', __( 'The current user cannot set this content status.', 'wpml-content-mcp' ) );
		}
		$before = $this->packages->capture_snapshot( $post_id );
		if ( is_wp_error( $before ) ) {
			return $before;
		}
		$audit_ready = $this->audit->begin_mutation( $post_id, $before );
		if ( is_wp_error( $audit_ready ) ) {
			return $audit_ready;
		}
		$updated = wp_update_post( array( 'ID' => $post_id, 'post_status' => $status ), true );
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}
		$after = $this->packages->capture_snapshot( $post_id );
		if ( is_wp_error( $after ) ) {
			return $after;
		}
		$this->audit->capture_mutation( $post_id, $before, $after );
		return array( 'post_id' => $post_id, 'status' => get_post_status( $post_id ) );
	}

	/** @return array<string,mixed>|WP_Error */
	public function restore( string $audit_uuid ): array|WP_Error {
		$record = $this->audit->get( $audit_uuid );
		if ( is_wp_error( $record ) ) {
			return $record;
		}
		if ( ! is_array( $record['before'] ) || empty( $record['post_id'] ) ) {
			return new WP_Error( 'audit_not_restorable', __( 'This audit record has no content snapshot.', 'wpml-content-mcp' ) );
		}
		return $this->with_content_lock(
			(int) $record['post_id'],
			fn(): array|WP_Error => $this->restore_locked( $audit_uuid )
		);
	}

	/** @return array<string,mixed>|WP_Error */
	private function restore_locked( string $audit_uuid ): array|WP_Error {
		$record = $this->audit->get( $audit_uuid );
		if ( is_wp_error( $record ) ) {
			return $record;
		}
		if ( ! is_array( $record['before'] ) || empty( $record['post_id'] ) ) {
			return new WP_Error( 'audit_not_restorable', __( 'This audit record has no content snapshot.', 'wpml-content-mcp' ) );
		}
		$post_id = (int) $record['post_id'];
		if ( ! $this->policy->allows( 'restore', $post_id ) ) {
			return new WP_Error( 'operation_not_allowed', __( 'The current user cannot restore this content.', 'wpml-content-mcp' ) );
		}
		$restored_status = (string) ( $record['before']['post']['post_status'] ?? '' );
		if ( 'trash' === $restored_status ) {
			return new WP_Error( 'restore_status_not_allowed', __( 'MCP cannot restore content to the trash.', 'wpml-content-mcp' ) );
		}
		if ( in_array( $restored_status, array( 'publish', 'private', 'future' ), true ) && ! $this->policy->allows( 'publish', $post_id ) ) {
			return new WP_Error( 'publish_not_allowed', __( 'Restoring this snapshot requires publish permission.', 'wpml-content-mcp' ) );
		}
		$current = $this->packages->capture_snapshot( $post_id );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		$audit_ready = $this->audit->begin_mutation( $post_id, $current );
		if ( is_wp_error( $audit_ready ) ) {
			return $audit_ready;
		}
		$restored = $this->packages->restore_snapshot( $record['before'] );
		if ( is_wp_error( $restored ) ) {
			return $restored;
		}
		$after = $this->packages->capture_snapshot( $post_id );
		if ( is_wp_error( $after ) ) {
			return $after;
		}
		$this->audit->mark_restored_from( $audit_uuid );
		$this->audit->capture_mutation( $post_id, $current, $after );
		return array( 'post_id' => $post_id, 'status' => get_post_status( $post_id ), 'restored_from' => $audit_uuid );
	}

	/** @return array<string,mixed>|WP_Error */
	private function with_content_lock( int $post_id, callable $callback ): array|WP_Error {
		global $wpdb;
		$original = $this->wpml->original( $post_id );
		$canonical_id = is_wp_error( $original ) ? $post_id : (int) $original['post_id'];
		$lock_name = 'wpml_mcp_content_' . substr( hash( 'sha256', (string) $canonical_id ), 0, 32 );
		$locked = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) );
		if ( 1 !== $locked ) {
			return new WP_Error( 'content_busy', __( 'Another MCP request is changing this WPML content group. Retry after it finishes.', 'wpml-content-mcp' ) );
		}
		try {
			return $callback();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	/** @return array{taxonomies:array<string,int[]>,warnings:string[]}|WP_Error */
	private function translated_taxonomies( int $source_post_id, string $target_language ): array|WP_Error {
		$source = $this->packages->raw_taxonomies( $source_post_id );
		$mapped = array();
		$warnings = array();
		foreach ( $source as $taxonomy => $term_ids ) {
			if ( 'translation_priority' === $taxonomy ) {
				continue;
			}
			if ( ! apply_filters( 'wpml_is_translated_taxonomy', false, $taxonomy ) ) {
				$mapped[ $taxonomy ] = $term_ids;
				continue;
			}
			$mapped[ $taxonomy ] = array();
			foreach ( $term_ids as $term_id ) {
				$translated = $this->wpml->translated_term_id( $term_id, $taxonomy, $target_language );
				if ( ! $translated ) {
					/* translators: 1: target language code, 2: taxonomy slug, 3: term ID. */
					$message = sprintf( __( 'No %1$s translation exists for %2$s term %3$d.', 'wpml-content-mcp' ), $target_language, $taxonomy, $term_id );
					if ( $this->policy->strict_taxonomy_mapping() ) {
						return new WP_Error( 'taxonomy_translation_missing', $message );
					}
					$warnings[] = $message;
					continue;
				}
				$mapped[ $taxonomy ][] = $translated;
			}
		}
		return array( 'taxonomies' => $mapped, 'warnings' => $warnings );
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function format( array $row ): array {
		return array(
			'proposal_id' => $row['uuid'],
			'mode' => $row['mode'],
			'source_post_id' => (int) $row['source_post_id'],
			'target_post_id' => $row['target_post_id'] ? (int) $row['target_post_id'] : null,
			'source_language' => $row['source_language'] ?: null,
			'target_language' => $row['target_language'] ?: null,
			'source_hash' => $row['source_hash'],
			'target_hash' => $row['target_hash'],
			'payload' => json_decode( $row['payload'], true ),
			'validation' => json_decode( $row['validation'], true ),
			'status' => $row['status'],
			'created_by' => (int) $row['created_by'],
			'applied_by' => $row['applied_by'] ? (int) $row['applied_by'] : null,
			'created_at' => $row['created_at'],
			'applied_at' => $row['applied_at'],
		);
	}
}
