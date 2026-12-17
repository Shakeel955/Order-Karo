# Phase 7: ERP depth (part 1)

## Owner step first
Supabase SQL editor: run the whole of `docs/supabase-phase7.sql` once (accounting tables, chart of accounts, staff attendance, roster, pay). Until then Admin > Accounting and Admin > Staff and payroll will show an error; everything else is unaffected.

## Built
- **Accounting** (Admin > Accounting): a double-entry journal built automatically from paid orders (cash, wallet, mobile/card), refunds, wallet top-ups, expenses and goods received. Posting is repeatable and never double counts. Shows Profit and loss, Trial balance (debits equal credits) and a Cash book with running balance for any date range. A daily job also posts new entries.
- **Staff** (Admin > Staff and payroll): staff clock in and out from their Profile; the admin plans a roster, sets each person's hourly rate and downloads a monthly payroll CSV.
- **Schema-drift test**: the test suite fails if the MySQL and Postgres migrations create different tables.

## Campaigns (second SQL step)
Run `docs/supabase-phase7b.sql` in Supabase once (adds the "offers by email" choice and the campaign log). Customers tick Profile > Send me offers by email. Admin > Campaigns shows the customer groups (all, win-back, new, loyal), sends an email to one group, and keeps a log. It sends at most 200 campaign emails a day so the free Brevo plan (300/day) always has room for sign-up codes. Only opted-in customers are ever emailed. Birthday offers are not built (no birthday is collected).

## CI on Postgres
The workflow now has a second job that runs the whole suite on Postgres. It is advisory (it will not block pushes) until it passes; check the Actions tab on GitHub.

## Not built
Custom roles and permissions (they touch every screen's access check; recommended after the final acceptance test unless you need them now). Cost of goods is not journalled.
