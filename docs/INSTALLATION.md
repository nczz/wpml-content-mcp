# Installation and usage

This guide covers a production WordPress installation and connection from an MCP-compatible agent. For local development, use the [development setup](../CONTRIBUTING.md#development-setup) instead.

## 1. Prerequisites

Confirm all of the following before changing the site:

- WordPress 6.9 or newer.
- PHP 8.2 or newer.
- HTTPS on the public MCP endpoint. Do not send an Application Password over plain HTTP.
- A separately licensed copy of WPML Multilingual CMS, installed and activated.
- Permission for WordPress to install plugins. WPML Content MCP installs its checksum-pinned MCP Adapter automatically.
- A dedicated WordPress user for the agent. Its role and capabilities define the maximum content the agent can read, edit, publish, or restore.
- WordPress Application Passwords enabled by the host and any security plugins.

WPML is proprietary and is not included in this project or its release archive.

## 2. Install the plugin

### WordPress administration

1. Download the latest `wpml-content-mcp-<version>.zip` and matching `.sha256` file from [GitHub Releases](https://github.com/nczz/wpml-content-mcp/releases/latest).
2. Verify the ZIP against the published SHA-256 before uploading it.
3. In WordPress, open **Plugins > Add New Plugin > Upload Plugin**, upload the ZIP, and select **Install Now**.
4. Activate **WPML Content MCP**.
5. Open **Settings > WPML Content MCP**. Confirm that WPML is active and MCP Adapter reports **Managed automatically and ready**.

Activation installs or upgrades the bundled, checksum-verified MCP Adapter when needed. If WordPress cannot write to the plugins directory, activation fails rather than leaving a partial runtime.

### WP-CLI

Run these commands from the WordPress installation directory after obtaining and verifying the release ZIP:

```bash
wp core version
wp eval 'echo PHP_VERSION, PHP_EOL;'
wp plugin is-active sitepress-multilingual-cms
wp plugin install /absolute/path/to/wpml-content-mcp-<version>.zip --activate
wp plugin status wpml-content-mcp
wp plugin status mcp-adapter
```

Do not download WPML from an unofficial source. If WPML is not installed, stop and obtain its licensed ZIP from the site owner.

## 3. Configure WordPress and WPML

1. In WPML settings, configure the required post types and taxonomies as translatable.
2. Mark only intended scalar custom fields as **Translate**. Serialized or nested fields, repeaters, flexible-content layouts, files, URLs, images, IDs, controls, and non-text ACF fields are not translated generically.
3. Create or select a dedicated WordPress user with the least-privileged editorial role that can access the intended content.
4. Open **Settings > WPML Content MCP**:
   - leave **Enable MCP read access** checked; it is enabled by default and is required for search and get;
   - leave the optional operation, post-type, role, and user restrictions empty unless site policy explicitly requires tighter access than the user's normal WordPress capabilities;
   - remember that **Additional globally disabled operations** is a deny list: checked means denied, while unchecked delegates authorization to WordPress;
   - choose warn or strict structure handling;
   - optionally reject missing translated taxonomy mappings;
   - add protected post-meta keys that must never be exposed.
5. Edit the dedicated user's profile only when site policy requires user-specific denied operations or post types.
6. While signed in as that user, open **Users > Profile > Application Passwords**, create a clearly named password such as `wpml-content-mcp-laptop`, and copy it once.

Application Passwords inherit the user's capabilities. They are not WordPress login passwords. Revoke the Application Password immediately if it is exposed or no longer needed.

## 4. Endpoint and authentication

Server name: `wpml-content`

Streamable HTTP endpoint:

```text
https://YOUR-WORDPRESS-HOST/wp-json/wpml-content-mcp/v1/mcp
```

Authentication is HTTP Basic authentication:

- username: the dedicated WordPress username;
- password: that user's Application Password.

For clients that accept an `Authorization` header, construct it without printing the password or committing it to a file:

```bash
read -rp 'WordPress username: ' WPML_USER
read -rsp 'WordPress Application Password: ' WPML_APP_PASSWORD; printf '\n'
export WPML_CONTENT_MCP_AUTH="Basic $(printf '%s:%s' "$WPML_USER" "$WPML_APP_PASSWORD" | base64 | tr -d '\r\n')"
unset WPML_APP_PASSWORD
export WPML_CONTENT_MCP_URL='https://YOUR-WORDPRESS-HOST/wp-json/wpml-content-mcp/v1/mcp'
```

The client process must inherit these environment variables. For a desktop application, use its supported OS secret store or dynamic header helper instead of saving the Application Password in a repository or a plaintext project configuration.

### Claude Code

Use user scope so credentials are not added to the project:

```bash
claude mcp add-json wpml-content \
  '{"type":"http","url":"${WPML_CONTENT_MCP_URL}","headers":{"Authorization":"${WPML_CONTENT_MCP_AUTH}"}}' \
  --scope user
claude mcp get wpml-content
claude mcp list
```

Then open Claude Code and inspect `/mcp`. Official reference: [Claude Code MCP](https://code.claude.com/docs/en/mcp).

### Codex CLI, IDE, or ChatGPT desktop app

Add this user-level entry to `~/.codex/config.toml`:

```toml
[mcp_servers.wpml-content]
url = "https://YOUR-WORDPRESS-HOST/wp-json/wpml-content-mcp/v1/mcp"
env_http_headers = { Authorization = "WPML_CONTENT_MCP_AUTH" }
```

Launch Codex from the shell that exports `WPML_CONTENT_MCP_AUTH`, then inspect the MCP server list. The Codex CLI, IDE extension, and ChatGPT desktop app share this configuration on the same host. Official reference: [Codex MCP](https://developers.openai.com/codex/mcp).

Client configuration formats change. If a command rejects these examples, use the installed client's `mcp --help` and its current official documentation; preserve Streamable HTTP, the endpoint, and Basic `Authorization` semantics.

## 5. Safe acceptance check

Start with read-only discovery. Ask the connected agent:

> Use `wpml-content` to list available post types and WPML languages. Do not create proposals or modify content. Report the authenticated user's visible scope.

Confirm the server exposes 12 tools and no delete or trash operation. Then use a disposable draft to exercise the complete recovery path:

1. Search and read the draft.
2. Prepare an edit or translation package.
3. Create and validate a proposal.
4. Review the diff and warnings before applying it.
5. Apply the proposal to the disposable draft and verify the expected status.
6. Inspect the record under **Tools > MCP Audit**.
7. Restore the audit record's before snapshot and verify the draft.
8. If publishing is part of the accepted workflow, test it only on disposable content with a user that already has the normal WordPress publish capability.

Never use production content for the first mutation test.

## 6. Normal agent workflow

The intended sequence is:

```text
discover → search/get → prepare → create proposal → validate → human review → apply → optional publish
```

Useful requests include:

- `List the post types and languages available through wpml-content. Do not modify anything.`
- `Find draft pages matching "Pricing", prepare a French translation package, and stop before creating a proposal.`
- `Create and validate a proposal from this approved translation. Show structural and taxonomy warnings; do not apply it.`
- `Apply proposal <id>, leave it as a draft, and return its audit ID.`
- `Inspect audit <id> and restore its before snapshot after showing what will be restored.`

Proposal hashes reject stale writes, and idempotency keys prevent duplicate proposal creation. New translations remain drafts. Publishing is a separate operation requiring normal WordPress publish capability.

## 7. Troubleshooting

| Symptom | Check |
|---|---|
| `401` or authentication failure | HTTPS URL, exact WordPress username, current Application Password, and whether Application Passwords are blocked by the host or a security plugin |
| `403` or a missing post type/operation | WordPress role capabilities, **Settings > WPML Content MCP**, and restrictions on the user's profile |
| Authentication succeeds but search is empty and get is restricted | Confirm **Enable MCP read access** is checked. In deny lists, checked operations are blocked; also inspect role and user restrictions |
| Translation tools reject a post type | The post type must be configured as translatable in WPML |
| Custom field is missing | It must be a supported scalar text field configured as **Translate** in WPML and not listed as protected |
| MCP Adapter is not ready | Check filesystem write permissions, then revisit **Settings > WPML Content MCP** to trigger administrator repair |
| Client cannot connect but direct HTTPS works | Confirm Streamable HTTP support, inherited header environment variables, proxy rules, and the client's MCP status output |
| Proposal becomes stale | Prepare a new package from current content; do not bypass the hash check |

## 8. Update and rollback

Before updating, retain the current plugin ZIP and a normal WordPress database backup. Install the new release ZIP through WordPress or `wp plugin install <zip> --force` and re-run read-only discovery plus the disposable-draft recovery check.

### Upgrading from 1.1.0, 1.1.1, 1.1.2, or 1.1.3

Version 1.1.4 preserves existing policy settings. For upgrades from 1.1.0 through 1.1.2, it also retains the idempotent migration of the legacy `disabled_operations` Read value to an explicit `read_enabled` setting. The migration does not broaden or narrow effective permissions:

- a site where Read was available remains readable;
- a site where Read was intentionally disabled remains disabled;
- edit, translate, publish, restore, post-type, role, user, and protected-meta restrictions remain unchanged.

The migration runs on activation and on normal loading of an already-active updated plugin. If WordPress cannot persist the normalized option, runtime compatibility still applies the legacy value and retries on the next request. **Settings > WPML Content MCP** displays an error until persistence succeeds.

When Read is disabled, the plugin retains a legacy deny shadow alongside the explicit setting. An emergency rollback to 1.1.1 therefore keeps Read disabled instead of broadening access. After updating or rolling back, confirm dependency readiness and the Read toggle, then run authenticated search and get against a known readable draft before testing mutations.

Rollback order:

1. Revoke the dedicated Application Password.
2. Disable or remove the client MCP entry.
3. Deactivate WPML Content MCP.
4. Restore the previous plugin release only when required.

Deactivation preserves proposals, audit records, snapshots, and WordPress revisions. Review retention requirements before deleting data manually.
