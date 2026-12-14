# Phase 1 Build Checklist

Generated from the requirement rows of SRS v2.1, section 5 and 12.10. Any ID not listed in the
SRS is out of scope (SRS Appendix B).

Status: `[ ]` not started, `[~]` in progress, `[x]` done.
"Check" says how the row is verified: **test** (automated test in `tests/`) or **manual**
(step written in the row).

> Update 13 December 2026: Phase 1 implementation completed, then Phases 2-5 were
> completed in the full-project delivery (see `FULL_PROJECT_CHECKLIST.md`). Rows checked by automated
> test are marked `[x]` — `php scripts/test.php` passes the full suite against a rebuilt
> `order_karo_test` database, including the Phase 1 exit-check flows (online payment,
> cash at counter, manual bank-transfer confirmation, kitchen preparation, counter
> completion, admin console, backup restore into a clean database). Rows whose check is
> **manual** are implemented and marked `[~]` until a person runs the written step
> (device widths, Google test account, image uploads, timing the live console).

## 5.1 Accounts and access (AUTH)

| ID | Requirement | Check | Status |
|---|---|---|---|
| P1-AUTH-01 | Sign in with identifier and password, or another enabled method; one generic error | test | [x] |
| P1-AUTH-02 | Access by role; another role's function is refused with 403 | test | [x] |
| P1-AUTH-03 | Admin creates, edits, deactivates, reactivates users; deactivated user cannot sign in; sessions end within a minute | test | [x] |
| P1-AUTH-04 | Import students from CSV (student ID, name, class); invalid rows listed; duplicates skipped | test | [x] |
| P1-AUTH-05 | New password at first sign-in for admin-created accounts; admin reset forces a change | test | [x] |
| P1-AUTH-06 | Passwords and OTP codes stored only as hashes | test | [x] |
| P1-AUTH-07 | Inactivity expiry: 30 min customers, 8 h staff (settings); cart kept | test | [x] |
| P1-AUTH-08 | Lock for 15 min after 5 failed sign-ins; failures audited | test | [x] |
| P1-AUTH-09 | Sign up with verification; duplicates refused with a clear message | test | [x] |
| P1-AUTH-10 | 6-digit OTP, 5 min, once; 5 wrong codes lock 15 min; resend after 60 s, 5 per hour | test | [x] |
| P1-AUTH-11 | Forgot password by mobile, Google or student ID with code; 15 min, once, audited | test | [x] |
| P1-AUTH-12 | Sign-in and sign-up pages follow the design system; labels and inline errors | manual: run an accessibility check on both pages | [~] |
| P1-AUTH-13 | Optional admin approval of new sign-ups; approval audited | test | [x] |
| P1-AUTH-14 | User list with search and filters; every change audited with old and new values | test | [x] |
| P1-AUTH-15 | User changes password, mobile (with OTP) and profile; old mobile stops receiving codes | test | [x] |
| P1-AUTH-16 | Password policy: 8+ chars, letters and digits, not the login identifier | test | [x] |

## 5.2 Login methods (LOG)

| ID | Requirement | Check | Status |
|---|---|---|---|
| LOG-01 | Student ID or username with password, all four roles | test | [x] |
| LOG-02 | Verified mobile number with password | test | [x] |
| LOG-03 | Mobile number with one-time code; only when a provider is configured | test | [x] |
| LOG-04 | Google sign-in; link from profile; one Google account per user; admin can unlink | manual: sign in with a Google test account | [~] |
| LOG-05 | Admin switches each method off for the system and per user; not offered and refused | test | [x] |
| LOG-06 | Every sign-in attempt in the audit log with method, identifier, result, time | test | [x] |
| LOG-07 | Active sessions list; end one or all others; ended session refused | test | [x] |

## 5.3 Admin master data (ADM)

| ID | Requirement | Check | Status |
|---|---|---|---|
| ADM-01 | Create, edit, deactivate master records; audited with old and new; no hard delete of used records | test | [x] |
| ADM-02 | Item image JPG, PNG or WebP up to 2 MB, live preview, resized for cards | manual: upload three types and one oversized file | [~] |
| ADM-03 | Reorder categories and items by drag or up/down; same order for customer and counter | test | [x] |
| ADM-04 | CSV import and export of menu items, users, stock items with row reasons | test | [x] |
| ADM-05 | Duplicate an item: copies options and tags, name gets "(copy)" | test | [x] |
| ADM-06 | Restore a deactivated record; restore audited | test | [x] |
| ADM-07 | Every admin list has search and filters; empty results show a clear message | manual: search and filter each admin list | [~] |
| ADM-08 | Delete only never-used records, with confirmation; full old record in audit; used records offer Deactivate | test | [x] |
| ADM-09 | Category add, edit, reorder, hide, deactivate, delete; a category with items cannot be deleted | test | [x] |
| ADM-10 | Change in-use records without deleting; past orders keep their copies | test | [x] |

## 5.5 Menu (MENU)

| ID | Requirement | Check | Status |
|---|---|---|---|
| P1-MENU-01 | Categories create, edit, reorder, hide; hidden disappears from the customer menu at once | test | [x] |
| P1-MENU-02 | Items need name, price above zero, category and source | test | [x] |
| P1-MENU-03 | Menu grouped by category with image, price, tags; hidden and sold-out items cannot be added | test | [x] |
| P1-MENU-04 | Dietary and allergen tags, several per item, shown on cards and detail | test | [x] |
| P1-MENU-05 | Search by name, filter by category and tag; filters combine; clear empty message | test | [x] |
| P1-MENU-06 | Option groups: single or multiple, required or optional, price add-ons; required groups block adding | test | [x] |
| P1-MENU-07 | Price or option change affects new orders only | test | [x] |

## 5.6 Cart (CART)

| ID | Requirement | Check | Status |
|---|---|---|---|
| P1-CART-01 | Add with options, quantity, note; different options are separate lines | test | [x] |
| P1-CART-02 | Change quantity, edit options, remove lines, empty cart; totals update at once | test | [x] |
| P1-CART-03 | Cart saved on the server; survives sign out, refresh and device change | test | [x] |
| P1-CART-04 | Cart shows line prices, add-ons and total; equals the order total | test | [x] |
| P1-CART-05 | Checkout re-checks every item; customer must accept or remove changed items | test | [x] |
| P1-CART-06 | Table or Counter; a table order needs a table from the Admin list | test | [x] |

## 5.7 Tables (TBL)

| ID | Requirement | Check | Status |
|---|---|---|---|
| P1-TBL-01 | Admin adds, renames, deactivates tables; only active tables can be chosen | test | [x] |
| TBL-01 | Free-text numbers, unique among active and inactive tables | test | [x] |
| TBL-02 | Renaming applies to new orders and the table link; past orders keep the old number; audited | test | [x] |
| TBL-03 | Table board Free, Occupied, Awaiting payment, Ready with total; students see Free or Occupied | test | [x] |
| TBL-04 | Optional table areas; filter by area | test | [x] |

## 5.8 Orders (ORD)

| ID | Requirement | Check | Status |
|---|---|---|---|
| P1-ORD-01 | Place order from a table, pay online or cash at counter; Placed then Awaiting payment; number shown | test | [x] |
| P1-ORD-02 | Order Taker creates walk-in orders with or without a student account; channel and taker recorded | test | [x] |
| P1-ORD-03 | Unique internal ID and short daily number | test | [x] |
| P1-ORD-04 | Order items keep their own name, price, options and source | test | [x] |
| P1-ORD-05 | Status changes follow the lifecycle only; skip or reverse is rejected | test | [x] |
| P1-ORD-06 | Every status change stores who and when; detail shows a timeline | test | [x] |
| P1-ORD-07 | Status screen refreshes every 10 s; customer sees only own orders | manual: change a status and watch the customer screen | [~] |
| P1-ORD-08 | Order history, newest first, with items, total and status | test | [x] |
| P1-ORD-09 | Order Taker queue of Awaiting payment and Ready orders, oldest first | test | [x] |
| P1-ORD-10 | Only a Ready order can be marked Completed | test | [x] |
| P1-ORD-11 | Unpaid orders cancelled automatically after the expiry time with reason "expired" | test | [x] |
| P1-ORD-12 | Customer cancels a Placed or Awaiting payment order; no money moves | test | [x] |

## 5.9 Admin order console (ADO)

| ID | Requirement | Check | Status |
|---|---|---|---|
| ADO-01 | Live list of all orders; changes appear within 2 seconds | manual: place an order and time the console | [~] |
| ADO-02 | Filters by status, channel, payment method and status, table, date, staff, customer | test | [x] |
| ADO-03 | Order detail shows payment fields, items with kitchen status and the full timeline | test | [x] |
| ADO-04 | Payments list with filters; totals equal the sum of the rows | test | [x] |
| ADO-05 | Admin confirms payment manually with a reason; flagged, audited | test | [x] |
| ADO-06 | Admin sees the kitchen board and can take kitchen actions, audited as Admin | test | [x] |
| ADO-07 | Admin cancels or refunds using the section 4.3 rules | test | [x] |
| ADO-08 | Alert when an unpaid order passes the wait setting; one alert per order | test | [x] |

## 5.10 Payments (PAY)

| ID | Requirement | Check | Status |
|---|---|---|---|
| P1-PAY-01 | One payment record per order with method, status, amount, reference, receiver, time | test | [x] |
| P1-PAY-02 | Pay online through one card gateway; sent to the gateway and returns with the result | manual: pay through the mock gateway | [~] |
| P1-PAY-03 | Successful online payment confirms the order within 5 seconds | test | [x] |
| P1-PAY-04 | Failed or abandoned payment leaves the order Awaiting payment; retry allowed | test | [x] |
| P1-PAY-05 | Gateway notifications verified by signature and processed once | test | [x] |
| P1-PAY-06 | Order Taker takes cash by order number and amount; recorded with their ID | test | [x] |
| P1-PAY-07 | Cash screen shows change due; less than the total cannot be submitted | test | [x] |
| P1-PAY-08 | Card details never stored | manual: inspect payments tables after an online payment | [~] |
| P1-PAY-09 | Order Taker sees own cash payments for the day | test | [x] |
| P1-PAY-10 | Admin payments screen; one click opens the order with payment history | manual | [~] |
| P1-PAY-11 | Each payment row shows a gateway reference or a confirming user | test | [x] |
| P1-PAY-12 | Payment method stays visible when the order is Cancelled or Refunded | test | [x] |

## 5.11 Kitchen display (KDS)

| ID | Requirement | Check | Status |
|---|---|---|---|
| P1-KDS-01 | Board of Confirmed and in-progress orders, oldest first; Awaiting payment never appears | test | [x] |
| P1-KDS-02 | Card shows number, table or counter, items with options, notes and age | manual: compare a card with its order | [~] |
| P1-KDS-03 | Every item shows Kitchen or Inventory | test | [x] |
| P1-KDS-04 | Green, amber, red by waiting time with admin thresholds; text label as well | manual: watch a card change band | [~] |
| P1-KDS-05 | Item Pending, Preparing, Ready; first Preparing sets the order Preparing; staff and time stored | test | [x] |
| P1-KDS-06 | Order becomes Ready when every item is Ready | test | [x] |
| P1-KDS-07 | Mark an item sold out and bring it back; leaves the menu within 10 s; confirmed orders unaffected | test | [x] |

## 5.12 Audit log (AUD)

| ID | Requirement | Check | Status |
|---|---|---|---|
| P1-AUD-01 | Entry for every listed action, in the same transaction, with who, role, action, record, old, new, time; no secrets | test | [x] |
| P1-AUD-02 | Entries cannot be edited or deleted from the application or by the app's database account | test | [x] |
| P1-AUD-03 | Admin filters by user, date range, action, record; results paged | test | [x] |

## 5.13 System (SYS)

| ID | Requirement | Check | Status |
|---|---|---|---|
| P1-SYS-02 | Settings screen: expiry, wait thresholds, session timeouts, cafe name, opening hours, login methods | test | [x] |
| P1-SYS-03 | Daily backup with copies kept away from the server; restore into a clean database passes | manual: run backup, then restore into a clean database | [~] |
| P1-SYS-04 | No successful backup for 26 hours raises an admin alert | test | [x] |
| P1-SYS-05 | Customer screens work from 360 px with no sideways scrolling | manual: view each customer screen at 360 px | [~] |

## 5.14 Counter shelf items (CTR)

| ID | Requirement | Check | Status |
|---|---|---|---|
| CTR-01 | Quick Add panel grouped by category with image and price; one tap adds one unit | manual: add shelf items on a 10-inch tablet size | [~] |
| CTR-02 | Stock count and zero-stock block | test (Phase 2 stock) | [x] |
| CTR-03 | Optional barcode, unique among active items; unknown barcode says "Item not found" | test | [x] |
| CTR-04 | "Counter only" or "Counter and app"; counter-only items are not on the customer menu | test | [x] |
| CTR-05 | Admin adds a shelf item in under a minute; appears on Quick Add at once | manual: time the form | [~] |
| CTR-06 | Phase 1 shelf sales recorded without stock deduction and included in payment totals | test | [x] |
| CTR-07 | Shelf sales shown separately in sales and shift reports | test (Phase 3 reports) | [x] |

## 5.15 Staff communication (COM)

| ID | Requirement | Check | Status |
|---|---|---|---|
| COM-01 | Internal order note visible to staff only, with author, role and time | test | [x] |
| COM-02 | Message up to 200 characters to kitchen or counter; banner until read; read time stored | test | [x] |
| COM-03 | "Call" alert for one order: sound and red banner on the kitchen board; audited | test | [x] |
| COM-04 | Kitchen reports an item cannot be made; counter and Admin notified; reason and time stored | test | [x] |
| COM-05 | Handover note shown at the next sign-in; reader must acknowledge | test | [x] |
| COM-06 | Admin searches messages and notes by author, date and order; nothing editable or deletable; audited | test | [x] |
| COM-07 | Admin sees which staff member is on which screen; sign out removes them at once | manual: sign in on two screens and sign out | [~] |
