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
		add_management_page( 'MCP Audit', 'MCP Audit', 'edit_posts', 'wpml-content-mcp-audit', array( $this, 'audit_page' ) );
	}

	public function settings_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage these settings.' ) );
		}
		$settings = $this->policy->settings();
		$post_types = $this->policy->supported_post_types();
		$roles = get_editable_roles();
		?>
		<div class="wrap">
			<h1>WPML Content MCP</h1>
			<p>Authenticated users are allowed by default according to their normal WordPress capabilities. These settings only add restrictions. MCP never exposes delete or trash.</p>
			<form method="post" action="options.php">
				<?php settings_fields( 'wpml_content_mcp' ); ?>
				<h2>Global policy</h2>
				<input type="hidden" name="<?php echo esc_attr( Policy::OPTION ); ?>[restrict_post_types]" value="0">
				<label><input type="checkbox" name="<?php echo esc_attr( Policy::OPTION ); ?>[restrict_post_types]" value="1" <?php checked( ! empty( $settings['restrict_post_types'] ) ); ?>> Restrict MCP to the selected post types</label>
				<fieldset><legend class="screen-reader-text">Allowed post types</legend>
				<?php foreach ( $post_types as $name => $object ) : ?>
					<label><input type="checkbox" name="<?php echo esc_attr( Policy::OPTION ); ?>[post_types][]" value="<?php echo esc_attr( $name ); ?>" <?php checked( in_array( $name, (array) $settings['post_types'], true ) ); ?>> <?php echo esc_html( $object->labels->singular_name ?: $object->label ); ?> <code><?php echo esc_html( $name ); ?></code></label><br>
				<?php endforeach; ?>
				</fieldset>
				<h3>Globally disabled operations</h3>
				<?php $this->operation_checkboxes( Policy::OPTION . '[disabled_operations]', (array) $settings['disabled_operations'] ); ?>
				<h3>Translation safety</h3>
				<label><input type="radio" name="<?php echo esc_attr( Policy::OPTION ); ?>[structure_mode]" value="warn" <?php checked( 'warn', $settings['structure_mode'] ); ?>> Warn and audit structural changes</label><br>
				<label><input type="radio" name="<?php echo esc_attr( Policy::OPTION ); ?>[structure_mode]" value="strict" <?php checked( 'strict', $settings['structure_mode'] ); ?>> Reject structural changes</label><br>
				<input type="hidden" name="<?php echo esc_attr( Policy::OPTION ); ?>[strict_taxonomy_mapping]" value="0">
				<label><input type="checkbox" name="<?php echo esc_attr( Policy::OPTION ); ?>[strict_taxonomy_mapping]" value="1" <?php checked( ! empty( $settings['strict_taxonomy_mapping'] ) ); ?>> Reject translations when a translated taxonomy term is missing</label>
				<p><label for="wpml-content-mcp-protected-meta">Protected post meta keys</label></p>
				<textarea id="wpml-content-mcp-protected-meta" name="<?php echo esc_attr( Policy::OPTION ); ?>[protected_meta_keys]" rows="4" cols="80"><?php echo esc_textarea( implode( "\n", (array) $settings['protected_meta_keys'] ) ); ?></textarea>
				<p class="description">Whitespace or comma separated. These keys are never exposed as translatable segments.</p>
				<h2>Role restrictions</h2>
				<p>Checked values are denied for that role. Restrictions from multiple roles are combined.</p>
				<?php foreach ( $roles as $role => $details ) :
					$rules = (array) ( $settings['role_restrictions'][ $role ] ?? array() ); ?>
					<details><summary><strong><?php echo esc_html( translate_user_role( $details['name'] ) ); ?></strong> <code><?php echo esc_html( $role ); ?></code></summary>
						<p>Denied operations</p>
						<?php $this->operation_checkboxes( Policy::OPTION . '[role_restrictions][' . $role . '][operations]', (array) ( $rules['operations'] ?? array() ) ); ?>
						<p>Denied post types</p>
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
		<h2>WPML Content MCP restrictions</h2>
		<p>Unchecked operations remain available according to the user’s normal WordPress capabilities.</p>
		<table class="form-table"><tr><th>Denied operations</th><td><?php $this->operation_checkboxes( Policy::USER_META . '[operations]', $rules['operations'] ); ?></td></tr>
		<tr><th>Denied post types</th><td><?php foreach ( $this->policy->supported_post_types() as $name => $object ) : ?>
			<label><input type="checkbox" name="<?php echo esc_attr( Policy::USER_META ); ?>[post_types][]" value="<?php echo esc_attr( $name ); ?>" <?php checked( in_array( $name, $rules['post_types'], true ) ); ?>> <?php echo esc_html( $object->labels->singular_name ?: $object->label ); ?></label><br>
		<?php endforeach; ?></td></tr></table>
		<?php
	}

	public function save_user_profile( int $user_id ): void {
		if ( ! current_user_can( 'edit_user', $user_id ) || ! isset( $_POST['wpml_content_mcp_user_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpml_content_mcp_user_nonce'] ) ), 'wpml_content_mcp_user_' . $user_id ) ) {
			return;
		}
		$input = isset( $_POST[ Policy::USER_META ] ) && is_array( $_POST[ Policy::USER_META ] ) ? wp_unslash( $_POST[ Policy::USER_META ] ) : array();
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
			wp_die( esc_html__( 'You are not allowed to view MCP audit records.' ) );
		}
		$uuid = isset( $_GET['audit'] ) ? sanitize_text_field( wp_unslash( $_GET['audit'] ) ) : '';
		?>
		<div class="wrap"><h1>MCP Audit</h1>
		<?php if ( $uuid ) :
			$record = $this->audit->get( $uuid );
			if ( is_wp_error( $record ) ) : ?><div class="notice notice-error"><p><?php echo esc_html( $record->get_error_message() ); ?></p></div>
			<?php else : ?><p><a href="<?php echo esc_url( admin_url( 'tools.php?page=wpml-content-mcp-audit' ) ); ?>">← Back</a></p><pre><?php echo esc_html( (string) wp_json_encode( $record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); ?></pre><?php endif;
		else :
			$records = $this->audit->list( array( 'limit' => 100 ) ); ?>
			<table class="widefat striped"><thead><tr><th>Time (UTC)</th><th>Ability</th><th>User</th><th>Application</th><th>Content</th><th>Status</th><th>Snapshot</th></tr></thead><tbody>
			<?php foreach ( $records['items'] as $record ) : ?><tr>
				<td><a href="<?php echo esc_url( add_query_arg( 'audit', $record['audit_id'], admin_url( 'tools.php?page=wpml-content-mcp-audit' ) ) ); ?>"><?php echo esc_html( $record['created_at'] ); ?></a></td>
				<td><?php echo esc_html( $record['ability'] ); ?></td><td><?php echo esc_html( (string) $record['user_id'] ); ?></td><td><?php echo esc_html( (string) ( $record['application_name'] ?? '—' ) ); ?></td><td><?php echo esc_html( (string) ( $record['post_id'] ?? '—' ) ); ?></td><td><?php echo esc_html( $record['status'] ); ?></td><td><?php echo $record['has_snapshot'] ? 'Yes' : 'No'; ?></td>
			</tr><?php endforeach; ?>
			</tbody></table>
		<?php endif; ?></div>
		<?php
	}

	/** @param string[] $selected */
	private function operation_checkboxes( string $name, array $selected ): void {
		foreach ( Policy::OPERATIONS as $operation ) {
			?><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[]" value="<?php echo esc_attr( $operation ); ?>" <?php checked( in_array( $operation, $selected, true ) ); ?>> <?php echo esc_html( ucfirst( $operation ) ); ?></label> <?php
		}
	}
}
