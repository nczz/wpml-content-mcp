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
$defaults = $policy->settings();
$assert( true === $defaults['read_enabled'], 'default policy keeps MCP read access enabled' );
$assert( ! in_array( 'read', $defaults['disabled_operations'], true ), 'default policy keeps Read out of the additional deny list' );
$assert( array() === $defaults['disabled_operations'], 'default policy adds no operation denies' );
$assert( false === $defaults['restrict_post_types'], 'default policy adds no post type restriction' );
$assert( array() === $defaults['post_types'], 'default policy has no post type allowlist' );
$assert( array() === $defaults['role_restrictions'], 'default policy adds no role restrictions' );
$assert( array() === $defaults['protected_meta_keys'], 'default policy adds no protected metadata restriction' );

$legacy_enabled = array( 'disabled_operations' => array( 'publish' ), 'protected_meta_keys' => array( 'legacy_key' ) );
update_option( WpmlContentMcp\Policy::OPTION, $legacy_enabled );
$assert( WpmlContentMcp\Policy::legacy_settings_pending(), 'legacy settings are detected before migration' );
$assert( WpmlContentMcp\Policy::migrate_legacy_settings(), 'legacy settings with Read enabled migrate successfully' );
$migrated_enabled = get_option( WpmlContentMcp\Policy::OPTION );
$assert( true === $migrated_enabled['read_enabled'], 'migration preserves legacy Read access' );
$assert( array( 'publish' ) === $migrated_enabled['disabled_operations'], 'migration preserves additional operation denies' );
$assert( ! in_array( 'read', $migrated_enabled['disabled_operations'], true ), 'Read-enabled migration remains readable after rollback to 1.1.1' );
$assert( array( 'legacy_key' ) === $migrated_enabled['protected_meta_keys'], 'migration preserves unrelated policy settings' );
$assert( WpmlContentMcp\Policy::migrate_legacy_settings(), 'policy migration is idempotent' );
$assert( $migrated_enabled === get_option( WpmlContentMcp\Policy::OPTION ), 'idempotent migration leaves persisted settings unchanged' );

$legacy_read_disabled = array( 'disabled_operations' => array( 'read' ) );
update_option( WpmlContentMcp\Policy::OPTION, $legacy_read_disabled );
$block_migration = static fn( $new_value, $old_value ) => $old_value;
add_filter( 'pre_update_option_' . WpmlContentMcp\Policy::OPTION, $block_migration, 10, 2 );
$assert( ! WpmlContentMcp\Policy::migrate_legacy_settings(), 'failed migration persistence is reported for retry' );
$assert( WpmlContentMcp\Policy::legacy_settings_pending(), 'failed migration remains pending' );
$compatible_legacy = $policy->settings();
$assert( false === $compatible_legacy['read_enabled'], 'runtime compatibility preserves a legacy Read shutdown while persistence is unavailable' );
$assert( array( 'read' ) === $compatible_legacy['disabled_operations'], 'runtime compatibility retains the legacy Read deny shadow without writing' );
remove_filter( 'pre_update_option_' . WpmlContentMcp\Policy::OPTION, $block_migration, 10 );
$assert( WpmlContentMcp\Policy::migrate_legacy_settings(), 'pending migration succeeds when option persistence recovers' );
$migrated_read_disabled = get_option( WpmlContentMcp\Policy::OPTION );
$assert( false === $migrated_read_disabled['read_enabled'], 'retry persists the legacy Read shutdown' );
$assert( array( 'read' ) === $migrated_read_disabled['disabled_operations'], 'retry persists the legacy Read deny shadow for safe rollback' );
$assert( ! WpmlContentMcp\Policy::legacy_settings_pending(), 'successful retry clears the pending migration state' );

$version_112_read_disabled = array( 'read_enabled' => false, 'disabled_operations' => array( 'publish' ) );
update_option( WpmlContentMcp\Policy::OPTION, $version_112_read_disabled );
$assert( WpmlContentMcp\Policy::legacy_settings_pending(), '1.1.2 Read shutdown without a rollback shadow is detected' );
$assert( WpmlContentMcp\Policy::migrate_legacy_settings(), '1.1.2 Read shutdown migrates successfully' );
$migrated_112 = get_option( WpmlContentMcp\Policy::OPTION );
$assert( array( 'read', 'publish' ) === $migrated_112['disabled_operations'], '1.1.2 migration adds the rollback-compatible Read deny shadow' );
$assert( ( ! $migrated_112['read_enabled'] ) === in_array( 'read', $migrated_112['disabled_operations'], true ), '1.1.2 migration preserves Read permission after rollback to 1.1.1' );

$legacy_disabled = array( 'disabled_operations' => WpmlContentMcp\Policy::OPERATIONS );
update_option( WpmlContentMcp\Policy::OPTION, $legacy_disabled );
WpmlContentMcp\Plugin::maybe_upgrade();
$migrated_disabled = get_option( WpmlContentMcp\Policy::OPTION );
$assert( false === $migrated_disabled['read_enabled'], 'upgrade lifecycle preserves an explicit legacy Read shutdown' );
$assert( in_array( 'read', $migrated_disabled['disabled_operations'], true ), 'migration retains the legacy Read deny shadow' );
$assert( WpmlContentMcp\Policy::OPERATIONS === $migrated_disabled['disabled_operations'], 'migration preserves a legacy all-operation shutdown without broadening access' );
$assert( ( ! $migrated_disabled['read_enabled'] ) === in_array( 'read', $migrated_disabled['disabled_operations'], true ), 'Read permission remains equivalent after rollback to 1.1.1' );
$read_denied = $execute( 'get', array( 'post_id' => $ids['item_en'] ) );
$assert( is_wp_error( $read_denied ) && 'operation_not_allowed' === $read_denied->get_error_code(), 'migrated Read shutdown remains enforced' );

$implicit_read = $policy->sanitize_settings( array( 'disabled_operations' => WpmlContentMcp\Policy::OPERATIONS ) );
$assert( true === $implicit_read['read_enabled'], 'new settings default Read to enabled when the positive control is omitted' );
$assert( ! in_array( 'read', $implicit_read['disabled_operations'], true ), 'new settings cannot disable Read through the additional deny list' );
$assert( in_array( 'publish', $implicit_read['disabled_operations'], true ), 'new settings preserve additional disabled operations' );
$explicit_read_shutdown = $policy->sanitize_settings( array( 'read_enabled' => '0' ) );
$assert( false === $explicit_read_shutdown['read_enabled'], 'the positive read control supports an explicit global shutdown' );
$assert( in_array( 'read', $explicit_read_shutdown['disabled_operations'], true ), 'explicit Read shutdown stores a rollback-compatible deny shadow' );
update_option( WpmlContentMcp\Policy::OPTION, $explicit_read_shutdown );
$read_denied = $execute( 'get', array( 'post_id' => $ids['item_en'] ) );
$assert( is_wp_error( $read_denied ) && 'operation_not_allowed' === $read_denied->get_error_code(), 'explicit Read shutdown is enforced' );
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
