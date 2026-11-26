#!/usr/bin/env bash
# Copy the nightly database dumps and uploaded documents to S3 (run by root's cron at 02:30,
# after `php artisan backup:database` at 02:00). Uses the EC2 instance's IAM role — no access keys.
# Install: docs/DEPLOYMENT-EC2.md §9. Replace <bucket> with your bucket name.
set -Eeuo pipefail

BUCKET="s3://<bucket>"
APP_DIR="/var/www/travel-agency-crm"
HOST="$(hostname)"

echo "[$(date -Is)] backup-to-s3 start"

# 1. Database dumps (new files only; S3 versioning + lifecycle handle retention there).
aws s3 sync "$APP_DIR/storage/app/backups/" "$BUCKET/db/$HOST/" \
  --exclude "*" --include "db-*.sql.gz" --only-show-errors

# 2. Uploaded documents (passports, tickets, receipts) — private files.
aws s3 sync "$APP_DIR/storage/app/private/" "$BUCKET/files/$HOST/" --only-show-errors

# 3. Fail loudly if last night's dump is missing (alert via the log / CloudWatch).
LATEST="$(ls -t "$APP_DIR"/storage/app/backups/db-*.sql.gz 2>/dev/null | head -1 || true)"
if [[ -z "$LATEST" ]] || [[ $(( $(date +%s) - $(stat -c %Y "$LATEST") )) -gt 93600 ]]; then
  echo "[$(date -Is)] WARNING: no database dump newer than 26 hours in storage/app/backups" >&2
  exit 1
fi

echo "[$(date -Is)] backup-to-s3 done (latest: $(basename "$LATEST"))"
