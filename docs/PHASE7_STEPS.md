# Phase 7: ERP depth (part 1)

## Owner step first
Supabase SQL editor: run the whole of `docs/supabase-phase7.sql` once (accounting tables, chart of accounts, staff attendance, roster, pay). Until then Admin > Accounting and Admin > Staff and payroll will show an error; everything else is unaffected.

## Built
- **Accounting** (Admin > Accounting): a double-entry journal built automatically from paid orders (cash, wallet, mobile/card), refunds, wallet top-ups, expenses and goods received. Posting is repeatable and never double counts. Shows Profit and loss, Trial balance (debits equal credits) and a Cash book with running balance for any date range. A daily job also posts new entries.
- **Staff** (Admin > Staff and payroll): staff clock in and out from their Profile; the admin plans a roster, sets each person's hourly rate and downloads a monthly payroll CSV.
- **Schema-drift test**: the test suite fails if the MySQL and Postgres migrations create different tables.

## Not yet built
Customer segments and email campaigns (win-back, birthday), custom roles and permissions, running the test suite on Postgres in CI. Cost of goods sold is not journalled yet; profit here is net sales minus recorded expenses.
