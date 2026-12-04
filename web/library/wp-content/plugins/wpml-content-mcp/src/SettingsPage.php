<?php

declare(strict_types=1);

namespace WpmlContentMcp;

final class SettingsPage {
	public function __construct( private readonly Policy $policy, private readonly AuditService $audit ) {}

	public function boot(): void {
		add_action( 'admin_init', array( $this, 'register' ) );
		add_action( 'admin_menu', array( $this, 'menus' ) );
		add_action( 'show_user_profile', array( $this, 'user_profile' ) );
		add_action( 'edit_user_profile', array( $this, 'user_profile' ) );
		add_action( 'personal_options_update', array( $this, 'save_user_profile' ) );
		add_action( 'edit_user_profile_update', array( $this, 'save_user_profile' ) );
	}

	public function register(): void {
		register_setting( 'wpml_content_mcp', Policy::OPTION, array( 'type' => 'array', 'sanitize_callback' => array( $this->policy, 'sanitize_settings' ), 'default' => array() ) );
	}

	public function menus(): void {
		add_options_page( 'WPML Content MCP', 'WPML Content MCP', 'manage_options', 'wpml-content-mcp', array( $this, 'settings_page' ) );
		add_management_page( __( 'MCP Audit', 'wpml-content-mcp' ), __( 'MCP Audit', 'wpml-content-mcp' ), 'edit_posts', 'wpml-content-mcp-audit', array( $this, 'audit_page' ) );
	}

	public function settings_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage these settings.', 'wpml-content-mcp' ) );
		}
		$settings = $this->policy->settings();
		$post_types = $this->policy->supported_post_types();
		$roles = get_editable_roles();
		$disabled_operations = array_values( array_intersect( array( 'edit', 'translate', 'publish', 'restore' ), (array) $settings['disabled_operations'] ) );
		$read_disabled = empty( $settings['read_enabled'] );
		$all_operations_disabled = $read_disabled && 4 === count( $disabled_operations );
		$migration_pending = Policy::legacy_settings_pending();
		?>
		<div class="wrap">
			<h1>WPML Content MCP</h1>
			<p><?php esc_html_e( 'WordPress roles and capabilities govern access by default. This plugin adds no operation, role, user, or post-type restrictions until an administrator explicitly selects them. MCP never exposes delete or trash.', 'wpml-content-mcp' ); ?></p>
			<?php if ( $migration_pending ) : ?>
				<div class="notice notice-error inline"><p><?php esc_html_e( 'Legacy policy migration could not be saved. Runtime compatibility remains active and migration will retry automatically; verify that WordPress can update options.', 'wpml-content-mcp' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $all_operations_disabled ) : ?>
				<div class="notice notice-error inline"><p><?php esc_html_e( 'All MCP operations are disabled. Authenticated clients can connect, but no content operation can succeed.', 'wpml-content-mcp' ); ?></p></div>
			<?php elseif ( $read_disabled ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'MCP read access is disabled. Authenticated clients can connect, but search and get cannot return content.', 'wpml-content-mcp' ); ?></p></div>
			<?php endif; ?>
			<?php $dependency = DependencyManager::status(); ?>
			<h2><?php esc_html_e( 'Runtime dependencies', 'wpml-content-mcp' ); ?></h2>
			<table class="widefat striped"><tbody>
				<tr><th><?php esc_html_e( 'WPML Multilingual CMS', 'wpml-content-mcp' ); ?></th><td><?php echo defined( 'ICL_SITEPRESS_VERSION' ) ? esc_html( ICL_SITEPRESS_VERSION ) : esc_html__( 'Not active', 'wpml-content-mcp' ); ?></td><td><?php esc_html_e( 'Licensed prerequisite', 'wpml-content-mcp' ); ?></td></tr>
				<tr><th><?php esc_html_e( 'MCP Adapter', 'wpml-content-mcp' ); ?></th><td><?php echo esc_html( $dependency['version'] ?? __( 'Not installed', 'wpml-content-mcp' ) ); ?></td><td><?php echo esc_html( $dependency['ready'] ? __( 'Managed automatically and ready', 'wpml-content-mcp' ) : __( 'Automatic repair pending', 'wpml-content-mcp' ) ); ?></td></tr>
			</tbody></table>
			<form method="post" action="options.php">
				<?php settings_fields( 'wpml_content_mcp' ); ?>
				<h2><?php esc_html_e( 'Global policy', 'wpml-content-mcp' ); ?></h2>
				<input type="hidden" name="<?php echo esc_attr( Policy::OPTION ); ?>[restrict_post_types]" value="0">
				<label><input type="checkbox" name="<?php echo esc_attr( Policy::OPTION ); ?>[restrict_post_types]" value="1" <?php checked( ! empty( $settings['restrict_post_types'] ) ); ?>> <?php esc_html_e( 'Restrict MCP to the selected post types', 'wpml-content-mcp' ); ?></label>
				<fieldset><legend class="screen-reader-text"><?php esc_html_e( 'Allowed post types', 'wpml-content-mcp' ); ?></legend>
				<?php foreach ( $post_types as $name => $object ) : ?>
					<label><input type="checkbox" name="<?php echo esc_attr( Policy::OPTION ); ?>[post_types][]" value="<?php echo esc_attr( $name ); ?>" <?php checked( in_array( $name, (array) $settings['post_types'], true ) ); ?>> <?php echo esc_html( $object->labels->singular_name ?: $object->label ); ?> <code><?php echo esc_html( $name ); ?></code></label><br>
				<?php endforeach; ?>
				</fieldset>
				<h3><?php esc_html_e( 'Read availability', 'wpml-content-mcp' ); ?></h3>
				<input type="hidden" name="<?php echo esc_attr( Policy::OPTION ); ?>[read_enabled]" value="0">
				<label><input type="checkbox" name="<?php echo esc_attr( Policy::OPTION ); ?>[read_enabled]" value="1" <?php checked( ! $read_disabled ); ?>> <?php esc_html_e( 'Enable MCP read access', 'wpml-content-mcp' ); ?></label>
				<p class="description"><?php esc_html_e( 'Enabled by default and required for search and get. Clear this only for an intentional global read shutdown; clients can still authenticate while content remains unavailable.', 'wpml-content-mcp' ); ?></p>
				<h3><?php esc_html_e( 'Optional globally disabled operations', 'wpml-content-mcp' ); ?></h3>
				<p><?php esc_html_e( 'No operation is denied by default. Check an operation only to add an MCP-specific deny on top of normal WordPress capabilities.', 'wpml-content-mcp' ); ?></p>
				<?php $this->operation_checkboxes( Policy::OPTION . '[disabled_operations]', $disabled_operations, array( 'edit', 'translate', 'publish', 'restore' ) ); ?>
				<h3><?php esc_html_e( 'Translation safety', 'wpml-content-mcp' ); ?></h3>
				<label><input type="radio" name="<?php echo esc_attr( Policy::OPTION ); ?>[structure_mode]" value="warn" <?php checked( 'warn', $settings['structure_mode'] ); ?>> <?php esc_html_e( 'Warn and audit structural changes', 'wpml-content-mcp' ); ?></label><br>
				<label><input type="radio" name="<?php echo esc_attr( Policy::OPTION ); ?>[structure_mode]" value="strict" <?php checked( 'strict', $settings['structure_mode'] ); ?>> <?php esc_html_e( 'Reject structural changes', 'wpml-content-mcp' ); ?></label><br>
				<input type="hidden" name="<?php echo esc_attr( Policy::OPTION ); ?>[strict_taxonomy_mapping]" value="0">
				<label><input type="checkbox" name="<?php echo esc_attr( Policy::OPTION ); ?>[strict_taxonomy_mapping]" value="1" <?php checked( ! empty( $settings['strict_taxonomy_mapping'] ) ); ?>> <?php esc_html_e( 'Reject translations when a translated taxonomy term is missing', 'wpml-content-mcp' ); ?></label>
				<p><label for="wpml-content-mcp-protected-meta"><?php esc_html_e( 'Protected post meta keys', 'wpml-content-mcp' ); ?></label></p>
				<textarea id="wpml-content-mcp-protected-meta" name="<?php echo esc_attr( Policy::OPTION ); ?>[protected_meta_keys]" rows="4" cols="80"><?php echo esc_textarea( implode( "\n", (array) $settings['protected_meta_keys'] ) ); ?></textarea>
				<p class="description"><?php esc_html_e( 'Whitespace or comma separated. These keys are never exposed as translatable segments.', 'wpml-content-mcp' ); ?></p>
				<h2><?php esc_html_e( 'Role restrictions', 'wpml-content-mcp' ); ?></h2>
				<p><?php esc_html_e( 'Checked values are denied for that role. Restrictions from multiple roles are combined.', 'wpml-content-mcp' ); ?></p>
				<?php foreach ( $roles as $role => $details ) :
					$rules = (array) ( $settings['role_restrictions'][ $role ] ?? array() ); ?>
					<details><summary><strong><?php echo esc_html( translate_user_role( $details['name'] ) ); ?></strong> <code><?php echo esc_html( $role ); ?></code></summary>
						<p><?php esc_html_e( 'Denied operations', 'wpml-content-mcp' ); ?></p>
						<?php $this->operation_checkboxes( Policy::OPTION . '[role_restrictions][' . $role . '][operations]', (array) ( $rules['operations'] ?? array() ) ); ?>
						<p><?php esc_html_e( 'Denied post types', 'wpml-content-mcp' ); ?></p>
						<?php foreach ( $post_types as $name => $object ) : ?>
							<label><input type="checkbox" name="<?php echo esc_attr( Policy::OPTION ); ?>[role_restrictions][<?php echo esc_attr( $role ); ?>][post_types][]" value="<?php echo esc_attr( $name ); ?>" <?php checked( in_array( $name, (array) ( $rules['post_types'] ?? array() ), true ) ); ?>> <?php echo esc_html( $object->labels->singular_name ?: $object->label ); ?></label>
						<?php endforeach; ?>
					</details>
				<?php endforeach; ?>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	public function user_profile( \WP_User $user ): void {
		if ( ! current_user_can( 'edit_user', $user->ID ) ) {
			return;
		}
		$rules = $this->policy->user_restrictions( $user->ID );
		wp_nonce_field( 'wpml_content_mcp_user_' . $user->ID, 'wpml_content_mcp_user_nonce' );
		?>
		<h2><?php esc_html_e( 'WPML Content MCP restrictions', 'wpml-content-mcp' ); ?></h2>
		<p><?php esc_html_e( 'Unchecked operations remain available according to the user’s normal WordPress capabilities.', 'wpml-content-mcp' ); ?></p>
		<table class="form-table"><tr><th><?php esc_html_e( 'Denied operations', 'wpml-content-mcp' ); ?></th><td><?php $this->operation_checkboxes( Policy::USER_META . '[operations]', $rules['operations'] ); ?></td></tr>
		<tr><th><?php esc_html_e( 'Denied post types', 'wpml-content-mcp' ); ?></th><td><?php foreach ( $this->policy->supported_post_types() as $name => $object ) : ?>
			<label><input type="checkbox" name="<?php echo esc_attr( Policy::USER_META ); ?>[post_types][]" value="<?php echo esc_attr( $name ); ?>" <?php checked( in_array( $name, $rules['post_types'], true ) ); ?>> <?php echo esc_html( $object->labels->singular_name ?: $object->label ); ?></label><br>
		<?php endforeach; ?></td></tr></table>
		<?php
	}

	public function save_user_profile( int $user_id ): void {
		if ( ! current_user_can( 'edit_user', $user_id ) || ! isset( $_POST['wpml_content_mcp_user_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpml_content_mcp_user_nonce'] ) ), 'wpml_content_mcp_user_' . $user_id ) ) {
			return;
		}
		$input = isset( $_POST[ Policy::USER_META ] ) && is_array( $_POST[ Policy::USER_META ] )
			? map_deep( wp_unslash( $_POST[ Policy::USER_META ] ), 'sanitize_text_field' )
			: array();
		$post_types = array_keys( $this->policy->supported_post_types() );
		update_user_meta(
			$user_id,
			Policy::USER_META,
			array(
				'operations' => array_values( array_intersect( Policy::OPERATIONS, array_map( 'sanitize_key', (array) ( $input['operations'] ?? array() ) ) ) ),
				'post_types' => array_values( array_intersect( $post_types, array_map( 'sanitize_key', (array) ( $input['post_types'] ?? array() ) ) ) ),
			)
		);
	}

	public function audit_page(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to view MCP audit records.', 'wpml-content-mcp' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter; authorization is enforced by AuditService.
		$uuid = isset( $_GET['audit'] ) ? sanitize_text_field( wp_unslash( $_GET['audit'] ) ) : '';
		?>
		<div class="wrap"><h1><?php esc_html_e( 'MCP Audit', 'wpml-content-mcp' ); ?></h1>
		<?php if ( $uuid ) :
			$record = $this->audit->get( $uuid );
			if ( is_wp_error( $record ) ) : ?><div class="notice notice-error"><p><?php echo esc_html( $record->get_error_message() ); ?></p></div>
			<?php else : ?><p><a href="<?php echo esc_url( admin_url( 'tools.php?page=wpml-content-mcp-audit' ) ); ?>"><?php esc_html_e( '← Back', 'wpml-content-mcp' ); ?></a></p><pre><?php echo esc_html( (string) wp_json_encode( $record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); ?></pre><?php endif;
		else :
			$records = $this->audit->list( array( 'limit' => 100 ) ); ?>
			<table class="widefat striped"><thead><tr>
				<th><?php esc_html_e( 'Time (UTC)', 'wpml-content-mcp' ); ?></th>
				<th><?php esc_html_e( 'Ability', 'wpml-content-mcp' ); ?></th>
				<th><?php esc_html_e( 'User', 'wpml-content-mcp' ); ?></th>
				<th><?php esc_html_e( 'Application', 'wpml-content-mcp' ); ?></th>
				<th><?php esc_html_e( 'Content', 'wpml-content-mcp' ); ?></th>
				<th><?php esc_html_e( 'Status', 'wpml-content-mcp' ); ?></th>
				<th><?php esc_html_e( 'Snapshot', 'wpml-content-mcp' ); ?></th>
			</tr></thead><tbody>
			<?php foreach ( $records['items'] as $record ) : ?><tr>
				<td><a href="<?php echo esc_url( add_query_arg( 'audit', $record['audit_id'], admin_url( 'tools.php?page=wpml-content-mcp-audit' ) ) ); ?>"><?php echo esc_html( $record['created_at'] ); ?></a></td>
				<td><?php echo esc_html( $record['ability'] ); ?></td><td><?php echo esc_html( (string) $record['user_id'] ); ?></td><td><?php echo esc_html( (string) ( $record['application_name'] ?? '—' ) ); ?></td><td><?php echo esc_html( (string) ( $record['post_id'] ?? '—' ) ); ?></td><td><?php echo esc_html( $record['status'] ); ?></td><td><?php echo esc_html( $record['has_snapshot'] ? __( 'Yes', 'wpml-content-mcp' ) : __( 'No', 'wpml-content-mcp' ) ); ?></td>
			</tr><?php endforeach; ?>
			</tbody></table>
		<?php endif; ?></div>
		<?php
	}

	/** @param string[] $selected @param string[] $operations */
	private function operation_checkboxes( string $name, array $selected, array $operations = Policy::OPERATIONS ): void {
		$labels = array(
			'read' => _x( 'Read', 'MCP operation', 'wpml-content-mcp' ),
			'edit' => _x( 'Edit', 'MCP operation', 'wpml-content-mcp' ),
			'translate' => _x( 'Translate', 'MCP operation', 'wpml-content-mcp' ),
			'publish' => _x( 'Publish', 'MCP operation', 'wpml-content-mcp' ),
			'restore' => _x( 'Restore', 'MCP operation', 'wpml-content-mcp' ),
		);
		foreach ( $operations as $operation ) {
			?><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[]" value="<?php echo esc_attr( $operation ); ?>" <?php checked( in_array( $operation, $selected, true ) ); ?>> <?php echo esc_html( $labels[ $operation ] ); ?></label> <?php
		}
	}
}
