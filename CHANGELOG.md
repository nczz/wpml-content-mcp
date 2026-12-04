# Changelog

All notable changes to this project are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and releases use [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]
## [1.1.4] - 2026-12-04

### Changed

- Make all additional MCP operation, role, user, and post-type restrictions explicitly opt-in and empty by default.
- Treat WordPress roles and capabilities as the primary authorization authority in the settings UI and installation guidance.
- Stop installation instructions from preconfiguring mutation or publishing denies.

### Added

- Regression assertions for the unrestricted default policy and WordPress-authorized publishing.

## [1.1.3] - 2026-12-04

### Fixed

- Retain a legacy Read deny shadow when Read is explicitly disabled so an emergency rollback to 1.1.1 cannot broaden access.
- Verify upgrade and rollback permission equivalence for Read-enabled, Read-disabled, and all-disabled policies.

## [1.1.2] - 2026-12-04

### Added

- An idempotent settings migration for upgrades from 1.1.0 and 1.1.1.
- Upgrade regression coverage for Read-enabled, Read-disabled, all-disabled, unrelated-setting preservation, failed-persistence recovery, and repeated migrations.
- An administrator warning when legacy settings remain compatible at runtime but cannot be normalized in the database.

### Changed

- Persist Read availability as an explicit `read_enabled` value instead of encoding it in the inverse operation deny list.

### Security

- Preserve effective legacy permissions during migration without silently broadening or narrowing access.
- Retry failed persistence on subsequent requests while applying the legacy policy through a non-writing compatibility path.


## [1.1.1] - 2026-12-04

### Added

- A production installation and usage guide covering WordPress, WPML, Claude Code, Codex, acceptance checks, troubleshooting, and rollback.
- A copy-paste instruction that an operations-capable agent can follow without exposing credentials or mutating production content during setup.
- Administrator warnings when Read or every MCP operation is disabled.
- Regression coverage for default Read availability, legacy inverse input, and explicit Read shutdown.

### Changed

- Replaced the inverse global Read deny checkbox with a positive, default-enabled **Enable MCP read access** control.
- Clarified that global, role, and user operation checkboxes are deny lists where checked means blocked.

### Fixed

- Prevented allowed-operation input from accidentally disabling Read through the additional disabled-operation list.

## [1.1.0] - 2026-12-02

### Added

- A checksum-pinned MCP Adapter package in every release archive.
- Automatic MCP Adapter installation, minimum-version enforcement, activation, and administrator repair.
- Dependency status in the plugin settings and a clean-install dependency regression test.

### Changed

- WPML remains the only operator-provided prerequisite; MCP Adapter no longer requires a separate installation step.

## [1.0.1] - 2026-12-02

### Added

- Complete WordPress gettext internationalization for admin UI, MCP metadata, validation messages, and plugin errors.
- A committed POT catalog plus reproducible extraction and freshness verification.
- Security regression coverage for authorization, audit availability, concurrency, metadata, taxonomy, and payload limits.

### Security

- Reserve audit records before execution and fail closed when audit storage is unavailable.
- Require current content authorization before disclosing stored proposal payloads.
- Serialize mutations across each WPML content group with database advisory locks.
- Enforce native metadata and taxonomy capabilities, sanitize registered metadata, bound request schemas and total payload size, and reject unsafe WPML duplicate fallbacks.
- Hash idempotency keys in audit summaries, restrict Application Password identity visibility, validate UUIDs, and suppress raw exception details.

## [1.0.0] - 2026-12-02

### Added

- Twelve MCP tools for content discovery, editing, WPML translation, publishing, audit inspection, and restoration.
- Generic discovery of WordPress post types, WPML languages, translatable scalar metadata, and translated taxonomy terms.
- Proposal validation, idempotency keys, optimistic concurrency hashes, structure warnings or enforcement, and WPML job conflict detection.
- WordPress capability-based authorization with optional global, role, and user restrictions.
- Application Password attribution and before/after snapshots for every mutating MCP operation.
- WordPress revisions and audited restoration of content, metadata, taxonomies, status, and WPML Duplicate state.
- Reproducible DDEV fixtures, STDIO and HTTP integration verification, and installable ZIP packaging.

[1.1.4]: https://github.com/nczz/wpml-content-mcp/releases/tag/v1.1.4
[1.1.3]: https://github.com/nczz/wpml-content-mcp/releases/tag/v1.1.3
[1.1.2]: https://github.com/nczz/wpml-content-mcp/releases/tag/v1.1.2
[1.1.1]: https://github.com/nczz/wpml-content-mcp/releases/tag/v1.1.1
[1.1.0]: https://github.com/nczz/wpml-content-mcp/releases/tag/v1.1.0
[1.0.1]: https://github.com/nczz/wpml-content-mcp/releases/tag/v1.0.1
[1.0.0]: https://github.com/nczz/wpml-content-mcp/releases/tag/v1.0.0
