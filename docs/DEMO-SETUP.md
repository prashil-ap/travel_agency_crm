# Demo Setup (internal — not for clients)

How to create and maintain the client demo agency **Muscat Horizon Travel & Tours** used by
[DEMO-GUIDE.md](DEMO-GUIDE.md) / `DEMO-GUIDE.pdf`. Share only the client guide with prospects.

## Seeding the demo

```bash
# .env on the demo server (never on a server holding real agencies)
DEMO_SEED_ALLOWED=true
DEMO_PASSWORD=Demo@12345        # must match the password printed in the client guide

php artisan db:seed --class=PlanSeeder --force
php artisan db:seed --class=ReferenceDataSeeder --force
php artisan db:seed --class=DemoAgencySeeder --force
```

- Creates the agency (slug `muscat-horizon`, Business plan, all modules), six users (one per role,
  `*@horizon.demo`) and a month of activity through the app's own services.
- Idempotent (skips if the agency exists) and all-or-nothing (rolls back on failure).
- Dates are relative to the seeding day, so overdue / due-soon items stay meaningful — re-seed
  before important presentations.
- Locally (APP_ENV=local) the `DEMO_SEED_ALLOWED` flag is not needed.

## Resetting

Demo users can change data. To reset: delete the Muscat Horizon organisation from the platform panel
(or restore the demo server from a snapshot), then run the demo seeder again.

## Updating the client guide / PDF

Edit `docs/DEMO-GUIDE.md`, then:

```bash
php scripts/md-to-pdf.php docs/DEMO-GUIDE.md docs/DEMO-GUIDE.pdf "Demo Guide — Muscat Horizon Travel & Tours"
```

If you change `DEMO_PASSWORD` on the server, update the password in the guide and rebuild the PDF.

## Internal accounts (do not share)

Platform administration (`/platform`) uses the admin created with `php artisan platform:create-admin`.
Local development seeds also create `platform@example.test`, `support@example.test`,
`billing@example.test` and the Alpha/Beta sample agencies (password `password`) — local only.
