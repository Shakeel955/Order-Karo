# File storage (Phase 2)

Vercel has no persistent disk, so uploads and backups go to **Supabase Storage** (free plan, no card).
Code: `app/Services/Storage/` (`StorageDriver`, `LocalStorage`, `SupabaseStorage`, `Storage`).

| What | Visibility | Where |
|---|---|---|
| Menu photos and thumbnails | public | bucket `public-files`, key = file name |
| Expense receipts | private | bucket `private-files`, `receipts/...`, opened by admins at `/admin/files?key=...` (60-second signed link) |
| Database backups | private | bucket `private-files`, `backups/...sql.gz`, newest 3 always kept, older than `BACKUP_RETENTION_DAYS` (14) deleted |

## One-time setup (owner, free)
1. supabase.com > your project > **Storage** > New bucket `public-files` (turn **Public bucket** ON, file size limit 5 MB, allowed types image/jpeg, image/png, image/webp).
2. New bucket `private-files` (Public OFF).
3. **Project Settings > API**: copy the Project URL and the `service_role` key. The service key is a secret: put it only in Vercel environment variables, never in git or chat.
4. Vercel > Settings > Environment Variables: `STORAGE_DRIVER=supabase`, `SUPABASE_URL`, `SUPABASE_SERVICE_KEY`, `SUPABASE_PUBLIC_BUCKET=public-files`, `SUPABASE_PRIVATE_BUCKET=private-files`.
5. Redeploy, upload a menu photo, redeploy again: the photo must still be there (Phase 2 exit check).

## Free limits to respect (re-check before launch)
About 1 GB total storage, 50 MB max file size on the free plan, bandwidth quota. Menu photos are resized to 800 px and thumbnails to 320 px; uploads over 2 MB or 25 megapixels are refused.

## Local development
`STORAGE_DRIVER=local` (default): public files in `public/uploads`, private files in `storage/private` (both git-ignored).

## Backups
On Postgres/Supabase or when `STORAGE_DRIVER=supabase`, backups are a portable gzip of INSERT statements made in PHP (no `pg_dump` needed). To restore: run the migrations on an empty database, then run the file. A scripted restore and drill are in Phase 9. On XAMPP the old `mysqldump` flow is unchanged.
