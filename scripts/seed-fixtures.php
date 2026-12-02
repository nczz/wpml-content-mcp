<?php
/**
 * Synthetic local fixtures for WPML Content MCP integration tests.
 */

if ( 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'Test fixtures may only run in a local environment.' );
}

global $wpdb;

$old = (array) get_option( 'wpml_content_mcp_test_ids', array() );
$cleanup_posts = array_map( 'intval', (array) ( $old['posts'] ?? array() ) );
foreach ( $cleanup_posts as $post_id ) {
	$translation = $wpdb->get_row(
		$wpdb->prepare( "SELECT trid, element_type FROM {$wpdb->prefix}icl_translations WHERE element_id=%d AND element_type LIKE 'post_%%' LIMIT 1", $post_id )
	);
	if ( $translation ) {
		$group_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT element_id FROM {$wpdb->prefix}icl_translations WHERE trid=%d AND element_type=%s",
				(int) $translation->trid,
				(string) $translation->element_type
			)
		);
		$cleanup_posts = array_merge( $cleanup_posts, array_map( 'intval', $group_ids ) );
	}
}
foreach ( array_unique( $cleanup_posts ) as $post_id ) {
	wp_delete_post( $post_id, true );
}
foreach ( (array) ( $old['terms'] ?? array() ) as $taxonomy => $term_ids ) {
	foreach ( (array) $term_ids as $term_id ) {
		wp_delete_term( (int) $term_id, (string) $taxonomy );
	}
}
foreach ( array( WpmlContentMcp\Plugin::proposal_table(), WpmlContentMcp\Plugin::audit_table() ) as $table ) {
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
		$wpdb->query( "TRUNCATE TABLE {$table}" );
	}
}

$active_languages = array( 'en', 'de', 'vi', 'zh-hant', 'th' );
$quoted = implode( ',', array_fill( 0, count( $active_languages ), '%s' ) );
$wpdb->query( "UPDATE {$wpdb->prefix}icl_languages SET active=0" );
$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}icl_languages SET active=1 WHERE code IN ({$quoted})", $active_languages ) );

global $sitepress;
$settings = (array) get_option( 'icl_sitepress_settings', array() );
$settings['default_language'] = 'en';
$settings['setup_complete'] = 1;
$settings['existing_content_language_verified'] = 1;
$settings['language_negotiation_type'] = 1;
$settings['languages_order'] = $active_languages;
$settings['hidden_languages'] = array( 'th' );
$settings['custom_posts_sync_option']['post'] = '1';
$settings['custom_posts_sync_option']['mcp_test_item'] = '1';
$settings['taxonomies_sync_option']['category'] = '1';
$settings['taxonomies_sync_option']['post_tag'] = '1';
$settings['taxonomies_sync_option']['mcp_test_topic'] = '1';
$settings['translation-management']['custom-types_readonly_config'] = (array) ( $settings['translation-management']['custom-types_readonly_config'] ?? array() );
$settings['translation-management']['post_translation_editor_wpml'] = 'wpml';
$settings['translation-management']['custom_fields_translation']['mcp_test_subtitle'] = 2;
$settings['translation-management']['custom_fields_translation']['mcp_test_source_url'] = 2;
if ( is_object( $sitepress ) && method_exists( $sitepress, 'save_settings' ) ) {
	$sitepress->save_settings( $settings );
	$sitepress->get_active_languages( true );
} else {
	update_option( 'icl_sitepress_settings', $settings, false );
}

$set_language = static function ( int $element_id, string $element_type, string $language, ?int $trid = null, ?string $source_language = null ): void {
	do_action(
		'wpml_set_element_language_details',
		array(
			'element_id' => $element_id,
			'element_type' => $element_type,
			'trid' => $trid ?: false,
			'language_code' => $language,
			'source_language_code' => $source_language,
			'check_duplicates' => true,
		)
	);
};

$term_pair = static function ( string $taxonomy, string $source_name, string $target_name ) use ( $set_language ): array {
	$suffix = strtolower( wp_generate_password( 8, false, false ) );
	$source = wp_insert_term( $source_name, $taxonomy, array( 'slug' => "fixture-en-{$suffix}" ) );
	$target = wp_insert_term( $target_name, $taxonomy, array( 'slug' => "fixture-de-{$suffix}" ) );
	if ( is_wp_error( $source ) || is_wp_error( $target ) ) {
		throw new RuntimeException( 'Could not create taxonomy fixtures.' );
	}
	$source_tt = (int) get_term( $source['term_id'], $taxonomy )->term_taxonomy_id;
	$target_tt = (int) get_term( $target['term_id'], $taxonomy )->term_taxonomy_id;
	$set_language( $source_tt, 'tax_' . $taxonomy, 'en' );
	$details = apply_filters( 'wpml_element_language_details', null, array( 'element_id' => $source_tt, 'element_type' => 'tax_' . $taxonomy ) );
	$set_language( $target_tt, 'tax_' . $taxonomy, 'de', (int) $details->trid, 'en' );
	return array( 'source' => (int) $source['term_id'], 'target' => (int) $target['term_id'] );
};

$category = $term_pair( 'category', 'Fixture Insights', 'Fixture Einblicke' );
$tag = $term_pair( 'post_tag', 'Fixture Collaboration', 'Fixture Zusammenarbeit' );
$topic = $term_pair( 'mcp_test_topic', 'Fixture Topic', 'Fixture Thema' );

$article_id = wp_insert_post(
	array(
		'post_type' => 'post',
		'post_status' => 'publish',
		'post_title' => 'Fixture collaboration guide',
		'post_excerpt' => 'Synthetic English content.',
		'post_content' => '<!-- wp:paragraph --><p>Use {{product_name}} with distributed teams.</p><!-- /wp:paragraph -->' . "\n\n" . '<a href="https://example.test/download?id=42">Download</a>',
		'post_category' => array( $category['source'] ),
		'tags_input' => array( 'Fixture Collaboration' ),
	),
	true
);
$vi_article_id = wp_insert_post(
	array(
		'post_type' => 'post',
		'post_status' => 'publish',
		'post_title' => 'Fixture hướng dẫn cộng tác',
		'post_excerpt' => 'Nội dung kiểm thử tổng hợp.',
		'post_content' => '<p>Nội dung kiểm thử với mã {{product_name}}.</p>',
	),
	true
);
$item_id = wp_insert_post(
	array(
		'post_type' => 'mcp_test_item',
		'post_status' => 'publish',
		'post_title' => 'Fixture custom post type',
		'post_excerpt' => 'Synthetic custom post type content.',
		'post_content' => '<!-- wp:paragraph --><p>A generic custom post type with {{product_name}}.</p><!-- /wp:paragraph -->',
	),
	true
);
foreach ( array( $article_id, $vi_article_id, $item_id ) as $id ) {
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( $id->get_error_message() );
	}
}

$set_language( (int) $article_id, 'post_post', 'en' );
$set_language( (int) $vi_article_id, 'post_post', 'vi' );
$set_language( (int) $item_id, 'post_mcp_test_item', 'en' );
wp_set_object_terms( (int) $item_id, array( $topic['source'] ), 'mcp_test_topic' );
wp_set_object_terms( (int) $article_id, array( $tag['source'] ), 'post_tag' );
update_post_meta( (int) $item_id, 'mcp_test_subtitle', 'Translatable fixture subtitle.' );
update_post_meta( (int) $item_id, '_mcp_test_subtitle', 'field_wpml_content_mcp_test_subtitle' );
update_post_meta( (int) $item_id, 'mcp_test_source_url', 'https://example.test/source' );
update_post_meta( (int) $item_id, '_mcp_test_source_url', 'field_wpml_content_mcp_test_source_url' );

global $wpml_post_translations, $wpml_term_translations;
if ( is_object( $wpml_post_translations ) && method_exists( $wpml_post_translations, 'reload' ) ) {
	$wpml_post_translations->reload();
}
if ( is_object( $wpml_term_translations ) && method_exists( $wpml_term_translations, 'reload' ) ) {
	$wpml_term_translations->reload();
}

$source_item = get_post( (int) $item_id );
$item_de = wp_insert_post(
	array(
		'post_type' => 'mcp_test_item',
		'post_status' => 'publish',
		'post_title' => $source_item->post_title,
		'post_excerpt' => $source_item->post_excerpt,
		'post_content' => $source_item->post_content,
	),
	true
);
if ( is_wp_error( $item_de ) ) {
	throw new RuntimeException( $item_de->get_error_message() );
}
$source_details = apply_filters( 'wpml_element_language_details', null, array( 'element_id' => (int) $item_id, 'element_type' => 'post_mcp_test_item' ) );
$set_language( (int) $item_de, 'post_mcp_test_item', 'de', (int) $source_details->trid, 'en' );
update_post_meta( (int) $item_de, '_icl_lang_duplicate_of', (int) $item_id );
update_post_meta( (int) $item_de, 'mcp_test_subtitle', 'Translatable fixture subtitle.' );
update_post_meta( (int) $item_de, 'mcp_test_source_url', 'https://example.test/source' );
wp_set_object_terms( (int) $item_de, array( $topic['source'] ), 'mcp_test_topic' );

$user = get_user_by( 'login', 'mcp-editor' );
if ( ! $user ) {
	$user_id = wp_create_user( 'mcp-editor', wp_generate_password( 32, true, true ), 'mcp-editor@example.test' );
	if ( is_wp_error( $user_id ) ) {
		throw new RuntimeException( $user_id->get_error_message() );
	}
	$user = get_user_by( 'id', $user_id );
}
$user->set_role( 'editor' );
delete_user_meta( $user->ID, WpmlContentMcp\Policy::USER_META );
delete_option( WpmlContentMcp\Policy::OPTION );

$ids = array(
	'posts' => array( (int) $article_id, (int) $vi_article_id, (int) $item_id, (int) $item_de ),
	'article_en' => (int) $article_id,
	'article_vi' => (int) $vi_article_id,
	'item_en' => (int) $item_id,
	'item_de_duplicate' => (int) $item_de,
	'terms' => array(
		'category' => array_values( $category ),
		'post_tag' => array_values( $tag ),
		'mcp_test_topic' => array_values( $topic ),
	),
);
update_option( 'wpml_content_mcp_test_ids', $ids, false );
flush_rewrite_rules();
echo wp_json_encode( $ids, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . PHP_EOL;
