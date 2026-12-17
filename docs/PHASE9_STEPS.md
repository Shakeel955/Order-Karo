# Phase 9: hardening, performance and handover

## Done
- **Rush load test** (`scripts/loadtest.php`): 16 processes x 10 orders at once. It found a real problem: under rush load the database sometimes aborted an order with a deadlock (about 1 in 10 at 12 workers). Transactions now retry deadlocks automatically (up to 6 times) and a rolled-back nested transaction is reported properly. Result now: 160/160 orders, unique order numbers, zero lost stock updates, about 50-60 orders per second on a laptop MySQL.
- **Secret scan** (`scripts/secret-scan.php`): checks every tracked file for keys, tokens, private keys and passwords in URLs; runs in CI and in the test suite. Currently clean.
- **Limits dashboard** (Admin > Limits and health): database size, storage, campaign emails, errors, job and backup freshness, with a warning above 80%.
- **Restore drill** (`scripts/restore-drill.php`): export, rebuild an empty database, load, compare row counts. PASS on the local database.
- **Docs**: `docs/RUNBOOK.md` (daily routine, deploy, restore, problems and fixes) and `docs/USER_GUIDE.md` (English, plus a short Urdu customer guide).

## Not done, and why
- **Refactor of OrderService, ExportService, MenuService, PaymentService** (4,300 lines): skipped on purpose. They work, 767 tests pass, and splitting them without browser end-to-end tests risks new bugs for no user benefit. Do it only if you plan to keep developing the code.
- **Browser end-to-end tests and dependency scan**: there are no third-party PHP packages (nothing to scan); browser end-to-end runs belong to Phase 10.
- **DB connection cap on Supabase**: tested only on local MySQL. The Supabase free pooler allows a limited number of connections; if Vercel shows "too many connections" under real load, use the pooler URL (port 6543) in `DB_HOST`/`DB_PORT`.
