<?php
/**
 * Plugin Name: WPML Content MCP
 * Description: Audited MCP abilities for editing, translating, publishing, and restoring WordPress content through WPML.
 * Version: 1.1.1
 * Author: WPML Content MCP contributors
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Text Domain: wpml-content-mcp
 * Domain Path: /languages
 * Requires at least: 6.9
 * Requires PHP: 8.2
 * Requires Plugins: sitepress-multilingual-cms
 *
 */
declare(strict_types=1);

namespace WpmlContentMcp;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const VERSION = '1.1.1';
const SCHEMA_VERSION = '2';
const PLUGIN_FILE = __FILE__;

require_once __DIR__ . '/src/DependencyManager.php';
require_once __DIR__ . '/src/Policy.php';
require_once __DIR__ . '/src/StructureGuard.php';
require_once __DIR__ . '/src/WpmlGateway.php';
require_once __DIR__ . '/src/PackageBuilder.php';
require_once __DIR__ . '/src/AuditService.php';
require_once __DIR__ . '/src/ProposalService.php';
require_once __DIR__ . '/src/SettingsPage.php';
require_once __DIR__ . '/src/Abilities.php';
require_once __DIR__ . '/src/Plugin.php';

register_activation_hook( __FILE__, array( Plugin::class, 'activate' ) );
Plugin::boot();
