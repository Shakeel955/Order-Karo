# Order Karo – Engineering & Product Design Review

Scope: static review of the PHP codebase (276 tracked files), plus a visual check of the live landing and sign-in pages (desktop and 375px mobile). Not done: running the test suite (local PHP has no PDO MySQL/pgsql driver, no DB running), and signed-in screens (customer, counter, kitchen, admin) – I did not log in with the credentials in `credentials.txt`.

## Overall
Strong for a custom no-framework build: clear MVC split, service layer, DB-backed sessions (hashed ids), CSRF on all state-changing routes, HMAC-signed idempotent payment webhooks, rate limiting on auth, audit log, security headers (CSP, HSTS, X-Frame-Options), image uploads validated by content, prepared statements throughout, tests and CI. Money is handled as integer paisa. English + Urdu with RTL.

## Engineering findings (by priority)

### High
1. **Forgeable payment webhook if the secret is unset.** `PaymentService::gatewaySecret()` (app/Services/PaymentService.php:361) falls back to the hard-coded `order-karo-mock-gateway-dev-secret`. If `PAYMENT_GATEWAY_SECRET` is missing in production, anyone can sign a "paid" callback for any order reference. Fix: throw when the secret is empty and `APP_ENV=production` (the validator script checks this, but nothing enforces it at runtime).
2. **CI does not gate on the production validator.** `.github/workflows/ci.yml` runs `validate-production.php … || true`, so it can never fail the build.
3. **Shared-hosting deploy exposes files.** The root `.htaccess` serves any existing file/dir directly (`-f [OR] -d → [L]`). If the project is uploaded to `htdocs` (the InfinityFree/htdocs zips), `/.env`, `/app/…`, `/database/…`, `/storage/…` become downloadable. Point the docroot at `public/`, or add deny rules/`RedirectMatch 404` for everything outside `public`. The `.env` holds a real-length Brevo API key – rotate it if it was ever on such a host.
4. **Secrets and defaults on disk.** `credentials.txt` (admin + demo logins) sits in the project folder; it is git-ignored and not in the zips, but keep it out of backups/shares. Demo accounts must be removed before real use. `.env` has `APP_ENV=development`, `APP_DEBUG=true` – fine locally, never in production (debug prints full stack traces).

### Medium
5. **Two databases to maintain.** `database/migrations` (MySQL, 11 files) vs `migrations-pgsql/001_full_schema.sql` (one squashed file). Schema drift risk; the tests/CI run MariaDB only while production runs Supabase/Postgres. Add Postgres to the CI matrix or pick one engine.
6. **Vercel + PHP community runtime** (`vercel-php@0.7.4`) with DB sessions, file-based storage (`storage/backups`, `public/uploads`) – serverless filesystems are ephemeral, so uploaded menu images and backups will not persist. Use object storage (Supabase Storage/S3) for uploads.
7. **Mock gateway only.** No real JazzCash/Easypaisa/card adapter yet; "pay" pages 404 in production, so online payment is effectively unavailable there. Decide: cash-at-counter only for launch, or build the adapter.
8. **Dynamic SQL fragments** in `CommunicationService.php:206-212` and similar are built from internal column names with bound values – safe today, but fragile; keep column names whitelisted.
9. **Rate limit keyed by IP + identifier** behind Vercel: `Request::ip()` (app/Core/Request.php:105) uses only `REMOTE_ADDR`; behind Vercel's proxy that may be a shared proxy address, so users could be throttled together. Verify, and read the trusted forwarded header if so.
10. **Large classes:** `OrderService` (1,456 lines), `ExportService` (1,098), `MenuService` (831), `PaymentService` (672). Split by responsibility before adding features.

### Low
- CSP allows `'unsafe-inline'` for script and style, and 31 inline `style=` attributes in views; moving to nonces would harden against XSS.
- Unescaped `<?= $var ?>` in views are all ints/booleans/literals (checked) – OK, but prefer `e()` or `(int)` consistently, e.g. the JS config in `counter/new-order.php:178-180`.
- Three zip bundles (~51 MB) in the project root; a `docs` + `Documentation` folder duplication; `IMPLEMENTATION_PLAN.md`, checklists – tidy before handover.
- No dependency manifest (no composer.json) – fine, but no static analysis (PHPStan/Psalm) or code style tooling in CI.

## Product design findings

What works: warm terracotta/sage palette with a proper token system (`tokens.css`), friendly hero with clear primary CTA, concise copy, trust chips, language switcher visible on every page, large (≈48px) inputs and buttons on mobile, good hierarchy on sign-in.

### High
1. **No password show/hide toggle** on sign-in (mobile especially). Add one, plus `autocomplete`/`inputmode` attributes.
2. **Sign-in field label is long and confusing**: "Email, student ID, username or mobile number". Use "Email or ID" with helper text, or detect the type.
3. **Accessibility gaps in CSS:** `focus` styles exist only in `components.css`/`modern.css`; `customer.css`, `admin.css`, `staff.css`, `auth.css` define none, and only `tokens.css` honours `prefers-reduced-motion`. Verify visible focus rings on every control and keyboard flow through checkout. Check contrast of muted text (`--neutral-500 #8D8A82` on `#FBFAF7` ≈ 3.3:1, fails AA for body text) and of the terracotta text (#D16049-range) on white.

### Medium
4. **CSS layering:** five stylesheets per page (`tokens → components → role.css → modern.css`) plus `app.css` for the error/plain layouts, with `modern.css` overriding earlier files. Consolidate; remove `!important` (9 uses) and overridden rules; it will make theming/dark mode and RTL much easier.
5. **RTL is partial:** the admin layout is hard-coded `dir="ltr"` while customer pages switch to RTL; only components/customer CSS has RTL rules. Staff-facing Urdu will look inconsistent.
6. **Landing page is thin:** no menu preview, opening hours, location or pricing cues, and the hero image is a single illustrated burger. Add real food photography, popular items, "how it works" in 3 steps, and a guest "Browse menu" action so people can see the menu before signing up (reduces drop-off).
7. **Only five generic SVG food illustrations** (burger, fries, pizza, drink, dessert) for menu items without photos – menu cards will look repetitive; enforce or encourage real photos in the admin item form.
8. **Dense admin and counter screens:** large 600-line admin CSS with 4 breakpoints; verify tables scroll horizontally on tablets and that the counter (touch-first) uses ≥44px targets and clear status colours that don't rely on colour alone.

### Low
- Language switcher appears as plain links on the landing page but as a segmented control on sign-in – make consistent.
- Add loading/empty/error states with illustration and a primary action; add a "Continue as guest / table QR" path prominently for dine-in.
- Add `<meta name="theme-color">`, PWA manifest and install prompt – the counter already has offline.js, so a manifest would complete it.

## Suggested order of work
1. Enforce gateway secret in production; make CI validator fail the build; lock down docroot/`.htaccess`; rotate the Brevo key.
2. Move uploads/backups to object storage; decide on payment launch scope.
3. Password toggle, sign-in label, focus rings, contrast fixes.
4. Consolidate CSS, fix RTL for admin/staff.
5. Enrich landing page and menu imagery.
6. Refactor large services; add Postgres to CI.
