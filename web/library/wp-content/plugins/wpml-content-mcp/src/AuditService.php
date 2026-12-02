<?php

declare(strict_types=1);

namespace WpmlContentMcp;

use Throwable;
use WP_Error;

final class AuditService {
	/** @var array<string,mixed>|null */
	private ?array $mutation = null;
	private ?string $restored_from = null;
	private ?string $active_uuid = null;

	/** @return mixed */
	public function run( string $ability, array $input, callable $callback ) {
		$this->mutation = null;
		$this->restored_from = null;
		$audit_id = $this->reserve( $ability, $input );
		if ( is_wp_error( $audit_id ) ) {
			return $audit_id;
		}
		$this->active_uuid = $audit_id;
		try {
			$result = $callback( $input );
		} catch ( Throwable $throwable ) {
			$this->finalize( $audit_id, new WP_Error( 'uncaught_exception', __( 'The operation failed unexpectedly.', 'wpml-content-mcp' ) ) );
			$this->active_uuid = null;
			throw $throwable;
		}
		$this->active_uuid = null;
		if ( ! $this->finalize( $audit_id, $result ) ) {
			return new WP_Error(
				'audit_finalize_failed',
				__( 'The operation completed, but its audit record could not be finalized. Do not retry automatically.', 'wpml-content-mcp' ),
				array( 'audit_id' => $audit_id )
			);
		}
		if ( is_array( $result ) ) {
			if ( isset( $result['audit_id'] ) ) {
				$result['operation_audit_id'] = $audit_id;
			} else {
				$result['audit_id'] = $audit_id;
			}
		}
		return $result;
	}

	/** @param array<string,mixed> $before */
	public function begin_mutation( int $post_id, array $before, ?string $proposal_uuid = null ): true|WP_Error {
		global $wpdb;
		if ( null === $this->active_uuid ) {
			return new WP_Error( 'audit_context_missing', __( 'The mutation has no active audit context.', 'wpml-content-mcp' ) );
		}
		$this->mutation = array( 'post_id' => $post_id, 'before' => $before, 'after' => $before, 'proposal_uuid' => $proposal_uuid );
		$updated = $wpdb->update(
			Plugin::audit_table(),
			array(
				'post_id' => $post_id,
				'proposal_uuid' => $proposal_uuid,
				'before_snapshot' => wp_json_encode( $before ),
			),
			array( 'uuid' => $this->active_uuid, 'status' => 'running' ),
			array( '%d', '%s', '%s' ),
			array( '%s', '%s' )
		);
		if ( false === $updated || 1 !== $updated ) {
			$this->mutation = null;
			return new WP_Error( 'audit_snapshot_failed', __( 'The before snapshot could not be secured, so the content was not changed.', 'wpml-content-mcp' ) );
		}
		return true;
	}

	/** @param array<string,mixed> $before @param array<string,mixed> $after */
	public function capture_mutation( int $post_id, array $before, array $after, ?string $proposal_uuid = null ): void {
		global $wpdb;
		$this->mutation = array( 'post_id' => $post_id, 'before' => $before, 'after' => $after, 'proposal_uuid' => $proposal_uuid );
		if ( null !== $this->active_uuid ) {
			$wpdb->update(
				Plugin::audit_table(),
				array( 'after_snapshot' => wp_json_encode( $after ) ),
				array( 'uuid' => $this->active_uuid, 'status' => 'running' ),
				array( '%s' ),
				array( '%s', '%s' )
			);
		}
	}

	public function mark_restored_from( string $audit_uuid ): void {
		$this->restored_from = $audit_uuid;
	}

	/** @return array<string,mixed>|WP_Error */
	public function get( string $uuid ): array|WP_Error {
		global $wpdb;
		if ( ! wp_is_uuid( $uuid ) ) {
			return new WP_Error( 'audit_not_found', __( 'Audit record was not found.', 'wpml-content-mcp' ) );
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE uuid=%s', Plugin::audit_table(), $uuid ), ARRAY_A );
		if ( ! $row ) {
			return new WP_Error( 'audit_not_found', __( 'Audit record was not found.', 'wpml-content-mcp' ) );
		}
		if ( ! $this->can_access( $row ) ) {
			return new WP_Error( 'audit_not_allowed', __( 'The current user cannot access this audit record.', 'wpml-content-mcp' ) );
		}
		return $this->format( $row );
	}

	/** @return array<string,mixed> */
	public function list( array $input = array() ): array {
		global $wpdb;
		$active_uuid = $this->active_uuid ?? '';
		$post_id = ! empty( $input['post_id'] ) ? (int) $input['post_id'] : 0;
		$ability = ! empty( $input['ability'] ) ? sanitize_key( (string) $input['ability'] ) : '';
		$limit = min( 100, max( 1, (int) ( $input['limit'] ?? 20 ) ) );
		$batch_size = current_user_can( 'manage_options' ) ? $limit : min( 500, max( 100, $limit * 5 ) );
		$cursor = 0;
		$items = array();
		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE (%s='' OR uuid<>%s) AND (%d=0 OR post_id=%d) AND (%s='' OR ability=%s) AND (%d=0 OR id<%d) ORDER BY id DESC LIMIT %d",
					Plugin::audit_table(),
					$active_uuid,
					$active_uuid,
					$post_id,
					$post_id,
					$ability,
					$ability,
					$cursor,
					$cursor,
					$batch_size
				),
				ARRAY_A
			);
			foreach ( $rows as $row ) {
				$cursor = (int) $row['id'];
				if ( ! $this->can_access( $row ) ) {
					continue;
				}
				$items[] = $this->format_list_item( $row );
				if ( count( $items ) >= $limit ) {
					break 2;
				}
			}
		} while ( count( $rows ) === $batch_size );
		return array( 'items' => $items, 'count' => count( $items ) );
	}

	/** @return array<string,mixed> */
	private function format_list_item( array $row ): array {
		$can_view_identity = current_user_can( 'manage_options' ) || (int) $row['user_id'] === get_current_user_id();
		return array(
			'audit_id' => $row['uuid'],
			'ability' => $row['ability'],
			'user_id' => (int) $row['user_id'],
			'application_name' => $can_view_identity && $row['application_name'] ? $row['application_name'] : null,
			'post_id' => $row['post_id'] ? (int) $row['post_id'] : null,
			'proposal_id' => $row['proposal_uuid'] ?: null,
			'status' => $row['status'],
			'error_code' => $row['error_code'] ?: null,
			'has_snapshot' => ! empty( $row['before_snapshot'] ),
			'created_at' => $row['created_at'],
		);
	}

	/** @return array<string,mixed> */
	private function format( array $row ): array {
		$can_view_identity = current_user_can( 'manage_options' ) || (int) $row['user_id'] === get_current_user_id();
		return array(
			'audit_id' => $row['uuid'],
			'ability' => $row['ability'],
			'user_id' => (int) $row['user_id'],
			'application_password_uuid' => $can_view_identity && $row['application_password_uuid'] ? $row['application_password_uuid'] : null,
			'application_name' => $can_view_identity && $row['application_name'] ? $row['application_name'] : null,
			'transport' => $row['transport'],
			'post_id' => $row['post_id'] ? (int) $row['post_id'] : null,
			'proposal_id' => $row['proposal_uuid'] ?: null,
			'status' => $row['status'],
			'error_code' => $row['error_code'] ?: null,
			'input' => json_decode( $row['input_summary'], true ),
			'result' => json_decode( $row['result_summary'], true ),
			'before' => $row['before_snapshot'] ? json_decode( $row['before_snapshot'], true ) : null,
			'after' => $row['after_snapshot'] ? json_decode( $row['after_snapshot'], true ) : null,
			'restored_from' => $row['restored_from_uuid'] ?: null,
			'created_at' => $row['created_at'],
		);
	}

	private function reserve( string $ability, array $input ): string|WP_Error {
		global $wpdb, $wp_rest_application_password_uuid;
		$uuid = wp_generate_uuid4();
		$user_id = get_current_user_id();
		$app_uuid = is_string( $wp_rest_application_password_uuid ?? null ) ? $wp_rest_application_password_uuid : null;
		$app_name = null;
		if ( $app_uuid && class_exists( '\\WP_Application_Passwords' ) ) {
			$app = \WP_Application_Passwords::get_user_application_password( $user_id, $app_uuid );
			$app_name = is_array( $app ) ? (string) $app['name'] : null;
		}
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
		$inserted = $wpdb->insert(
			Plugin::audit_table(),
			array(
				'uuid' => $uuid,
				'ability' => sanitize_key( $ability ),
				'user_id' => $user_id,
				'application_password_uuid' => $app_uuid,
				'application_name' => $app_name,
				'transport' => defined( 'WP_CLI' ) && WP_CLI ? 'stdio' : ( $app_uuid ? 'http' : 'wordpress' ),
				'remote_hash' => '' === $remote ? null : hash_hmac( 'sha256', $remote, wp_salt( 'auth' ) ),
				'request_hash' => hash( 'sha256', $user_id . '|' . $ability . '|' . wp_json_encode( $input ) . '|' . microtime( true ) ),
				'post_id' => isset( $input['post_id'] ) ? (int) $input['post_id'] : null,
				'proposal_uuid' => isset( $input['proposal_id'] ) ? sanitize_text_field( (string) $input['proposal_id'] ) : null,
				'status' => 'running',
				'error_code' => null,
				'input_summary' => wp_json_encode( $this->input_summary( $input ) ),
				'result_summary' => '{}',
				'before_snapshot' => null,
				'after_snapshot' => null,
				'restored_from_uuid' => null,
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		return false === $inserted
			? new WP_Error( 'audit_unavailable', __( 'The audit log is unavailable, so the operation was not executed.', 'wpml-content-mcp' ) )
			: $uuid;
	}

	/** @param mixed $result */
	private function finalize( string $uuid, $result ): bool {
		global $wpdb;
		$error = is_wp_error( $result );
		$summary = $error ? array( 'message' => $result->get_error_message(), 'data' => $result->get_error_data() ) : $this->result_summary( $result );
		$data = array(
			'status' => $error ? 'error' : 'success',
			'error_code' => $error ? $result->get_error_code() : null,
			'result_summary' => wp_json_encode( $summary ),
		);
		$formats = array( '%s', '%s', '%s' );
		if ( $this->mutation ) {
			$data['post_id'] = $this->mutation['post_id'];
			$data['proposal_uuid'] = $this->mutation['proposal_uuid'];
			$data['before_snapshot'] = wp_json_encode( $this->mutation['before'] );
			$data['after_snapshot'] = wp_json_encode( $this->mutation['after'] );
			array_push( $formats, '%d', '%s', '%s', '%s' );
		}
		if ( null !== $this->restored_from ) {
			$data['restored_from_uuid'] = $this->restored_from;
			$formats[] = '%s';
		}
		$updated = $wpdb->update( Plugin::audit_table(), $data, array( 'uuid' => $uuid ), $formats, array( '%s' ) );
		return false !== $updated;
	}

	/** @return array<string,mixed> */
	private function input_summary( array $input ): array {
		if ( isset( $input['segments'] ) && is_array( $input['segments'] ) ) {
			$input['segment_ids'] = array_keys( $input['segments'] );
			$input['segments_hash'] = hash( 'sha256', (string) wp_json_encode( $input['segments'] ) );
			unset( $input['segments'] );
		}
		if ( isset( $input['idempotency_key'] ) ) {
			$input['idempotency_key_hash'] = hash( 'sha256', (string) $input['idempotency_key'] );
			unset( $input['idempotency_key'] );
		}
		return $input;
	}

	/** @param mixed $result @return array<string,mixed> */
	private function result_summary( $result ): array {
		if ( ! is_array( $result ) ) {
			return array( 'type' => get_debug_type( $result ) );
		}
		$keys = array( 'proposal_id', 'source_post_id', 'target_post_id', 'post_id', 'status', 'count', 'valid' );
		return array_intersect_key( $result, array_flip( $keys ) ) + array( 'keys' => array_keys( $result ) );
	}

	private function can_access( array $row ): bool {
		if ( current_user_can( 'manage_options' ) || (int) $row['user_id'] === get_current_user_id() ) {
			return true;
		}
		$post_id = (int) ( $row['post_id'] ?? 0 );
		return $post_id > 0 && current_user_can( 'edit_post', $post_id ) && ( new Policy() )->allows( 'read', $post_id );
	}
}
