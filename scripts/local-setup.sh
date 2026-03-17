#!/usr/bin/env zsh
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT_DIR"

if [[ ! -f .env ]]; then
  cp .env.example .env
fi

docker compose up -d db wordpress

echo "Waiting for WordPress container..."
until docker compose exec -T wordpress sh -lc 'test -f /var/www/html/wp-config.php'; do
  sleep 2
done

echo "Installing WordPress if needed..."
if ! docker compose run --rm wpcli core is-installed --allow-root >/dev/null 2>&1; then
  docker compose run --rm wpcli core install \
    --url="${WP_SITE_URL:-http://localhost:8080}" \
    --title="${WP_SITE_TITLE:-時間指定テーマ切り替え検証環境}" \
    --admin_user="${WP_ADMIN_USER:-admin}" \
    --admin_password="${WP_ADMIN_PASSWORD:-admin12345}" \
    --admin_email="${WP_ADMIN_EMAIL:-admin@example.com}" \
    --skip-email \
    --allow-root
fi

echo "Activating plugin..."
docker compose run --rm wpcli plugin activate time-based-theme-switcher --allow-root >/dev/null 2>&1 || true

echo "Done."
echo "Site URL: ${WP_SITE_URL:-http://localhost:8080}"
echo "Admin User: ${WP_ADMIN_USER:-admin}"
echo "Admin Password: ${WP_ADMIN_PASSWORD:-admin12345}"
echo "Plugin Settings: ${WP_SITE_URL:-http://localhost:8080}/wp-admin/options-general.php?page=tbts-settings"
