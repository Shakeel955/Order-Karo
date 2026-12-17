# Order Karo runbook

For the person who keeps the site running. Everything is on free plans (Vercel, Supabase, Brevo, GitHub).

## Where things live
| What | Where |
|---|---|
| Website and code | GitHub repo Shakeel955/Order-Karo, deployed to Vercel project `order-karo` |
| Database and file storage | Supabase project (Postgres, public and private buckets) |
| Email (sign-up codes, receipts, campaigns) | Brevo free plan, 300 emails a day |
| Scheduled jobs | Vercel cron once a day, plus GitHub Actions scheduler; `/internal/jobs/run` protected by `JOB_TOKEN` |
| Health | https://order-karo-woad.vercel.app/health and Admin > Limits and health |

## Every day (2 minutes)
1. Open Admin > Limits and health. Anything above 80% shows a warning; "Scheduled jobs" should say ok.
2. Open Admin > Payments: clear any JazzCash/Easypaisa payments waiting for verification.

## Deploying a change
```
git add -A
git commit -m "what changed"
git push origin main
npx vercel deploy --prod --yes
```
Then open `/health`. If a change needs a database step, run the matching `docs/supabase-*.sql` in the Supabase SQL editor **before** deploying.

## Backups and restore
- Admin > Backups runs and lists backups; they are kept in the private storage bucket and old ones are deleted automatically.
- **Restore drill (do it once a month on your computer):** with XAMPP MySQL running and the project's `.env` pointing at a copy of the data, run `php scripts/restore-drill.php`. It exports, rebuilds an empty scratch database, loads the export and compares row counts, then deletes the scratch database. Expected last line: `PASS`.
- **Real recovery on Supabase:** create a new free Supabase project, run every file in `database/migrations-pgsql/` in order in its SQL editor, then load the newest backup (`.sql.gz`: unzip it, paste or run the INSERT statements, tables with foreign keys after their parents; the file is already in a safe order). Update the Vercel environment variables to the new project and redeploy. Check `/health`.

## Problems and fixes
| Symptom | Do this |
|---|---|
| Site shows an error page | Open `/health`. If `database` is not connected, check the Supabase project is not paused (free projects pause after a week of no use: open the dashboard and restore). |
| "Scheduled jobs: stale" | Run the GitHub Actions workflow "Scheduler" by hand, or open `/internal/jobs/run` with the `JOB_TOKEN`. |
| Sign-up codes not arriving | Brevo: check the sender is verified, the daily limit (300) and the IP allow-list setting. |
| Photos disappeared | Check Supabase storage buckets exist and `SUPABASE_*` variables are set in Vercel. |
| A customer paid by JazzCash but the order is waiting | Admin or counter > Payments to verify: check the amount and transaction ID in your JazzCash app, then Approve. |
| Admin locked out | Run `php scripts/create-admin.php` on a computer that has the production variables. |
| Suspicious activity | Admin > Audit and security; rotate keys in Supabase, Brevo and Vercel; change admin passwords. |

## Security routine
- Run `php scripts/secret-scan.php` before pushing (CI also runs it). It must say `clean`.
- Never put keys in code or chat; they live only in Vercel environment variables and your password manager.
- Rotate the Supabase service key, Brevo key and `JOB_TOKEN` every few months.

## Load check
`php scripts/loadtest.php --workers=16 --per=10` fires 160 orders from 16 processes at once into a throwaway database and checks that every order number is unique and the stock ledger loses nothing. Expected: four `PASS` lines. (Found and fixed in Phase 9: deadlocks under rush load are now retried automatically.)
