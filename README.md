# WPML Content MCP

WPML Content MCP is a WordPress plugin that exposes audited content editing and WPML translation workflows to MCP-compatible AI agents. Authentication uses WordPress Application Passwords.

The plugin contains no site-specific post IDs, post types, languages, field names, domains, credentials, or deployment paths.

## Requirements

- WordPress 6.9 or newer
- PHP 8.2 or newer
- WPML Multilingual CMS
- MCP Adapter 0.7.2 or a compatible release
- HTTPS for remote Application Password authentication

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

1. Install and activate your separately licensed WPML Multilingual CMS plugin.
2. Install and activate `wpml-content-mcp-1.1.0.zip`.
3. WPML Content MCP verifies, installs, and activates its checksum-pinned MCP Adapter package automatically. No separate MCP Adapter action or runtime download is required.
4. Create a dedicated WordPress user with the intended editorial role.
5. Generate a named Application Password for that user.
6. Configure the MCP client with `https://example.com/wp-json/wpml-content-mcp/v1/mcp`.
7. Verify discovery, a draft proposal, apply, audit lookup, and restore before enabling publishing.

If an equal or newer standalone MCP Adapter is already installed, it is reused. A missing, inactive, or older adapter is installed, activated, or upgraded from the verified package shipped inside this release. Activation stops with a stable error if WordPress cannot write to the plugins directory; the product is never left active without its MCP runtime.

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

The command creates `dist/wpml-content-mcp-1.1.0.zip` and its SHA-256 file. The release archive contains WPML Content MCP plus the official checksum-pinned MCP Adapter installation package. WPML itself is never bundled.

## Project policies

- [Changelog](CHANGELOG.md)
- [Contributing](CONTRIBUTING.md)
- [Security policy](SECURITY.md)
- [Third-party notices](web/library/wp-content/plugins/wpml-content-mcp/THIRD-PARTY-NOTICES.md)

## License

Copyright (C) 2026 WPML Content MCP contributors.

WPML Content MCP is free software licensed under [GPL-2.0-or-later](LICENSE). It is distributed without warranty; see the license for details.

Rollback starts by revoking the Application Password, then deactivating WPML Content MCP. Deactivation leaves audit records, proposals, and WordPress revisions intact.
