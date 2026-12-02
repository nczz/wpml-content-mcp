# Contributing

Contributions are welcome through GitHub issues and pull requests.

## Development setup

Requirements:

- DDEV and Docker
- `curl`, `jq`, `zip`, and `openssl`
- A locally downloaded, properly licensed WPML Multilingual CMS ZIP

```bash
export WPML_ZIP=/absolute/path/to/sitepress-multilingual-cms.zip
./scripts/bootstrap.sh
./scripts/verify.sh
```

WPML is proprietary and must never be committed, attached to an issue, or included in a pull request.

## Change requirements

- Keep the plugin independent of individual sites, domains, post type names, field names, language sets, and deployment paths.
- Use WordPress and WPML public APIs where available.
- Preserve normal WordPress capability checks and the invariant that MCP exposes no delete or trash operation.
- Include deterministic integration coverage for behavior changes.
- Do not weaken audit snapshots, optimistic concurrency, translation locks, or restore behavior.
- Do not commit credentials, Application Passwords, customer data, licensed dependencies, generated WordPress files, or DDEV runtime state.

## Pull requests

Before opening a pull request:

1. Run `./scripts/verify.sh`.
2. Confirm the release archive contains only `wpml-content-mcp/` plugin files.
3. Update `CHANGELOG.md` for user-visible changes.
4. Explain compatibility or migration effects in the pull request description.

By contributing, you agree that your contribution is licensed under GPL-2.0-or-later.
