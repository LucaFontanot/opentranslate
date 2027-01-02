#!/usr/bin/env bash
# Starts the test site and installs WordPress on first run.
set -euo pipefail
cd "$(dirname "$0")/.."
compose="docker compose -f docker-compose.test.yml"
$compose up -d
# Large plugins do not fit in the default 128 MB of WP-CLI.
$compose exec -T -u root cli sh -c 'echo memory_limit=512M > /usr/local/etc/php/conf.d/memory.ini'
wp() { $compose exec -T cli wp "$@"; }
until $compose exec -T cli test -f wp-config.php; do sleep 1; done
if ! wp core is-installed 2>/dev/null; then
	wp core install --url="http://localhost:${LIBERONDA_TRANSLATE_PORT:-8130}" --title="Test site" --admin_user=admin --admin_password=admin --admin_email=admin@example.test --skip-email
	wp rewrite structure '/%postname%/'
fi
wp plugin activate liberonda-translate
