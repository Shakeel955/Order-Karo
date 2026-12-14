# Order Karo: Implementation Plan

This is the working plan for building Order Karo. It says what is being built, the decisions
behind it, how the code is organised, and the order of work. Progress against each
requirement is tracked in [docs/BUILD_CHECKLIST.md](docs/BUILD_CHECKLIST.md).

Sources:

- `Documentation/Order Karo Software Requirements Specification.pdf` (SRS v2.1, 5 December 2026)
- `Documentation/Order Karo – UI UX Screens.pdf` (25 screens and the design system)

Requirement IDs in these documents (for example `P1-AUTH-08`) refer to the SRS.

## 1. What is being built

A web application for a school or campus cafe with one backend and four role-based front ends:

| Front end | Role | Device |
|---|---|---|
| Customer app | Customer | Phone, 360 px and up |
| Counter | Order Taker | 10-inch tablet or PC |
| Kitchen board | Kitchen Staff | Wall screen or tablet |
| Admin console | Admin | Desktop, 1280 px and up |

The SRS delivers the product in five phases, each with its own exit check. No phase starts
before the previous one passes (SRS section 14). Phase 1 (Core Cafe) contains about 112
requirement rows and is the current target.

## 2. Decisions

| Topic | Decision | Reason |
|---|---|---|
| Backend | Plain PHP 8.1 and up, no framework. Runs on XAMPP's PHP 8.2.12. | Owner's choice |
| Database | MariaDB 10.4 from XAMPP, database `order_karo` | Owner's choice. Already installed and visible in phpMyAdmin. |
| Front end | Server-rendered HTML, plain CSS, vanilla JavaScript. No frameworks and no build step. | Owner's choice |
| Development address | `http://localhost/order-karo/`, served by XAMPP Apache | Owner's choice |
| Card gateway | A mock gateway that behaves like a real one (redirect, return, signed callback) | SRS open item O1: no merchant account yet |
| OTP delivery | A provider interface. The `log` provider writes codes to a log file in development. | SRS open item O2: no SMS or WhatsApp provider yet |
| Google sign-in | Fully implemented, shown only when OAuth credentials are configured | Needs a Google Cloud project |

### Where this differs from the SRS, and what it changes

The SRS recommends React, Node.js with Express, PostgreSQL and Socket.io and says this is a
recommendation, not a requirement. The chosen stack differs in three places:

1. **MariaDB instead of PostgreSQL.** The schema is the same. Three PostgreSQL features are
   replaced: partial unique indexes become a nullable unique column, `RETURNING` becomes a
   second query inside the same transaction, and strict SQL mode is switched on for every
   connection because XAMPP runs without it.
2. **Polling instead of Socket.io.** Screens ask the server for changes on a timer: every 10
   seconds for customer, counter and kitchen screens, and every 2 seconds for the admin
   console. The events come from one event feed, so Phase 2 can add per-role filtering and
   reconnection handling without redesign.
3. **Server-rendered pages instead of React.** Pages are HTML from PHP templates. Live areas
   (order tracking, counter queue, kitchen board, live orders, table board) are drawn by small
   JavaScript modules that read JSON from the API.

## 3. Architecture

### Request flow

```
Browser -> Apache -> public/.htaccess -> public/index.php
       -> Router -> Controller -> Service -> Database (PDO, prepared statements)
       -> HTML page (View) or JSON (API)
```

### Folder layout

```
Order Karo/
├── Documentation/        SRS and UI mockups (not changed)
├── public/               Web root. The only folder Apache serves.
│   ├── index.php         Front controller
│   ├── assets/           css, js, img, fonts
│   └── uploads/          Menu item images
├── app/
│   ├── Core/             Router, Database, Session, Auth, Csrf, Validator, View, AuditLog, ...
│   ├── Services/         Business rules and transactions
│   ├── Controllers/      Page controllers and API controllers
│   ├── Views/            Templates: layouts, pages, partials
│   └── routes.php        Every route with its allowed roles
├── database/
│   ├── migrations/       Numbered SQL files
│   └── seeds/            Demo data for development
├── scripts/              setup, migrate, seed, test, backup, restore
├── storage/              logs, backups (outside the web root)
├── tests/                Plain PHP tests
└── docs/                 Build checklist, API reference
```

### Rules for the code

- **Controllers are thin.** They read input, check access, call one service, and return a
  page or JSON.
- **Services hold the business rules.** Anything that changes money, order status, stock or
  master data runs in a service inside a database transaction, and writes its audit entry in
  the same transaction (P1-AUD-01).
- **All SQL is in prepared statements** with bound values (NFR-06).
- **All output is escaped** by the `e()` helper in templates. JavaScript builds HTML with a
  template helper that escapes every value.
- **Every POST carries a CSRF token**: a hidden field in forms, a header in `fetch` calls.
- **Roles are checked on the server** for every route. A wrong role gets 403 (P1-AUTH-02).
- **Records with history are deactivated, not deleted.** A record that was never used can be
  deleted; the full old record goes to the audit log (ADM-08).
- **Orders are snapshots.** Order items keep their own name, price, options and source; orders
  keep the table number they were placed with (BR-02, BR-17, TBL-02).

### Live updates

Every change that a screen must show writes a row to the `events` table. Screens poll
`GET /api/live?since=<last id>` and redraw only when something new arrives. Customers receive
only events for their own orders (P2-RT-01 is prepared here and completed in Phase 2).

### Background jobs

Unpaid-order expiry (BR-05) and unpaid-order alerts (P1-ADO-08) are run by a small job runner.
It runs from the command line (`scripts\jobs.cmd`, for Windows Task Scheduler) and, if no
scheduler is set up, at the end of a web request at most once every 30 seconds.

## 4. Cross-cutting rules from the SRS

| Rule | How it is applied |
|---|---|
| Money is whole numbers in paisa (BR-01) | `BIGINT` columns, integers in PHP, formatted by one helper |
| Time in UTC, shown in Asia/Karachi (NFR-14) | Stored as UTC `DATETIME`, converted in one helper |
| Daily order numbers (BR-13) | `A-042` style. A counter row per day, incremented in the order transaction. |
| Payment confirmed exactly once (BR-14) | The confirm step updates the row only if it is still pending, and a unique column allows one paid payment per order |
| Balances come from ledgers (BR-06) | Wallet, loyalty and stock tables (later phases) are ledgers with no balance column |
| Audit log is add-only (P1-AUD-02) | Database triggers reject `UPDATE` and `DELETE` on `audit_log` |
| Passwords, OTP codes, reset tokens stored only as hashes (P1-AUTH-06) | bcrypt for passwords and OTP codes, SHA-256 for session ids and reset tokens |
| Sign-in lockout (P1-AUTH-08) | 5 failures lock the account for 15 minutes; every failure is audited |
| Session inactivity (P1-AUTH-07) | 30 minutes for customers, 8 hours for staff; both are settings |
| Session tokens in secure cookies (NFR-06) | HttpOnly, SameSite=Lax, Secure when HTTPS |

## 5. Data model for Phase 1

| Area | Tables |
|---|---|
| Core | `roles`, `users`, `user_identities`, `login_methods`, `user_login_methods`, `otp_codes`, `signup_requests`, `password_resets`, `sessions`, `settings` |
| Menu | `menu_categories`, `menu_items`, `item_tags`, `menu_item_tags`, `option_groups`, `options`, `menu_item_option_groups`, `table_areas`, `cafe_tables` |
| Cart and orders | `carts`, `cart_items`, `orders`, `order_items`, `order_item_options`, `order_status_history`, `order_notes` |
| Payments | `payments`, `payment_events` |
| System | `audit_log`, `events`, `notifications`, `staff_messages`, `order_call_alerts`, `item_reports`, `handover_notes`, `handover_note_reads`, `backup_log`, `messages_log`, `schema_migrations` |

Tables for later phases (wallet, stock, shifts, promotions and so on) are added with their
phase, following SRS section 11.

## 6. Design system

The tokens, type scale, spacing, radii and status colours come from SRS section 12 and the
design-system screen. They live in `public/assets/css/tokens.css` as CSS variables.

- **Colours:** Espresso `#3B2A20`, Coffee `#6F4E37`, Cream `#F5EBDD`, Ivory `#FBF8F3`,
  Terracotta `#B5583A`, Olive `#56662E`, Charcoal `#2B2B2B`, Slate `#5F6B7A`, plus amber for
  the "5 to 10 min" waiting band.
- **Type:** Inter, with the system font stack as fallback. Display 40, H1 32, H2 24, H3 20,
  body 16, small 14, caption 12. Kitchen order numbers and item names are at least 24 px.
- **Shape:** 4 px grid. Radius 8 for inputs and buttons, 12 for cards, 16 for dialogs.
- **Status is never shown by colour alone.** Every badge has an icon and a text label (NFR-10).
- **Controls for later phases are not drawn** until that phase exists. A visible control always
  does something (SRS 12.8).

Shared components (buttons, fields, dialogs, badges, tables, toasts, timelines, empty states,
loading skeletons) are built once in `public/assets/css/components.css` and `public/assets/js/ui/`.

## 7. Milestones

Phase 1 is built as a sequence of working milestones. Each one leaves the application runnable.

| # | Milestone | Covers | Done when |
|---|---|---|---|
| M0 | Scaffold and design system | Folder layout, config, router, sessions, CSRF, layouts, CSS tokens and components, JS helpers | A styled page opens at `localhost/order-karo/` |
| M1 | Database | Migrations runner, Phase 1 schema, seed data, setup script | `scripts\setup.cmd` creates and fills `order_karo` |
| M2 | Accounts and access | Sign-in, sign-up with OTP, forgot password, lockout, sessions, profile, admin user management, login-method switches, CSV import | P1-AUTH-01 to 16, LOG-01 to 07 |
| M3 | Menu and master data | Categories, items, images, option groups, tags, reordering, duplicate, deactivate, restore, delete rules, tables and areas, shelf items, customer menu | ADM-01 to 10, MENU-01 to 07, TBL-01 to 05, CTR-03 to 05 |
| M4 | Ordering | Cart, customise, checkout, place order, tracking, history, cancel, counter walk-in orders, table links | CART-01 to 06, ORD-01 to 12 |
| M5 | Payments and operations | Mock gateway, cash at counter, manual confirmation, payments list, order console, kitchen board, counter queue, table board, Quick Add and barcode | PAY-01 to 12, ADO-01 to 08, KDS-01 to 07, CTR-01, CTR-06 |
| M6 | System and staff communication | Settings, expiry and alert jobs, notifications, audit log page, messages, call alerts, handover notes, presence, backups and restore | SYS-02 to 05, AUD-01 to 03, COM-01 to 07 |
| M7 | Hardening and handover | Automated tests, API reference, accessibility and responsive pass, README, Phase 1 exit check | Phase 1 exit check passes |

## 8. Phases 2-5 (implemented)

All remaining SRS phases are implemented in the same architecture. Requirement-by-requirement
status is in `docs/FULL_PROJECT_CHECKLIST.md` (147 IDs; `[~]` only for manual device/printer
checks and live external accounts).

| Phase | Implemented | Key design choices |
|---|---|---|
| 2. Real-time, stock, pre-orders | Per-role event polling with own-order filtering, notifications + Admin centre, stock/recipes/option ingredients with movement ledger, receipts, rush/favourites/reorder/table move-merge, pre-orders (Scheduled), table QR sheet, rate limits and order blocking | Polling equivalent of Socket.io for PHP/XAMPP: Admin live orders 2s, customer/counter/kitchen 10s, reconnect checks, connection indicator. Stock quantities are integer milli-units (1000 = 1 kg/litre/piece) so ledger sums are exact. QR codes are generated in plain PHP (byte mode, ECC M) with no dependency. |
| 3. Money | Wallet ledger + online/cash top-ups, refunds with approvals, JazzCash/Easypaisa through the common gateway interface, shifts/PIN, reconciliation + day lock, expenses/profit, tax/discounts, reports with PDF/Excel/CSV export + schedules, feedback | Cash only in an open shift with PIN (BR-07). Large Admin refunds, manual confirmations and price changes wait for a second Admin; customer-entitlement refunds execute so a cancellation is never left half-done. Tax defaults to 0% excluding tax until the cafe decides (open item O5), fully configurable. Exports are generated without dependencies (manual PDF/XLSX/CSV). |
| 4. Growth and operations | Combos, promo codes, happy hours, loyalty ledger, suppliers/POs/goods received, batch expiry with FEFO, wastage review, group orders, Urdu customer screens with RTL | One promo per order with combine flags; each discount is its own snapshot line. Loyalty may go below zero only through refund reversal, per SRS. Group members each pay their own share by wallet. Staff screens and receipts stay English. |
| 5. Resilience and insights | Counter offline cash queue with provisional numbers and idempotent sync, reorder suggestions, peak-hour forecast, slow-moving, also-added, fraud flags | Offline orders keep sold prices, sync in order, never drop silently; shortages flag Stock problem. Server-only features are disabled offline with reasons. Fraud flags are review-only, never auto-block. Forecast appears only after 4 weeks of orders. |

External integrations without credentials are adapters, not fakes: card/JazzCash/Easypaisa
use the mock gateway until merchant accounts exist, OTP uses the log provider until an
SMS (or WhatsApp HTTP) provider is configured, and Google buttons appear only with OAuth
credentials. Internal flows are complete and tested with the mock/log providers.

## 9. Verification

- **Automated tests.** `scripts\test.cmd` rebuilds a separate `order_karo_test` database and
  runs `tests/run.php` (Phase 1) plus `tests/full_project.php` (Phases 2-5). Tests call the
  application directly, with no web server. They cover sign-in, role checks, ordering,
  payments, wallet/stock/loyalty ledgers, refunds/approvals, shifts/PIN, reconciliation,
  promos/loyalty/purchasing/expiry/wastage, group orders, Urdu, offline sync idempotency,
  insights/fraud and the delete rules (NFR-11).
- **Requirement checks.** Each row in the build checklist names how it is checked: a test, or
  a manual step written next to it.
- **Screen review.** Each screen is compared with its mockup in a browser at the device width
  in SRS section 12.6.
- **Phase 1 exit check** (SRS section 13): one student signs up, verifies by OTP, orders from a
  table and pays online; another pays cash at the counter; the Admin confirms a bank transfer
  manually; the kitchen prepares both; the Order Taker completes them; the Admin sees both
  orders and payments on the console; a backup restore test passes.

## 10. Assumptions and interpretations

1. **"Hidden" and "deactivated" are different.** A hidden category and its items disappear
   from the customer menu (P1-MENU-01) but can still be sold at the counter. A deactivated
   record cannot be ordered anywhere.
2. **Order number prefix is `A`**, as in every mockup. It is a setting.
3. **Order Taker PIN and shifts are Phase 3** (SRS 7.4) and are now enforced: cash
   acceptance, cash top-ups and cash refunds need an open shift; refunds/overrides/cash
   top-ups need the PIN every time, cash acceptance once per PIN window (BR-07).
4. **Sign-up approval is off by default** (SRS open item O3 proposed default).
5. **Students see Free or Occupied only** on tables (SRS open item O9 proposed default).
6. **The Admin does not take walk-in orders** (SRS open item O11 proposed default). The Admin
   can still take kitchen actions (ADO-06) and mark orders Completed.
7. **The mock gateway is for development and demonstration.** A real gateway is connected by
   adding one adapter class and its credentials; no other code changes.
8. **Image resizing needs the GD extension**, which XAMPP ships switched off. Uploads work
   without it and show the original image. Switching GD on adds the card-sized copies.
9. **The call alert on the kitchen board clears** when kitchen staff acknowledge it or the
   order is completed. The SRS does not say when it ends.
10. **The daily backup** runs from Windows Task Scheduler through `scripts\backup.cmd`, which
    uses XAMPP's `mysqldump` and copies the file to a second location named in `.env`.

## 11. Running the project

```
scripts\setup.cmd      Create the database, run migrations, add demo data (first time)
scripts\migrate.cmd    Apply new migrations
scripts\test.cmd       Rebuild the test database and run the tests
scripts\backup.cmd     Write a backup to storage\backups and the off-site folder
scripts\restore.cmd    Restore a backup into a clean database
scripts\jobs.cmd       Run the background jobs once
```

The app itself is at `http://localhost/order-karo/` whenever XAMPP's Apache and MySQL are running.
