<?php
/**
 * Plugin Name: WPML Content MCP Test Fixtures
 * Description: Local-only synthetic post type and custom-field fixtures for integration tests.
 */

if ( function_exists( 'wp_get_environment_type' ) && 'local' !== wp_get_environment_type() ) {
	return;
}

add_action(
	'init',
	static function (): void {
		register_post_type(
			'mcp_test_item',
			array(
				'label' => 'MCP Test Items',
				'public' => true,
				'show_ui' => true,
				'show_in_rest' => true,
				'rewrite' => array( 'slug' => 'mcp-test-items' ),
				'supports' => array( 'title', 'editor', 'excerpt', 'revisions' ),
			)
		);
		register_taxonomy(
			'mcp_test_topic',
			array( 'mcp_test_item' ),
			array( 'label' => 'MCP Test Topics', 'public' => true, 'show_ui' => true, 'show_in_rest' => true, 'hierarchical' => true )
		);
	},
	5
);

add_action(
	'acf/init',
	static function (): void {
		if ( ! function_exists( 'acf_add_local_field_group' ) ) {
			return;
		}
		acf_add_local_field_group(
			array(
				'key' => 'group_wpml_content_mcp_test',
				'title' => 'MCP Translation Test Fields',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'mcp_test_item' ) ) ),
				'fields' => array(
					array( 'key' => 'field_wpml_content_mcp_test_subtitle', 'label' => 'Subtitle', 'name' => 'mcp_test_subtitle', 'type' => 'text', 'wpml_cf_preferences' => 2 ),
					array( 'key' => 'field_wpml_content_mcp_test_source_url', 'label' => 'Source URL', 'name' => 'mcp_test_source_url', 'type' => 'url', 'wpml_cf_preferences' => 2 ),
				),
			)
		);
	}
);
