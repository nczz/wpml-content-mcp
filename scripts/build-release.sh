#!/usr/bin/env bash
set -euo pipefail

PROJECT_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$PROJECT_ROOT"

VERSION="$(awk -F': ' '/^ \* Version:/{print $2; exit}' web/library/wp-content/plugins/wpml-content-mcp/wpml-content-mcp.php)"
if [[ ! "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
  echo "Invalid plugin version: $VERSION" >&2
  exit 1
fi

mkdir -p dist
archive="dist/wpml-content-mcp-$VERSION.zip"
rm -f "$archive" "${archive}.sha256"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
mkdir -p "$work/wpml-content-mcp"
rsync -a --delete --exclude='.DS_Store' web/library/wp-content/plugins/wpml-content-mcp/ "$work/wpml-content-mcp/"
cp LICENSE "$work/wpml-content-mcp/LICENSE"
(
  cd "$work"
  zip -qr "$PROJECT_ROOT/$archive" wpml-content-mcp
)
( cd "$(dirname "$archive")" && shasum -a 256 "$(basename "$archive")" ) | tee "${archive}.sha256"
unzip -tq "$archive" >/dev/null
printf 'Built %s\n' "$archive"
