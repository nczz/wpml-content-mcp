#!/usr/bin/env bash
set -euo pipefail

PROJECT_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$PROJECT_ROOT"
PLUGIN_DIR="web/library/wp-content/plugins/wpml-content-mcp"
POT_FILE="${POT_FILE:-$PLUGIN_DIR/languages/wpml-content-mcp.pot}"

mkdir -p "$(dirname "$POT_FILE")"
ddev wp i18n make-pot "$PLUGIN_DIR" "$POT_FILE" \
  --domain=wpml-content-mcp \
  --exclude=languages \
  --headers='{"Report-Msgid-Bugs-To":"https://github.com/nczz/wpml-content-mcp/issues"}'

printf 'Updated %s\n' "$POT_FILE"
