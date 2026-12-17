# Phase 10: acceptance test report (2026-12-17)

Run on a local copy (seeded database, test accounts created through the real sign-up screen) because passwords and logins for the live site are never typed by Claude. Live checks marked "owner" need your own sign-in.

## Passed (browser, local)
Sign-up with email code; wrong and empty/invalid payment details rejected; JazzCash order -> counter verifies (wrong amount blocked, exact amount accepted) -> kitchen Start and Ready -> customer sees Ready with notification badge; sign-in failure message is generic; Urdu right-to-left on the order screen; menu and cart at phone width; 100 GET pages crawled as admin, Order Taker, Kitchen, customer and guest: only expected 404s (`/admin/files` has no index, assetlinks until the APK is set, first-run when already set up).
Automated: 776 tests, 0 failed; 16-way rush load test; secret scan clean.

## Defects found and fixed
1. **Staff buttons showed raw JSON** (kitchen Start/Mark ready, counter Complete/Take cash/Call, notes): forms posted to `/api/...` and always got JSON. Browser form posts now get a redirect back to the screen; scripts still get JSON. Regression tests added.
2. **Customers had no Sign out.** Added at the top of Profile.
3. After sending a transaction ID the order page still offered to pay again; now hidden until the counter decides.
4. Admin item edit preview ignored Supabase/asset image paths.

## New in this phase
- Digital receipt (styled, on screen, no print button) for customers; the receipt is emailed (HTML, plus text) when an order is confirmed, and "Email me this receipt" resends (5 per hour).
- Showcase menu: 22 items in 5 categories with English/Urdu names, descriptions and original illustrations (`public/assets/img/menu/`). Run `docs/supabase-showcase-menu.sql` in Supabase to load them live (safe to repeat).

## Not tested / open (owner or later)
Live manual payments, real-phone APK, push, camera scan, real Brevo delivery of the receipt, Safari/Firefox, screen reader. Urdu: category and tag names (Hot drinks, Veg...) and the order header ("Order A-003", "Ready") still show in English. Counter/admin receipts still use the print layout (thermal printers need it).
