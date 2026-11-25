# Local Setup Guide

How to run the Travel Agency Management & Accounting SaaS on a development machine.
Written for **Windows + Laragon** (the current dev environment), with notes for other setups.

---

## 1. Requirements

| Tool | Version | Notes |
|---|---|---|
| PHP | **8.3 or newer** | Extensions: `bcmath`, `intl`, `pdo_mysql`, `mbstring`, `openssl`, `fileinfo`, `gd`, `zip`, `curl`, `sodium` |
| Composer | 2.x | |
| MySQL | 8.x | MariaDB is not tested |
| Node.js | 20+ | Only needed for the public welcome page assets; the admin panels work without it |
| Git | any | |

Redis is **not** required yet: cache, sessions and queues use the database in development.

### Laragon notes (Windows)

Laragon ships everything above. Two things to watch:

1. **Use Laragon's PHP, not another PHP on your PATH.** This machine also has a PHP 8.4 installed by
   WinGet that is missing `intl` and `pdo_mysql`. Check which one runs:

   ```powershell
   php -v
   php -m
   ```

   If `intl` or `pdo_mysql` is missing from the list, open the project from **Laragon → Terminal**
   (which puts Laragon's PHP first), or put Laragon's PHP first on the PATH for the current session:

   ```powershell
   $env:Path = "C:\laragon\bin\php\php-8.3.33-Win32-vs16-x64;C:\laragon\bin\composer;" + $env:Path
   ```

2. **Start Laragon's services** (Laragon → **Start All**) so MySQL is running.

---

## 2. First-time setup

Run these from the project folder (`C:\laragon\www\travel-agency-crm`).

### 2.1 Install PHP dependencies

```powershell
composer install
```

This also publishes Filament's CSS/JS into `public/` (via `filament:upgrade`).

### 2.2 Create the environment file

```powershell
Copy-Item .env.example .env
```

```powershell
php artisan key:generate
```

Default database settings in `.env` match Laragon (user `root`, empty password):

```ini
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=travel_agency_crm
DB_USERNAME=root
DB_PASSWORD=
```

> `APP_KEY` encrypts passport numbers and supplier bank details. **Never change it on a database
> that already has data**, or those fields can no longer be read.

### 2.3 Create the databases

One for the app, one for automated tests (tests wipe their database on every run):

```powershell
& "C:\laragon\bin\mysql\mysql-8.4.3-winx64\bin\mysql.exe" -uroot -e "CREATE DATABASE IF NOT EXISTS travel_agency_crm CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; CREATE DATABASE IF NOT EXISTS travel_agency_crm_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
```

(Or create them in HeidiSQL: Laragon → Database.)

### 2.4 Create tables and load data

```powershell
php artisan migrate
```

Migrations also load the platform reference data (currencies, airlines, airports).

Then load the default plans and the **development demo data** (refuses to create demo users in
production):

```powershell
php artisan db:seed
```

### 2.5 Front-end assets (optional)

Only the public welcome page at `/` uses Vite. The admin panels do not need this step.

```powershell
npm install
```

```powershell
npm run build
```

---

## 3. Run the app

### Option A: Laragon virtual host (recommended)

Laragon serves every folder in `C:\laragon\www` automatically. After creating the project, use
**Laragon → Menu → Apache (or Nginx) → Reload** once. Then open:

- Agency workspace: <http://travel-agency-crm.test/app>
- Platform admin: <http://travel-agency-crm.test/platform>

### Option B: Built-in PHP server

```powershell
php artisan serve
```

Then open <http://127.0.0.1:8000/app> and <http://127.0.0.1:8000/platform>, and set
`APP_URL=http://127.0.0.1:8000` in `.env` so generated links (e.g. document downloads) are correct.

### Background workers (optional for now)

Subscription status changes (trial → expired, active → grace → expired) run on a schedule.
In development you can run it on demand:

```powershell
php artisan subscriptions:refresh-statuses
```

or keep the scheduler running in a separate terminal:

```powershell
php artisan schedule:work
```

Queued jobs (used by later phases for large reports) are processed with:

```powershell
php artisan queue:work
```

---

## 4. Demo logins

All demo accounts use the password **`password`**. They exist only after `php artisan db:seed` in a
non-production environment.

| Email | Where | What it shows |
|---|---|---|
| `platform@example.test` | `/platform` | Super Admin: tenants, plans, subscriptions, reference data, audit logs |
| `billing@example.test` | `/platform` | Subscription Administrator: plans, subscriptions, payments |
| `support@example.test` | `/platform` | Platform Support Admin: read-only |
| `owner@alpha.test` | `/app/alpha-travel` | Organisation Admin of **Alpha Travel** (Professional plan, sample customers/suppliers) |
| `owner@beta.test` | `/app/beta-tours` | Organisation Admin of **Beta Tours** (Starter plan, trial) |

Platform accounts cannot open agency workspaces, and agency users cannot open `/platform`. This is
deliberate (tenant isolation).

To try other agency roles, sign in as `owner@alpha.test` → **Settings → Staff → Add staff** and
pick a role (Booking Staff, Accountant, Cashier, Auditor, Manager).

---

## 5. Run the automated tests

Tests use the separate `travel_agency_crm_test` database (configured in `phpunit.xml`):

```powershell
php vendor/bin/pest
```

Run one area only:

```powershell
php vendor/bin/pest tests/Feature/Parties
```

---

## 6. Everyday commands

| Task | Command |
|---|---|
| Apply new migrations after pulling code | `php artisan migrate` |
| Give existing agencies new roles/permissions/defaults after a deploy | `php artisan tenants:provision` |
| Reload platform reference data (adds missing only) | `php artisan db:seed --class=ReferenceDataSeeder` |
| Clear cached config/routes/views | `php artisan optimize:clear` |
| List scheduled tasks | `php artisan schedule:list` |
| **Reset the dev database** (deletes ALL local data) | `php artisan migrate:fresh --seed` |

Run `php artisan migrate` and then `php artisan tenants:provision` every time you pull new code.

---

## 7. Troubleshooting

| Symptom | Fix |
|---|---|
| `could not find driver` or `Class "Locale" not found` | Wrong PHP on PATH, see §1 Laragon notes. Run `php -m` and check for `pdo_mysql` and `intl`. |
| `SQLSTATE[HY000] [2002]` connection refused | MySQL isn't running: Laragon → Start All. |
| `Unknown database 'travel_agency_crm'` | Create the databases (§2.3). |
| `travel-agency-crm.test` doesn't open | Laragon → Menu → Apache/Nginx → Reload, or use `php artisan serve` (§3 Option B). |
| Admin panel has no styling | `php artisan filament:assets` |
| 404 when opening an agency URL | You're signed in as a platform user, or that user isn't a member of that agency (§4). |
| "Subscription inactive" page (HTTP 402) | The agency's trial or subscription ended. As `platform@example.test`, open the tenant → **Subscription → Renew** or **Activate paid plan**. |
| A menu item is missing | The module is off for that agency (Settings → Modules), not in its plan, or your role lacks permission. |
| Passport / bank details show errors after changing `.env` | `APP_KEY` was changed; restore the original key. |
| `Missing exchange rate` when using a foreign currency | Add a rate under Master data → Exchange rates. |

---

## 8. Production notes (preview)

A full deployment guide comes in Phase 18. Key differences from local:

- `APP_ENV=production`, `APP_DEBUG=false`, HTTPS only, keep `APP_KEY` safe and backed up.
- Private documents on S3: `FILESYSTEM_TENANT_DISK=s3` plus `AWS_*` credentials.
- Redis for cache, sessions and queues; a supervised `queue:work` process.
- Cron entry: `* * * * * php /path/to/artisan schedule:run`.
- After each deploy: `php artisan migrate --force` and `php artisan tenants:provision`.
- Do **not** run `php artisan db:seed` on production except `--class=PlanSeeder` / `--class=ReferenceDataSeeder` (both are safe and idempotent).
