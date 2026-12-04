# WPML Content MCP

WPML Content MCP is a WordPress plugin that exposes audited content editing and WPML translation workflows to MCP-compatible AI agents. Authentication uses WordPress Application Passwords.

The plugin contains no site-specific post IDs, post types, languages, field names, domains, credentials, or deployment paths.

## Requirements

- WordPress 6.9 or newer
- PHP 8.2 or newer
- WPML Multilingual CMS
- MCP Adapter 0.7.2 or a compatible release
- HTTPS for remote Application Password authentication
- WordPress Application Passwords enabled for the dedicated MCP user

WPML is a licensed dependency and is not distributed by this repository.

WPML Content MCP is an independent project and is not affiliated with or endorsed by WPML’s owner.

## Generic content model

The plugin discovers every UI-enabled WordPress post type supporting a title or editor. It:

- follows the actual original element in each WPML translation group;
- creates translations through WPML’s public hooks;
- makes an existing WPML Duplicate independent before writing translated text;
- maps translated taxonomy terms;
- exposes scalar post meta configured as **Translate** in WPML;
- supports ACF text, textarea, and WYSIWYG fields when ACF is present;
- protects URLs, files, images, IDs, controls, serialized values, non-text ACF fields, and administrator-configured meta.

Post types not configured as translatable in WPML remain editable but cannot use translation operations. Serialized or nested data models such as repeaters and flexible-content layouts require an explicit adapter and are not modified generically.

## MCP interface

Server ID: `wpml-content`

HTTP endpoint: `/wp-json/wpml-content-mcp/v1/mcp`

| Tool | Purpose |
|---|---|
| `wpml-content-list-post-types` | Discover available built-in and custom post types |
| `wpml-content-list-languages` | Discover WPML languages and active or hidden state |
| `wpml-content-search` | Search readable content across permitted post types |
| `wpml-content-get` | Read editable segments and the current WPML relationship |
| `wpml-content-prepare` | Build an authoritative source-edit or translation package |
| `wpml-content-create-proposal` | Validate and stage changes without writing content |
| `wpml-content-validate-proposal` | Recheck policy, hashes, structure, and WPML job state |
| `wpml-content-apply-proposal` | Apply an edit or WPML translation and create a revision |
| `wpml-content-set-status` | Set draft, pending, private, or publish status |
| `wpml-content-list-audit` | List visible MCP operation records |
| `wpml-content-get-audit` | Read operation metadata and before or after snapshots |
| `wpml-content-restore-audit` | Restore a mutation’s before snapshot and create a revision |

No delete or trash tool exists. Recommended sequence:

`discover → search/get → prepare → create proposal → validate → apply → optional publish`

New translations remain drafts. Idempotency keys prevent duplicate proposals; source and target hashes reject stale writes.

## Authorization and audit

- Default behavior follows normal WordPress read, edit, and publish capabilities.
- Settings can add a global post-type allowlist, globally denied operations, role-level denies, user-level denies, protected meta, strict structure mode, and strict taxonomy mapping.
- Every tool execution reserves an audit record before its callback runs. If audit storage is unavailable, the callback is not executed.
- Completed calls record the WordPress user, Application Password UUID and name, transport, timestamp, hashed remote address, redacted input summary, result, and error.
- Mutations retain before and after snapshots for content, translatable meta, taxonomies, status, and WPML Duplicate state.
- Application Password identity is visible only to administrators and the user who owns the audit record. Other editors may inspect content snapshots only when they can edit that content.
- Proposal payloads require current content authorization. Mutations use a database lock for the whole WPML content group and optimistic content hashes.
- Metadata and taxonomy writes enforce native WordPress meta and taxonomy capabilities in addition to post-edit capability.
- Restoring a published, private, or scheduled snapshot also requires normal WordPress publish capability.

## Installation

Setup has three required parts. Complete them in order.

### 1. Install the WordPress plugins

1. Confirm WordPress 6.9+, PHP 8.2+, HTTPS, and permission to install plugins.
2. Install and activate your separately licensed WPML Multilingual CMS plugin.
3. Download the latest WPML Content MCP ZIP and matching SHA-256 file from [GitHub Releases](https://github.com/nczz/wpml-content-mcp/releases/latest), then verify the checksum.
4. Upload and activate the ZIP through **Plugins > Add New Plugin > Upload Plugin**.
5. Open **Settings > WPML Content MCP** and confirm that WPML is active and MCP Adapter reports **Managed automatically and ready**.

WPML Content MCP installs or upgrades its bundled, checksum-verified MCP Adapter automatically. If WordPress cannot write to the plugins directory, activation stops instead of leaving a partial runtime.

### 2. Enable and restrict WordPress access

1. In WPML, configure the intended post types and taxonomies as translatable. Mark only intended scalar custom fields as **Translate**.
2. Create a dedicated, least-privileged WordPress user for the agent.
3. Under **Settings > WPML Content MCP**, leave **Enable MCP read access** checked, restrict post types, and check only operations that must be denied. Checked entries under **Additional globally disabled operations** are blocked, not allowed. Keep **Publish** checked there during initial validation.
4. Add user-specific denies on the dedicated user's profile when needed.
5. Confirm Application Passwords are enabled by the host and security plugins.
6. While signed in as the dedicated user, create a named password under **Users > Profile > Application Passwords**. This is an API credential, not the user's login password.

### 3. Connect the Agent MCP client

1. Configure a Streamable HTTP MCP server named `wpml-content`.
2. Use endpoint `https://YOUR-WORDPRESS-HOST/wp-json/wpml-content-mcp/v1/mcp`.
3. Authenticate with HTTP Basic authentication: the dedicated WordPress username plus its Application Password.
4. Store the credential in an environment variable, dynamic header helper, or OS secret store. Do not commit it to the project.
5. Start with `wpml-content-list-post-types` and `wpml-content-list-languages`; these are read-only and show the authenticated user's visible scope.

Client-specific commands and configuration:

- [Claude Code and Codex setup](docs/INSTALLATION.md#4-endpoint-and-authentication)
- [Copy-paste installation instruction for Claude Code, Codex, or another operations-capable agent](docs/AGENT-INSTALL.md)

### 4. Verify before production use

Keep mutation and publishing operations disabled until read-only discovery matches the intended scope. Then use a disposable draft to test:

`search/get → prepare → create proposal → validate → human review → apply → audit → restore`

Inspect the resulting records under **Tools > MCP Audit**. Enable publishing only after the recovery test succeeds and only when the dedicated role requires it. New translations remain drafts, and no delete or trash tool exists.

For WordPress Admin and WP-CLI installation, client configuration, acceptance checks, troubleshooting, updates, and rollback, follow the complete [installation and usage guide](docs/INSTALLATION.md).

## Local development

Prerequisites: DDEV, Docker, `curl`, `jq`, `zip`, and a locally downloaded WPML ZIP.

```bash
export WPML_ZIP=/absolute/path/to/sitepress-multilingual-cms.zip
./scripts/bootstrap.sh
./scripts/verify.sh
```

The DDEV project downloads public WordPress and MCP Adapter dependencies. It never connects to an existing WordPress site. All test users, content, post types, taxonomies, and metadata are synthetic.

Local URL: `https://wpml-content-mcp.ddev.site`

## Internationalization

Human-readable admin UI, MCP labels and descriptions, validation warnings, and plugin-defined errors use the `wpml-content-mcp` text domain. Machine contracts remain locale-independent: tool names, JSON keys, enum values, audit status values, and error codes are never translated.

Translations use standard WordPress gettext catalogs from `languages/`. Update the committed POT after changing a source string:

```bash
./scripts/update-pot.sh
```

The active WordPress user locale controls human-readable MCP metadata and messages. Stored proposal, audit, snapshot, and policy identifiers remain stable across locale changes.

## Release

```bash
./scripts/build-release.sh
```

The command creates `dist/wpml-content-mcp-1.1.3.zip` and its SHA-256 file. The release archive contains WPML Content MCP plus the official checksum-pinned MCP Adapter installation package. WPML itself is never bundled.

Updating from 1.1.0, 1.1.1, or 1.1.2 migrates the legacy inverse Read value to an explicit `read_enabled` setting. The migration is idempotent and preserves effective access: enabled Read stays enabled, intentional Read shutdown stays disabled, and unrelated policy settings are unchanged. A compatibility shadow keeps the same Read restriction if an emergency rollback loads 1.1.1. If persistence fails, runtime compatibility remains active and WordPress retries the migration on the next request.

## Project policies

- [Changelog](CHANGELOG.md)
- [Contributing](CONTRIBUTING.md)
- [Security policy](SECURITY.md)
- [Third-party notices](web/library/wp-content/plugins/wpml-content-mcp/THIRD-PARTY-NOTICES.md)

## License

Copyright (C) 2026 WPML Content MCP contributors.

WPML Content MCP is free software licensed under [GPL-2.0-or-later](LICENSE). It is distributed without warranty; see the license for details.

Rollback starts by revoking the Application Password, then deactivating WPML Content MCP. Deactivation leaves audit records, proposals, and WordPress revisions intact.
