<?php

use WpmlContentMcp\Plugin;

global $wpdb;

$passed = 0;
$assert = static function ( bool $condition, string $message ) use ( &$passed ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'FAIL: ' . $message );
	}
	++$passed;
	echo 'PASS: ' . $message . PHP_EOL;
};
$execute = static function ( string $name, array $input = array() ) {
	$ability = wp_get_ability( 'wpml-content/' . $name );
	if ( ! $ability ) {
		throw new RuntimeException( "Ability {$name} is not registered." );
	}
	return $ability->execute( $input );
};
$expect_error = static function ( $value, string $code, string $message ) use ( $assert ): void {
	$assert( is_wp_error( $value ), $message . ' returns an error' );
	$assert( $code === $value->get_error_code(), $message . " returns {$code}" );
};

$ids = (array) get_option( 'wpml_content_mcp_test_ids', array() );
$assert( ! empty( $ids['article_en'] ) && ! empty( $ids['item_en'] ), 'synthetic built-in and custom post type fixtures exist' );
$assert( defined( 'ICL_SITEPRESS_VERSION' ), 'WPML is active' );
$assert( defined( 'WP_MCP_VERSION' ), 'MCP Adapter is active' );
$ability_names = WpmlContentMcp\Abilities::names();
$assert( 12 === count( $ability_names ), 'twelve MCP abilities are registered' );
$assert( ! in_array( 'wpml-content/delete', $ability_names, true ) && ! in_array( 'wpml-content/trash', $ability_names, true ), 'no delete or trash ability exists' );

$post_types = $execute( 'list-post-types' );
$post_type_names = wp_list_pluck( $post_types['items'], 'name' );
foreach ( array( 'post', 'page', 'mcp_test_item' ) as $post_type ) {
	$assert( in_array( $post_type, $post_type_names, true ), "{$post_type} is discovered through the generic post type policy" );
}
$languages = $execute( 'list-languages' );
$thai = current( array_filter( $languages['items'], static fn( array $item ): bool => 'th' === $item['code'] ) );
$assert( $thai && $thai['active'] && $thai['hidden'], 'language discovery exposes active and hidden WPML state' );

$search = $execute( 'search', array( 'search' => 'Fixture', 'limit' => 100 ) );
$assert( ! is_wp_error( $search ) && $search['count'] >= 4, 'search spans all allowed post types' );
$item_search = $execute( 'search', array( 'post_type' => 'mcp_test_item', 'search' => 'Fixture' ) );
$assert( 2 === $item_search['count'], 'custom post type can be searched by slug' );
$item = $execute( 'get', array( 'post_id' => $ids['item_en'] ) );
$assert( isset( $item['segments']['meta:mcp_test_subtitle'] ), 'WPML Translate text meta is exposed generically' );
$assert( ! isset( $item['segments']['meta:mcp_test_source_url'] ), 'URL meta remains protected' );

$source_package = $execute( 'prepare', array( 'mode' => 'source_edit', 'post_id' => $ids['article_en'] ) );
$source_segments = $source_package['segments'];
$source_segments['title'] = 'Fixture collaboration guide — audited';
$source_segments['content'] = str_replace( 'download?id=42', 'download?id=43', $source_segments['content'] );
$source_revisions = count( wp_get_post_revisions( (int) $ids['article_en'] ) );
$source_proposal = $execute( 'create-proposal', array( 'mode' => 'source_edit', 'post_id' => $ids['article_en'], 'segments' => $source_segments, 'idempotency_key' => 'fixture-source-edit' ) );
$assert( ! is_wp_error( $source_proposal ) && ! empty( $source_proposal['validation']['warnings'] ), 'default warn mode allows structural edits and records warnings' );
$source_applied = $execute( 'apply-proposal', array( 'proposal_id' => $source_proposal['proposal_id'] ) );
$assert( ! is_wp_error( $source_applied ) && 'applied' === $source_applied['status'], 'source edit applies through normal WordPress capabilities' );
$assert( count( wp_get_post_revisions( (int) $ids['article_en'] ) ) > $source_revisions, 'source edit creates a WordPress revision' );
$source_audit = $execute( 'get-audit', array( 'audit_id' => $source_applied['audit_id'] ) );
$assert( $source_audit['before']['post']['post_title'] !== $source_audit['after']['post']['post_title'], 'apply audit stores before and after snapshots' );
$before_restore_revisions = count( wp_get_post_revisions( (int) $ids['article_en'] ) );
$restored = $execute( 'restore-audit', array( 'audit_id' => $source_applied['audit_id'] ) );
$assert( ! is_wp_error( $restored ) && 'Fixture collaboration guide' === get_the_title( (int) $ids['article_en'] ), 'audit restore reinstates content' );
$assert( count( wp_get_post_revisions( (int) $ids['article_en'] ) ) > $before_restore_revisions, 'audit restore creates another WordPress revision' );
$restore_audit = $execute( 'get-audit', array( 'audit_id' => $restored['audit_id'] ) );
$assert( $source_applied['audit_id'] === $restore_audit['restored_from'], 'restore audit links to the original mutation' );

$vi_package = $execute( 'prepare', array( 'mode' => 'translation', 'post_id' => $ids['article_vi'], 'target_language' => 'de' ) );
$assert( ! is_wp_error( $vi_package ) && 'vi' === $vi_package['source_language'], 'translation derives the original language from the WPML group' );
$expect_error( $execute( 'prepare', array( 'mode' => 'translation', 'post_id' => $ids['article_vi'], 'target_language' => 'th' ) ), 'target_language_not_allowed', 'hidden target language' );
$vi_segments = $vi_package['segments'];
$vi_segments['title'] = 'Fixture Leitfaden';
$vi_segments['excerpt'] = 'Synthetischer Inhalt.';
$vi_segments['content'] = '<p>Deutscher Testinhalt mit {{product_name}}.</p>';
$vi_proposal = $execute( 'create-proposal', array( 'mode' => 'translation', 'post_id' => $ids['article_vi'], 'target_language' => 'de', 'segments' => $vi_segments, 'idempotency_key' => 'fixture-vi-de' ) );
$vi_applied = $execute( 'apply-proposal', array( 'proposal_id' => $vi_proposal['proposal_id'] ) );
$assert( ! is_wp_error( $vi_applied ) && $vi_applied['target_post_id'] > 0, 'non-English original translation is created through WPML' );
$vi_details = apply_filters( 'wpml_element_language_details', null, array( 'element_id' => $vi_applied['target_post_id'], 'element_type' => 'post_post' ) );
$assert( 'de' === $vi_details->language_code && 'vi' === $vi_details->source_language_code, 'WPML source relationship is preserved' );
$assert( 'draft' === get_post_status( $vi_applied['target_post_id'] ), 'new translation remains draft' );
$status = $execute( 'set-status', array( 'post_id' => $vi_applied['target_post_id'], 'status' => 'publish' ) );
$assert( ! is_wp_error( $status ) && 'publish' === $status['status'], 'normal WordPress publisher can publish' );
$execute( 'restore-audit', array( 'audit_id' => $status['audit_id'] ) );
$assert( 'draft' === get_post_status( $vi_applied['target_post_id'] ), 'status audit restores published content to draft' );

$item_package = $execute( 'prepare', array( 'mode' => 'translation', 'post_id' => $ids['item_de_duplicate'], 'target_language' => 'de' ) );
$item_segments = $item_package['segments'];
$item_segments['title'] = 'Fixture benutzerdefinierter Inhalt';
$item_segments['meta:mcp_test_subtitle'] = 'Übersetzter Untertitel.';
$item_target = (int) $ids['item_de_duplicate'];
$item_proposal = $execute( 'create-proposal', array( 'mode' => 'translation', 'post_id' => $ids['item_de_duplicate'], 'target_language' => 'de', 'segments' => $item_segments, 'idempotency_key' => 'fixture-item-de' ) );
$item_applied = $execute( 'apply-proposal', array( 'proposal_id' => $item_proposal['proposal_id'] ) );
$assert( ! get_post_meta( $item_target, '_icl_lang_duplicate_of', true ), 'existing WPML Duplicate becomes independent' );
$assert( 'Übersetzter Untertitel.' === get_post_meta( $item_target, 'mcp_test_subtitle', true ), 'generic WPML Translate text meta is written' );
$assert( 'https://example.test/source' === get_post_meta( $item_target, 'mcp_test_source_url', true ), 'generic URL meta remains protected' );
do_action( 'wpml_switch_language', 'de' );
$terms = wp_get_object_terms( $item_target, 'mcp_test_topic' );
$assert( 1 === count( $terms ) && str_starts_with( $terms[0]->slug, 'fixture-de-' ), 'translated taxonomy is mapped through WPML' );
do_action( 'wpml_switch_language', 'en' );
$item_restored = $execute( 'restore-audit', array( 'audit_id' => $item_applied['audit_id'] ) );
$assert( ! is_wp_error( $item_restored ) && (int) $ids['item_en'] === (int) get_post_meta( $item_target, '_icl_lang_duplicate_of', true ), 'audit restore reinstates the WPML Duplicate relationship' );
$assert( 'Translatable fixture subtitle.' === get_post_meta( $item_target, 'mcp_test_subtitle', true ), 'audit restore reinstates translated meta' );

$strict_package = $execute( 'prepare', array( 'mode' => 'translation', 'post_id' => $ids['article_en'], 'target_language' => 'zh-hant' ) );
$strict_segments = $strict_package['segments'];
$strict_segments['content'] = str_replace( 'download?id=42', 'download?id=99', $strict_segments['content'] );
update_option( WpmlContentMcp\Policy::OPTION, array( 'structure_mode' => 'strict' ) );
$strict = $execute( 'create-proposal', array( 'mode' => 'translation', 'post_id' => $ids['article_en'], 'target_language' => 'zh-hant', 'segments' => $strict_segments, 'idempotency_key' => 'fixture-strict' ) );
$expect_error( $strict, 'proposal_invalid', 'strict structure policy' );
delete_option( WpmlContentMcp\Policy::OPTION );

$stale_package = $execute( 'prepare', array( 'mode' => 'translation', 'post_id' => $ids['article_en'], 'target_language' => 'zh-hant' ) );
$stale_segments = $stale_package['segments'];
$stale_segments['title'] = 'Fixture 繁體中文';
$stale = $execute( 'create-proposal', array( 'mode' => 'translation', 'post_id' => $ids['article_en'], 'target_language' => 'zh-hant', 'segments' => $stale_segments, 'idempotency_key' => 'fixture-stale' ) );
wp_update_post( array( 'ID' => (int) $ids['article_en'], 'post_excerpt' => 'Changed after proposal creation.' ) );
$stale_check = $execute( 'validate-proposal', array( 'proposal_id' => $stale['proposal_id'] ) );
$assert( ! $stale_check['validation']['valid'], 'source hash rejects a stale proposal' );
$expect_error( $execute( 'apply-proposal', array( 'proposal_id' => $stale['proposal_id'] ) ), 'proposal_stale', 'stale proposal apply' );

$translation_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT translation_id FROM {$wpdb->prefix}icl_translations WHERE element_id=%d AND element_type='post_mcp_test_item'", $item_target ) );
$old_status = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}icl_translation_status WHERE translation_id=%d", $translation_id ) );
$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}icl_translation_status SET status=2 WHERE translation_id=%d", $translation_id ) );
$expect_error( $execute( 'prepare', array( 'mode' => 'translation', 'post_id' => $ids['item_en'], 'target_language' => 'de' ) ), 'wpml_job_locked', 'in-progress WPML job' );
$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}icl_translation_status SET status=%d WHERE translation_id=%d", (int) $old_status, $translation_id ) );

$audit = $execute( 'list-audit', array( 'limit' => 100 ) );
$assert( $audit['count'] >= 20, 'successful and failed MCP operations are retained' );
$assert( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Plugin::audit_table() . " WHERE status='error'" ) >= 3, 'failed operations are audited' );

echo "Integration assertions passed: {$passed}" . PHP_EOL;
