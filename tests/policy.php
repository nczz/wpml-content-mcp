<?php

$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'FAIL: ' . $message );
	}
	echo 'PASS: ' . $message . PHP_EOL;
};
$execute = static function ( string $name, array $input = array() ) {
	$ability = wp_get_ability( 'wpml-content/' . $name );
	if ( ! $ability ) {
		throw new RuntimeException( "Ability {$name} is not registered." );
	}
	return $ability->execute( $input );
};
$ids = (array) get_option( 'wpml_content_mcp_test_ids', array() );
$user = wp_get_current_user();
$policy = new WpmlContentMcp\Policy();
delete_option( WpmlContentMcp\Policy::OPTION );
$assert( ! in_array( 'read', $policy->settings()['disabled_operations'], true ), 'default policy keeps MCP read access enabled' );
$implicit_read = $policy->sanitize_settings( array( 'disabled_operations' => WpmlContentMcp\Policy::OPERATIONS ) );
$assert( ! in_array( 'read', $implicit_read['disabled_operations'], true ), 'settings input cannot disable read through the inverse disabled-operation list' );
$assert( in_array( 'publish', $implicit_read['disabled_operations'], true ), 'settings input preserves additional disabled operations' );
$explicit_read_shutdown = $policy->sanitize_settings(
	array(
		'read_enabled' => '0',
		'disabled_operations' => array( 'edit', 'translate', 'publish', 'restore' ),
	)
);
$assert( in_array( 'read', $explicit_read_shutdown['disabled_operations'], true ), 'the positive read control supports an explicit global shutdown' );
update_option( WpmlContentMcp\Policy::OPTION, $explicit_read_shutdown );
$read_denied = $execute( 'get', array( 'post_id' => $ids['item_en'] ) );
$assert( is_wp_error( $read_denied ) && 'operation_not_allowed' === $read_denied->get_error_code(), 'explicit read shutdown is enforced' );
delete_option( WpmlContentMcp\Policy::OPTION );


$assert( in_array( 'editor', $user->roles, true ), 'integration user uses a normal WordPress Editor role' );
$assert( current_user_can( 'edit_others_posts' ) && current_user_can( 'publish_posts' ), 'normal WordPress capabilities allow edit and publish' );
$assert( ! current_user_can( 'manage_options' ), 'Editor cannot administer plugin settings' );
$assert( ! current_user_can( 'activate_plugins' ), 'Editor cannot activate plugins' );
$ability_names = WpmlContentMcp\Abilities::names();
$assert( ! in_array( 'wpml-content/delete', $ability_names, true ) && ! in_array( 'wpml-content/trash', $ability_names, true ), 'MCP exposes no destructive delete or trash operation' );
$assert( ! is_wp_error( $execute( 'get', array( 'post_id' => $ids['item_en'] ) ) ), 'default policy allows normal Editor access to a custom post type' );
$published = $execute( 'set-status', array( 'post_id' => $ids['item_en'], 'status' => 'publish' ) );
$assert( ! is_wp_error( $published ), 'default policy allows publish when WordPress does' );
$visible_audit = $execute( 'list-audit', array( 'post_id' => $ids['article_en'], 'limit' => 100 ) );
$assert( $visible_audit['count'] >= 1, 'Editor can inspect audit records for content the Editor can edit' );

update_option(
	WpmlContentMcp\Policy::OPTION,
	array( 'role_restrictions' => array( 'editor' => array( 'operations' => array( 'publish' ), 'post_types' => array() ) ) )
);
$denied = $execute( 'set-status', array( 'post_id' => $ids['item_en'], 'status' => 'publish' ) );
$assert( is_wp_error( $denied ) && 'operation_not_allowed' === $denied->get_error_code(), 'role operation restriction overrides the permissive default' );

delete_option( WpmlContentMcp\Policy::OPTION );
update_user_meta( $user->ID, WpmlContentMcp\Policy::USER_META, array( 'post_types' => array( 'mcp_test_item' ), 'operations' => array() ) );
$denied = $execute( 'search', array( 'post_type' => 'mcp_test_item' ) );
$assert( is_wp_error( $denied ) && 'post_type_not_allowed' === $denied->get_error_code(), 'user custom post type restriction is enforced' );
$assert( ! is_wp_error( $execute( 'search', array( 'post_type' => 'post' ) ) ), 'user restriction does not block other post types' );

delete_user_meta( $user->ID, WpmlContentMcp\Policy::USER_META );
update_option( WpmlContentMcp\Policy::OPTION, array( 'restrict_post_types' => true, 'post_types' => array( 'mcp_test_item' ) ) );
$denied = $execute( 'search', array( 'post_type' => 'post' ) );
$assert( is_wp_error( $denied ) && 'post_type_not_allowed' === $denied->get_error_code(), 'global custom post type allowlist is enforced' );
$assert( ! is_wp_error( $execute( 'search', array( 'post_type' => 'mcp_test_item' ) ) ), 'globally allowed custom post type remains available' );

delete_option( WpmlContentMcp\Policy::OPTION );
delete_user_meta( $user->ID, WpmlContentMcp\Policy::USER_META );

echo 'Policy assertions passed.' . PHP_EOL;
