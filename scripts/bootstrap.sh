#!/usr/bin/env bash
set -euo pipefail

PROJECT_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$PROJECT_ROOT"

ddev start

WP=(ddev wp --path=web/library)
SITE_URL="https://wpml-content-mcp.ddev.site"
WP_VERSION="${WP_VERSION:-latest}"
WP_ADMIN_PASSWORD="${WP_ADMIN_PASSWORD:-$(openssl rand -hex 24)}"

mkdir -p web/library
if [[ ! -f web/library/wp-load.php ]]; then
  "${WP[@]}" core download --version="$WP_VERSION"
fi

if ! "${WP[@]}" config path >/dev/null 2>&1; then
  "${WP[@]}" config create --dbname=db --dbuser=db --dbpass=db --dbhost=db --dbprefix=wp_ --skip-check
fi

"${WP[@]}" config set WP_ENVIRONMENT_TYPE local
"${WP[@]}" config set WP_DEBUG false --raw
"${WP[@]}" config set WP_DEBUG_LOG true --raw
"${WP[@]}" config set WP_DEBUG_DISPLAY false --raw
"${WP[@]}" config set WP_HOME "$SITE_URL"
"${WP[@]}" config set WP_SITEURL "$SITE_URL"

if ! "${WP[@]}" core is-installed >/dev/null 2>&1; then
  "${WP[@]}" core install \
    --url="$SITE_URL" \
    --title='WPML Content MCP Development' \
    --admin_user="${WP_ADMIN_USER:-admin}" \
    --admin_password="$WP_ADMIN_PASSWORD" \
    --admin_email="${WP_ADMIN_EMAIL:-admin@example.test}" \
    --skip-email
fi
mkdir -p web/library/wp-content/themes
if [[ ! -f web/library/wp-content/themes/twentytwentyfive/style.css ]]; then
  "${WP[@]}" theme install twentytwentyfive --force >/dev/null
fi
"${WP[@]}" theme activate twentytwentyfive >/dev/null
"${WP[@]}" rewrite structure '/%postname%/' --hard >/dev/null


./scripts/install-dependencies.sh

"${WP[@]}" plugin activate mcp-adapter sitepress-multilingual-cms wpml-content-mcp
"${WP[@]}" config set WP_DEBUG true --raw
"${WP[@]}" eval-file scripts/seed-fixtures.php --user="${WP_ADMIN_USER:-admin}"
"${WP[@]}" rewrite flush --hard

printf '\nRuntime matrix:\n'
ddev exec php -r 'echo "PHP=" . PHP_VERSION . PHP_EOL;'
ddev mysql -Nse 'SELECT CONCAT("MySQL=", VERSION());'
"${WP[@]}" core version
"${WP[@]}" plugin list --name=mcp-adapter,sitepress-multilingual-cms,wpml-content-mcp --fields=name,status,version --format=table
printf '\nLocal site: %s\n' "$SITE_URL"
