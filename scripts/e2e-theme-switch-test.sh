#!/usr/bin/env zsh
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT_DIR"

TARGET_THEME="${1:-twentytwentyfour}"
SCHEDULE_AFTER_SECONDS="${SCHEDULE_AFTER_SECONDS:-120}"

run_wp() {
  docker compose run --rm wpcli "$@" --allow-root
}

echo "Ensuring local environment is ready..."
./scripts/local-setup.sh >/dev/null

CURRENT_THEME="$(run_wp theme list --status=active --field=name | tr -d '\r')"

echo "Current active theme: ${CURRENT_THEME}"

echo "Ensuring target theme is installed: ${TARGET_THEME}"
if ! run_wp theme is-installed "${TARGET_THEME}" >/dev/null 2>&1; then
  run_wp theme install "${TARGET_THEME}" >/dev/null
fi

if [[ "${CURRENT_THEME}" == "${TARGET_THEME}" ]]; then
  if [[ "${TARGET_THEME}" == "twentytwentyfour" ]]; then
    TARGET_THEME="twentytwentythree"
  else
    TARGET_THEME="twentytwentyfour"
  fi

  echo "Target theme was active. Switching test target to: ${TARGET_THEME}"

  if ! run_wp theme is-installed "${TARGET_THEME}" >/dev/null 2>&1; then
    run_wp theme install "${TARGET_THEME}" >/dev/null
  fi
fi

SCHEDULE_TS="$(( $(date +%s) + SCHEDULE_AFTER_SECONDS ))"

echo "Registering schedule option and cron event..."
run_wp eval "update_option('tbts_schedule', array('timestamp' => ${SCHEDULE_TS}, 'theme' => '${TARGET_THEME}'), false); wp_clear_scheduled_hook('tbts_execute_theme_switch'); wp_schedule_single_event(${SCHEDULE_TS}, 'tbts_execute_theme_switch'); echo 'scheduled';" >/dev/null

echo "Scheduled theme switch to ${TARGET_THEME} at unix time ${SCHEDULE_TS}."
echo "Running scheduled hook immediately for E2E verification..."
run_wp cron event run tbts_execute_theme_switch >/dev/null

NEW_THEME="$(run_wp theme list --status=active --field=name | tr -d '\r')"

if [[ "${NEW_THEME}" == "${TARGET_THEME}" ]]; then
  echo "E2E PASS: theme switched to ${NEW_THEME}"
else
  echo "E2E FAIL: expected ${TARGET_THEME}, got ${NEW_THEME}" >&2
  exit 1
fi

echo "Admin notice option:"
run_wp option get tbts_admin_notice --format=json || true

echo "Check admin page: ${WP_SITE_URL:-http://localhost:8080}/wp-admin/options-general.php?page=tbts-settings"
