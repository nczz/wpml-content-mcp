<?php

declare(strict_types=1);

namespace WpmlContentMcp;

final class Policy {
	public const OPTION = 'wpml_content_mcp_settings';
	public const USER_META = 'wpml_content_mcp_restrictions';
	public const OPERATIONS = array( 'read', 'edit', 'translate', 'publish', 'restore' );

	/** @return array<string,mixed> */
	public function settings(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? self::normalize_legacy_settings( $stored ) : array();
		return array_replace_recursive(
			array(
				'restrict_post_types' => false,
				'post_types' => array(),
				'read_enabled' => true,
				'disabled_operations' => array(),
				'role_restrictions' => array(),
				'protected_meta_keys' => array(),
				'structure_mode' => 'warn',
				'strict_taxonomy_mapping' => false,
			),
			$stored
		);
	}

	public static function legacy_settings_pending(): bool {
		$stored = get_option( self::OPTION, null );
		return is_array( $stored ) && self::normalize_legacy_settings( $stored ) !== $stored;
	}

	/** Normalize 1.1.0-1.1.2 Read storage without changing effective access. */
	public static function migrate_legacy_settings(): bool {
		$stored = get_option( self::OPTION, null );
		if ( ! is_array( $stored ) ) {
			return true;
		}
		$migrated = self::normalize_legacy_settings( $stored );
		if ( $migrated === $stored || update_option( self::OPTION, $migrated ) ) {
			return true;
		}
		return get_option( self::OPTION, array() ) === $migrated;
	}

	/** @param array<string,mixed> $settings @return array<string,mixed> */
	private static function normalize_legacy_settings( array $settings ): array {
		$disabled = array_values( array_intersect( self::OPERATIONS, array_map( 'sanitize_key', (array) ( $settings['disabled_operations'] ?? array() ) ) ) );
		if ( ! array_key_exists( 'read_enabled', $settings ) ) {
			$settings['read_enabled'] = ! in_array( 'read', $disabled, true );
		} else {
			$settings['read_enabled'] = ! empty( $settings['read_enabled'] );
		}
		$disabled = array_values( array_diff( $disabled, array( 'read' ) ) );
		if ( ! $settings['read_enabled'] ) {
			array_unshift( $disabled, 'read' );
		}
		$settings['disabled_operations'] = $disabled;
		return $settings;
	}

	/** @return array<string,\WP_Post_Type> */
	public function supported_post_types(): array {
		$objects = get_post_types( array( 'show_ui' => true ), 'objects' );
		$allowed = array();
		foreach ( $objects as $name => $object ) {
			if ( 'attachment' === $name ) {
				continue;
			}
			if ( ! post_type_supports( $name, 'title' ) && ! post_type_supports( $name, 'editor' ) ) {
				continue;
			}
			$allowed[ $name ] = $object;
		}
		ksort( $allowed );
		return $allowed;
	}

	/** @return array<int,array<string,mixed>> */
	public function describe_post_types(): array {
		$items = array();
		foreach ( $this->supported_post_types() as $name => $object ) {
			if ( ! $this->post_type_allowed( $name ) || ! current_user_can( $object->cap->edit_posts ) ) {
				continue;
			}
			$items[] = array(
				'name' => $name,
				'label' => $object->labels->singular_name ?: $object->label,
				'hierarchical' => (bool) $object->hierarchical,
				'wpml_translatable' => (bool) apply_filters( 'wpml_is_translated_post_type', false, $name ),
				'supports' => get_all_post_type_supports( $name ),
			);
		}
		return $items;
	}

	public function allows( string $operation, int $post_id = 0, ?string $post_type = null ): bool {
		if ( ! is_user_logged_in() || ! in_array( $operation, self::OPERATIONS, true ) ) {
			return false;
		}
		if ( $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post ) {
				return false;
			}
			$post_type = $post->post_type;
		}
		if ( ! $post_type || ! $this->post_type_allowed( $post_type ) ) {
			return false;
		}
		if ( $this->operation_denied( $operation ) ) {
			return false;
		}
		$object = get_post_type_object( $post_type );
		if ( ! $object ) {
			return false;
		}
		if ( 'translate' === $operation && ! apply_filters( 'wpml_is_translated_post_type', false, $post_type ) ) {
			return false;
		}
		if ( 'publish' === $operation ) {
			return current_user_can( $object->cap->publish_posts ) && ( ! $post_id || current_user_can( 'edit_post', $post_id ) );
		}
		if ( $post_id ) {
			return 'read' === $operation ? current_user_can( 'read_post', $post_id ) : current_user_can( 'edit_post', $post_id );
		}
		return current_user_can( $object->cap->edit_posts );
	}

	public function post_type_allowed( string $post_type, ?int $user_id = null ): bool {
		if ( ! isset( $this->supported_post_types()[ $post_type ] ) ) {
			return false;
		}
		$settings = $this->settings();
		if ( ! empty( $settings['restrict_post_types'] ) && ! in_array( $post_type, (array) $settings['post_types'], true ) ) {
			return false;
		}
		$user = get_userdata( $user_id ?: get_current_user_id() );
		if ( ! $user ) {
			return false;
		}
		foreach ( $user->roles as $role ) {
			$denied = (array) ( $settings['role_restrictions'][ $role ]['post_types'] ?? array() );
			if ( in_array( $post_type, $denied, true ) ) {
				return false;
			}
		}
		$user_rules = $this->user_restrictions( $user->ID );
		return ! in_array( $post_type, $user_rules['post_types'], true );
	}

	/** @return array{post_types:string[],operations:string[]} */
	public function user_restrictions( int $user_id ): array {
		$value = get_user_meta( $user_id, self::USER_META, true );
		$value = is_array( $value ) ? $value : array();
		return array(
			'post_types' => array_values( array_intersect( array_keys( $this->supported_post_types() ), array_map( 'sanitize_key', (array) ( $value['post_types'] ?? array() ) ) ) ),
			'operations' => array_values( array_intersect( self::OPERATIONS, array_map( 'sanitize_key', (array) ( $value['operations'] ?? array() ) ) ) ),
		);
	}

	/** @return string[] */
	public function protected_meta_keys(): array {
		return array_values( array_unique( array_map( 'sanitize_key', (array) $this->settings()['protected_meta_keys'] ) ) );
	}

	public function strict_structure(): bool {
		return 'strict' === $this->settings()['structure_mode'];
	}

	public function strict_taxonomy_mapping(): bool {
		return ! empty( $this->settings()['strict_taxonomy_mapping'] );
	}

	/** @param mixed $input @return array<string,mixed> */
	public function sanitize_settings( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$post_types = array_keys( $this->supported_post_types() );
		$roles = array_keys( wp_roles()->roles );
		$protected_meta = $input['protected_meta_keys'] ?? array();
		if ( is_string( $protected_meta ) ) {
			$protected_meta = preg_split( '/[\s,]+/', $protected_meta ) ?: array();
		}
		$disabled_operations = array_values( array_intersect( self::OPERATIONS, array_map( 'sanitize_key', (array) ( $input['disabled_operations'] ?? array() ) ) ) );
		$disabled_operations = array_values( array_diff( $disabled_operations, array( 'read' ) ) );
		$read_enabled = ! array_key_exists( 'read_enabled', $input ) || ! empty( $input['read_enabled'] );
		if ( ! $read_enabled ) {
			array_unshift( $disabled_operations, 'read' );
		}
		$clean = array(
			'restrict_post_types' => ! empty( $input['restrict_post_types'] ),
			'post_types' => array_values( array_intersect( $post_types, array_map( 'sanitize_key', (array) ( $input['post_types'] ?? array() ) ) ) ),
			'read_enabled' => $read_enabled,
			'disabled_operations' => $disabled_operations,
			'role_restrictions' => array(),
			'protected_meta_keys' => array_values( array_filter( array_map( 'sanitize_key', (array) $protected_meta ) ) ),
			'structure_mode' => 'strict' === ( $input['structure_mode'] ?? '' ) ? 'strict' : 'warn',
			'strict_taxonomy_mapping' => ! empty( $input['strict_taxonomy_mapping'] ),
		);
		foreach ( $roles as $role ) {
			$rules = (array) ( $input['role_restrictions'][ $role ] ?? array() );
			$clean['role_restrictions'][ $role ] = array(
				'post_types' => array_values( array_intersect( $post_types, array_map( 'sanitize_key', (array) ( $rules['post_types'] ?? array() ) ) ) ),
				'operations' => array_values( array_intersect( self::OPERATIONS, array_map( 'sanitize_key', (array) ( $rules['operations'] ?? array() ) ) ) ),
			);
		}
		return $clean;
	}

	private function operation_denied( string $operation ): bool {
		$settings = $this->settings();
		if ( ( 'read' === $operation && empty( $settings['read_enabled'] ) ) || in_array( $operation, (array) $settings['disabled_operations'], true ) ) {
			return true;
		}
		$user = wp_get_current_user();
		foreach ( $user->roles as $role ) {
			if ( in_array( $operation, (array) ( $settings['role_restrictions'][ $role ]['operations'] ?? array() ), true ) ) {
				return true;
			}
		}
		return in_array( $operation, $this->user_restrictions( $user->ID )['operations'], true );
	}
}
