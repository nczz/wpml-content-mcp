# Agent-assisted installation instruction

Give the instruction below to Claude Code, Codex, or another operations-capable coding agent. Replace the bracketed values you already know. Leave unknown values blank; the agent must discover non-secret facts and ask only for unavailable licensed files, access, secrets, or policy decisions.

This instruction is designed for a production site. It permits installation and configuration, but forbids content mutation during setup.

```text
Install and configure WPML Content MCP for my WordPress site, then connect this agent client to it.

Inputs
- WordPress base URL: [https://example.com]
- WordPress access method: [SSH + WP-CLI / WordPress Admin]
- SSH host and WordPress path, if applicable: [host and /path/to/wordpress]
- Dedicated MCP username or desired new username: [username]
- Dedicated user's email and role: [email, editor or another least-privileged role]
- Additional MCP post-type restriction: [none by default / explicit allowlist]
- Additional MCP operation denies: [none by default / explicit deny list]
- Structure mode: [warn / strict]
- Strict translated-taxonomy mapping: [yes/no]
- Protected meta keys: [list or none]
- Client and scope: [Claude Code user scope / Codex user scope / other]
- Licensed WPML ZIP location, only if WPML is not already active: [path]

Rules
1. Read https://github.com/nczz/wpml-content-mcp/blob/main/docs/INSTALLATION.md before acting. Use the latest stable GitHub release and its published SHA-256. Do not build a production ZIP from the repository unless I explicitly request a development build.
2. Inspect the site and installed client first. Confirm WordPress >= 6.9, PHP >= 8.2, HTTPS, WPML Multilingual CMS active, Application Password support, filesystem/plugin-install ability, and the installed client's current MCP configuration syntax. Do not change unrelated plugins, themes, users, roles, content, WPML language settings, or global security controls.
3. WPML is licensed and is never downloaded from an unofficial source. If it is missing, request the licensed ZIP path or stop at that dependency.
4. Before any change, state the exact target site, plugin version, dedicated user, proposed role, any explicit MCP post-type or operation restrictions, and files/settings to be changed. If an input is blank, leave optional MCP restrictions empty and ask me only when it is a real policy choice or unavailable access.
5. Download the latest release ZIP and checksum from GitHub Releases, verify SHA-256, then install and activate WPML Content MCP. Its bundled checksum-pinned MCP Adapter must be installed and activated automatically. Do not separately download MCP Adapter. Stop on checksum mismatch.
6. Confirm Settings > WPML Content MCP reports WPML active and MCP Adapter "Managed automatically and ready". Keep "Enable MCP read access" checked unless Inputs explicitly require a read shutdown. Leave all optional operation, role, user, and post-type restriction controls empty by default; add only restrictions explicitly stated in Inputs. Never infer a restriction from an omitted input. WordPress roles and capabilities remain the primary authorization authority.
   When upgrading from 1.1.0, 1.1.1, 1.1.2, or 1.1.3, record the effective pre-upgrade Read and deny settings, install the update, and verify those effective permissions are unchanged after migration before altering policy. If rollback is required, verify the same effective permissions again before restoring the Application Password.
7. Use a dedicated WordPress account. Never reuse an administrator account for MCP. Do not broaden a role globally to make setup pass; report missing capabilities instead. Create a named Application Password for this client only.
8. Treat the WordPress login password, Application Password, and derived Basic Authorization value as secrets: never print them, paste them into chat, include them in command arguments visible to other users, commit them, or store them in project files. Disable shell tracing. Prefer the client's environment-header mapping, dynamic header helper, or OS secret store. If human entry is required, pause with the exact UI field or local command and continue after I confirm completion.
9. Configure Streamable HTTP endpoint https://HOST/wp-json/wpml-content-mcp/v1/mcp with HTTP Basic authentication: dedicated WordPress username plus Application Password. Use user scope, not repository scope. For Claude Code, prefer an http entry whose Authorization header references a non-provider environment variable. For Codex, prefer env_http_headers in ~/.codex/config.toml. Preserve all unrelated client configuration.
10. Verify without mutating content:
   - TLS and endpoint reachability;
   - authenticated MCP initialize;
   - tools/list returns exactly 12 wpml-content tools;
   - no tool name contains delete or trash;
   - list post types and languages through the connected client;
   - search for a known readable item and get it by ID; successful authentication or tools/list alone is insufficient;
   - the access visible to the dedicated user matches the requested scope.
11. Do not create, apply, publish, restore, delete, or trash content during installation. Do not use production content as a test fixture. After read-only verification, provide a separate disposable-draft acceptance plan covering prepare, proposal, validate, apply, audit, and restore; wait for explicit approval before running it.
12. If a step fails, diagnose the root cause from site/client output. Do not disable TLS checks, WordPress authorization, audit fail-closed behavior, proposal hashes, client approvals, or security plugins as a workaround.
13. Finish with an evidence-based report containing:
   - installed WPML Content MCP and MCP Adapter versions;
   - checksum verification result;
   - endpoint host and client scope, with no credentials;
   - dedicated username, WordPress role, effective WordPress scope, and any explicit MCP restrictions;
   - the 12 discovered tool names;
   - read-only discovery result;
   - every file or WordPress setting changed;
   - remaining manual steps and rollback commands.

Rollback if requested: revoke this client's Application Password first, remove/disable the user-scoped MCP client entry, then deactivate WPML Content MCP. Do not delete audit/proposal data or WordPress revisions without separate approval.
```

## Why the instruction has checkpoints

The plugin can edit, translate, publish, and restore content under the authenticated user's normal WordPress capabilities. The installation agent therefore needs authority to install software, but it should not silently acquire content-mutation authority or prove the connection against production content. The read-only setup check and separate disposable-draft acceptance check preserve that boundary.
