<?php

use WpmlContentMcp\AuditService;
use WpmlContentMcp\PackageBuilder;
use WpmlContentMcp\Policy;
use WpmlContentMcp\ProposalService;
use WpmlContentMcp\StructureGuard;
use WpmlContentMcp\WpmlGateway;

require_once ABSPATH . 'wp-admin/includes/user.php';

global $wpdb;

$passed = 0;
$assert = static function ( bool $condition, string $message ) use ( &$passed ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'FAIL: ' . $message );
	}
	++$passed;
	echo 'PASS: ' . $message . PHP_EOL;
};
$ids = (array) get_option( 'wpml_content_mcp_test_ids', array() );
$admin_id = get_current_user_id();
$policy = new Policy();
$builder = new PackageBuilder( new WpmlGateway(), new StructureGuard(), $policy );
$proposals = new ProposalService( $builder, new WpmlGateway(), $policy, new AuditService() );

$assert( 0 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . WpmlContentMcp\Plugin::audit_table() . " WHERE status='running'" ), 'completed requests leave no running audit records' );
$input_json = $wpdb->get_var( 'SELECT input_summary FROM ' . WpmlContentMcp\Plugin::audit_table() . " WHERE ability='create-proposal' ORDER BY id DESC LIMIT 1" );
$input_summary = json_decode( (string) $input_json, true );
$assert( ! isset( $input_summary['idempotency_key'] ) && isset( $input_summary['idempotency_key_hash'] ), 'audit summaries hash idempotency keys' );

$invalid_proposal = $proposals->get( 'not-a-uuid' );
$assert( is_wp_error( $invalid_proposal ) && 'proposal_not_found' === $invalid_proposal->get_error_code(), 'invalid proposal identifiers fail closed' );
$invalid_audit = ( new AuditService() )->get( 'not-a-uuid' );
$assert( is_wp_error( $invalid_audit ) && 'audit_not_found' === $invalid_audit->get_error_code(), 'invalid audit identifiers fail closed' );

$proposal_row = $wpdb->get_row( 'SELECT uuid, source_post_id FROM ' . WpmlContentMcp\Plugin::proposal_table() . " WHERE status='proposed' ORDER BY id DESC LIMIT 1", ARRAY_A );
$proposal_uuid = (string) ( $proposal_row['uuid'] ?? '' );
$assert( wp_is_uuid( $proposal_uuid ), 'a proposed fixture exists for authorization and lock tests' );
$subscriber_login = 'mcp-security-subscriber-' . wp_rand( 100000, 999999 );
$subscriber_id = wp_create_user( $subscriber_login, wp_generate_password( 32 ), $subscriber_login . '@example.test' );
if ( is_wp_error( $subscriber_id ) ) {
	throw new RuntimeException( $subscriber_id->get_error_message() );
}
( new WP_User( $subscriber_id ) )->set_role( 'subscriber' );
wp_set_current_user( $subscriber_id );
$unauthorized = $proposals->get( $proposal_uuid );
$assert( is_wp_error( $unauthorized ) && 'proposal_not_allowed' === $unauthorized->get_error_code(), 'proposal payloads require current content authorization' );
wp_set_current_user( $admin_id );
wp_delete_user( $subscriber_id );

$source_id = (int) $ids['item_en'];
$target_id = (int) $ids['item_de_duplicate'];
$source_author = (int) get_post_field( 'post_author', $source_id );
$target_author = (int) get_post_field( 'post_author', $target_id );
$limited_login = 'mcp-security-author-' . wp_rand( 100000, 999999 );
$limited_id = wp_create_user( $limited_login, wp_generate_password( 32 ), $limited_login . '@example.test' );
if ( is_wp_error( $limited_id ) ) {
	throw new RuntimeException( $limited_id->get_error_message() );
}
( new WP_User( $limited_id ) )->set_role( 'author' );
$wpdb->update( $wpdb->posts, array( 'post_author' => $limited_id ), array( 'ID' => $source_id ), array( '%d' ), array( '%d' ) );
$wpdb->update( $wpdb->posts, array( 'post_author' => $admin_id ), array( 'ID' => $target_id ), array( '%d' ), array( '%d' ) );
clean_post_cache( $source_id );
clean_post_cache( $target_id );
try {
	wp_set_current_user( $limited_id );
	$assert( current_user_can( 'edit_post', $source_id ) && ! current_user_can( 'edit_post', $target_id ), 'limited author can edit the source but not its existing translation target' );
	$target_disclosure = $builder->prepare( 'translation', $source_id, 'de' );
	$assert( is_wp_error( $target_disclosure ) && 'target_not_allowed' === $target_disclosure->get_error_code(), 'existing translation segments require target authorization' );
} finally {
	wp_set_current_user( $admin_id );
	$wpdb->update( $wpdb->posts, array( 'post_author' => $source_author ), array( 'ID' => $source_id ), array( '%d' ), array( '%d' ) );
	$wpdb->update( $wpdb->posts, array( 'post_author' => $target_author ), array( 'ID' => $target_id ), array( '%d' ), array( '%d' ) );
	clean_post_cache( $source_id );
	clean_post_cache( $target_id );
	wp_delete_user( $limited_id );
}

$settings = (array) get_option( 'icl_sitepress_settings', array() );
$old_preference = $settings['translation-management']['custom_fields_translation']['mcp_security_secret'] ?? null;
$settings['translation-management']['custom_fields_translation']['mcp_security_secret'] = 2;
update_option( 'icl_sitepress_settings', $settings, false );
register_post_meta(
	'mcp_test_item',
	'mcp_security_secret',
	array( 'type' => 'string', 'single' => true, 'auth_callback' => '__return_false' )
);
update_post_meta( (int) $ids['item_en'], 'mcp_security_secret', 'must-not-be-exposed' );
register_taxonomy(
	'mcp_security_topic',
	array( 'mcp_test_item' ),
	array( 'public' => false, 'capabilities' => array( 'assign_terms' => 'manage_options' ) )
);
$term = wp_insert_term( 'Security term', 'mcp_security_topic' );
$term_id = is_wp_error( $term ) ? 0 : (int) $term['term_id'];
$editor = get_user_by( 'login', 'mcp-editor' );
wp_set_current_user( $editor->ID );
$segments = $builder->segments( (int) $ids['item_en'] );
$assert( ! isset( $segments['meta:mcp_security_secret'] ), 'metadata denied by WordPress auth callbacks is not exposed' );
$meta_write = $builder->write_segments( (int) $ids['item_en'], array( 'meta:mcp_security_secret' => 'changed' ) );
$assert( is_wp_error( $meta_write ) && 'meta_not_allowed' === $meta_write->get_error_code(), 'unauthorized metadata writes fail before content mutation' );
$taxonomy_write = $builder->validate_taxonomies_raw( (int) $ids['item_en'], array( 'mcp_security_topic' => array( $term_id ) ) );
$assert( is_wp_error( $taxonomy_write ) && 'taxonomy_not_allowed' === $taxonomy_write->get_error_code(), 'taxonomy assignment honors taxonomy capabilities' );
$restricted_audit_uuid = (string) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT uuid FROM ' . WpmlContentMcp\Plugin::audit_table() . ' WHERE user_id=%d AND post_id=%d ORDER BY id DESC LIMIT 1',
		$admin_id,
		(int) $ids['item_en']
	)
);
$assert( wp_is_uuid( $restricted_audit_uuid ), 'an administrator audit exists for post-type restriction testing' );
update_user_meta( $editor->ID, Policy::USER_META, array( 'post_types' => array( 'mcp_test_item' ), 'operations' => array() ) );
$restricted_audit = ( new AuditService() )->get( $restricted_audit_uuid );
$assert( is_wp_error( $restricted_audit ) && 'audit_not_allowed' === $restricted_audit->get_error_code(), 'post-type restrictions also protect another user’s audit snapshots' );
delete_user_meta( $editor->ID, Policy::USER_META );
wp_set_current_user( $admin_id );
if ( $term_id ) {
	wp_delete_term( $term_id, 'mcp_security_topic' );
}
delete_post_meta( (int) $ids['item_en'], 'mcp_security_secret' );
if ( null === $old_preference ) {
	unset( $settings['translation-management']['custom_fields_translation']['mcp_security_secret'] );
} else {
	$settings['translation-management']['custom_fields_translation']['mcp_security_secret'] = $old_preference;
}
update_option( 'icl_sitepress_settings', $settings, false );

$large_validation = $builder->validate_segments( array( 'segments' => array( 'content' => '' ) ), array( 'content' => str_repeat( 'x', 10000001 ) ) );
$assert( ! $large_validation['valid'], 'combined proposal payloads are bounded' );

$original = ( new WpmlGateway() )->original( (int) $proposal_row['source_post_id'] );
$canonical_id = is_wp_error( $original ) ? (int) $proposal_row['source_post_id'] : (int) $original['post_id'];
$lock_name = 'wpml_mcp_content_' . substr( hash( 'sha256', (string) $canonical_id ), 0, 32 );
$locker = mysqli_init();
if ( ! $locker || ! mysqli_real_connect( $locker, DB_HOST, DB_USER, DB_PASSWORD, DB_NAME ) ) {
	throw new RuntimeException( 'Could not open an independent database connection for the proposal lock test.' );
}
$lock_result = mysqli_query( $locker, "SELECT GET_LOCK('" . mysqli_real_escape_string( $locker, $lock_name ) . "', 0) AS acquired" );
$lock_row = mysqli_fetch_assoc( $lock_result );
$assert( 1 === (int) $lock_row['acquired'], 'security test acquires an independent proposal lock' );
$locked_apply = $proposals->apply( $proposal_uuid );
$assert( is_wp_error( $locked_apply ) && 'content_busy' === $locked_apply->get_error_code(), 'concurrent content-group mutation is rejected' );
mysqli_query( $locker, "SELECT RELEASE_LOCK('" . mysqli_real_escape_string( $locker, $lock_name ) . "')" );
mysqli_close( $locker );

$audit_table = WpmlContentMcp\Plugin::audit_table();
$hold_table = $audit_table . '_hold_' . substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 8 );
$callback_ran = false;
$previous_suppression = $wpdb->suppress_errors( true );
$renamed = false;
try {
	$renamed = false !== $wpdb->query( "RENAME TABLE `{$audit_table}` TO `{$hold_table}`" );
	if ( ! $renamed ) {
		throw new RuntimeException( 'Could not isolate the audit table for the fail-closed test.' );
	}
	$audit_failure = ( new AuditService() )->run(
		'security-reservation-test',
		array(),
		static function () use ( &$callback_ran ): array {
			$callback_ran = true;
			return array( 'unexpected' => true );
		}
	);
	$assert( is_wp_error( $audit_failure ) && 'audit_unavailable' === $audit_failure->get_error_code(), 'unavailable audit storage returns a stable error' );
	$assert( ! $callback_ran, 'operations fail closed before mutation when audit reservation fails' );
} finally {
	if ( $renamed ) {
		$wpdb->query( "RENAME TABLE `{$hold_table}` TO `{$audit_table}`" );
	}
	$wpdb->suppress_errors( $previous_suppression );
}

$assert( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $audit_table ) ) ) === $audit_table, 'audit table is restored after failure testing' );
echo "PASS: {$passed} security assertions.\n";
