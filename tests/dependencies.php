<?php

use WpmlContentMcp\DependencyManager;

require_once ABSPATH . 'wp-admin/includes/plugin.php';

$passed = 0;
$assert = static function ( bool $condition, string $message ) use ( &$passed ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'FAIL: ' . $message );
	}
	++$passed;
	echo 'PASS: ' . $message . PHP_EOL;
};

$status = DependencyManager::status();
$manifest_path = plugin_dir_path( WpmlContentMcp\PLUGIN_FILE ) . 'dependencies.json';
$manifest = wp_json_file_decode( $manifest_path, array( 'associative' => true ) );
$dependency = $manifest['mcp_adapter'] ?? array();
$package = plugin_dir_path( WpmlContentMcp\PLUGIN_FILE ) . (string) ( $dependency['package'] ?? '' );

$assert( ! in_array( 'mcp-adapter', WP_Plugin_Dependencies::get_dependencies( plugin_basename( WpmlContentMcp\PLUGIN_FILE ) ), true ), 'MCP Adapter does not block product activation as a manual WordPress dependency' );
$assert( is_readable( $package ), 'release contains the managed MCP Adapter package' );
$assert( hash_equals( (string) $dependency['sha256'], (string) hash_file( 'sha256', $package ) ), 'managed MCP Adapter package matches the pinned SHA-256 digest' );
$assert( $status['installed'] && $status['active'] && $status['ready'], 'product activation installs and activates MCP Adapter automatically' );
$assert( version_compare( (string) $status['version'], (string) $status['required_version'], '>=' ), 'installed MCP Adapter satisfies the required version' );
$assert( defined( 'WP_MCP_VERSION' ) && version_compare( WP_MCP_VERSION, (string) $status['required_version'], '>=' ), 'managed MCP Adapter runtime is loaded' );
$plugin_file = (string) $dependency['plugin'];
deactivate_plugins( $plugin_file, true );
$assert( ! is_plugin_active( $plugin_file ), 'managed MCP Adapter can be repaired from an inactive state' );
$repaired = DependencyManager::ensure();
$assert( ! is_wp_error( $repaired ) && is_plugin_active( $plugin_file ), 'dependency repair reactivates MCP Adapter without a manual step' );

echo "PASS: {$passed} dependency assertions.\n";
