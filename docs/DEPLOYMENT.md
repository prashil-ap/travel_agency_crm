# Production Deployment & Operations Guide

How to run the Travel Agency Management & Accounting SaaS in production: server setup, configuration,
deployment, scheduled jobs, backups and restore, security hardening and monitoring.

**On AWS?** Follow the step-by-step [EC2 Ubuntu 24.04 guide](DEPLOYMENT-EC2.md).

> This system is a business application holding **financial records**. Treat backups, access and
> updates as accounting controls, not just IT chores. It does not claim regulatory compliance
> (e.g. Oman VAT or Fawtara e-invoicing); have the configuration reviewed by your accountant.

---

## 1. Server requirements

| Component | Version / note |
|---|---|
| PHP | 8.3+ (8.4 recommended) with `bcmath, ctype, curl, dom, fileinfo, gd, intl, mbstring, openssl, pdo_mysql, tokenizer, xml, zip` |
| Web server | Nginx (recommended) or Apache, serving `public/` only |
| Database | MySQL 8.0+ or MariaDB 10.11+, InnoDB, `utf8mb4` |
| Cache / queue | Redis 7 (recommended) — or the database driver for small installs |
| Process manager | Supervisor / systemd for the queue worker |
| Scheduler | cron (every minute) |
| TLS | Required. Terminate HTTPS at the web server or load balancer |
| Tools | `mysqldump` / `mysql` client on the server (backups), Node 20+ only on the build machine |

Size guide for a first production server serving several agencies: 2 vCPU, 4 GB RAM, SSD, separate
managed MySQL if available.

---

## 2. Environment (`.env`)

Start from `.env.example` and change at least:

```dotenv
APP_ENV=production
APP_DEBUG=false                 # never true in production: it leaks stack traces and config
APP_URL=https://app.example.om
APP_KEY=                        # php artisan key:generate --show ; keep it secret and backed up

DB_CONNECTION=mysql
DB_HOST=...
DB_DATABASE=travel_agency_crm
DB_USERNAME=travel_app          # a dedicated user, not root (see §7)
DB_PASSWORD=...

SESSION_DRIVER=redis            # or database
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true      # cookies only over HTTPS
SESSION_LIFETIME=120

CACHE_STORE=redis
QUEUE_CONNECTION=redis
REDIS_HOST=127.0.0.1

LOG_CHANNEL=daily
LOG_LEVEL=warning

BACKUP_MYSQLDUMP_PATH=/usr/bin/mysqldump
BACKUP_KEEP_DAYS=14
```

> **APP_KEY encrypts passport numbers and supplier bank details.** If it is lost, that data cannot
> be decrypted. Store it in your password manager / secrets vault together with the database backups.

---

## 3. First deployment

```bash
git clone <repo> /var/www/travel-agency-crm && cd /var/www/travel-agency-crm
composer install --no-dev --optimize-autoloader
cp .env.example .env && nano .env          # settings from §2
php artisan key:generate
npm ci && npm run build                    # or build on CI and upload public/build
php artisan migrate --force
php artisan db:seed --class=PlanSeeder --force
php artisan db:seed --class=ReferenceDataSeeder --force
php artisan storage:link
php artisan optimize                       # config, routes, events, views
php artisan filament:optimize              # Filament components & icons cache
php artisan make:filament-user             # first platform super admin (or your own onboarding)
chown -R www-data:www-data storage bootstrap/cache && chmod -R ug+rwX storage bootstrap/cache
```

Do **not** run `php artisan db:seed` (the full seeder) in production: it creates demo users and data.

### Nginx

```nginx
server {
    listen 443 ssl http2;
    server_name app.example.om;
    root /var/www/travel-agency-crm/public;
    index index.php;
    client_max_body_size 12m;                 # document uploads

    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
    }
    location ~ /\.(?!well-known) { deny all; }
}
```

The app already sends `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`,
`Permissions-Policy`, `Cross-Origin-Opener-Policy` and, over HTTPS, `Strict-Transport-Security`
(`app/Http/Middleware/SecurityHeaders.php`). Also set in `php.ini`: `expose_php = Off`.

---

## 4. Updating (each release)

```bash
php artisan down --render="errors::503"      # optional for schema changes
git pull
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan backup:database                  # ALWAYS before migrating
php artisan migrate --force
php artisan tenants:provision                # adds new default roles/permissions/categories, never overwrites edits
php artisan optimize && php artisan filament:optimize
php artisan queue:restart
php artisan up
```

`tenants:provision` is idempotent: it adds permissions, chart accounts, expense categories and
mappings introduced by a release to every organisation, without touching what they changed.

---

## 5. Scheduled jobs and queue

Cron (as the web user):

```cron
* * * * * cd /var/www/travel-agency-crm && php artisan schedule:run >> /dev/null 2>&1
```

What the scheduler runs (`routes/console.php`):

| Time | Command | Purpose |
|---|---|---|
| hourly | `subscriptions:refresh-statuses` | trial / grace / expiry transitions |
| 01:00 | `expenses:generate-recurring` | creates **draft** recurring expenses (never posts) |
| 02:00 | `backup:database` | compressed database backup + retention |
| 07:00 | `notifications:financial-checks` | due-soon / overdue / supplier-due in-app reminders (deduplicated) |

All are safe to re-run. Check with `php artisan schedule:list`.

Queue worker (Supervisor):

```ini
[program:travel-queue]
command=php /var/www/travel-agency-crm/artisan queue:work --sleep=3 --tries=3 --max-time=3600
user=www-data
numprocs=1
autostart=true
autorestart=true
stopwaitsecs=3600
```

---

## 6. Backups and restore

### What to back up

1. **The database** — all organisations, ledgers, audit trail.
2. **`storage/app/private`** — uploaded documents (passports, tickets, receipts).
3. **`.env` / `APP_KEY`** — without the key, encrypted fields are unreadable.

### Database backups

`php artisan backup:database` writes `storage/app/backups/db-YYYYmmdd-HHiiss.sql.gz` using
`mysqldump --single-transaction` (consistent snapshot, no table locks) and deletes files older than
`BACKUP_KEEP_DAYS`. It runs nightly at 02:00. **Copy the folder off the server every day**, e.g.:

```bash
aws s3 sync /var/www/travel-agency-crm/storage/app/backups s3://my-backups/travel-crm/db/ --storage-class STANDARD_IA
aws s3 sync /var/www/travel-agency-crm/storage/app/private s3://my-backups/travel-crm/files/
```

Recommended retention: 14 daily on the server, 90 days + 12 month-ends off-site. A managed database
with point-in-time recovery is even better — keep the dumps as a second, independent copy.

### Restore (practise this quarterly)

```bash
php artisan down
mysql -u root -p -e "CREATE DATABASE travel_restore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
gunzip -c storage/app/backups/db-20261126-020000.sql.gz | mysql -u root -p travel_restore
# verify: row counts, a trial balance per organisation, recent journal entries
# then point DB_DATABASE at travel_restore (or rename), and:
php artisan optimize && php artisan up
```

Restore documents by syncing `storage/app/private` back. The restore procedure was verified during
Phase 18: a backup was loaded into a scratch database and matched the live database (71 tables,
identical row counts).

---

## 7. Security checklist

- [ ] `APP_DEBUG=false`, `APP_ENV=production`, HTTPS everywhere, `SESSION_SECURE_COOKIE=true`.
- [ ] Database user has only `SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES, LOCK TABLES` on this schema; no remote root.
- [ ] `storage/` and `.env` are not web-accessible (only `public/` is the web root).
- [ ] Firewall: only 80/443 (and SSH from known IPs). MySQL/Redis bound to localhost or a private network.
- [ ] `composer audit` and `npm audit` clean before each release (Phase 18: no Composer advisories).
- [ ] Platform super admins use strong, unique passwords; remove demo accounts if any were seeded.
- [ ] Off-site backups running and a restore tested this quarter.
- [ ] Log rotation (`LOG_CHANNEL=daily`) and an error tracker (Sentry, Flare, Bugsnag) configured.

Built-in protections (for reviewers): tenant isolation at the model layer (fail-closed scope),
permission + policy checks on every action, CSRF on all forms, signed private document downloads,
encrypted passport numbers and bank details, immutable posted entries (corrections by reversal),
idempotent posting, period locks, accountant verification with no self-approval, and a full audit log.

---

## 8. Performance notes

- `php artisan optimize` + `filament:optimize` on every deploy; enable OPcache (`opcache.enable=1`,
  `opcache.validate_timestamps=0` in production, reset on deploy via php-fpm reload).
- Use Redis for cache, sessions and queues when more than a handful of users work concurrently.
- Ledger queries use `(tenant_id, account_id, entry_date)` and `(tenant_id, party_type, party_id, entry_date)`
  indexes; document lists use `(tenant_id, type, status)` / `(tenant_id, due_date)`.
- In non-production, lazy loading throws (`Model::shouldBeStrict`), so N+1 queries are caught in development and tests.
- Large exports currently stream synchronously; move them to queued jobs if single reports exceed a few thousand rows.

---

## 9. Monitoring

- Health check endpoint: `GET /up` (returns 200 when the app boots).
- Watch: queue backlog (`php artisan queue:monitor redis:default --max=100`), failed jobs
  (`php artisan queue:failed`), scheduler last run, disk space for `storage/`, backup file age (alert if
  the newest file in `storage/app/backups` is older than 26 hours).
