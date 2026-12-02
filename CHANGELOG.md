# Changelog

All notable changes to this project are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and releases use [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- Complete WordPress gettext internationalization for admin UI, MCP metadata, validation messages, and plugin errors.
- A committed POT catalog plus reproducible extraction and freshness verification.

## [1.0.0] - 2026-12-02

### Added

- Twelve MCP tools for content discovery, editing, WPML translation, publishing, audit inspection, and restoration.
- Generic discovery of WordPress post types, WPML languages, translatable scalar metadata, and translated taxonomy terms.
- Proposal validation, idempotency keys, optimistic concurrency hashes, structure warnings or enforcement, and WPML job conflict detection.
- WordPress capability-based authorization with optional global, role, and user restrictions.
- Application Password attribution and before/after snapshots for every mutating MCP operation.
- WordPress revisions and audited restoration of content, metadata, taxonomies, status, and WPML Duplicate state.
- Reproducible DDEV fixtures, STDIO and HTTP integration verification, and installable ZIP packaging.

[1.0.0]: https://github.com/nczz/wpml-content-mcp/releases/tag/v1.0.0
