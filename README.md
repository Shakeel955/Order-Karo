# Order Karo

A school/campus cafe ordering system: one backend, four role-based screens.

- **Customer** (phone, 360 px and up) — menu/combos, cart, checkout, wallet, loyalty,
  pre-orders, group orders, favourites, notifications, receipts, feedback, English/Urdu (RTL)
- **Counter / Order Taker** (tablet or PC) — queue, walk-in orders, Quick Add shelf, barcode,
  shifts/PIN cash, wallet cash top-ups, refunds/overrides, rush/tables, receipt printing, offline cash mode
- **Kitchen board** (wall screen or tablet) — confirmed orders, item Preparing/Ready, sold-out
  toggles, stock/batches read-only, flag low, wastage log, call alerts
- **Admin console** (desktop) — dashboard, live orders, payments, stock/recipes, finance
  (expenses/reconciliation/shifts/wallets), approvals, promotions, purchasing, reports/exports,
  feedback, insights/fraud flags, users, menu, tables/QR sheet, messages, audit, notifications,
  backups, settings

This is the **full project: Phases 1-5 of SRS v2.1** (147 Phase 2-5 requirement IDs).
See `IMPLEMENTATION_PLAN.md`, `docs/BUILD_CHECKLIST.md` (Phase 1) and
`docs/FULL_PROJECT_CHECKLIST.md` (Phases 2-5, with honest manual/external checks marked `[~]`).

## Stack

Plain PHP 8.1+ (no framework, no build step), MariaDB/MySQL, server-rendered HTML,
plain CSS, vanilla JavaScript. Designed for XAMPP (PHP 8.2 + MariaDB 10.4).

## Quick start on XAMPP (Windows)

1. Install XAMPP and start **Apache** and **MySQL** from the XAMPP control panel.
2. Copy this project folder into `C:\xampp\htdocs\order-karo`
   (so `C:\xampp\htdocs\order-karo\public\index.php` exists).
3. Copy `.env.example` to `.env`. The defaults already match XAMPP:
   database `order_karo`, user `root`, empty password, base path `/order-karo`.
4. Create the database, run migrations and add demo data:

   ```
   scripts\setup.cmd
   ```

5. Open <http://localhost/order-karo/> and sign in with a demo account below.

The `.cmd` scripts find XAMPP's PHP automatically (`C:\xampp` or `D:\xampp`),
falling back to `php` on the PATH.

### Serving from a domain root instead

Point the web server's document root at the `public/` folder and set
`APP_BASE_PATH=` (empty) in `.env`.

### Linux / macOS development

```bash
cp .env.example .env        # set APP_BASE_PATH= and your DB credentials
php scripts/setup.php
php -S 127.0.0.1:8099 -t public public/index.php
# open http://127.0.0.1:8099/
```

## Demo accounts (development only)

All demo accounts share the password `password123`.

| Sign in as | Identifier | Role |
|---|---|---|
| Sana Ahmed | `admin` | Admin |
| Hira Malik | `hira` | Order Taker (counter) |
| Omar Farooq | `omar` | Kitchen Staff |
| Ayesha Khan | `2024-0153` (mobile +92 300 1234567) | Customer, Class 11-B |
| Sara Iqbal | `2024-0211` (mobile +92 300 9876543) | Customer, Class 10-A |

Demo menu: Chai, Cold Coffee, Chicken Sandwich (with Bread/Sauces/Extras options),
Samosa, Club Sandwich (sold out), and counter-shelf Biscuits/Chips/Chocolate/Cold drink
with barcodes. Tables A1–C2 (Indoor) and Lawn-1/Lawn-2. A table QR/link looks like
`http://localhost/order-karo/t/A3` (Admin → Tables → QR sheet prints labelled QR codes).
Demo full-project data: stock items with opening balances/recipes/option ingredients,
a Chai + Samosa combo, promo code `WELCOME10` (10%, minimum Rs 200, 3 uses per customer),
a supplier, expense categories and payment-method switches. The demo Order Taker PIN is
`1234` (development only — change it at Counter → Shift before any real use).

**Change or remove these accounts before any real use.** Demo data is only seeded
when `APP_ENV` is not `production`.

## How the main flows work

- **Order lifecycle:** Placed → Awaiting payment → Confirmed → Preparing → Ready → Completed
  (or Cancelled/Refunded). Paid pre-orders wait as Scheduled and enter the kitchen queue
  15 minutes before pickup (Admin setting). No skipping or reversing. Daily numbers like `A-042`.
- **Payments:** card/JazzCash/Easypaisa through the built-in **mock gateway** (a test pay page
  with a signed server-to-server callback — no real money, no card details stored) until
  merchant accounts exist, wallet (ledger balance, never below zero), cash at the counter
  during an open shift with the taker PIN, or bank transfer confirmed manually by the Admin
  with a reason (second-Admin approval above the threshold). Admin can switch each payment
  method on/off. A payment is confirmed exactly once, however often a callback repeats;
  unknown gateway results wait as Pending verification and are rechecked by jobs; a payment
  arriving after expiry is refunded to the wallet automatically.
- **Stock:** recipes, option ingredients and inventory items deduct from a stock-movement
  ledger when an order is Confirmed (FEFO batches for perishables). Orders stock cannot
  cover are refused before payment; a paid order that races for the last stock is Confirmed
  and flagged Stock problem, never auto-cancelled. Auto sold-out is separate from manual.
- **Money controls:** wallet/loyalty/stock balances come from add-only ledgers; refunds
  (full/partial/item, wallet/cash/original) never exceed the amount paid and large Admin
  refunds need a second Admin; shifts reconcile expected vs counted cash; daily
  reconciliation can lock a day; expenses/profit, tax and student/staff discounts are
  Admin settings applied to new orders only; reports export PDF/Excel/CSV and can be scheduled.
- **Growth/operations:** combos, promo codes, happy hours, loyalty earn/redeem/free item,
  suppliers/purchase orders/goods received, expiry alerts/write-off, wastage review,
  group orders (each member pays own share by wallet), Urdu customer screens with RTL.
- **Resilience/insights:** counter offline cash orders queue on the device with provisional
  OFF- numbers and sync in order without duplicates (wallet/online/refunds/overrides are
  disabled offline with the reason shown); reorder suggestions, peak-hour forecast
  (after 4 weeks of data), slow-moving items, also-added suggestions and fraud flags
  (review only, never auto-block).
- **Kitchen:** only Confirmed/Preparing orders appear. Items go Pending → Preparing → Ready;
  inventory/shelf items are Ready as soon as payment is confirmed. Waiting bands turn
  amber/red at Admin-set thresholds. Sold-out toggles reach menus within one poll (10 s).
- **Live updates:** screens poll an event feed — customer/counter/kitchen every 10 seconds,
  Admin live orders every 2 seconds.
- **Jobs:** unpaid orders expire (default 20 min) and alert the Admin (default 10 min);
  due pre-orders enter the queue; expiring batches, loyalty expiry, group auto-close,
  long shifts, pending-verification rechecks, scheduled reports and fraud scans run;
  a missing backup alerts after 26 hours. Jobs tick after web requests and can also be
  scheduled: `scripts\jobs.cmd` every minute.
- **Audit:** every sign-in, change, payment and status move is written to an add-only
  audit log (database triggers reject updates/deletes). Secrets are never logged.

## Scripts

```
scripts\setup.cmd      Create database, run migrations, add demo data (first time)
scripts\migrate.cmd    Apply new migrations
scripts\test.cmd       Rebuild the test database and run the tests
scripts\backup.cmd     Write a backup to storage\backups (+ off-site folder)
scripts\restore.cmd    Restore a backup (asks for confirmation; CLI only)
scripts\jobs.cmd       Run background jobs once (expiry, alerts, pruning)
php scripts/seed.php   Re-add base/demo data without touching existing records
```

On Linux/macOS use the `.php` versions: `php scripts/setup.php`, etc.

## Tests

```bash
php scripts/test.php     # or scripts\test.cmd on Windows
```

The suite rebuilds a separate `order_karo_test` database (it refuses any database
whose name does not end in `_test`), applies all migrations, seeds demo data, and runs
service-level plus HTTP-level checks for Phases 1-5: sign-in/lockout/roles, password-reset
security, menu/cart/ordering, mock-gateway callback idempotency, shift/PIN cash, manual
confirmation and approvals, kitchen flow, stock/recipes/FEFO, pre-orders, receipts/QR,
wallet/refunds/reconciliation/expenses/tax/reports/exports, feedback, combos/promos/
happy hours, loyalty, purchasing/expiry/wastage, group orders, Urdu, offline sync
idempotency, insights/fraud, admin filters/totals, audit add-only, settings,
communication, every role's screens, and a backup → restore-into-clean-database check.
Exit code 0 means everything passed. The exact pass count is printed by the suite.

## Configuration (.env)

| Key | Meaning |
|---|---|
| `APP_ENV` | `development` or `production` (production hides errors, skips demo seed) |
| `APP_DEBUG` | Show exception details on error pages (development only) |
| `APP_BASE_PATH` | Folder the app is served from, e.g. `/order-karo`; empty at domain root |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | MariaDB/MySQL connection |
| `APP_TIMEZONE` | Display timezone (times are stored in UTC) |
| `EMAIL_PROVIDER`, `BREVO_API_KEY`, `BREVO_SENDER_EMAIL`, `BREVO_SENDER_NAME` | Primary email verification; Brevo free tier allows 300 emails/day |
| `EMAIL_HTTP_URL`, `EMAIL_HTTP_METHOD`, `EMAIL_HTTP_HEADERS` | Custom email gateway for production email verification |
| `SMS_PROVIDER` | `log` writes OTP codes to `storage/logs/sms.log` (development); `twilio` sends via Twilio; `http` uses a custom SMS API |
| `TWILIO_ACCOUNT_SID`, `TWILIO_AUTH_TOKEN`, `TWILIO_FROM_NUMBER` | Twilio credentials for production SMS |
| `SMS_HTTP_URL`, `SMS_HTTP_METHOD`, `SMS_HTTP_HEADERS`, `SMS_HTTP_BODY` | Custom HTTP SMS gateway; `{to}` and `{message}` are replaced (JSON-escaped) |
| `APP_URL`, `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI` | Public URL and Google OAuth credentials; register the exact callback URI in Google Cloud |
| `PAYMENT_GATEWAY` | `mock` for the built-in test gateway |
| `JAZZCASH_MERCHANT_ID`, `JAZZCASH_PASSWORD`, `JAZZCASH_INTEGRITY_SALT` | JazzCash merchant account; empty keeps the mock gateway for JazzCash |
| `EASYPAISA_STORE_ID`, `EASYPAISA_HASH_KEY` | Easypaisa merchant account; empty keeps the mock gateway for Easypaisa |
| `WHATSAPP_PROVIDER`, `WHATSAPP_HTTP_URL`, `WHATSAPP_HTTP_METHOD`, `WHATSAPP_HTTP_HEADERS`, `WHATSAPP_HTTP_BODY` | Optional WhatsApp OTP delivery; only offered when `http` with a URL |
| `PAYMENT_GATEWAY_SECRET` | Signs/verifies gateway callbacks. **Set a long random value in production** |
| `BACKUP_DIR`, `BACKUP_OFFSITE_DIR`, `BACKUP_RETENTION_DAYS` | Backup folders and retention in days |
| `UPLOAD_DIR`, `UPLOAD_URL` | Local upload directory and public URL; set both consistently on a VM or container |
| `ADMIN_USERNAME`, `ADMIN_FULL_NAME`, `ADMIN_PASSWORD` | Credentials for one-time production Admin bootstrap |
| `MYSQLDUMP_PATH`, `MYSQL_PATH` | Paths to `mysqldump`/`mysql` (XAMPP defaults provided) |

Cafe settings that change day to day (cafe name, opening hours, unpaid expiry/alert,
wait bands, session timeouts, sign-up approval, login-method and payment-method switches,
pre-order windows, rate limits, wallet top-up limits, approval/shift thresholds, PIN window,
tax rate and prices-include-tax, student/staff discounts, loyalty rates/free item/expiry,
group limits, expiry-alert days, insight/fraud thresholds) live in **Admin → Settings**,
not in `.env`, and every change is audited. Defaults chosen for SRS open items: tax 0%
with prices excluding tax until the cafe decides; SMS first with WhatsApp as a later
adapter; sign-up approval off; Order Taker marks Completed.

## Backups and restore

Schedule `scripts\backup.cmd` daily (Windows Task Scheduler) or
`php scripts/backup.php` from cron. Each run is recorded in Admin → Backups;
if no backup succeeds for 26 hours the Admin is alerted. Set `BACKUP_OFFSITE_DIR`
to a folder away from this computer so a copy leaves the machine.

Restore is command-line only, so it can never happen by accident:

```
php scripts/restore.php storage/backups/order_karo_20261213_120000.sql
php scripts/restore.php <file.sql> --database=order_karo_restore_test --yes
```

Test a restore into a clean database before launch and every quarter.

## Free production hosting

The supported free baseline is a self-hosted VM: Oracle Cloud Always Free Ampere A1 (availability varies) or a no-cost trial from your selected provider. A managed free PHP host is not included because this application uses MySQL, background jobs, and persistent writable storage.

Free limits to plan for:
- Oracle Always Free: account and VM availability vary; keep database and backups on attached persistent storage.
- Cloudflare: free DNS and HTTPS proxy; no application runtime included.
- Twilio: SMS trial/credit and geographical restrictions; production SMS requires account verification and may require a paid balance.
- Google OAuth: free account and API usage; configure the exact HTTPS callback URL.
- GitHub Actions: free monthly usage limits apply to private/public repositories.

Linux deployment:

```bash
docker compose up -d --build
docker compose exec app php scripts/migrate-linux.php
docker compose exec app php scripts/setup.php --no-seed
```

Schedule jobs every minute on the host:

```bash
crontab -e
* * * * * cd /srv/order-karo && docker compose run --rm jobs >> /var/log/order-karo-jobs.log 2>&1
```

## Vercel + Supabase deployment

The app can run on Vercel with the included community PHP runtime and use Supabase
PostgreSQL. The existing PostgreSQL schema is in
`database/migrations-pgsql/001_full_schema.sql`.

1. Create a Supabase project and run that SQL file in the Supabase SQL Editor.
2. In Vercel, import this folder and add these environment variables:
   - `APP_ENV=production`
   - `APP_DEBUG=false`
   - `APP_BASE_PATH=` (empty)
   - `APP_URL=https://your-project.vercel.app`
   - `DB_DRIVER=pgsql`
   - `DB_HOST=<Supabase host>`
   - `DB_PORT=5432` (or `6543` for the Supabase transaction pooler)
   - `DB_DATABASE=postgres`
   - `DB_USERNAME=<Supabase database username>`
   - `DB_PASSWORD=<Supabase database password>`
   - `DB_SSLMODE=require`
   - `PAYMENT_GATEWAY_SECRET=<long random secret>`
   - `SESSION_COOKIE=orderkaro_session`
3. Deploy. `vercel.json` routes requests through `api/index.php`, and
   `public/index.php` serves the existing CSS, JavaScript and uploaded assets.
4. Seed base data from a local terminal with the same Supabase variables:

   ```bash
   php scripts/seed.php
   ```

   Use `APP_ENV=production` for a production database; then create the first
   Admin with `php scripts/create-admin.php`.

Vercel serverless functions are ephemeral and have a read-only application
filesystem. The database and sessions are already stored in Supabase, but
menu-image uploads and backups require external storage (for example Supabase
Storage or another object store) before they can be considered production-ready.

## Production database bootstrap

```bash
php scripts/setup.php --no-seed
ADMIN_USERNAME=owner ADMIN_FULL_NAME="Cafe Owner" ADMIN_PASSWORD="A-long-random-password-2026" php scripts/create-admin.php
```

The production setup never seeds demo accounts or demo menu data. The Admin bootstrap refuses weak passwords and duplicate usernames.

## Production checklist

- Set `APP_ENV=production`, `APP_DEBUG=false`, serve over HTTPS.
- Change/remove demo accounts; set a strong Admin password.
- Set `PAYMENT_GATEWAY_SECRET` to a long random value; connect real card/JazzCash/
  Easypaisa merchant adapters before taking real payments (the mock gateway moves no money,
  and setting merchant IDs alone does not make the mock live).
- Configure a real SMS provider (`SMS_PROVIDER=http`) before offering OTP sign-in;
  the `log` provider writes codes to a file and must never run in production.
  WhatsApp OTP needs `WHATSAPP_PROVIDER=http` plus a provider URL.
- Configure Google OAuth credentials if Google sign-in is wanted.
- Schedule daily backups with an off-site copy, and the jobs script every minute.
- Enable the GD extension in PHP for card-sized image thumbnails (uploads work without it).
- Keep `.env`, `storage/logs/`, `storage/backups/` and `public/uploads/` out of version control
  (`.gitignore` already does this).

## Project layout

```
app/Controllers/   Thin controllers per role (customer, counter, kitchen, admin)
app/Services/      Business rules: orders, payments, cart, menu, comms, backups…
app/Core/          Router, session, CSRF, database, events, jobs, settings
app/Views/         Server-rendered templates per role + layouts and partials
database/migrations/  Schema (001 core … 010 Phase 4 Urdu), applied by scripts/migrate
public/            Front controller, CSS, JS, icons, uploads
scripts/           setup, migrate, seed, test, backup, restore, jobs (+ .cmd wrappers)
tests/run.php      Automated test suite (includes tests/full_project.php for Phases 2-5)
docs/              BUILD_CHECKLIST.md, FULL_PROJECT_CHECKLIST.md, API.md
Documentation/     SRS and UI/UX screen PDFs
```

The JSON endpoints the screens poll are documented in `docs/API.md`.
