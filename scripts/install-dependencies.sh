#!/usr/bin/env bash
set -euo pipefail

PROJECT_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
WP_ROOT="$PROJECT_ROOT/web/library"
DOWNLOAD_DIR="$PROJECT_ROOT/.ddev/.downloads"
MCP_VERSION="${MCP_ADAPTER_VERSION:-0.7.2}"
MCP_SHA256="${MCP_ADAPTER_SHA256:-baab734f26bd347a87947d141bb0728a8594ab7f17af03d2ae2e95e31d828b5b}"

mkdir -p "$WP_ROOT/wp-content/plugins" "$DOWNLOAD_DIR"

archive="$DOWNLOAD_DIR/mcp-adapter-$MCP_VERSION.zip"
if [[ ! -f "$archive" ]]; then
  curl -fsSL "https://github.com/WordPress/mcp-adapter/releases/download/v$MCP_VERSION/mcp-adapter.zip" -o "$archive"
fi
printf '%s  %s\n' "$MCP_SHA256" "$archive" | shasum -a 256 -c -
rm -rf "$WP_ROOT/wp-content/plugins/mcp-adapter"
unzip -q "$archive" -d "$WP_ROOT/wp-content/plugins"

if [[ ! -f "$WP_ROOT/wp-content/plugins/sitepress-multilingual-cms/sitepress.php" ]]; then
  if [[ -z "${WPML_ZIP:-}" || ! -f "${WPML_ZIP:-}" ]]; then
    echo 'WPML is a licensed dependency. Set WPML_ZIP to a local sitepress-multilingual-cms ZIP.' >&2
    exit 1
  fi
  ddev wp --path=web/library plugin install "$WPML_ZIP" --force >/dev/null
fi

echo "Installed MCP Adapter $MCP_VERSION and found the user-supplied WPML dependency."
