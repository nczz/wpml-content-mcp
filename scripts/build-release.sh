#!/usr/bin/env bash
set -euo pipefail

PROJECT_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$PROJECT_ROOT"

VERSION="$(awk -F': ' '/^ \* Version:/{print $2; exit}' web/library/wp-content/plugins/wpml-content-mcp/wpml-content-mcp.php)"
if [[ ! "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
  echo "Invalid plugin version: $VERSION" >&2
  exit 1
fi

manifest="web/library/wp-content/plugins/wpml-content-mcp/dependencies.json"
mcp_version="$(jq -er '.mcp_adapter.version' "$manifest")"
mcp_url="$(jq -er '.mcp_adapter.url' "$manifest")"
mcp_sha256="$(jq -er '.mcp_adapter.sha256' "$manifest")"
mcp_package="$(jq -er '.mcp_adapter.package' "$manifest")"
download_dir="$PROJECT_ROOT/.ddev/.downloads"
mcp_archive="$download_dir/mcp-adapter-$mcp_version.zip"
mkdir -p "$download_dir"
if [[ ! -f "$mcp_archive" ]]; then
  curl -fsSL "$mcp_url" -o "$mcp_archive"
fi
printf '%s  %s\n' "$mcp_sha256" "$mcp_archive" | shasum -a 256 -c - >/dev/null

mkdir -p dist
archive="dist/wpml-content-mcp-$VERSION.zip"
rm -f "$archive" "${archive}.sha256"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
mkdir -p "$work/wpml-content-mcp"
rsync -a --delete --exclude='.DS_Store' --exclude='dependencies/' --exclude='LICENSE' web/library/wp-content/plugins/wpml-content-mcp/ "$work/wpml-content-mcp/"
cp LICENSE "$work/wpml-content-mcp/LICENSE"
mkdir -p "$work/wpml-content-mcp/$(dirname "$mcp_package")"
cp "$mcp_archive" "$work/wpml-content-mcp/$mcp_package"
(
  cd "$work"
  zip -qr "$PROJECT_ROOT/$archive" wpml-content-mcp
)
( cd "$(dirname "$archive")" && shasum -a 256 "$(basename "$archive")" ) | tee "${archive}.sha256"
unzip -tq "$archive" >/dev/null
printf 'Built %s\n' "$archive"
