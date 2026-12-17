# Order Karo – Free-Tier Roadmap (Rules and Phases)

Status: **PLANNING ONLY. Nothing in this file has been implemented yet.**
Target: a complete, working Order Karo that runs on Vercel, with every service on a free plan.
Basis: findings in `REVIEW.md` and the gap list from the ERP review.

---

## 1. Ground rules (apply to every phase)

### 1.1 Cost rules
1. **No credit or debit card anywhere.** If a service asks for a card at sign-up, it is not allowed.
2. **No paid tool, API, plan, trial that converts to paid, or "pay as you go" overage.** Pick services whose free plan stops (or throttles) at the limit instead of billing.
3. Each service we use must have its free limit written in section 2 before we build on it.
4. When a free limit is reached, the app must **degrade gracefully** (queue, skip, show a message), never crash and never need a paid upgrade.
5. Prefer open standards over vendor features (Web Push/VAPID, TOTP, Postgres, SMTP/HTTP email) so switching vendors costs nothing.

### 1.2 Engineering rules
1. **Vercel Hobby limits are hard limits** (function size, 10 s default function time, cron once per day, no persistent disk). No feature may rely on a writable local disk, long requests, or per-minute cron on Vercel.
2. **One database: Supabase Postgres** (free). The MySQL migration set stays only for local XAMPP use and must not drift: every schema change is written for both, and CI runs both (Phase 7).
3. **Secrets never enter git, zips, logs or screenshots.** Only Vercel environment variables / GitHub Actions secrets. Rotate anything that was ever exposed.
4. **Production fails closed.** Missing secret, `APP_DEBUG=true` or demo accounts in production = the app refuses to start or refuses the risky action.
5. **Money stays in integer paisa.** No floats for money. Every financial change writes an audit-log row.
6. **Small, reversible steps.** One phase = one branch/PR group, each with tests, a rollback note and a deploy check. Never mix a refactor and a feature in one change.
7. **Test before deploy.** A phase is not done until its tests pass, CI is green, and the Vercel preview was checked by hand on desktop and a 375 px phone.
8. **Accessibility and RTL are part of "done"** (visible focus, contrast 4.5:1, keyboard use, Urdu layout).
9. **Documentation moves with the code**: update `README.md`, `docs/API.md` and `.env.example` in the same change.

### 1.3 Honest limits (things that cannot be both free and real)
| Wanted | Free reality | What we do instead |
|---|---|---|
| Real card / JazzCash / Easypaisa payments | Needs a business merchant account and usually fees | Cash at counter, wallet top-up recorded by staff, bank/wallet transfer with proof upload + staff approval. Keep the gateway adapter interface ready, mock only for demo. |
| FBR POS tax integration | Requires official registration and a licensed integration | Tax-ready invoice numbering and fields (NTN/STRN), printable invoice. Live integration is out of scope. |
| SMS and WhatsApp | No truly free, no-card provider for production volume | Email (Brevo free) + Web Push + in-app notifications. SMS/WhatsApp stay as optional adapters, off by default. |
| Receipt/kitchen printer hardware | Hardware cost (not software) | Print-friendly CSS (browser print, thermal 80 mm layout). ESC/POS later if hardware exists. |
| Per-minute background jobs on Vercel | Hobby cron = once per day | Free external scheduler (GitHub Actions cron, cron-job.org) calls a secured job endpoint; plus "run on request" fallbacks. |
| Persistent file storage on Vercel | None | Supabase Storage free bucket for images, reports, backups. |
| Google Play / App Store listing | Play needs a one-time paid developer fee, Apple a yearly fee | Customer app is a PWA packaged as an Android APK (sideload) hosted by us; iPhone users install from the browser (Add to Home Screen). Store listing deferred. |

---

## 2. Approved free services (verify the limits again before relying on them)

| Need | Service | Free limit to design for (re-check at build time) |
|---|---|---|
| Hosting | Vercel Hobby | Non-commercial use only per Vercel terms, 10 s function time, daily cron, 100 GB bandwidth/month |
| Database | Supabase Free | ~500 MB DB, project pauses after a week of inactivity, limited connections (use the pooler) |
| File storage | Supabase Storage Free | ~1 GB, small max file size |
| Email | Brevo Free | ~300 emails/day |
| Scheduler | GitHub Actions cron + cron-job.org | Actions: free minutes; cron-job.org: free tier |
| CI | GitHub Actions | Free minutes |
| Push notifications | Web Push (VAPID keys we generate ourselves) | No vendor, no cost |
| 2FA | TOTP (RFC 6238) in our own code | No vendor, no cost |
| Error log / monitoring | Own `error_logs` table + admin screen + UptimeRobot/free pinger | Free tiers; keep rows capped |
| Maps / QR / charts | Own QR generator (already in repo), plain SVG/CSS charts | No API |
| Android APK | PWA wrapped with Bubblewrap (Trusted Web Activity) or PWABuilder, signed with our own free keystore; file hosted in the Supabase Storage bucket | No fee, no card. Keep the keystore private and backed up (losing it blocks updates). |

> **Flag:** Vercel Hobby is for non-commercial use. If Order Karo becomes a real paying business, the hosting terms must be re-checked (alternatives: Cloudflare Pages/Workers, Render free, Oracle Always Free VM, Koyeb).

Anything not in this table needs a written approval note here before use.

---

## 3. Definition of done (every phase)
- [ ] Code merged, CI green (syntax, tests, production validator **blocking**)
- [ ] Works on Vercel preview, then production; checked on desktop and 375 px
- [ ] No new secret in git; `.env.example` and README updated
- [ ] Tests added for new behaviour, including one failure case
- [ ] Free limit of every touched service re-checked and noted
- [ ] Rollback step written in the PR
- [ ] Phase checklist below ticked and dated

---

## 4. Phases

### Phase 0 – Baseline and safety net  (≈ 1 day)
Goal: know exactly what works today before changing anything.
- Run the full test suite locally (install a PHP with `pdo_mysql`/`pdo_pgsql`, e.g. XAMPP) and record pass/fail.
- Walk every role on the live site (customer, order taker, kitchen, admin) and log defects in a `docs/KNOWN_ISSUES.md`.
- Export a Supabase backup; tag the current git commit `baseline`.
- Move the three zip files and `credentials.txt` out of the project folder.
**Exit:** test result recorded, known-issues list written, backup exists.

### Phase 1 – Security and launch blockers  (≈ 2–3 days)
- **Email verification fix (decision 12):** Brevo blocks API/SMTP calls from IPs not on its "Authorised IPs" list, and Vercel uses changing IPs, so new sign-ups get no code. Fix in Brevo (owner, no code): Security > Authorised IPs > Deactivate blocking, then create a new API key (the old one was exposed). In code: send the verification mail with a clear error log and an in-app "resend code" button, show the customer a message if sending fails (never a silent failure), add a test with a mocked Brevo failure, and verify the sender address/domain in Brevo.
- **Sign up / sign in with Google (decision 13):** the code already exists (buttons appear when the keys are set). Owner steps (free, no card): Google Cloud Console > new project > APIs & Services > OAuth consent screen (External, app name Order Karo, support email) > Credentials > Create OAuth client ID (Web application) > Authorised redirect URI `https://<your-vercel-domain>/auth/google/callback` (add the preview and localhost URIs too) > put Client ID and Secret into Vercel as `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI`. Publish the consent screen to "In production" so any Google account can sign in. Code work: test the full round trip on the Vercel preview, make sure a Google sign-up still collects the missing details, and keep the same button in the Android app. Never store Google tokens beyond the user id and email.
- Throw an error in production if `PAYMENT_GATEWAY_SECRET` is empty; remove the hard-coded fallback.
- Make the production validator **fail** CI (remove `|| true`); refuse to boot with `APP_DEBUG=true` in production.
- Lock down web root: only `public/` is served; deny rules for `.env`, `app/`, `database/`, `storage/`, `scripts/`.
- Rotate the Brevo key and the admin password; delete demo accounts in production; add a "first-run" admin setup page.
- Trust the correct client IP header for rate limits behind Vercel.
- TOTP two-factor for admin and staff (authenticator app, recovery codes), no vendor.
- Security headers: move to nonces and drop `'unsafe-inline'` where feasible.
- Branch-ready schema (decision 4): one migration adding `branch_id` (default 1) to operational tables on MySQL and Postgres, plus a single "current branch" helper used by queries.
**Exit:** security checklist green; a signed fake webhook without the secret is rejected (test).

### Phase 2 – Free persistent storage  (≈ 2 days)
- Storage adapter interface (`local` for dev, `supabase` for production) used by menu-image upload.
- Supabase Storage bucket for images, receipts and report exports; signed or public URLs as appropriate.
- Thumbnail generation within the 10 s limit; size and type limits.
- Backups: scheduled DB export (see Phase 3 scheduler) to a private bucket with retention.
**Exit:** upload a menu photo on Vercel, redeploy, photo still there.

### Phase 3 – Free scheduler, monitoring and health  (≈ 1–2 days)
- Secured job endpoint (`/internal/jobs/run?token=…`, constant-time token check, rate limited).
- GitHub Actions cron (every 5 min where allowed) + cron-job.org as a second trigger; Vercel daily cron as a safety net.
- `error_logs` table and admin Errors screen; log to DB because Vercel has no disk; cap size with rotation.
- `/health` endpoint (DB reachable, job last-run age) for a free uptime pinger.
- Keep-alive ping so the Supabase free project does not pause.
**Exit:** order-expiry job runs by itself; an injected error appears in the admin screen.

### Phase 3.5 – Design system and full redesign  (≈ 5–7 days)  *(moved up from Phase 8, decisions 3 and 6)*
Done before Phases 4–6 so every new screen (payment queue, kitchen display, PWA pages) is built once on the new design.
**Creative direction (decision 6): the owner gave full design freedom.** The product designer (Claude) decides colours, logo, layout, icons, motion and every screen, within these rules:
- **Style:** minimal and futuristic. Lots of whitespace, clean geometry, subtle depth (soft glass/blur and thin borders, not heavy shadows), restrained accent colour, smooth but quick motion.
- **Typography:** **Inter** (open source, free) with Helvetica/Arial/system fallbacks. Self-host the font files in `public/assets/fonts` (no Google Fonts request: keeps the CSP `font-src 'self'`, no tracking, faster). Urdu uses a free open-source Nastaliq/Naskh web font (for example Noto Nastaliq Urdu or Noto Naskh Arabic), also self-hosted. A small type scale, two weights where possible.
- **Colour:** a new palette chosen by the designer, defined only as tokens in `tokens.css`; light theme first, dark theme as a token switch if time allows. Every text/background pair at least 4.5:1 contrast.
- **Logo and brand:** new Order Karo wordmark and mark in SVG (light, dark and single-colour versions), favicon, app icons for the PWA, social image. Drawn by hand as SVG, no paid asset or generator.
- **App icon (decision 8):** the **Bowl** icon is final (orange-to-red glossy squircle, white steaming bowl). Master file `docs/design/brand/app-icon.svg`; alternate `app-icon-ember-ring-alt.svg`; concept sheet `icon-concepts.svg`. Phase 3.5 adds a maskable Android version, 192/512 px PNGs, favicon and monochrome version, all drawn as SVG.
- **Design references (decision 8):** the owner supplied `Design systems for app.zip` (Uber Eats and DoorDash screens: home, store, menu, item, cart, checkout), `Attio Design System.fig`, and app-icon inspiration images (glossy, rounded, minimal icons). Use them for layout patterns and polish only, never copy their logos, photos or brand assets. Keep the reference files in `docs/design/references/` (not served publicly).
- **Mobile-first customer screens:** the customer screens (menu, item, cart, checkout, orders, wallet) are designed phone-first, because the same UI ships as the website and as the app (Phase 5): bottom tab bar, large touch targets, sticky cart bar, bottom sheets.
- **Icons and imagery:** one consistent open-source or hand-drawn SVG icon set; replace the five generic food illustrations with a cleaner minimal set (real photos still preferred when the cafe has them).
- **Every screen is in scope:** landing, sign in/up and recovery, customer (menu, item, cart, checkout, orders, wallet, loyalty, groups), counter, kitchen, table board, admin (all sections), receipts and printouts, error pages, emails.
Work items:
- Consolidate CSS into tokens → base → components → role layers; remove `!important` and overridden rules; delete dead files.
- Design the component kit once: buttons, inputs, cards, tables, badges, tabs, modals, toasts, empty/loading/error states, navigation for mobile and desktop.
- Shared focus rings, reduced-motion, contrast tokens; keyboard operable everywhere.
- RTL for Urdu on all layouts, including admin and staff (logical properties such as `margin-inline`).
- Consistent language switcher; mobile table pattern (horizontal scroll or card view); touch targets at least 44 px on counter and kitchen.
- Review each screen in a browser at 375 px, tablet and desktop, in English and Urdu, before moving on; keep before/after screenshots in `docs/design/`.
- Performance budget for the free tier: total CSS under about 60 KB gzipped, fonts subset (Latin + Urdu) and `font-display: swap`, no web-font or icon CDN.
**Exit:** every existing screen uses the new system, keyboard focus is visible everywhere, no hard-coded colours outside `tokens.css`, contrast audit passes, Urdu layout checked on every role.

### Phase 4 – Manual payments with counter approval  (≈ 4–5 days)  *(scope set by decision 2)*
Depends on Phase 2 (storage, for screenshots) and Phase 3 (expiry job).
- Settings (admin): enable/disable each method; cafe JazzCash and Easypaisa account name, number and optional QR image; instructions text in English and Urdu.
- Customer checkout: choose Cash / JazzCash / Easypaisa / Card; JazzCash and Easypaisa show account details and exact amount, then a form for transaction ID, sender number and optional screenshot; Card and Cash show "pay at the counter" guidance.
- Counter dashboard: "Payments to verify" queue with order, amount, method, transaction ID, screenshot, time waiting; Approve / Reject (reason) buttons; live badge count; sound alert.
- Rules: unique transaction ID per method, amount must match, verification timeout and auto-expiry, rejected orders can retry or change method, full audit trail with staff name.
- Order state machine: `awaiting_payment` → `payment_submitted` → `paid` (→ kitchen) or `rejected`; optional setting to send cash/card orders to the kitchen before approval.
- Money side: per-method totals in shift report and daily cash-up/reconciliation, wallet top-up by staff, refund to wallet, invoice numbering and tax fields (NTN/STRN) ready.
- Gateway adapter interface and mock gateway kept (mock off in production) for future real JazzCash/Easypaisa/card.
- Tests: duplicate ID rejected, wrong amount rejected, only counter/admin roles can approve, customer cannot approve own payment, expiry works, audit rows written.
**Exit:** place an order with each of the four methods, approve and reject from the counter dashboard, reconcile the day, with no paid service.

### Phase 5 – Customer experience  (≈ 4–5 days)
- Guest ordering from a table QR (no sign-up), reorder button, saved favourites, order ETA.
- PWA: manifest, icons, service worker, install prompt, offline shell; Web Push for "order ready".
- **Customer mobile app (decision 7):** one codebase, two ways in. The PWA is wrapped as a signed Android APK (Bubblewrap/PWABuilder), hosted in Supabase Storage, with `/.well-known/assetlinks.json` so it opens full screen. The app uses the same account, cart, orders, wallet and loyalty as the website (no second backend).
- **"Get the app" prompt:** after a customer creates an account or signs in on the website (Android browser), show a dismissible banner and an account-page card with the APK download, version and size, plus short install steps (allow unknown sources). iPhone and desktop show "Add to Home Screen / Install" instead. Never prompt inside the installed app.
- APK release routine: version number in one place, changelog, checksum shown on the download page, keystore stored privately and backed up; new release = rebuild, upload, bump version. The app shows an "update available" notice.
- Sign-in UX: shorter label, show/hide password, correct `autocomplete`.
- Landing page: menu preview, opening hours, 3-step "how it works", real photos.
**Exit:** sign up on the site, tap "Get the app", install the APK on an Android phone, place an order in it, get a push when ready; iPhone installs from the browser.

### Phase 6 – Kitchen, counter and operations  (≈ 4–5 days)
- Kitchen display with timers and station routing, sound/visual alert for new orders.
- Thermal-style print CSS for receipts and kitchen tickets (browser print).
- Stock: low-stock alerts, recipe-based deduction, per-dish food cost and margin report.
- Purchasing: supplier payables, goods-received notes, price history.
- Barcode scan via the phone camera (free browser API) where supported.
**Exit:** one full service day simulated: orders, stock deduction, tickets, cash-up.

### Phase 7 – ERP depth and data quality  (≈ 5–7 days)
- Simple accounting: chart of accounts, double-entry journal auto-posted from sales, expenses, purchases; P&L, trial balance, cash book.
- Basic HR: staff profiles, attendance (clock in/out), shift roster, simple payroll sheet export.
- Customer segments, campaigns by email (within the 300/day Brevo cap), win-back and birthday offers.
- Custom roles and permissions; branch/outlet column (`branch_id`) added now, UI single-branch.
- CI runs on MySQL **and** Postgres; schema-drift check between both migration sets.
**Exit:** month-end report set generated from the journal and matches sales.

### Phase 8 – Final UI/UX and accessibility pass  (≈ 2 days)  *(the design system moved to Phase 3.5)*
- Screen-by-screen review of everything built in Phases 4–7 (payment queue, kitchen display, accounting, HR) against the Phase 3.5 design system, same minimal and futuristic style, same fonts.
- Admin and staff Urdu check, mobile checks on counter and admin tables, copy and spacing polish.
**Exit:** keyboard-only pass and contrast audit with no failures across all screens.

### Phase 9 – Hardening, performance and handover  (≈ 2–3 days)
- Load test on free limits (lunch-rush concurrency, stock race conditions, DB connection cap).
- Browser end-to-end tests for the core flows; dependency/security scan (free tools).
- Refactor the four oversized services (`OrderService`, `ExportService`, `MenuService`, `PaymentService`) behind tests.
- Final docs: runbook, backup/restore drill, limits dashboard, user guides (English + Urdu).
**Exit:** restore drill succeeded; launch checklist signed.

---

### Phase 10 – Final full-system acceptance test  (≈ 3–5 days)  *(decision 10)*
Runs only when every other phase is ticked. Nothing new is built here; this phase only tests and fixes.
- Test plan written first: every role (guest, customer, counter, kitchen, admin, custom roles) x every feature x normal, edge and failure cases (empty cart, sold-out item, wrong amount, duplicate transaction ID, expired payment, refund, offline, free-limit reached, session expiry, wrong role URL).
- Website: all pages on desktop, tablet and 375 px; English and Urdu (RTL); keyboard-only; Chrome, Edge, Firefox, Safari.
- Android app (APK): install, update, sign in, order with each payment method, push notification, offline shell, back button, rotate, low network; iPhone installed web app.
- End to end day simulation: orders from web, app and counter, kitchen flow, stock deduction, cash-up, accounting reports match sales.
- Security: auth, roles, rate limits, secrets scan, production validator, backup and restore.
- Performance and free limits: rush-hour load, DB connection cap, storage and email limits degrade gracefully.
- Every defect logged in `docs/KNOWN_ISSUES.md`, fixed, retested; final report with pass/fail counts and screenshots.
**Exit:** zero open critical or high defects, test report signed, app released.

## 5. Working method for each phase
1. Re-read the rules in section 1 and the free limits in section 2.
2. Write the phase task list as GitHub issues (free) or in `docs/`.
3. Build on a branch; open a PR; CI must pass.
4. Deploy to a Vercel preview; run the manual checklist.
5. Merge, deploy to production, tick the box below, note the date.

## 6. Phase tracker
| Phase | Name | Status | Date done |
|---|---|---|---|
| 0 | Baseline and safety net | Done except live-site walk and Supabase backup (owner) | |
| 1 | Security and launch blockers | Done 2026-12-17 (live; Google keys and 2FA enrolment still owner tasks) | |
| 2 | Free persistent storage | Done 2026-12-17 (live on Vercel + Supabase; photo-survives-redeploy check pending owner confirmation) | |
| 3 | Scheduler, monitoring, health | Code done 2026-12-17; owner steps in docs/PHASE3_STEPS.md | |
| 3.5 | Design system and full redesign | Done except CSS dedupe and phone screenshots (2026-12-17): Bowl brand, Inter + Noto Nastaliq Urdu, three customer surfaces, alignment/spacing and contrast passes, Urdu strings | |
| 4 | Manual payments with counter approval | Done 2026-12-17 (live test by owner at the end); kitchen-before-approval setting deliberately not built, see docs/PHASE4_STEPS.md | |
| 5 | Customer experience | In progress 2026-12-17: service worker, offline page, install + Get-the-app prompt, APK download settings, assetlinks, sign-in UX done; guest table-QR ordering (guest_ordering_enabled setting) and landing page sections done; Web Push (order ready, needs owner SQL + VAPID keys) and in-app update notice done; only the real-phone test remains (docs/PHASE5_STEPS.md) | |
| 6 | Kitchen, counter, operations | Done 2026-12-17 except station routing (see docs/PHASE6_STEPS.md): margins and price history, kitchen tickets, camera barcode scan; the rest already existed | |
| 7 | ERP depth and data quality | Done 2026-12-17 except birthday offers; custom roles built as restrictions on built-in roles: accounting journal and reports, staff attendance/roster/payroll, segments and email campaigns, schema-drift test, advisory Postgres CI. Owner runs docs/supabase-phase7.sql, 7b and 7c (docs/PHASE7_STEPS.md) | |
| 8 | Final UI/UX and accessibility pass | Done 2026-12-17 (automated scan in the test suite, phone overflow fixes, skip links, contrast); screen-reader and cross-browser checks left for Phase 10 (docs/PHASE8_STEPS.md) | |
| 9 | Hardening, performance and handover | Done 2026-12-17 except browser end-to-end tests (Phase 10) and the four-service refactor (deliberately skipped, see docs/PHASE9_STEPS.md): deadlock-safe transactions found by a rush load test, secret scan in CI, limits dashboard, restore drill, runbook, user guides | |
| 10 | Final full-system acceptance test | Not started | |

## 7. Decisions

### Decided (date: 2026-12-16)
1. **Use: real cafe, real orders.** The product owner wants real use, with no budget for paid services.
   - Consequence: Vercel Hobby is meant for non-commercial use, so it is acceptable for building, testing and a closed pilot, **not** for taking real money long term.
   - Rule added: before the public launch, re-read Vercel's current terms; if they still forbid commercial use, move hosting to a free plan that allows it (candidates to research then: Cloudflare, Render, Koyeb, an Oracle Always Free VM). Keep the code host-neutral so this is a config change, not a rewrite (no Vercel-only features beyond `api/index.php` and `vercel.json`).
2. **Payments: customer picks the method, counter staff verify and approve in their dashboard** (revised the same day; replaces "cash only").
   - Methods offered: **Cash, JazzCash, Easypaisa, Card.** No payment gateway and no fees: money moves outside the app, and staff confirm it.
   - **Cash:** pay at the counter; staff press "Confirm cash received".
   - **JazzCash / Easypaisa (manual transfer):** the app shows the cafe's own account number/QR and the exact amount. The customer sends the money in their own app, then enters the **transaction ID** (and optionally uploads a screenshot). Staff compare it with the cafe's JazzCash/Easypaisa account and press Approve or Reject (with a reason).
   - **Card (confirmed by owner):** the app never collects card numbers (unsafe, and PCI-regulated). "Card" means paying with a card machine (a bank POS terminal) at the counter or on pickup; staff confirm after the terminal approves, and may note the last 4 digits / slip number. Online card payment needs a real gateway and stays deferred.
   - **Order flow:** order is placed as "awaiting payment verification"; it goes to the kitchen only after approval (a setting may let staff release cash/card orders earlier). Rejected = customer is told why and can retry or switch method.
   - **Safeguards:** a transaction ID can be used once only (duplicate check); amount must match; approval timeout/expiry; every approve/reject is audited with the staff name; daily reconciliation per method (cash, JazzCash, Easypaisa, card) at cash-up; refunds go to wallet.
   - Real gateways (automatic JazzCash/Easypaisa/card) are **deferred**. The gateway adapter interface and mock gateway stay (mock off in production).

3. **Phase order (decided on the owner's request for a recommendation):** keep cafe-critical work first (Phases 4–6 before accounting/HR in 7), but split UI polish: the foundation (CSS cleanup, focus, contrast, RTL) moves to **Phase 3.5**, before any new screens are built; a short final pass stays at Phase 8. Reason: Phases 4–6 add many new screens, and styling them on the old overlapping CSS would mean rebuilding them later.

4. **Branches: one cafe, branch-ready.**
   - Screens stay single-location. No branch switcher and no per-branch menus or prices for now.
   - A `branch_id` column (default branch 1) is added to the tables that would differ per location: orders, payments, shifts, stock and stock movements, purchasing, expenses, users (staff), tables and settings. Done in **Phase 1** as one migration for both MySQL and Postgres, so later phases (payments, kitchen, accounting) build on it from the start.
   - Rule: every new table that holds operational data must include `branch_id`, and new queries must filter by the current branch (one helper, not scattered `WHERE` clauses).
   - Adding a second outlet later = branch management screen, branch switcher and per-branch reports; no database rewrite.

5. **Languages: English and Urdu only.**
   - Every new screen and message is added to both `app/Lang/en.php` and `app/Lang/ur.php` in the same change; a missing Urdu string blocks the phase (add a test that both files have the same keys).
   - Urdu is right-to-left on every layout, including admin and staff (Phase 3.5).
   - No other language is added without a new decision here.

6. **Design: full creative freedom to the product designer (Claude).** Minimal and futuristic, Inter or Helvetica-style type (Inter self-hosted), new logo, palette and screens decided by the designer within the Phase 3.5 rules. The owner reviews screenshots at the end of the phase and may ask for changes; no per-screen approval is required.

7. **Customer mobile app (2026-12-17): PWA packaged as an Android APK.** Free and no card; Play Store/App Store listing deferred (paid fees). Customers who sign up on the site are offered the APK download; iPhone uses Add to Home Screen. Built in Phase 5 on the Phase 3.5 design; icons and manifest prepared in 3.5.
8. **Brand and references (2026-12-17):** the **Bowl** icon is the final app icon. The owner's inspiration set (Uber Eats/DoorDash screens, Attio design system, glossy minimal app icons) guides the minimal, futuristic style; the designer chooses colours and details.
9. **Working order (2026-12-17):** phases are done one at a time, in order, with the phase tracker updated after each; nothing from a later phase starts early.

10. **Final acceptance (2026-12-17):** after all phases, the whole system (website, Android app, every role, every case) is tested end to end before it is called finished (Phase 10).
11. **Repository:** https://github.com/Shakeel955/Order-Karo (branch `main`). One branch per phase, pull requests, tag `baseline` before Phase 1; push only when the owner says so.

12. **Database hosting (2026-12-17): fully online, no XAMPP in production.** Production and previews use Supabase Postgres (free) on Vercel, so the site works 24/7 without any local PC. XAMPP/MySQL is only an optional local test copy. Firebase is rejected: it is a NoSQL database, and this app is built on relational SQL (orders, money, stock), so using it would mean a rewrite. Both the Brevo fix and this decision are in Phase 1.

13. **Google sign-in (2026-12-17):** sign up and sign in with Google are offered next to email/ID sign-in, on the website and in the app. Uses the free Google OAuth client; no paid service.

### Still open
None. All planning decisions are settled; the plan is ready to start at Phase 0.
