# Phase 8: UI/UX and accessibility pass

## What was checked
- **Automated scan** (`tests/a11y.php`, part of the normal test run): 60+ screens across guest, customer, Order Taker, Kitchen and Admin, English and Urdu. It checks page language, a main heading, duplicate ids, form fields with labels, images with alt text, links and buttons with names, table header cells, ARIA references, and that Urdu pages are right-to-left. Findings fixed: Admin kitchen board had no heading; unlabeled inputs on Finance and Tables; Areas table had no header cells.
- **Phone check**: 20+ admin screens at 375 px for sideways scrolling. Fixed Tables (wide table pushed the page) and stacked the inline filter/add forms on phones (roster, month, dates).
- **Keyboard**: every screen now starts with a "Skip to main content" link (visible on first Tab); focus outlines already existed globally.
- **Contrast**: badge, banner and muted-text pairs are all 4.8:1 or better (needs 4.5:1).

## Not covered (needs a person)
Screen-reader listening test, Safari/Firefox visual check, and Urdu on staff/admin screens (staff screens are English only by design).
