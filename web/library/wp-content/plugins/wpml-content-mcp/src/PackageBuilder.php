<?php

declare(strict_types=1);

namespace WpmlContentMcp;

use WP_Error;
use WP_Query;

final class PackageBuilder {
	public function __construct(
		private readonly WpmlGateway $wpml,
		private readonly StructureGuard $guard,
		private readonly Policy $policy
	) {}

	/** @return array<string,mixed> */
	public function post_types(): array {
		$items = $this->policy->describe_post_types();
		return array( 'items' => $items, 'count' => count( $items ) );
	}

	/** @return array<string,mixed> */
	public function languages(): array {
		$items = $this->wpml->languages();
		return array( 'items' => $items, 'count' => count( $items ) );
	}

	/** @return array<string,mixed>|WP_Error */
	public function search( array $input ): array|WP_Error {
		$post_types = array_keys( $this->policy->supported_post_types() );
		if ( ! empty( $input['post_type'] ) ) {
			$post_type = sanitize_key( (string) $input['post_type'] );
			if ( ! in_array( $post_type, $post_types, true ) || ! $this->policy->post_type_allowed( $post_type ) ) {
				return new WP_Error( 'post_type_not_allowed', __( 'This post type is unavailable for the current user.', 'wpml-content-mcp' ) );
			}
			$post_types = array( $post_type );
		} else {
			$post_types = array_values( array_filter( $post_types, fn( string $type ): bool => $this->policy->post_type_allowed( $type ) ) );
		}
		$limit = min( 100, max( 1, (int) ( $input['limit'] ?? 20 ) ) );
		$query = new WP_Query(
			array(
				'post_type' => $post_types,
				'post_status' => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				's' => sanitize_text_field( (string) ( $input['search'] ?? '' ) ),
				'posts_per_page' => min( 500, max( $limit, $limit * 5 ) ),
				'orderby' => 'modified',
				'order' => 'DESC',
				'perm' => 'readable',
				'suppress_filters' => true,
			)
		);
		$items = array();
		foreach ( $query->posts as $post ) {
			if ( ! $this->policy->allows( 'read', (int) $post->ID ) ) {
				continue;
			}
			$details = $this->wpml->details( (int) $post->ID );
			$language = is_wp_error( $details ) ? null : $details['language_code'];
			if ( ! empty( $input['language'] ) && $language !== (string) $input['language'] ) {
				continue;
			}
			$items[] = array(
				'id' => (int) $post->ID,
				'type' => $post->post_type,
				'status' => $post->post_status,
				'title' => get_the_title( $post ),
				'language' => $language,
				'modified_gmt' => $post->post_modified_gmt,
			);
			if ( count( $items ) >= $limit ) {
				break;
			}
		}
		return array( 'items' => $items, 'count' => count( $items ) );
	}

	/** @return array<string,mixed>|WP_Error */
	public function describe( int $post_id ): array|WP_Error {
		$post = $this->allowed_post( $post_id, 'read' );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$details = $this->wpml->details( $post_id );
		$original = is_wp_error( $details ) ? $details : $this->wpml->original( $post_id );
		return array(
			'id' => $post_id,
			'type' => $post->post_type,
			'status' => $post->post_status,
			'language' => is_wp_error( $details ) ? null : $details['language_code'],
			'source_language' => is_wp_error( $details ) ? null : $details['source_language_code'],
			'trid' => is_wp_error( $details ) ? null : $details['trid'],
			'original_post_id' => is_wp_error( $original ) ? null : $original['post_id'],
			'is_original' => ! is_wp_error( $details ) && null === $details['source_language_code'],
			'is_duplicate' => (bool) get_post_meta( $post_id, '_icl_lang_duplicate_of', true ),
			'segments' => $this->segments( $post_id ),
			'segment_metadata' => $this->segment_metadata( $post_id ),
			'allowed_target_languages' => $this->wpml->allowed_target_languages(),
			'modified_gmt' => $post->post_modified_gmt,
		);
	}

	/** @return array<string,mixed>|WP_Error */
	public function prepare( string $mode, int $post_id, ?string $target_language = null ): array|WP_Error {
		if ( ! in_array( $mode, array( 'source_edit', 'translation' ), true ) ) {
			return new WP_Error( 'invalid_mode', __( 'Mode must be source_edit or translation.', 'wpml-content-mcp' ) );
		}
		$operation = 'translation' === $mode ? 'translate' : 'edit';
		$post = $this->allowed_post( $post_id, $operation );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$target = null;
		$source_id = $post_id;
		if ( 'translation' === $mode ) {
			$ready = $this->wpml->assert_ready();
			if ( is_wp_error( $ready ) ) {
				return $ready;
			}
			if ( ! $target_language ) {
				return new WP_Error( 'target_required', __( 'A target language is required.', 'wpml-content-mcp' ) );
			}
			$target = $this->wpml->target( $post_id, $target_language );
			if ( is_wp_error( $target ) ) {
				return $target;
			}
			$language_check = $this->wpml->validate_target_language( $target['source_language'], $target_language );
			if ( is_wp_error( $language_check ) ) {
				return $language_check;
			}
			$source_id = (int) $target['original_post_id'];
			if ( ! $this->policy->allows( 'translate', $source_id ) ) {
				return new WP_Error( 'operation_not_allowed', __( 'Translation is restricted for this content.', 'wpml-content-mcp' ) );
			}
			$conflict = $this->wpml->conflict( $source_id, $target['target_post_id'], $target_language );
			if ( is_wp_error( $conflict ) ) {
				return $conflict;
			}
		}
		$source_post = get_post( $source_id );
		$details = $this->wpml->details( $source_id );
		$segments = $this->segments( $source_id );
		$target_id = 'translation' === $mode ? $target['target_post_id'] : $source_id;
		if ( $target_id && 'translation' === $mode && ! $this->policy->allows( 'translate', (int) $target_id ) ) {
			return new WP_Error( 'target_not_allowed', __( 'The current user cannot access the existing translation target.', 'wpml-content-mcp' ) );
		}
		$target_segments = $target_id ? $this->segments( (int) $target_id ) : array();
		return array(
			'mode' => $mode,
			'source_post_id' => $source_id,
			'target_post_id' => $target_id,
			'post_type' => $source_post->post_type,
			'source_language' => is_wp_error( $details ) ? null : $details['language_code'],
			'target_language' => $target_language,
			'is_duplicate' => (bool) ( $target['is_duplicate'] ?? false ),
			'source_hash' => $this->hash( $source_id, $segments, $details ),
			'target_hash' => $target_id ? $this->hash( (int) $target_id, $target_segments, $this->wpml->details( (int) $target_id ) ) : hash( 'sha256', 'new' ),
			'segments' => $segments,
			'segment_metadata' => $this->segment_metadata( $source_id ),
			'target_segments' => $target_segments,
			'protected' => $this->protected_fields( $source_id ),
		);
	}

	/** @param array<string,string> $candidate @return array{valid:bool,errors:string[],warnings:string[],diff:array<string,mixed>} */
	public function validate_segments( array $package, array $candidate ): array {
		$source = $package['segments'];
		$errors = array();
		$warnings = array();
		$total_bytes = array_sum( array_map( static fn( $value ): int => is_string( $value ) ? strlen( $value ) : 0, $candidate ) );
		if ( $total_bytes > 10000000 ) {
			$errors[] = __( 'The combined segment payload exceeds the 10 MB limit.', 'wpml-content-mcp' );
		}
		$source_ids = array_keys( $source );
		$candidate_ids = array_keys( $candidate );
		sort( $source_ids );
		sort( $candidate_ids );
		if ( $source_ids !== $candidate_ids ) {
			$errors[] = __( 'Segment IDs must exactly match the package.', 'wpml-content-mcp' );
		}
		foreach ( $source as $id => $value ) {
			if ( ! array_key_exists( $id, $candidate ) || ! is_string( $candidate[ $id ] ) ) {
				continue;
			}
			if ( strlen( $candidate[ $id ] ) > 500000 ) {
				/* translators: %s: segment identifier. */
				$errors[] = sprintf( __( 'Segment %s exceeds the size limit.', 'wpml-content-mcp' ), $id );
			}
			$changes = $this->guard->compare( $value, $candidate[ $id ] );
			foreach ( $changes as $change ) {
				/* translators: 1: segment identifier, 2: structural warning. */
				$warnings[] = sprintf( __( '%1$s: %2$s', 'wpml-content-mcp' ), $id, $change );
			}
		}
		if ( isset( $candidate['title'] ) && '' === trim( $candidate['title'] ) ) {
			$errors[] = __( 'Title cannot be empty.', 'wpml-content-mcp' );
		}
		if ( $this->policy->strict_structure() && $warnings ) {
			$errors = array_merge( $errors, $warnings );
		}
		$diff = array();
		foreach ( $source as $id => $value ) {
			$next = $candidate[ $id ] ?? null;
			$diff[ $id ] = array( 'changed' => $value !== $next, 'before_chars' => strlen( $value ), 'after_chars' => is_string( $next ) ? strlen( $next ) : null );
		}
		return array( 'valid' => ! $errors, 'errors' => array_values( array_unique( $errors ) ), 'warnings' => array_values( array_unique( $warnings ) ), 'diff' => $diff );
	}

	/** @return array<string,string> */
	public function segments( int $post_id ): array {
		$post = get_post( $post_id );
		$segments = array();
		if ( post_type_supports( $post->post_type, 'title' ) ) {
			$segments['title'] = (string) $post->post_title;
		}
		if ( post_type_supports( $post->post_type, 'excerpt' ) ) {
			$segments['excerpt'] = (string) $post->post_excerpt;
		}
		if ( post_type_supports( $post->post_type, 'editor' ) ) {
			$segments['content'] = (string) $post->post_content;
		}
		foreach ( $this->translatable_meta_keys( $post_id ) as $key ) {
			$segments[ 'meta:' . $key ] = (string) get_post_meta( $post_id, $key, true );
		}
		return $segments;
	}

	/** @return array<string,array<string,string>> */
	public function segment_metadata( int $post_id ): array {
		$post = get_post( $post_id );
		$meta = array();
		if ( post_type_supports( $post->post_type, 'title' ) ) {
			$meta['title'] = array( 'label' => __( 'Title', 'wpml-content-mcp' ), 'source' => 'post_title' );
		}
		if ( post_type_supports( $post->post_type, 'excerpt' ) ) {
			$meta['excerpt'] = array( 'label' => __( 'Excerpt', 'wpml-content-mcp' ), 'source' => 'post_excerpt' );
		}
		if ( post_type_supports( $post->post_type, 'editor' ) ) {
			$meta['content'] = array( 'label' => __( 'Content', 'wpml-content-mcp' ), 'source' => 'post_content' );
		}
		foreach ( $this->translatable_meta_keys( $post_id ) as $key ) {
			$field = function_exists( 'get_field_object' ) ? get_field_object( $key, $post_id, false ) : false;
			$meta[ 'meta:' . $key ] = array( 'label' => is_array( $field ) && ! empty( $field['label'] ) ? (string) $field['label'] : $key, 'source' => 'post_meta' );
		}
		return $meta;
	}

	/** @param array<string,string> $segments */
	public function write_segments( int $post_id, array $segments, ?string $status = null ): int|WP_Error {
		$update = array( 'ID' => $post_id );
		$allowed_meta = array_flip( $this->translatable_meta_keys( $post_id ) );
		foreach ( array( 'title' => 'post_title', 'excerpt' => 'post_excerpt', 'content' => 'post_content' ) as $segment => $field ) {
			if ( array_key_exists( $segment, $segments ) ) {
				$update[ $field ] = $segments[ $segment ];
			}
		}
		foreach ( $segments as $id => $value ) {
			if ( str_starts_with( $id, 'meta:' ) && ! isset( $allowed_meta[ substr( $id, 5 ) ] ) ) {
				return new WP_Error( 'meta_not_allowed', __( 'A metadata segment is no longer editable by the current user.', 'wpml-content-mcp' ) );
			}
		}
		if ( $status ) {
			$update['post_status'] = $status;
		}
		$updated = wp_update_post( $update, true );
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}
		$post_type = get_post_type( $post_id );
		foreach ( $segments as $id => $value ) {
			if ( str_starts_with( $id, 'meta:' ) ) {
				$key = substr( $id, 5 );
				update_post_meta( $post_id, $key, sanitize_meta( $key, $value, 'post', $post_type ?: '' ) );
				$this->flush_acf_value_cache( $post_id, $key );
			}
		}
		return (int) $updated;
	}

	/** @return array<string,mixed>|WP_Error */
	public function capture_snapshot( int $post_id ): array|WP_Error {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'post_not_found', __( 'Content was not found.', 'wpml-content-mcp' ) );
		}
		$meta = array();
		foreach ( $this->translatable_meta_keys( $post_id ) as $key ) {
			$meta[ $key ] = array( 'exists' => metadata_exists( 'post', $post_id, $key ), 'value' => get_post_meta( $post_id, $key, true ) );
		}
		return array(
			'version' => 1,
			'post_id' => $post_id,
			'post_type' => $post->post_type,
			'post' => array( 'post_title' => $post->post_title, 'post_excerpt' => $post->post_excerpt, 'post_content' => $post->post_content, 'post_status' => $post->post_status ),
			'meta' => $meta,
			'wpml_duplicate' => array(
				'exists' => metadata_exists( 'post', $post_id, '_icl_lang_duplicate_of' ),
				'value' => get_post_meta( $post_id, '_icl_lang_duplicate_of', true ),
			),
			'taxonomies' => $this->raw_taxonomies( $post_id ),
		);
	}

	/** @param array<string,mixed> $snapshot */
	public function restore_snapshot( array $snapshot ): int|WP_Error {
		$post_id = (int) ( $snapshot['post_id'] ?? 0 );
		$post = get_post( $post_id );
		if ( ! $post || $post->post_type !== ( $snapshot['post_type'] ?? null ) ) {
			return new WP_Error( 'snapshot_target_invalid', __( 'The snapshot target no longer matches the content.', 'wpml-content-mcp' ) );
		}
		foreach ( (array) $snapshot['meta'] as $key => $entry ) {
			if ( ! current_user_can( 'edit_post_meta', $post_id, (string) $key ) ) {
				return new WP_Error( 'meta_not_allowed', __( 'The current user cannot restore one or more metadata fields.', 'wpml-content-mcp' ) );
			}
		}
		$taxonomy_check = $this->validate_taxonomies_raw( $post_id, (array) $snapshot['taxonomies'] );
		if ( is_wp_error( $taxonomy_check ) ) {
			return $taxonomy_check;
		}
		$post_data = $snapshot['post'] ?? null;
		$required_fields = array( 'post_title', 'post_excerpt', 'post_content', 'post_status' );
		if ( ! is_array( $post_data ) || array_diff( $required_fields, array_keys( $post_data ) ) || array_diff( array_keys( $post_data ), $required_fields ) || array_filter( $post_data, static fn( $value ): bool => ! is_string( $value ) ) ) {
			return new WP_Error( 'snapshot_invalid', __( 'The stored content snapshot is invalid.', 'wpml-content-mcp' ) );
		}
		$result = wp_update_post(
			array(
				'ID' => $post_id,
				'post_title' => $post_data['post_title'],
				'post_excerpt' => $post_data['post_excerpt'],
				'post_content' => $post_data['post_content'],
				'post_status' => $post_data['post_status'],
			),
			true
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		foreach ( (array) $snapshot['meta'] as $key => $entry ) {
			$key = (string) $key;
			if ( ! empty( $entry['exists'] ) ) {
				update_post_meta( $post_id, $key, sanitize_meta( $key, $entry['value'], 'post', $post->post_type ) );
			} else {
				delete_post_meta( $post_id, $key );
			}
			$this->flush_acf_value_cache( $post_id, $key );
		}
		if ( ! empty( $snapshot['wpml_duplicate']['exists'] ) ) {
			update_post_meta( $post_id, '_icl_lang_duplicate_of', $snapshot['wpml_duplicate']['value'] );
		} else {
			delete_post_meta( $post_id, '_icl_lang_duplicate_of' );
		}
		$terms = $this->set_taxonomies_raw( $post_id, (array) $snapshot['taxonomies'] );
		return is_wp_error( $terms ) ? $terms : (int) $result;
	}

	/** @return array<string,int[]> */
	public function raw_taxonomies( int $post_id ): array {
		global $wpdb;
		$out = array();
		foreach ( get_object_taxonomies( get_post_type( $post_id ) ) as $taxonomy ) {
			$out[ $taxonomy ] = array_map(
				'intval',
				$wpdb->get_col(
					$wpdb->prepare( 'SELECT tt.term_id FROM %i tr JOIN %i tt ON tt.term_taxonomy_id=tr.term_taxonomy_id WHERE tr.object_id=%d AND tt.taxonomy=%s ORDER BY tt.term_id', $wpdb->term_relationships, $wpdb->term_taxonomy, $post_id, $taxonomy )
				)
			);
		}
		return $out;
	}

	/** @param array<string,int[]> $taxonomies */
	public function validate_taxonomies_raw( int $post_id, array $taxonomies ): true|WP_Error {
		$post_type = get_post_type( $post_id );
		foreach ( $taxonomies as $taxonomy => $term_ids ) {
			$taxonomy = (string) $taxonomy;
			$object = get_taxonomy( $taxonomy );
			if ( ! $object || ! $post_type || ! is_object_in_taxonomy( $post_type, $taxonomy ) ) {
				return new WP_Error( 'taxonomy_invalid', __( 'A taxonomy does not belong to the target content type.', 'wpml-content-mcp' ) );
			}
			if ( ! current_user_can( $object->cap->assign_terms ) ) {
				return new WP_Error( 'taxonomy_not_allowed', __( 'The current user cannot assign one or more taxonomies.', 'wpml-content-mcp' ) );
			}
		}
		return true;
	}

	/** @param array<string,int[]> $taxonomies */
	public function set_taxonomies_raw( int $post_id, array $taxonomies ): true|WP_Error {
		$validation = $this->validate_taxonomies_raw( $post_id, $taxonomies );
		if ( is_wp_error( $validation ) ) {
			return $validation;
		}
		$disable_adjustment = static fn(): bool => true;
		add_filter( 'wpml_disable_term_adjust_id', $disable_adjustment );
		try {
			foreach ( $taxonomies as $taxonomy => $term_ids ) {
				$result = wp_set_object_terms( $post_id, array_map( 'intval', (array) $term_ids ), (string) $taxonomy, false );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}
		} finally {
			remove_filter( 'wpml_disable_term_adjust_id', $disable_adjustment );
		}
		return true;
	}
	private function flush_acf_value_cache( int $post_id, string $key ): void {
		if ( ! function_exists( 'acf_flush_value_cache' ) ) {
			return;
		}
		$names = array( $key );
		if ( function_exists( 'get_field_object' ) && function_exists( 'acf_get_field' ) ) {
			$field = get_field_object( $key, $post_id, false );
			$seen = array();
			while ( is_array( $field ) && ! empty( $field['parent'] ) ) {
				$parent_key = (string) $field['parent'];
				if ( isset( $seen[ $parent_key ] ) ) {
					break;
				}
				$seen[ $parent_key ] = true;
				$parent = acf_get_field( $parent_key );
				if ( ! is_array( $parent ) ) {
					break;
				}
				if ( ! empty( $parent['name'] ) ) {
					$names[] = (string) $parent['name'];
				}
				$field = $parent;
			}
		}
		foreach ( array_unique( $names ) as $name ) {
			acf_flush_value_cache( $post_id, $name );
		}
	}


	/** @return string[] */
	private function translatable_meta_keys( int $post_id ): array {
		$settings = (array) get_option( 'icl_sitepress_settings', array() );
		$preferences = (array) ( $settings['translation-management']['custom_fields_translation'] ?? array() );
		$protected = $this->policy->protected_meta_keys();
		$keys = array();
		foreach ( $preferences as $key => $preference ) {
			$key = (string) $key;
			if ( 2 !== (int) $preference || in_array( $key, $protected, true ) || ! metadata_exists( 'post', $post_id, $key ) || ! current_user_can( 'edit_post_meta', $post_id, $key ) ) {
				continue;
			}
			$value = get_post_meta( $post_id, $key, true );
			if ( ! is_string( $value ) || is_serialized( $value ) || preg_match( '/(?:^|_)(?:url|uri|href|src|file|image|attachment|id|control|enabled|status|mode|skip)$/i', $key ) || filter_var( trim( $value ), FILTER_VALIDATE_URL ) ) {
				continue;
			}
			if ( str_starts_with( $value, 'field_' ) ) {
				continue;
			}
			if ( function_exists( 'get_field_object' ) ) {
				$field = get_field_object( $key, $post_id, false );
				if ( is_array( $field ) && ! in_array( (string) $field['type'], array( 'text', 'textarea', 'wysiwyg' ), true ) ) {
					continue;
				}
			}
			$keys[] = $key;
		}
		sort( $keys );
		return $keys;
	}

	/** @return array<string,mixed> */
	private function protected_fields( int $post_id ): array {
		$post = get_post( $post_id );
		$meta = array();
		foreach ( $this->policy->protected_meta_keys() as $key ) {
			$meta[ $key ] = get_post_meta( $post_id, $key, true );
		}
		return array( 'featured_media' => (int) get_post_thumbnail_id( $post_id ), 'slug' => $post->post_name, 'taxonomies' => $this->raw_taxonomies( $post_id ), 'meta' => $meta );
	}

	private function hash( int $post_id, array $segments, array|WP_Error $details ): string {
		$post = get_post( $post_id );
		return hash( 'sha256', (string) wp_json_encode( array( 'id' => $post_id, 'modified' => $post->post_modified_gmt, 'segments' => $segments, 'protected' => $this->protected_fields( $post_id ), 'details' => is_wp_error( $details ) ? $details->get_error_code() : $details ) ) );
	}

	private function allowed_post( int $post_id, string $operation ): \WP_Post|WP_Error {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'post_not_found', __( 'Content was not found.', 'wpml-content-mcp' ) );
		}
		if ( ! $this->policy->allows( $operation, $post_id ) ) {
			return new WP_Error( 'operation_not_allowed', __( 'This operation is restricted for the current user or post type.', 'wpml-content-mcp' ) );
		}
		return $post;
	}
}
