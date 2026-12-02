#!/usr/bin/env bash
set -euo pipefail

PROJECT_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$PROJECT_ROOT"

bash -n scripts/bootstrap.sh scripts/install-dependencies.sh scripts/build-release.sh scripts/update-pot.sh scripts/verify.sh
mapfile -t php_files < <(
  printf '%s\n' scripts/seed-fixtures.php tests/dependencies.php tests/i18n.php tests/integration.php tests/policy.php tests/security.php web/library/wp-content/mu-plugins/wpml-content-mcp-test-fixtures.php
  find web/library/wp-content/plugins/wpml-content-mcp -type f -name '*.php' -print
)
for file in "${php_files[@]}"; do
  ddev exec php -l "$file" >/dev/null
done

mkdir -p web/library/wp-content/plugins/wpml-content-mcp/languages
generated_pot="$(mktemp web/library/wp-content/plugins/wpml-content-mcp/languages/.generated.XXXXXX.pot)"
POT_FILE="$generated_pot" ./scripts/update-pot.sh >/dev/null
if ! diff -u <(grep -v '^"POT-Creation-Date:' web/library/wp-content/plugins/wpml-content-mcp/languages/wpml-content-mcp.pot) <(grep -v '^"POT-Creation-Date:' "$generated_pot"); then
  rm -f "$generated_pot"
  echo 'Translation template is stale. Run ./scripts/update-pot.sh.' >&2
  exit 1
fi
rm -f "$generated_pot"

./scripts/build-release.sh >/dev/null
version="$(awk -F': ' '/^ \* Version:/{print $2; exit}' web/library/wp-content/plugins/wpml-content-mcp/wpml-content-mcp.php)"
archive="dist/wpml-content-mcp-$version.zip"
archive_listing="$(mktemp)"
unzip -Z1 "$archive" > "$archive_listing"
grep -q '^wpml-content-mcp/wpml-content-mcp.php$' "$archive_listing"
grep -q '^wpml-content-mcp/languages/wpml-content-mcp.pot$' "$archive_listing"
dependency_package="$(jq -er '.mcp_adapter.package' web/library/wp-content/plugins/wpml-content-mcp/dependencies.json)"
dependency_sha256="$(jq -er '.mcp_adapter.sha256' web/library/wp-content/plugins/wpml-content-mcp/dependencies.json)"
grep -q "^wpml-content-mcp/$dependency_package$" "$archive_listing"
test "$(unzip -p "$archive" "wpml-content-mcp/$dependency_package" | shasum -a 256 | awk '{print $1}')" = "$dependency_sha256"
if grep -Eq '(^|/)(tests|scripts|\.git)(/|$)' "$archive_listing"; then
  rm -f "$archive_listing"
  echo 'Release archive contains development-only files.' >&2
  exit 1
fi
rm -f "$archive_listing"

WP=(ddev wp --path=web/library)
"${WP[@]}" plugin deactivate wpml-content-mcp mcp-adapter >/dev/null 2>&1 || true
adapter_count="$("${WP[@]}" eval 'echo file_exists( WP_PLUGIN_DIR . "/mcp-adapter/mcp-adapter.php" ) ? "1" : "0";')"
if [[ "$adapter_count" -gt 0 ]]; then
  "${WP[@]}" plugin delete mcp-adapter >/dev/null
fi
adapter_count="$("${WP[@]}" eval 'echo file_exists( WP_PLUGIN_DIR . "/mcp-adapter/mcp-adapter.php" ) ? "1" : "0";')"
if [[ "$adapter_count" -ne 0 ]]; then
  echo 'Standalone MCP Adapter remained installed before the clean-install test.' >&2
  exit 1
fi
"${WP[@]}" plugin install "$archive" --force --activate >/dev/null
"${WP[@]}" eval-file tests/dependencies.php --user=admin
"${WP[@]}" eval-file scripts/seed-fixtures.php --user=admin >/dev/null
"${WP[@]}" eval-file tests/i18n.php --user=admin
"${WP[@]}" eval-file tests/integration.php --user=admin
"${WP[@]}" eval-file tests/policy.php --user=mcp-editor
"${WP[@]}" eval-file tests/security.php --user=admin

initialize='{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"verify","version":"1.0"}}}'
initialized='{"jsonrpc":"2.0","method":"notifications/initialized","params":{}}'
tools_list='{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{}}'
stdio_response="$(
  printf '%s\n%s\n%s\n' "$initialize" "$initialized" "$tools_list" |
    "${WP[@]}" mcp-adapter serve --user=admin --server=wpml-content
)"
tools_response="$(printf '%s\n' "$stdio_response" | jq -cs 'map(select(.id == 2))[0]')"
printf '%s' "$tools_response" | jq -e '.result.tools | length == 12' >/dev/null
printf '%s' "$tools_response" | jq -e '.result.tools | map(.name) | index("wpml-content-restore-audit") != null' >/dev/null
printf '%s' "$tools_response" | jq -e '.result.tools | map(.name) | all(.[]; ((contains("delete") or contains("trash")) | not))' >/dev/null
printf '%s' "$tools_response" | jq -e '.result.tools[] | select(.name == "wpml-content-create-proposal") | .inputSchema.properties.segments | .maxProperties == 2000 and .additionalProperties.maxLength == 500000' >/dev/null

"${WP[@]}" user application-password delete mcp-editor --all >/dev/null 2>&1 || true
password="$("${WP[@]}" user application-password create mcp-editor verify-http --porcelain)"
headers="$(mktemp)"
cleanup() {
  "${WP[@]}" user application-password delete mcp-editor --all >/dev/null 2>&1 || true
  rm -f "$headers"
}
trap cleanup EXIT

url='https://wpml-content-mcp.ddev.site/wp-json/wpml-content-mcp/v1/mcp'
http_response="$(
  curl -ksS --fail-with-body -D "$headers" -u "mcp-editor:$password" \
    -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
    --data "$initialize" "$url"
)"
session="$(grep -i '^mcp-session-id:' "$headers" | tail -1 | tr -d '\r' | awk '{print $2}')"
test -n "$session"
printf '%s' "$http_response" | jq -e '.result.protocolVersion == "2025-11-25"' >/dev/null

http_headers=(
  -H 'Content-Type: application/json'
  -H 'Accept: application/json, text/event-stream'
  -H "Mcp-Session-Id: $session"
  -H 'MCP-Protocol-Version: 2025-11-25'
)
curl -ksS --fail-with-body -u "mcp-editor:$password" "${http_headers[@]}" --data "$initialized" "$url" >/dev/null
http_response="$(
  curl -ksS --fail-with-body -u "mcp-editor:$password" "${http_headers[@]}" --data "$tools_list" "$url"
)"
printf '%s' "$http_response" | jq -e '.result.tools | length == 12' >/dev/null

search_call='{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"wpml-content-search","arguments":{"post_type":"mcp_test_item","search":"Fixture","limit":20}}}'
http_response="$(
  curl -ksS --fail-with-body -u "mcp-editor:$password" "${http_headers[@]}" --data "$search_call" "$url"
)"
printf '%s' "$http_response" | jq -e '.result.isError == false and (.result.structuredContent.items | length >= 1)' >/dev/null

http_audit_count="$(ddev mysql -Nse "SELECT COUNT(*) FROM wp_wpml_content_mcp_audit WHERE transport='http' AND application_password_uuid IS NOT NULL AND application_name='verify-http';")"
test "$http_audit_count" -ge 1

echo 'PASS: release installs cleanly; STDIO and authenticated HTTP expose 12 audited non-delete tools.'
