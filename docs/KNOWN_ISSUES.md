# Known issues (Phase 0 baseline, 2026-12-17)

## Test result
Full suite on commit `edae04c` (tag `baseline`, local only): **533 passed, 0 failed** (MySQL/MariaDB via XAMPP PHP 8.2, throwaway database on port 3307).

## Open issues
| # | Area | Issue | Planned fix |
|---|---|---|---|
| 1 | Code | FIXED on branch phase-1-security: `Database::connect(null)` now connects to the server only (MySQL). Tests pass with no pre-created database. | Done |
| 2 | Tooling | Default `php` on PATH (8.5.10) has no `pdo_mysql`/`pdo_pgsql`; only XAMPP's PHP runs the tests. | Document in README (Phase 1) |
| 3 | Dev machine | XAMPP MySQL on this PC will not start (`proxies_priv` incorrect file format). Not touched, to protect its existing data (`ecommerce_db`). | Owner decision |
| 4 | Repo | Untracked duplicate `docs/Order Karo Roadmap.md` next to `docs/ROADMAP.md`. | Remove one |
| 6 | Security | Permissions-Policy blocks the camera (`camera=()`); phone barcode scanning in Phase 6 needs `camera=(self)`. | Phase 6 |
| 7 | Database | New Postgres migrations (002 two-factor, 003 branch_id) are written to mirror MySQL 012/013 but have not been run on a real Postgres/Supabase database from here. | Run on Supabase preview before merge |
| 8 | Security | Inline `style=""` attributes remain, so `style-src` keeps `unsafe-inline` (scripts no longer do). | Phase 3.5 CSS rebuild |
| 9 | Storage | Generated report files (`storage/reports`) are still written to local disk; they move to private storage with the Phase 3 job endpoint. | Phase 3 |
| 10 | Storage | PHP `gd` (thumbnails) availability on the Vercel PHP runtime is unverified; without it photos are stored at original size, no thumbnail. | Check on Vercel preview |
| 11 | Backups | Retention was never applied before (`prune` was not called); fixed for private storage, local-disk backups still never pruned. | Phase 3 |
| 12 | Backups | No scripted restore for the new logical backup format yet. | Phase 9 drill |
| 5 | Phase 0 | Live-site walk of all roles and the Supabase backup are not done (need owner sign-in / dashboard access; credentials are never entered by Claude). | Owner + Claude together |

## Done in Phase 0
- Tests run and recorded; git tag `baseline` created locally (not pushed).
- Three zip files and `credentials.txt` moved out of the project to `D:\Order-Karo-Private\`. `credentials.txt` was git-ignored and never committed.
