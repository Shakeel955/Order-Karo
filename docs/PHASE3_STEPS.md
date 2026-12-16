# Phase 3 owner steps (about 5 minutes, all free)

1. **Supabase**: SQL Editor, new query, paste all of `docs/supabase-phase3.sql`, Run. ("Success" is expected.)
2. **Vercel** (Production): add `JOB_TOKEN` as a **Secret**, a long random value (30+ characters).
3. **GitHub** repo Settings, Secrets and variables, Actions, add two repository secrets:
   - `SITE_URL` = `https://order-karo-woad.vercel.app` (no trailing slash)
   - `JOB_TOKEN` = the same value as in Vercel
4. Tell Claude to redeploy. Then GitHub, Actions, "Scheduler", Run workflow once to test.
5. Admin, Errors: the Scheduler card should say "Jobs ran N min ago".

Backup plan: free cron-job.org can call `https://order-karo-woad.vercel.app/internal/jobs/run?token=...` every 5 minutes too.
