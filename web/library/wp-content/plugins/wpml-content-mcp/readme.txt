=== WPML Content MCP ===
Contributors: nczz
Tags: mcp, wpml, translation, ai, audit
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 8.2
Stable tag: 1.1.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Audited MCP tools for editing, translating, publishing, and restoring WordPress content through WPML.

== Description ==

WPML Content MCP connects MCP-compatible AI agents to WordPress through authenticated Application Passwords.

The plugin discovers eligible built-in and custom post types dynamically. It follows actual WPML translation groups, creates translations through WPML, handles existing Duplicates, maps translated taxonomy terms, and exposes scalar metadata configured as Translate in WPML.

Every tool call reserves an audit record before execution. Mutations retain before and after snapshots and can be restored through MCP or the WordPress administration area.

Authorization follows normal WordPress capabilities by default. Administrators can add post type, role, user, operation, structure, taxonomy, and metadata restrictions. Metadata and taxonomy writes also enforce their native WordPress capabilities.

The plugin intentionally exposes no delete or trash operation.

WPML Multilingual CMS requires a separate license and installation. The official MCP Adapter package is included and managed automatically.

== Installation ==

1. Download the latest release ZIP and matching SHA-256 from https://github.com/nczz/wpml-content-mcp/releases/latest and verify the checksum.
2. Install and activate your separately licensed WPML Multilingual CMS plugin.
3. Under Plugins > Add New Plugin > Upload Plugin, upload and activate WPML Content MCP.
4. Under Settings > WPML Content MCP, confirm that the managed MCP Adapter is ready.
5. Configure intended post types, taxonomies, and scalar custom fields as translatable in WPML.
6. Create a dedicated, least-privileged WordPress user and generate a named Application Password under Users > Profile.
7. Under Settings > WPML Content MCP, leave Enable MCP read access checked. Optional operation, role, user, and post-type restrictions start empty; add only restrictions explicitly required by site policy.
8. Connect the MCP client to https://YOUR-HOST/wp-json/wpml-content-mcp/v1/mcp over HTTPS using the dedicated username and Application Password as HTTP Basic credentials.
9. Verify read-only discovery, then use a disposable draft to test proposal, apply, audit, and restore. Test publishing only when it is part of the accepted workflow and the user has the normal WordPress capability.

No runtime download or separate MCP Adapter action is required. If WordPress cannot write to the plugins directory, activation stops instead of leaving the product active without its MCP runtime.

Full setup, Claude Code, Codex, troubleshooting, and rollback instructions:
https://github.com/nczz/wpml-content-mcp/blob/main/docs/INSTALLATION.md

Copy-paste installation instruction for an operations-capable agent:
https://github.com/nczz/wpml-content-mcp/blob/main/docs/AGENT-INSTALL.md

== Frequently Asked Questions ==

= Does this plugin support custom post types? =

Yes. It dynamically discovers UI-enabled post types supporting a title or editor. Translation operations additionally require the post type to be configured as translatable in WPML.

= Which custom fields can an agent translate? =

Scalar string metadata configured as Translate in WPML is eligible. URLs, files, images, identifiers, controls, serialized values, protected keys, and non-text ACF fields are excluded.

= Can an agent delete content? =

No. The MCP server exposes no delete or trash tool.

= How are mistakes recovered? =

Mutating operations store before and after snapshots and create WordPress revisions. Authorized users can restore the before snapshot through MCP or inspect it under Tools > MCP Audit.

= Is this plugin affiliated with WPML? =

No. WPML is a trademark of its respective owner. This independent plugin requires a separately licensed WPML installation.

== Changelog ==

= 1.1.4 =

* Made every additional MCP operation, role, user, and post-type restriction explicitly opt-in and empty by default.
* Clarified that WordPress roles and capabilities are the primary authorization authority.
* Removed installation guidance that preconfigured mutation or publishing denies.

= 1.1.3 =

* Retained a rollback-compatible Read deny shadow alongside the explicit setting.
* Added regression coverage proving Read permissions remain equivalent after rollback to 1.1.1.

= 1.1.2 =

* Added an idempotent upgrade migration from legacy inverse Read storage to an explicit setting.
* Preserved effective Read and deny permissions during upgrades without broadening access.
* Added retry-safe runtime compatibility and an administrator warning when migration cannot persist.

= 1.1.1 =

* Replaced the inverse global Read deny checkbox with a positive, default-enabled read control.
* Added warnings when Read or every MCP operation is disabled.
* Clarified deny-list semantics in installation and agent setup guidance.

= 1.1.0 =

* Bundled the checksum-pinned official MCP Adapter package.
* Added automatic MCP Adapter installation, activation, version enforcement, repair, and dependency verification.

= 1.0.1 =

* Internationalized admin UI, MCP metadata, validation messages, and plugin errors.
* Added fail-closed audit reservation, proposal authorization, content-group mutation locks, bounded inputs, and native meta/taxonomy capability enforcement.

= 1.0.0 =

* Initial public release.
