#!/usr/bin/env bash
# Deploy the latest code on the server. Run as the `deploy` user:
#   sudo -iu deploy /var/www/travel-agency-crm/deploy/deploy.sh [branch]
#
# Order matters for financial data: a database backup is taken BEFORE migrations run.
# The script stops at the first error. If it fails after maintenance mode starts, the site stays
# in maintenance mode so you can investigate (or restore the backup), then run `php artisan up`.
set -Eeuo pipefail

APP_DIR="/var/www/travel-agency-crm"
BRANCH="${1:-main}"
PHP="/usr/bin/php"

cd "$APP_DIR"
log() { printf '\n\033[1;36m==> %s\033[0m\n' "$*"; }
trap 'printf "\n\033[1;31mDeploy FAILED at line %s. Site may still be in maintenance mode: check, then run: php artisan up\033[0m\n" "$LINENO"' ERR

log "Fetching $BRANCH"
git fetch --prune origin
if ! git diff --quiet || ! git diff --cached --quiet; then
  echo "Local changes on the server would be overwritten. Commit/stash them first." >&2
  exit 1
fi

log "Maintenance mode"
$PHP artisan down --retry=30 --refresh=15 || true

log "Updating code"
git checkout -q "$BRANCH"
git reset -q --hard "origin/$BRANCH"
git log -1 --format='Deploying %h — %s (%an, %ar)'

log "PHP dependencies"
composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist

log "Front-end build"
npm ci --no-audit --no-fund
npm run build

log "Database backup (before migrations)"
$PHP artisan backup:database

log "Migrations"
$PHP artisan migrate --force

log "Provision new defaults for every organisation (idempotent)"
$PHP artisan tenants:provision

log "Caches"
$PHP artisan optimize:clear
$PHP artisan optimize
$PHP artisan filament:optimize

log "Reload PHP-FPM (OPcache) and restart queue workers"
sudo /usr/bin/systemctl reload php8.3-fpm
$PHP artisan queue:restart

log "Back online"
$PHP artisan up
trap - ERR
log "Deploy finished. Health: $(curl -s -o /dev/null -w '%{http_code}' "$(grep -E '^APP_URL=' .env | cut -d= -f2-)/up")"
