# Order Karo — JSON API reference

The screens are server-rendered; these JSON endpoints power live updates and the
counter/kitchen actions. All paths are relative to the app base path
(e.g. `/order-karo` on XAMPP).

## Conventions

- **Authentication:** the normal signed-in session cookie. Role rules apply exactly
  as on the pages; the wrong role gets `403`, no session gets `401`.
- **CSRF:** every `POST` needs the token from `<meta name="csrf-token">` in the
  `X-CSRF-Token` header (the payment webhook is the one exception — it carries an
  HMAC signature instead).
- **Bodies:** `POST` accepts JSON or form fields. Responses are JSON.
- **Errors:** `{"error": {"code": "...", "message": "...", "fields": {...}}}` with
  `401` unauthenticated, `403` forbidden, `404` not found, `409` business rule
  refused, `419` page expired (CSRF), `422` validation failed.
- **Money** is always whole paisa integers (`total_paisa`), plus a formatted
  string where helpful (`total`: `"Rs 414"`).
- **Times** are ISO 8601 UTC in JSON; pages display Asia/Karachi.

## Live event feed

```
GET /api/live?since=<last-event-id>
```

Any signed-in role. Returns events after the cursor that the caller may see:
staff screens get staff events, customers only their own order events.

```json
{
  "cursor": 128,
  "events": [
    {"id": 127, "type": "order.changed",
     "payload": {"id": 9, "public_id": "…", "number": "A-009", "status": "ready"}}
  ]
}
```

`since=0` (or a cursor at/after the newest event) returns just the current
cursor with no events — the first poll only learns the position. Event types
include `order.changed`, `menu.changed`, `staff.message`, `staff.message.read`,
`handover.added`, `item.reported`, `notification.created`.

Poll intervals used by the screens: customer/counter/kitchen 10 s, Admin 2 s.

## Customer

```
GET  /api/cart                      Current cart with priced lines and problems flags
GET  /api/orders/{token}            Own order status + item statuses (tracking poll)
```

`{token}` is the order's 32-character public id, never the daily number.
Another customer's order returns `404`.

Cart actions also answer JSON when sent with `Accept: application/json`:
`POST /cart/items`, `POST /cart/items/{id}`, `POST /cart/items/{id}/remove`,
`POST /cart/combos`, `POST /cart/empty`, `POST /checkout/accept-price`,
`POST /orders/{token}/cancel`, `POST /menu/items/{id}/favourite`.

Customer account pages (server-rendered, same session/CSRF rules): `GET /wallet`,
`POST /wallet/top-up`, `GET /loyalty`, `GET /notifications`,
`POST /notifications/{id}/read`, `POST /notifications/read-all`, `GET /favourites`,
`GET /orders/{token}/receipt`, `POST /orders/{token}/feedback`,
`POST /orders/{token}/reorder`, `POST /language`, group orders under `/groups`
(create/join/detail/items/pay/close). Checkout `POST /orders` accepts
`payment_method` (`card`, `jazzcash`, `easypaisa`, `wallet`, `cash`, `bank_transfer`),
`promo_code`, `loyalty_points`, `loyalty_free_item` and `scheduled_for`
(pre-order pickup, paid online/wallet only).

## Counter (Order Taker only)

```
GET  /api/counter/queue             Awaiting-payment + Ready orders, oldest first, + unread messages
GET  /api/counter/menu?q=chai       Counter catalog grouped by category
GET  /api/counter/menu?barcode=…    One shelf item, or 404 {"error":… "Item not found …"}
GET  /api/counter/shelf             Quick Add shelf items
POST /api/counter/orders            Create a walk-in order
POST /api/counter/orders/{id}/cash       Take cash {amount_received: "500"} or {amount_received_paisa: 50000}
POST /api/counter/orders/{id}/complete   Complete a Ready order
POST /api/counter/orders/{id}/notes      Internal note {note} (staff only)
POST /api/counter/orders/{id}/call       Call the kitchen {reason}
```

Counter pages/actions also include shift open/close/report (`/counter/shift…`),
PIN set/change (`POST /counter/pin`), cash wallet top-up
(`POST /counter/wallet/top-up`), refund/override-cancel/rush/move-table per order,
table merge/board, receipt print (`GET /counter/orders/{id}/receipt?format=80mm|a4`)
and the offline page (`GET /counter/offline`). Cash acceptance, cash top-ups and
refunds need an open shift and the taker PIN (cash acceptance once per PIN window).

Offline sync (Phase 5):

```
POST /api/counter/offline/sync
{"device_id": "counter-tablet-1", "orders": [
  {"client_order_id": "device-uuid-1", "provisional_number": "OFF-001",
   "sold_at": "2026-12-13T10:15:00Z", "shift_id": 3, "student_id": "2024-0153",
   "table_number": "A3", "amount_received_paisa": 50000,
   "lines": [{"menu_item_id": 4, "option_ids": [], "quantity": 1,
              "unit_price_paisa": 41400, "note": ""}]}]}
```

Orders sync in the order sent. `client_order_id` is the idempotency key: resending
the same batch returns the same final order numbers and creates no duplicates.
Sold prices are kept; stock shortages flag the order Stock problem instead of
dropping it; failures are stored server-side, notified to Admin and returned per order.

Walk-in order body:

```json
{
  "items": [{"menu_item_id": 4, "option_ids": [1, 5], "quantity": 2, "note": "Less spicy"}],
  "customer_name": "Walk-in student",
  "student_id": "2024-0153",
  "table_number": "A3",
  "customer_note": "",
  "amount_received": "700"
}
```

`student_id`, `table_number` and `amount_received` are optional. With
`amount_received` the order is created and paid in one step; the response
includes `order.payment.change_due`. Cash below the total is refused (`409`)
and no order is left half-paid.

## Kitchen (Kitchen Staff; Admin may also act, audited as Admin)

Kitchen pages: `GET /kitchen/stock` (read-only stock/batches/expiry),
`POST /kitchen/stock/{id}/flag-low`, `GET /kitchen/wastage`,
`POST /kitchen/wastage`. Kitchen Staff cannot change quantities.

```
GET  /api/kitchen/board                     Confirmed + Preparing orders with age and wait band
POST /api/kitchen/items/{id}/status         {status: "preparing" | "ready"} — no skipping/reversing
POST /api/kitchen/menu/{id}/sold-out        {sold_out: true|false}
POST /api/kitchen/orders/{id}/call/acknowledge
```

## Table board (Order Taker, Admin)

```
GET /api/tables/board
```

Each table: `state` (`free`, `occupied`, `awaiting_payment`, `ready`),
`status`, `total_paisa`, `order_count`. Students never see this endpoint;
their table view is Free/Occupied only.

## Admin

```
GET /api/admin/orders?status=&channel=&payment_method=&payment=&table=&date=&staff=&customer=&q=
GET /api/admin/orders/{token}        Order detail: items, payments, history, notes
GET /api/admin/presence              Which staff member is on which screen
GET /api/notifications/unread        {"unread": 3}
```

Admin pages (server-rendered): stock/recipes/CSV (`/admin/stock…`), finance
(expenses, reconciliation + online CSV, shifts, wallets/loyalty corrections under
`/admin/finance…`), approvals (`/admin/approvals…`), promotions
(combos/promos/happy-hours under `/admin/promotions…`), purchasing
(suppliers/POs/receiving/wastage review under `/admin/purchasing…`), reports
(`/admin/reports/{report}` with `?from=&to=`, exports
`/admin/reports/{report}/export?format=pdf|xlsx|csv`, schedules and run downloads),
feedback (`/admin/feedback`), insights/fraud (`/admin/insights…`), table QR sheet
(`/admin/tables/qr-sheet`), payment-method switches
(`POST /admin/settings/payment-methods`). Report export filenames contain the
report name and date range, and exported totals equal the screen totals.

## Payment gateway webhook

```
POST /api/payments/webhook/{gateway}
X-Signature: <hex HMAC-SHA256>
Content-Type: application/json

{"reference": "OK-…", "status": "paid" | "failed" | "pending_verification",
 "amount_paisa": 41400, "simulate_result": "paid"}
```

- The signature is `hash_hmac('sha256', canonical_json, PAYMENT_GATEWAY_SECRET)`
  where canonical JSON is the payload with keys sorted, encoded without spaces
  or escaped slashes/unicode. The mock gateway signs exactly this way.
- No session or CSRF token: the signature is the authentication. Forged or
  amount-mismatched callbacks are rejected with `400`.
- Processing is **idempotent**: a repeated "paid" callback returns success and
  creates no second payment or confirmation. A late success after a failure
  confirms the order if it is still awaiting payment. Wallet top-up payments use
  the same webhook and credit the wallet exactly once. `pending_verification`
  holds the payment for the every-minute recheck job and notifies Admin. A paid
  callback for an expired/cancelled order refunds to the student's wallet
  automatically (ledger + refund record) and notifies the student.
- Rate limits: sign-in/OTP/forgot attempts are limited per account/IP and API
  calls per user/IP; excess returns `429` with a clear message. Order placing is
  limited by Admin settings (default 5 orders/10 minutes, max 3 awaiting payment).
- Card numbers, expiry and CVV are never sent to or stored by Order Karo.

The mock gateway's hosted page is `GET /gateway/mock/pay/{reference}`; the
customer returns to `GET /payments/return?reference=…`, and the webhook —
not the return page — is what confirms the order.

## Health

```
GET /health   →   {"ok": true, "time": "2026-12-13 07:35:51"}
```
