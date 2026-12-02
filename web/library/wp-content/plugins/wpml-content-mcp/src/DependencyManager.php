<?php

declare(strict_types=1);

namespace WpmlContentMcp;

use WP_Error;

final class DependencyManager {
	private const ERROR_OPTION = 'wpml_content_mcp_dependency_error';

	/** @var array<string,string>|null */
	private static ?array $manifest = null;

	public static function ensure( bool $network_wide = false ): true|WP_Error {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$manifest = self::manifest();
		if ( is_wp_error( $manifest ) ) {
			return $manifest;
		}

		$plugin_file = $manifest['plugin'];
		$absolute_plugin = WP_PLUGIN_DIR . '/' . $plugin_file;
		$version = self::installed_version( $absolute_plugin );
		if ( null === $version || version_compare( $version, $manifest['version'], '<' ) ) {
			if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) && ! current_user_can( 'install_plugins' ) ) {
				return new WP_Error( 'mcp_adapter_install_not_allowed', __( 'The current user cannot install the required MCP Adapter package.', 'wpml-content-mcp' ) );
			}
			$installed = self::install_bundled_package( $manifest );
			if ( is_wp_error( $installed ) ) {
				return $installed;
			}
			$version = self::installed_version( $absolute_plugin );
			if ( null === $version || version_compare( $version, $manifest['version'], '<' ) ) {
				return new WP_Error( 'mcp_adapter_version_invalid', __( 'The managed MCP Adapter version could not be verified.', 'wpml-content-mcp' ) );
			}
		}

		if ( self::is_active( $plugin_file, $network_wide ) ) {
			delete_option( self::ERROR_OPTION );
			return true;
		}

		$activated = activate_plugin( $plugin_file, '', $network_wide, false );
		if ( is_wp_error( $activated ) ) {
			return new WP_Error( 'mcp_adapter_activation_failed', __( 'MCP Adapter was installed but could not be activated.', 'wpml-content-mcp' ), array( 'cause' => $activated->get_error_code() ) );
		}
		delete_option( self::ERROR_OPTION );
		return true;
	}

	public static function repair(): void {
		if ( ! is_admin() || wp_doing_ajax() ) {
			return;
		}
		$status = self::status();
		if ( $status['ready'] ) {
			delete_option( self::ERROR_OPTION );
			return;
		}
		if ( ! current_user_can( 'activate_plugins' ) || ! current_user_can( 'install_plugins' ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$network_wide = is_multisite() && is_plugin_active_for_network( plugin_basename( PLUGIN_FILE ) );
		$result = self::ensure( $network_wide );
		if ( is_wp_error( $result ) ) {
			update_option( self::ERROR_OPTION, $result->get_error_code(), false );
		}
	}

	public static function admin_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$status = self::status();
		if ( $status['ready'] ) {
			return;
		}
		$error_code = sanitize_key( (string) get_option( self::ERROR_OPTION, '' ) );
		$message = $error_code
			? __( 'WPML Content MCP could not prepare its managed MCP Adapter runtime. Reactivate WPML Content MCP after confirming that WordPress can write to the plugins directory.', 'wpml-content-mcp' )
			: __( 'WPML Content MCP is waiting for its managed MCP Adapter runtime.', 'wpml-content-mcp' );
		printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $message ) );
	}

	/** @return array{installed:bool,active:bool,ready:bool,version:?string,required_version:string} */
	public static function status(): array {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$manifest = self::manifest();
		if ( is_wp_error( $manifest ) ) {
			return array( 'installed' => false, 'active' => false, 'ready' => false, 'version' => null, 'required_version' => '' );
		}
		$version = self::installed_version( WP_PLUGIN_DIR . '/' . $manifest['plugin'] );
		$active = self::is_active( $manifest['plugin'], false );
		return array(
			'installed' => null !== $version,
			'active' => $active,
			'ready' => null !== $version && version_compare( $version, $manifest['version'], '>=' ) && $active,
			'version' => $version,
			'required_version' => $manifest['version'],
		);
	}

	/** @return array<string,string>|WP_Error */
	private static function manifest(): array|WP_Error {
		if ( null !== self::$manifest ) {
			return self::$manifest;
		}
		$path = dirname( __DIR__ ) . '/dependencies.json';
		$data = wp_json_file_decode( $path, array( 'associative' => true ) );
		$manifest = is_array( $data ) && is_array( $data['mcp_adapter'] ?? null ) ? $data['mcp_adapter'] : array();
		$required = array( 'plugin', 'version', 'package', 'sha256' );
		foreach ( $required as $key ) {
			if ( empty( $manifest[ $key ] ) || ! is_string( $manifest[ $key ] ) ) {
				return new WP_Error( 'mcp_adapter_manifest_invalid', __( 'The MCP Adapter dependency manifest is invalid.', 'wpml-content-mcp' ) );
			}
		}
		if (
			'mcp-adapter/mcp-adapter.php' !== $manifest['plugin']
			|| ! preg_match( '/^\d+\.\d+\.\d+$/', $manifest['version'] )
			|| ! preg_match( '/^[a-f0-9]{64}$/', $manifest['sha256'] )
			|| str_contains( $manifest['package'], '..' )
			|| str_starts_with( $manifest['package'], '/' )
		) {
			return new WP_Error( 'mcp_adapter_manifest_invalid', __( 'The MCP Adapter dependency manifest is invalid.', 'wpml-content-mcp' ) );
		}
		self::$manifest = array_map( 'strval', $manifest );
		return self::$manifest;
	}

	/** @param array<string,string> $manifest */
	private static function install_bundled_package( array $manifest ): true|WP_Error {
		$package = dirname( __DIR__ ) . '/' . $manifest['package'];
		if ( ! is_readable( $package ) ) {
			return new WP_Error( 'mcp_adapter_package_missing', __( 'The verified MCP Adapter package is missing from this release.', 'wpml-content-mcp' ) );
		}
		$actual_hash = hash_file( 'sha256', $package );
		if ( ! is_string( $actual_hash ) || ! hash_equals( $manifest['sha256'], $actual_hash ) ) {
			return new WP_Error( 'mcp_adapter_package_invalid', __( 'The bundled MCP Adapter package failed integrity verification.', 'wpml-content-mcp' ) );
		}

		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$temporary_package = wp_tempnam( $package );
		// phpcs:ignore PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite -- The verified package is copied to a core-generated temporary path, never into the plugin directory.
		if ( ! is_string( $temporary_package ) || ! copy( $package, $temporary_package ) ) {
			return new WP_Error( 'mcp_adapter_install_failed', __( 'The bundled MCP Adapter package could not be prepared for installation.', 'wpml-content-mcp' ) );
		}
		$upgrader = new \Plugin_Upgrader( new \Automatic_Upgrader_Skin() );
		$result = $upgrader->install( $temporary_package, array( 'overwrite_package' => true ) );
		if ( file_exists( $temporary_package ) ) {
			wp_delete_file( $temporary_package );
		}
		if ( is_wp_error( $result ) ) {
			return new WP_Error( 'mcp_adapter_install_failed', __( 'The bundled MCP Adapter package could not be installed.', 'wpml-content-mcp' ), array( 'cause' => $result->get_error_code() ) );
		}
		if ( true !== $result ) {
			return new WP_Error( 'mcp_adapter_install_failed', __( 'The bundled MCP Adapter package could not be installed.', 'wpml-content-mcp' ) );
		}
		wp_clean_plugins_cache( true );
		return true;
	}

	private static function installed_version( string $absolute_plugin ): ?string {
		if ( ! is_readable( $absolute_plugin ) ) {
			return null;
		}
		$data = get_plugin_data( $absolute_plugin, false, false );
		return isset( $data['Version'] ) && is_string( $data['Version'] ) && '' !== $data['Version'] ? $data['Version'] : null;
	}

	private static function is_active( string $plugin_file, bool $network_wide ): bool {
		if ( $network_wide ) {
			return is_plugin_active_for_network( $plugin_file );
		}
		return is_plugin_active( $plugin_file ) || ( is_multisite() && is_plugin_active_for_network( $plugin_file ) );
	}
}
