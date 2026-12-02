<?php

declare(strict_types=1);

namespace WpmlContentMcp;

use WP_Error;

final class WpmlGateway {
	public function assert_ready(): true|WP_Error {
		if ( ! defined( 'ICL_SITEPRESS_VERSION' ) ) {
			return new WP_Error( 'wpml_unavailable', __( 'WPML is not active.', 'wpml-content-mcp' ) );
		}
		foreach ( array( 'wpml_element_language_details', 'wpml_get_element_translations', 'wpml_copy_post_to_language' ) as $hook ) {
			if ( ! has_filter( $hook ) ) {
				/* translators: %s: WPML hook name. */
				return new WP_Error( 'wpml_api_unavailable', sprintf( __( 'Required WPML API %s is unavailable.', 'wpml-content-mcp' ), $hook ) );
			}
		}
		return true;
	}

	/** @return array<int,array<string,mixed>> */
	public function languages(): array {
		global $wpdb;
		$settings = (array) get_option( 'icl_sitepress_settings', array() );
		$hidden = array_map( 'strval', (array) ( $settings['hidden_languages'] ?? array() ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT code, english_name, active FROM %i ORDER BY english_name', $wpdb->prefix . 'icl_languages' ), ARRAY_A );
		return array_map(
			static fn( array $row ): array => array(
				'code' => (string) $row['code'],
				'name' => (string) $row['english_name'],
				'active' => (bool) $row['active'],
				'hidden' => in_array( (string) $row['code'], $hidden, true ),
			),
			$rows
		);
	}

	/** @return array<string,mixed>|WP_Error */
	public function details( int $post_id ): array|WP_Error {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'post_not_found', __( 'Content was not found.', 'wpml-content-mcp' ) );
		}
		$element_type = apply_filters( 'wpml_element_type', $post->post_type );
		$details = apply_filters( 'wpml_element_language_details', null, array( 'element_id' => $post_id, 'element_type' => $element_type ) );
		if ( ! is_object( $details ) ) {
			return new WP_Error( 'wpml_details_missing', __( 'The content has no WPML language details.', 'wpml-content-mcp' ) );
		}
		return array(
			'element_type' => (string) $element_type,
			'trid' => (int) $details->trid,
			'language_code' => (string) $details->language_code,
			'source_language_code' => null === $details->source_language_code ? null : (string) $details->source_language_code,
		);
	}

	/** @return array<string,mixed>|WP_Error */
	public function original( int $post_id ): array|WP_Error {
		$details = $this->details( $post_id );
		if ( is_wp_error( $details ) ) {
			return $details;
		}
		$translations = (array) apply_filters( 'wpml_get_element_translations', array(), $details['trid'], $details['element_type'] );
		foreach ( $translations as $language => $translation ) {
			if ( empty( $translation->source_language_code ) ) {
				return array( 'post_id' => (int) $translation->element_id, 'language' => (string) $language, 'details' => $details );
			}
		}
		return new WP_Error( 'wpml_original_missing', __( 'The WPML translation group has no original element.', 'wpml-content-mcp' ) );
	}

	/** @return array<string,mixed>|WP_Error */
	public function target( int $post_id, string $target_language ): array|WP_Error {
		$original = $this->original( $post_id );
		if ( is_wp_error( $original ) ) {
			return $original;
		}
		$details = $this->details( (int) $original['post_id'] );
		$translations = (array) apply_filters( 'wpml_get_element_translations', array(), $details['trid'], $details['element_type'] );
		$target = $translations[ $target_language ] ?? null;
		return array(
			'original_post_id' => (int) $original['post_id'],
			'source_language' => (string) $original['language'],
			'target_language' => $target_language,
			'target_post_id' => $target ? (int) $target->element_id : null,
			'is_duplicate' => $target ? (bool) get_post_meta( (int) $target->element_id, '_icl_lang_duplicate_of', true ) : false,
			'trid' => (int) $details['trid'],
		);
	}

	/** @return string[] */
	public function allowed_target_languages(): array {
		return array_values( array_map( static fn( array $row ): string => $row['code'], array_filter( $this->languages(), static fn( array $row ): bool => $row['active'] && ! $row['hidden'] ) ) );
	}

	public function validate_target_language( string $source, string $target ): true|WP_Error {
		if ( ! preg_match( '/^[A-Za-z0-9_-]{2,16}$/', $target ) ) {
			return new WP_Error( 'target_language_invalid', __( 'Target language has an invalid format.', 'wpml-content-mcp' ) );
		}
		if ( $source === $target ) {
			return new WP_Error( 'same_language', __( 'Source and target languages must differ.', 'wpml-content-mcp' ) );
		}
		if ( ! in_array( $target, $this->allowed_target_languages(), true ) ) {
			return new WP_Error( 'target_language_not_allowed', __( 'Target language is inactive, hidden, or unknown.', 'wpml-content-mcp' ) );
		}
		return true;
	}

	public function conflict( int $source_post_id, ?int $target_post_id, string $target_language ): true|WP_Error {
		global $wpdb;
		$table = $wpdb->prefix . 'icl_translation_status';
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( $target_post_id && $table === $exists ) {
			$status = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT s.status FROM %i s JOIN %i t ON t.translation_id=s.translation_id WHERE t.element_id=%d AND t.element_type LIKE %s LIMIT 1',
					$table,
					$wpdb->prefix . 'icl_translations',
					$target_post_id,
					'post_%'
				)
			);
			if ( in_array( (int) $status, array( 1, 2 ), true ) ) {
				return new WP_Error( 'wpml_job_locked', __( 'A WPML translation job is waiting or in progress.', 'wpml-content-mcp' ) );
			}
		}
		return true;
	}

	public function create_translation( int $source_post_id, string $target_language ): int|WP_Error {
		$created = apply_filters( 'wpml_copy_post_to_language', $source_post_id, $target_language, false );
		return is_numeric( $created ) && (int) $created > 0 ? (int) $created : new WP_Error( 'wpml_copy_failed', __( 'WPML could not create the translation.', 'wpml-content-mcp' ) );
	}

	public function make_independent( int $target_post_id ): true|WP_Error {
		if ( ! get_post_meta( $target_post_id, '_icl_lang_duplicate_of', true ) ) {
			return true;
		}
		global $iclTranslationManagement;
		if ( ! is_object( $iclTranslationManagement ) || ! method_exists( $iclTranslationManagement, 'reset_duplicate_flag' ) ) {
			return new WP_Error( 'wpml_api_unavailable', __( 'WPML cannot safely make this duplicate independent.', 'wpml-content-mcp' ) );
		}
		$iclTranslationManagement->reset_duplicate_flag( $target_post_id );
		return get_post_meta( $target_post_id, '_icl_lang_duplicate_of', true ) ? new WP_Error( 'wpml_duplicate_reset_failed', __( 'WPML did not make the duplicate independent.', 'wpml-content-mcp' ) ) : true;
	}

	public function translated_term_id( int $term_id, string $taxonomy, string $language ): ?int {
		$translated = apply_filters( 'wpml_object_id', $term_id, $taxonomy, false, $language );
		return $translated ? (int) $translated : null;
	}
}
