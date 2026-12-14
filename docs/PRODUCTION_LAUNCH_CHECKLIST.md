# Production Launch Checklist

## Before Deployment

- [ ] Set `APP_ENV=production` and `APP_DEBUG=false`.
- [ ] Set HTTPS `APP_URL` and an empty or correct `APP_BASE_PATH`.
- [ ] Set a database host, database name, username, and strong password.
- [ ] Set a random `PAYMENT_GATEWAY_SECRET` of at least 32 characters.
- [ ] Configure `EMAIL_PROVIDER=brevo` or `EMAIL_PROVIDER=http`; never use email `log` in production.
- [ ] SMS is optional; if enabled, configure `SMS_PROVIDER=twilio` or `SMS_PROVIDER=http`; never use SMS `log` in production.
- [ ] Configure Twilio or HTTP SMS credentials.
- [ ] Configure Google OAuth only if you will offer it; set the exact HTTPS callback URI.
- [ ] Configure a real payment adapter before enabling card, JazzCash, or Easypaisa methods.
- [ ] Set upload directory, public upload URL, backup directory, off-site backup location, and retention.
- [ ] Run `php scripts/setup.php --no-seed`.
- [ ] Create the first Admin through `scripts/create-admin.php` with one-time `ADMIN_*` environment variables.
- [ ] Change the real cafe name and opening hours; remove any local/demo content.
- [ ] Remove demo credentials and local `.env` data before the public launch.

## Infrastructure

- [ ] Run migrations automatically on deploy.
- [ ] Schedule `php scripts/jobs.php` every minute.
- [ ] Schedule `php scripts/backup.php` once daily.
- [ ] Verify the backup file and restore it into a clean database.
- [ ] Configure HTTPS and security headers.
- [ ] Configure persistent database, upload, log, and backup volumes.
- [ ] Confirm `/health` returns HTTP 200 and `database=connected`.
- [ ] Configure uptime monitoring and alerts.

## Live Smoke Test

```bash
php scripts/validate-production.php
php scripts/smoke.php https://your-domain.example
```

- [ ] Sign up and receive a real OTP.
- [ ] Verify the OTP and sign in.
- [ ] Reset a password and sign in again.
- [ ] Create a menu item and upload an image.
- [ ] Add a cart item and complete a supported payment/cash flow.
- [ ] Move the order through the counter and kitchen.
- [ ] Confirm role restrictions for customer, counter, kitchen, and Admin.
- [ ] Trigger `/health`, a 404, and a validation error; confirm logs contain no secrets or OTP codes.

## Free-Tier Limits

- Twilio Trial: SMS only to verified numbers unless the account is upgraded; trial balance and regional restrictions apply.
- Custom HTTP SMS: provider-specific free allowance and sender registration rules apply.
- Google OAuth: free for normal account usage; callback and consent-screen verification rules apply.
- GitHub Actions: monthly private/free runner limits apply; public repositories may receive more generous use.
- Oracle Cloud Always Free: account/VM availability varies; persistent backup and volume retention are your responsibility.
- Cloudflare: free DNS/HTTPS does not include application compute or database hosting.
