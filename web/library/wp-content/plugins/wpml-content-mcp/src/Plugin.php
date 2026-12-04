<?php

declare(strict_types=1);

namespace WpmlContentMcp;

final class Plugin {
	public static function boot(): void {
		add_filter( 'mcp_adapter_create_default_server', '__return_false' );
		add_action( 'init', array( self::class, 'load_textdomain' ), 0 );
		add_action( 'plugins_loaded', array( self::class, 'maybe_upgrade' ), 20 );
		add_action( 'admin_init', array( DependencyManager::class, 'repair' ), 1 );
		add_action( 'admin_notices', array( DependencyManager::class, 'admin_notice' ) );
		add_action( 'network_admin_notices', array( DependencyManager::class, 'admin_notice' ) );
		add_action( 'wp_abilities_api_categories_init', array( Abilities::class, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( Abilities::class, 'register' ) );
		add_action( 'mcp_adapter_init', array( self::class, 'register_mcp_server' ) );
		( new SettingsPage( new Policy(), new AuditService() ) )->boot();
	}

	public static function load_textdomain(): void {
		load_plugin_textdomain( 'wpml-content-mcp', false, dirname( plugin_basename( PLUGIN_FILE ) ) . '/languages' );
	}

	public static function activate( bool $network_wide = false ): void {
		$dependency = DependencyManager::ensure( $network_wide );
		if ( is_wp_error( $dependency ) ) {
			deactivate_plugins( plugin_basename( PLUGIN_FILE ), true, $network_wide );
			/* translators: %s: stable dependency error code. */
			$message = sprintf( __( 'MCP Adapter setup failed (%s). WPML Content MCP was not activated.', 'wpml-content-mcp' ), $dependency->get_error_code() );
			wp_die(
				esc_html( $message ),
				esc_html__( 'Dependency setup failed', 'wpml-content-mcp' ),
				array( 'back_link' => true )
			);
		}
		self::create_schema();
		update_option( 'wpml_content_mcp_schema_version', SCHEMA_VERSION, false );
		Policy::migrate_legacy_settings();
	}

	public static function maybe_upgrade(): void {
		if ( SCHEMA_VERSION !== get_option( 'wpml_content_mcp_schema_version' ) ) {
			self::create_schema();
			update_option( 'wpml_content_mcp_schema_version', SCHEMA_VERSION, false );
		}
		Policy::migrate_legacy_settings();
	}

	public static function proposal_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'wpml_content_mcp_proposals';
	}

	public static function audit_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'wpml_content_mcp_audit';
	}

	public static function register_mcp_server( $adapter ): void {
		if ( ! class_exists( '\\WP\\MCP\\Transport\\HttpTransport' ) ) {
			return;
		}
		$adapter->create_server(
			'wpml-content',
			'wpml-content-mcp/v1',
			'mcp',
			'WPML Content MCP',
			__( 'Audited editing, translation, publishing, and restore abilities for WordPress content managed by WPML.', 'wpml-content-mcp' ),
			VERSION,
			array( \WP\MCP\Transport\HttpTransport::class ),
			\WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler::class,
			\WP\MCP\Infrastructure\Observability\NullMcpObservabilityHandler::class,
			Abilities::names(),
			array(),
			array(),
			static fn(): bool => is_user_logged_in()
		);
	}

	private static function create_schema(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$proposal = self::proposal_table();
		dbDelta(
			"CREATE TABLE {$proposal} (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				idempotency_key varchar(100) NOT NULL,
				mode varchar(24) NOT NULL,
				source_post_id bigint unsigned NOT NULL,
				target_post_id bigint unsigned NULL,
				source_language varchar(16) NOT NULL,
				target_language varchar(16) NULL,
				source_hash char(64) NOT NULL,
				target_hash char(64) NOT NULL,
				payload longtext NOT NULL,
				validation longtext NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'proposed',
				created_by bigint unsigned NOT NULL,
				applied_by bigint unsigned NULL,
				created_at datetime NOT NULL,
				applied_at datetime NULL,
				PRIMARY KEY (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY idempotency_key (idempotency_key),
				KEY source_post_id (source_post_id),
				KEY target_post_id (target_post_id),
				KEY status (status)
			) {$charset};"
		);
		$audit = self::audit_table();
		dbDelta(
			"CREATE TABLE {$audit} (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				ability varchar(100) NOT NULL,
				user_id bigint unsigned NOT NULL,
				application_password_uuid char(36) NULL,
				application_name varchar(191) NULL,
				transport varchar(20) NOT NULL,
				remote_hash char(64) NULL,
				request_hash char(64) NOT NULL,
				post_id bigint unsigned NULL,
				proposal_uuid char(36) NULL,
				status varchar(20) NOT NULL,
				error_code varchar(100) NULL,
				input_summary longtext NOT NULL,
				result_summary longtext NOT NULL,
				before_snapshot longtext NULL,
				after_snapshot longtext NULL,
				restored_from_uuid char(36) NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY uuid (uuid),
				KEY ability (ability),
				KEY user_id (user_id),
				KEY post_id (post_id),
				KEY proposal_uuid (proposal_uuid),
				KEY status (status),
				KEY created_at (created_at)
			) {$charset};"
		);
	}
}
