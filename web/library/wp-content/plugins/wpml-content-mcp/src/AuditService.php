<?php

declare(strict_types=1);

namespace WpmlContentMcp;

use Throwable;
use WP_Error;

final class AuditService {
	/** @var array<string,mixed>|null */
	private ?array $mutation = null;
	private ?string $restored_from = null;

	/** @return mixed */
	public function run( string $ability, array $input, callable $callback ) {
		$this->mutation = null;
		$this->restored_from = null;
		try {
			$result = $callback( $input );
			$audit_id = $this->insert( $ability, $input, $result );
			if ( is_array( $result ) ) {
				if ( isset( $result['audit_id'] ) ) {
					$result['operation_audit_id'] = $audit_id;
				} else {
					$result['audit_id'] = $audit_id;
				}
			}
			return $result;
		} catch ( Throwable $throwable ) {
			$this->insert( $ability, $input, new WP_Error( 'uncaught_exception', $throwable->getMessage() ) );
			throw $throwable;
		}
	}

	/** @param array<string,mixed> $before @param array<string,mixed> $after */
	public function capture_mutation( int $post_id, array $before, array $after, ?string $proposal_uuid = null ): void {
		$this->mutation = array( 'post_id' => $post_id, 'before' => $before, 'after' => $after, 'proposal_uuid' => $proposal_uuid );
	}

	public function mark_restored_from( string $audit_uuid ): void {
		$this->restored_from = $audit_uuid;
	}

	/** @return array<string,mixed>|WP_Error */
	public function get( string $uuid ): array|WP_Error {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Plugin::audit_table() . ' WHERE uuid=%s', $uuid ), ARRAY_A );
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
		$where = array( '1=1' );
		$args = array();
		if ( ! empty( $input['post_id'] ) ) {
			$where[] = 'post_id=%d';
			$args[] = (int) $input['post_id'];
		}
		if ( ! empty( $input['ability'] ) ) {
			$where[] = 'ability=%s';
			$args[] = sanitize_key( (string) $input['ability'] );
		}
		$limit = min( 100, max( 1, (int) ( $input['limit'] ?? 20 ) ) );
		$batch_size = current_user_can( 'manage_options' ) ? $limit : min( 500, max( 100, $limit * 5 ) );
		$cursor = null;
		$items = array();
		do {
			$batch_where = $where;
			$batch_args = $args;
			if ( null !== $cursor ) {
				$batch_where[] = 'id<%d';
				$batch_args[] = $cursor;
			}
			$sql = 'SELECT * FROM ' . Plugin::audit_table() . ' WHERE ' . implode( ' AND ', $batch_where ) . ' ORDER BY id DESC LIMIT ' . $batch_size;
			$rows = $wpdb->get_results( $batch_args ? $wpdb->prepare( $sql, $batch_args ) : $sql, ARRAY_A );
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
		return array(
			'audit_id' => $row['uuid'],
			'ability' => $row['ability'],
			'user_id' => (int) $row['user_id'],
			'application_name' => $row['application_name'] ?: null,
			'post_id' => $row['post_id'] ? (int) $row['post_id'] : null,
			'proposal_id' => $row['proposal_uuid'] ?: null,
			'status' => $row['status'],
			'error_code' => $row['error_code'] ?: null,
			'has_snapshot' => ! empty( $row['before_snapshot'] ),
			'created_at' => $row['created_at'],
		);
	}

	private function format( array $row ): array {
		return array(
			'audit_id' => $row['uuid'],
			'ability' => $row['ability'],
			'user_id' => (int) $row['user_id'],
			'application_password_uuid' => $row['application_password_uuid'] ?: null,
			'application_name' => $row['application_name'] ?: null,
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

	/** @param mixed $result */
	private function insert( string $ability, array $input, $result ): string {
		global $wpdb, $wp_rest_application_password_uuid;
		$uuid = wp_generate_uuid4();
		$user_id = get_current_user_id();
		$app_uuid = is_string( $wp_rest_application_password_uuid ?? null ) ? $wp_rest_application_password_uuid : null;
		$app_name = null;
		if ( $app_uuid && class_exists( '\\WP_Application_Passwords' ) ) {
			$app = \WP_Application_Passwords::get_user_application_password( $user_id, $app_uuid );
			$app_name = is_array( $app ) ? (string) $app['name'] : null;
		}
		$error = is_wp_error( $result );
		$summary = $error ? array( 'message' => $result->get_error_message(), 'data' => $result->get_error_data() ) : $this->result_summary( $result );
		$mutation = $this->mutation ?: array();
		$remote = (string) ( $_SERVER['REMOTE_ADDR'] ?? '' );
		$wpdb->insert(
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
				'post_id' => $mutation['post_id'] ?? ( isset( $input['post_id'] ) ? (int) $input['post_id'] : null ),
				'proposal_uuid' => $mutation['proposal_uuid'] ?? ( $input['proposal_id'] ?? null ),
				'status' => $error ? 'error' : 'success',
				'error_code' => $error ? $result->get_error_code() : null,
				'input_summary' => wp_json_encode( $this->input_summary( $input ) ),
				'result_summary' => wp_json_encode( $summary ),
				'before_snapshot' => isset( $mutation['before'] ) ? wp_json_encode( $mutation['before'] ) : null,
				'after_snapshot' => isset( $mutation['after'] ) ? wp_json_encode( $mutation['after'] ) : null,
				'restored_from_uuid' => $this->restored_from,
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		return $uuid;
	}

	/** @return array<string,mixed> */
	private function input_summary( array $input ): array {
		if ( isset( $input['segments'] ) && is_array( $input['segments'] ) ) {
			$input['segment_ids'] = array_keys( $input['segments'] );
			$input['segments_hash'] = hash( 'sha256', (string) wp_json_encode( $input['segments'] ) );
			unset( $input['segments'] );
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
		return ! empty( $row['post_id'] ) && current_user_can( 'edit_post', (int) $row['post_id'] );
	}
}
