# Phase 4: manual payments (JazzCash and Easypaisa)

Customers pay your own JazzCash or Easypaisa account, enter the transaction ID, and the counter approves it. No payment gateway, no fees, no card.

## Owner steps (once, after the deploy)
1. Supabase > SQL Editor > paste the contents of `docs/supabase-phase4.sql` > Run. (It must say Success.)
2. Sign in as admin > Settings. Under **JazzCash: manual payments** (and **Easypaisa**): tick the box, enter the account name and number, optionally upload your QR image, and write the instructions in English and Urdu. Save.
3. Keep **Card** switched off in Payment methods unless you have a real card gateway.

## How it works
- Checkout: customer picks JazzCash or Easypaisa. The next page shows the exact amount, account details and QR. The customer sends the money, then enters the transaction ID, the number they paid from, and optionally a screenshot.
- Counter: the queue shows **Payments to verify**. The staff member checks the money in the cafe's JazzCash/Easypaisa app, types the amount received (it must equal the order total) and presses **Approve**, or gives a reason and presses **Reject**. Admin sees the same list under Payments.
- Approve sends the order to the kitchen. Reject tells the customer why; they can send a new payment or pick another method.
- A transaction ID can be used once per method. Proofs nobody checks within the setting "Submitted payment proof must be checked within" (default 60 min) are rejected automatically by the scheduler.
- Screenshots are stored in the private bucket under `proofs/` and are visible only to counter staff and admins.

## Also included
- The counter (and admin Payments page) beeps and shows a banner when a customer sends a transaction ID.
- Settings now has Business address, NTN and STRN. When set they print on receipts (a receipt with an STRN is titled Sales tax invoice). A manual payment's transaction ID is printed as the payment reference.

## Deliberately not built
Sending cash orders to the kitchen before payment is approved. It would let food be made for an order that is never paid, so it needs your decision first.
