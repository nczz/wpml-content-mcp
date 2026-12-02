<?php

use WpmlContentMcp\AuditService;
use WpmlContentMcp\PackageBuilder;
use WpmlContentMcp\Policy;
use WpmlContentMcp\SettingsPage;
use WpmlContentMcp\StructureGuard;
use WpmlContentMcp\WpmlGateway;

$passed = 0;
$assert = static function ( bool $condition, string $message ) use ( &$passed ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'FAIL: ' . $message );
	}
	++$passed;
	echo 'PASS: ' . $message . PHP_EOL;
};

$translations = array(
	'Global policy' => 'Localized global policy',
	'Title' => 'Localized title',
	'Mode must be source_edit or translation.' => 'Localized invalid mode',
	'Protected %s structure changed.' => 'Localized protected %s structure',
);
$filter = static function ( string $translation, string $text, string $domain ) use ( $translations ): string {
	return 'wpml-content-mcp' === $domain && isset( $translations[ $text ] ) ? $translations[ $text ] : $translation;
};
add_filter( 'gettext_wpml-content-mcp', $filter, 10, 3 );

$ids = (array) get_option( 'wpml_content_mcp_test_ids', array() );
$post_id = (int) ( $ids['article_en'] ?? 0 );
$temporary_post = false;
if ( ! $post_id ) {
	$post_id = (int) wp_insert_post( array( 'post_title' => 'i18n fixture', 'post_content' => 'Fixture content', 'post_status' => 'draft', 'post_type' => 'post' ) );
	$temporary_post = true;
}
$builder = new PackageBuilder( new WpmlGateway(), new StructureGuard(), new Policy() );
$metadata = $builder->segment_metadata( $post_id );
$assert( 'Localized title' === $metadata['title']['label'], 'segment labels use the plugin text domain' );

$invalid = $builder->prepare( 'invalid', $post_id );
$assert( is_wp_error( $invalid ) && 'invalid_mode' === $invalid->get_error_code(), 'localization does not change machine error codes' );
$assert( 'Localized invalid mode' === $invalid->get_error_message(), 'plugin-defined errors use the plugin text domain' );

$warnings = ( new StructureGuard() )->compare( '<a href="https://example.test/a">A</a>', '<a href="https://example.test/b">A</a>' );
$assert( isset( $warnings[0] ) && str_starts_with( $warnings[0], 'Localized protected ' ), 'validation warnings use the plugin text domain' );

ob_start();
( new SettingsPage( new Policy(), new AuditService() ) )->settings_page();
$settings_html = (string) ob_get_clean();
$assert( str_contains( $settings_html, 'Localized global policy' ), 'admin settings render translated text' );

$names = WpmlContentMcp\Abilities::names();
$assert( in_array( 'wpml-content/create-proposal', $names, true ), 'localization does not change MCP tool identifiers' );

remove_filter( 'gettext_wpml-content-mcp', $filter, 10 );
if ( $temporary_post ) {
	wp_delete_post( $post_id, true );
}

echo "PASS: {$passed} i18n assertions.\n";
