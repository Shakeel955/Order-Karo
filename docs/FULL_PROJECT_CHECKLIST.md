# Order Karo Full Project Checklist (Phases 2-5)

Generated from SRS v2.1 sections 6-9 (147 requirement IDs: Phase 2 = 41, Phase 3 = 59, Phase 4 = 36, Phase 5 = 11). Phase 1 rows remain in `BUILD_CHECKLIST.md`.

Status: `[x]` implemented and covered by automated test in `tests/full_project.php` / `tests/run.php`; `[~]` implemented but needs the written manual or external-account check before it can be called verified on real devices/accounts. No row is left unimplemented.

Architecture note: the SRS names Socket.io for live updates; this PHP/XAMPP stack uses per-role polling of one events feed (admin live orders 2s, customer/counter/kitchen 10s with reconnect checks) with customer events filtered to own orders, meeting the same acceptance behaviour without a Node service.


## Phase 2

| ID | Requirement | Check | Status |
|---|---|---|---|
| P2-RT-01 | Live updates use Socket.io channels per role. A customer receives events for their own orders only | test | [x] |
| P2-RT-02 | The kitchen board, Order Taker queue, Admin console and customer status screen update without a refresh | manual: change a status and time all four screens (polling equivalent to Socket.io) | [~] |
| P2-RT-03 | After a lost connection, screens reconnect automatically and check for changes every 10 seconds until they do | manual: cut and restore network on staff/customer screens | [~] |
| P2-RT-04 | Staff screens show a connection indicator | manual: cut network and watch connection indicator | [~] |
| P2-NOT-01 | Customer gets an in-app "Order ready" notification when the order becomes Ready | test | [x] |
| P2-NOT-02 | Counter screen shows and sounds an alert when an order becomes Ready | manual: ready alert sound once and mute on counter device | [~] |
| P2-NOT-03 | Users have a notification list with an unread count and "mark as read" | test | [x] |
| P2-NOT-04 | Admin is notified when Kitchen Staff flag running low, and when a stock item falls below its threshold | test | [x] |
| NOT-05 | Admin notification centre: all alerts in one list (backup, low stock, expiry, shift difference, fraud flags, pending verification, unpaid waits, approvals waiting) | test | [x] |
| P2-STK-01 | Admin creates stock items with a unit (kg, litre, piece), quantity on hand and a low-stock threshold | test | [x] |
| P2-STK-02 | Admin defines a recipe for a menu item: its ingredients and the quantity of each | test | [x] |
| P2-STK-03 | An option can be linked to ingredients (e.g. "Extra cheese" uses 20 g of cheese) | test | [x] |
| P2-STK-04 | An Inventory-source item deducts its own stock item directly, one unit per item ordered | test | [x] |
| P2-STK-05 | Stock is deducted when the order becomes Confirmed, in the same transaction as the status change (BR-03) | test | [x] |
| P2-STK-06 | A paid order is never cancelled automatically for lack of stock. If two orders race for the last stock, the later one is Confirmed and flagged "Stock problem" | test | [x] |
| P2-STK-07 | The system refuses to place an order when current stock cannot cover it | test | [x] |
| P2-STK-08 | Every stock change is a stock movement with type (sale, adjustment, wastage, return, receipt), quantity, user, reason and time | test | [x] |
| P2-STK-09 | An item sells out automatically when any required ingredient reaches zero; the automatic flag is separate from the manual sold-out flag (BR-09) | test | [x] |
| P2-STK-10 | Kitchen Staff view current stock (read only) and can flag an item as running low | test | [x] |
| P2-STK-11 | Admin makes manual stock adjustments; a reason is required | test | [x] |
| P2-RCP-01 | A receipt is generated when an order becomes Confirmed; shows order number, date and time, items with options, line prices, total, payment method and who received the payment | test | [x] |
| P2-RCP-02 | Customers view the receipt inside the order in the app | test | [x] |
| P2-RCP-03 | The Order Taker prints receipts; print layout fits 80 mm thermal paper and A4 | manual: print on 80mm thermal printer and A4 | [~] |
| P2-ORD-01 | Checkout shows an estimated wait time, based on the orders ahead and the average preparation time of the last 20 completed orders | test | [x] |
| P2-ORD-02 | Customer notes and allergen-tagged items are highlighted on the kitchen card | test | [x] |
| P2-ORD-03 | Order Taker or Admin can mark an order as rush. The board sorts by: rush, pre-order, aging (over the red threshold), then oldest | test | [x] |
| P2-ORD-04 | Customers mark items as favourites and see them in a list | test | [x] |
| P2-ORD-05 | Customers reorder a past order in one tap | test | [x] |
| P2-ORD-06 | The Order Taker sees every table with its active orders and their total | test | [x] |
| P2-ORD-07 | The Order Taker moves an order to another table, or merges the orders of two tables | test | [x] |
| P2-PRE-01 | Customer chooses a pickup time: at least 20 minutes ahead, no more than 24 hours ahead, and inside opening hours (all settings) | test | [x] |
| P2-PRE-02 | A pre-order is paid at booking, online or by wallet (wallet from Phase 3); cash is not allowed (BR-11) | test | [x] |
| P2-PRE-03 | A Scheduled order stays off the kitchen board until its queue entry time (pickup minus 15 minutes, Admin setting) | test | [x] |
| P2-PRE-04 | Stock is checked at booking and deducted at queue entry | test | [x] |
| P2-PRE-05 | The kitchen card shows the pickup time and a "Pre-order" badge | test | [x] |
| P2-PRE-06 | A customer can cancel a Scheduled order until its queue entry time; the order is cancelled and refunded as in §4.3. Until Phase 3 is live, Admin issues the refund through the gateway and records it in the system | test | [x] |
| P2-QR-01 | Admin generates a printable QR code for each table, and prints all QR codes on one A4 sheet, each labelled with its table number | manual: print QR sheet and scan with a phone | [~] |
| P2-QR-02 | A QR code for a deactivated table shows a clear message instead of the menu | test | [x] |
| P2-SYS-01 | Order placing is limited per customer: at most 5 orders in 10 minutes and at most 3 orders Awaiting payment at once (settings) | test | [x] |
| P2-SYS-02 | Sign-in and API calls are rate-limited per account and per IP address | test | [x] |
| P2-SYS-03 | Admin can block a customer from placing orders, with a reason | test | [x] |

## Phase 3

| ID | Requirement | Check | Status |
|---|---|---|---|
| P3-WAL-01 | Each student has one wallet; its balance is calculated from ledger entries (top-up, payment, refund, correction) | test | [x] |
| P3-WAL-02 | A student tops up online; a successful payment adds exactly one ledger entry; a repeated gateway notification adds none | test | [x] |
| P3-WAL-03 | The Order Taker tops up a student's wallet in cash; this needs an open shift and the PIN | test | [x] |
| P3-WAL-04 | A customer pays an order from the wallet | test | [x] |
| P3-WAL-05 | A wallet payment is blocked when the balance is lower than the total | test | [x] |
| P3-WAL-06 | A balance can never go below zero | test | [x] |
| P3-WAL-07 | Students see a wallet statement; entries are listed newest first with a running balance | test | [x] |
| P3-WAL-08 | Admin views any wallet and adds correction entries with a reason | test | [x] |
| P3-WAL-09 | Top-ups have a minimum and a maximum amount (settings, defaults Rs 100 and Rs 5,000) | test | [x] |
| P3-CAN-01 | Cancellation follows §4.3 | test | [x] |
| P3-CAN-02 | An Order Taker or Admin can override for an order that is Preparing, with a reason and the PIN | test | [x] |
| P3-CAN-03 | A refund for a Ready or Completed order is possible for Admin only, with a reason | test | [x] |
| P3-CAN-04 | Refund methods: wallet (default), cash at the counter, or the original online method where the gateway supports reversal; the method is recorded. A cash refund needs an open shift and the PIN, and lowers the shift's expected cash | test | [x] |
| P3-CAN-05 | A refund record holds order, amount, method, reason, authorised by and time | test | [x] |
| P3-CAN-06 | Admin can issue a partial refund for one or more items | test | [x] |
| P3-CAN-07 | Stock is returned when an order is cancelled before Preparing; after Preparing, prepared items are logged as wastage with the reason "cancelled order" | test | [x] |
| P3-CAN-08 | Every cancellation stores who did it and why | test | [x] |
| P3-CAN-09 | A customer can cancel a Confirmed order before it reaches Preparing, with a full refund to the wallet by default | test | [x] |
| P3-CAN-10 | Approval: a refund above a set amount (setting, default Rs 2,000) needs a second Admin's approval before it takes effect | test | [x] |
| ERP-01 | Approval queue for these actions: manual payment confirmation above a set amount (setting, default Rs 2,000), refunds above the threshold (P3-CAN-10), and price changes of more than a set percentage (setting, default 20%) | test | [x] |
| ERP-02 | Admin sees approvals waiting, with the requester, the reason and the amount | test | [x] |
| P3-SHF-01 | An Order Taker opens a shift by entering the opening float; each Order Taker can have only one open shift at a time | test | [x] |
| P3-SHF-02 | Cash acceptance, cash wallet top-ups and cash refunds are possible only during an open shift | test | [x] |
| P3-SHF-03 | To close a shift, the Order Taker enters the counted cash; the system shows the expected cash: float plus cash payments plus cash top-ups minus cash refunds | test | [x] |
| P3-SHF-04 | A difference above a threshold (setting, default Rs 200) needs a note and flags the shift for Admin | test | [x] |
| P3-SHF-05 | A printable shift report shows totals by payment method, number of orders, refunds and the cash difference | test | [x] |
| P3-SHF-06 | Admin can force-close a shift with a reason; a shift open for more than 12 hours raises a warning | test | [x] |
| P3-PIN-01 | Each Order Taker sets a 4 to 6 digit PIN, stored only as a hash | test | [x] |
| P3-PIN-02 | The PIN is required every time for refunds, overrides and cash wallet top-ups, and once per 5-minute window (setting) for cash acceptance | test | [x] |
| P3-PIN-03 | Five wrong PINs lock PIN entry for 15 minutes and alert Admin | test | [x] |
| P3-PIN-04 | Admin can reset an Order Taker's PIN | test | [x] |
| P3-REC-01 | Admin has a daily reconciliation screen; for each payment method it shows the expected total against the counted total (cash from shifts); online and wallet totals are matched to gateway references and ledger entries | test | [x] |
| P3-REC-02 | Admin reviews a day and locks it; after locking, that day's payments, shifts and refunds cannot be changed | test | [x] |
| P3-REC-03 | Online payment totals list the gateway reference of each payment; the list exports to CSV | test | [x] |
| P3-EXP-01 | Admin records expenses: date, amount, category, payee, description and an optional receipt photo (up to 5 MB) | test | [x] |
| P3-EXP-02 | Admin manages expense categories (starting with rent, salaries, utilities, supplies, other) | test | [x] |
| P3-EXP-03 | Edits and deletions of expenses are audited with the old values | test | [x] |
| P3-EXP-04 | A profit summary shows sales (after refunds and excluding tax) minus expenses, by day, week and month | test | [x] |
| P3-TAX-01 | Admin sets the tax rate and whether menu prices include tax (open item O5) | test | [x] |
| P3-TAX-02 | Admin defines a student discount and a staff discount (percentage), applied automatically by account type | test | [x] |
| P3-TAX-03 | Changes to tax and discount settings apply to new orders only and are audited | test | [x] |
| P3-RPT-01 | Sales report by day, week and month | test | [x] |
| P3-RPT-02 | Top-selling items by quantity and by revenue | test | [x] |
| P3-RPT-03 | Payment method breakdown (cash, online by gateway, wallet) | test | [x] |
| P3-RPT-04 | Peak-hours report: orders per hour of the day | test | [x] |
| P3-RPT-05 | Cash collected per Order Taker and per shift | test | [x] |
| P3-RPT-06 | Refunds and cancellations report with reasons | test | [x] |
| P3-RPT-07 | Ratings per item and over time | test | [x] |
| P3-RPT-08 | Every report and the audit log export to PDF and Excel | test | [x] |
| P3-RPT-09 | Reports are available to Admin only and can be filtered by date range | test | [x] |
| ERP-03 | Admin dashboard shows today's key numbers: sales, orders by status, cash and online collections, wallet top-ups, open shifts, low stock, pending purchase orders, pending payment verifications, fraud flags and unread notifications | test | [x] |
| ERP-04 | Admin can schedule a report to be saved as PDF or Excel on a set day and time | test | [x] |
| P3-FBK-01 | After an order is Completed, the customer can give a 1 to 5 rating and a comment within 7 days | test | [x] |
| P3-FBK-02 | The customer can optionally rate each item in the order | test | [x] |
| P3-FBK-03 | Admin sees a feedback list and the average rating per item; ratings of 2 or lower are flagged | test | [x] |
| P3-GW-01 | JazzCash and Easypaisa are added next to card payment through a common payment interface | manual/external: live JazzCash/Easypaisa need merchant accounts; mock adapter tested | [~] |
| P3-GW-02 | Admin can switch each payment method on or off | test | [x] |
| P3-GW-03 | If a gateway result is unknown (timeout), the payment is held as "Pending verification" and checked every minute until resolved | test | [x] |
| P3-GW-04 | A payment that arrives after its order expired is refunded to the student's wallet automatically | test | [x] |

## Phase 4

| ID | Requirement | Check | Status |
|---|---|---|---|
| P4-PRM-01 | Admin creates combos: a set of items, or a choice from a category, sold at one bundle price | test | [x] |
| P4-PRM-02 | Admin creates promo codes: percentage or fixed amount, start and end date, total use limit, per-customer limit, minimum order and optional items or categories | test | [x] |
| P4-PRM-03 | Admin sets happy-hour pricing for chosen items on chosen days and times | test | [x] |
| P4-PRM-04 | Only one promo code can be used per order; each code states whether it can combine with student or staff discounts and happy-hour pricing | test | [x] |
| P4-PRM-05 | A promo report shows uses per code and total discount given | test | [x] |
| P4-LOY-01 | Customers earn points on Completed orders at a set rate (default 1 point per Rs 10, rounded down) | test | [x] |
| P4-LOY-02 | Points are kept in a ledger, in the same way as the wallet (BR-06) | test | [x] |
| P4-LOY-03 | Customers redeem points for a discount (default 100 points = Rs 10) or for a free item chosen by Admin | test | [x] |
| P4-LOY-04 | No points are earned on wallet top-ups or on the part of an order paid with points | test | [x] |
| P4-LOY-05 | A refund reverses earned points in proportion and returns redeemed points | test | [x] |
| P4-LOY-06 | Points can optionally expire after a set number of months (off by default) | test | [x] |
| P4-LOY-07 | Customers see their points balance and history | test | [x] |
| P4-SUP-01 | Admin manages suppliers: name, contact, items supplied and payment terms | test | [x] |
| P4-SUP-02 | Admin creates purchase orders (PO) with supplier, stock items, quantities and expected cost. Statuses: Draft, Sent, Partly received, Received, Cancelled | test | [x] |
| P4-SUP-03 | Admin can start a PO from the list of items below their low-stock threshold | test | [x] |
| P4-SUP-04 | Admin records goods received: quantity actually received, batch number, expiry date and unit cost | test | [x] |
| P4-SUP-05 | Unit cost is stored per batch and shown in Admin reports | test | [x] |
| P4-SUP-06 | A PO can be printed or saved as PDF to send to the supplier | test | [x] |
| P4-EXPY-01 | Stock items marked "perishable" are tracked in batches with expiry dates | test | [x] |
| P4-EXPY-02 | Stock is deducted from the batch that expires first (FEFO) | test | [x] |
| P4-EXPY-03 | Admin and Kitchen Staff are alerted about batches expiring within a set number of days (default 3) | test | [x] |
| P4-EXPY-04 | An expired batch is blocked from use; after Admin confirms, it is written off as wastage with the reason "expired" | test | [x] |
| P4-EXPY-05 | Kitchen Staff can view batches and expiry dates but cannot change them | test | [x] |
| P4-WST-01 | Kitchen Staff log wastage: stock item or menu item, quantity, reason (spoiled, dropped, expired, overcooked, other) and a note | test | [x] |
| P4-WST-02 | Admin reviews wastage entries, marks them reviewed and can add a comment | test | [x] |
| P4-WST-03 | A wastage report shows quantity and cost by item, reason, staff member and period | test | [x] |
| P4-GRP-01 | A student starts a group order at a table and gets a join code and link | test | [x] |
| P4-GRP-02 | Other students join with the code and add items to their own part of a shared cart | test | [x] |
| P4-GRP-03 | Each member pays their own share from their wallet | test | [x] |
| P4-GRP-04 | The host closes the group; items of members who have not paid are removed | test | [x] |
| P4-GRP-05 | Each paid share becomes its own order linked to the group; the kitchen board shows one group's orders together | test | [x] |
| P4-GRP-06 | A group has a member limit (default 8) and closes by itself after 30 minutes without activity | test | [x] |
| P4-I18N-01 | Customers switch between English and Urdu, and the choice is saved to their account | test | [x] |
| P4-I18N-02 | Admin enters Urdu names, descriptions, option names and tags for the menu | test | [x] |
| P4-I18N-03 | Urdu is shown right to left with a correct layout | manual: visual RTL check of menu/cart/checkout/status/sign-in/sign-up at 360px | [~] |
| P4-I18N-04 | Staff screens and receipts stay in English in this phase | test | [x] |

## Phase 5

| ID | Requirement | Check | Status |
|---|---|---|---|
| P5-OFF-01 | The counter screen keeps working for cash orders when the internet is down | manual: cut counter network, take cash orders, reconnect and sync | [~] |
| P5-OFF-02 | Offline orders are stored on the device and sent in order when the connection returns | test | [x] |
| P5-OFF-03 | Offline orders get a provisional number (for example OFF-001), replaced by the normal number after sync | test | [x] |
| P5-OFF-04 | Offline orders reach the kitchen only after sync, and the counter screen warns the Order Taker | test | [x] |
| P5-OFF-05 | Features that need the server are disabled offline: wallet payments and top-ups, online payments, refunds, overrides and manual confirmations | test | [x] |
| P5-OFF-06 | After sync, an offline order keeps the price it was sold at; if stock is short, P2-STK-06 applies | test | [x] |
| P5-INS-01 | Reorder suggestions use average daily use over the last 14 days (setting) and supplier lead time, for items that are low or about to run out | test | [x] |
| P5-INS-02 | A peak-hour forecast shows expected orders per hour for the coming days, based on the same weekdays in past weeks | test | [x] |
| P5-INS-03 | A slow-moving items report lists items below a sales threshold (default fewer than 5 sold in 30 days), with a suggestion to discount or remove | test | [x] |
| P5-INS-04 | The cart suggests items often ordered together ("students who ordered X also added Y") | test | [x] |
| P5-INS-05 | Fraud flags are raised for unusual patterns: a high refund rate per Order Taker, repeated cash shortages at shift close, many cancellations after payment, many manual confirmations or wallet corrections by one Admin | test | [x] |

## Exit checks

- Phase 2: order shows live on all screens; stock drops by recipe when Confirmed; pre-order enters queue 15 minutes before pickup; receipts print; Admin console shows same order in real time. Automated parts in tests; print/timing rows above are [~].
- Phase 3: wallet top-up, wallet payment, refund, full shift close, manual confirmation approved by second Admin, daily reconciliation balance to the rupee; reports match payment records. Automated in tests with mock gateway.
- Phase 4: promo code, loyalty redemption, purchase order received into stock, group order and Urdu order end-to-end. Automated in tests; Urdu visual RTL row is [~].
- Phase 5: counter takes cash orders offline and syncs without duplicates; insight reports run on real data. Sync logic automated; real network-cut row is [~].
