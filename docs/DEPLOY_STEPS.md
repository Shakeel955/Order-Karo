# Deploy steps for the owner (about 10 minutes, all free)

Claude cannot do these: they need your Supabase, Vercel and Brevo logins, and secret keys must only be typed by you.
Never paste a key in chat, git or screenshots.

## 1. Supabase (database changes)
SQL Editor > New query > paste the whole file `docs/supabase-run-once.sql` > Run.

## 2. Supabase (storage key)
Project Settings > API: copy **Project URL** and the **service_role** key (the secret one).

## 3. Vercel environment variables
Project > Settings > Environment Variables. Tick **Production** and **Preview** for each.

| Name | Value |
|---|---|
| `STORAGE_DRIVER` | `supabase` |
| `SUPABASE_URL` | Project URL from step 2 |
| `SUPABASE_SERVICE_KEY` | service_role key from step 2 (mark **Sensitive**) |
| `SUPABASE_PUBLIC_BUCKET` | `public-files` (your public bucket's exact name) |
| `SUPABASE_PRIVATE_BUCKET` | `private-files` (your private bucket's exact name) |
| `APP_KEY` | a long random value (32+ characters); never change it later |
| `FIRST_RUN_TOKEN` | a long random value; remove it after step 6 |
| `BREVO_API_KEY` | the NEW Brevo key (old one was exposed) |
| `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI` | optional, from Google Cloud (see roadmap Phase 1) |

Tip for random values: PowerShell `-join ((48..57)+(97..122) | Get-Random -Count 40 | % {[char]$_})`

## 4. Deploy
Pushing a branch makes a Vercel preview automatically. Open the preview of `phase-2-storage` first; when it looks right, merge the pull request into `main` for production.

## 5. Check (Phase 2 exit)
Admin > Menu > edit an item > upload a photo. Redeploy. The photo must still show.

## 6. First admin
Open `/first-run`, enter `FIRST_RUN_TOKEN`, create your admin (demo accounts switch off). Then delete `FIRST_RUN_TOKEN` in Vercel.

After you finish, tell Claude: it can then check the live site's `/health`, review the preview, and fix anything that fails.
