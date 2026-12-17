# Phase 6: kitchen, counter and operations

## Already built in earlier phases (checked, not rebuilt)
Kitchen board with timers and green/amber/red wait bands, alert sound for new orders, stock with low-stock alerts, recipe-based deduction, batches and expiry, wastage log, suppliers, purchase orders, goods received, reorder suggestions, cash-up shifts.

## New in Phase 6
- **Food cost and margins** (Admin > Food cost and margins): cost per dish from its recipe and the latest price paid for each ingredient, margin in Rs and %, plus ingredient price history with the change from the previous delivery. Add recipes and receive purchase orders to fill it.
- **Kitchen ticket printing**: Print ticket on every kitchen card opens an 80mm thermal-style ticket (items, options, notes, allergy warning, no prices). Use the browser print dialog.
- **Camera barcode scan**: Counter > New order > Scan with camera (appears only in browsers that support it, such as Chrome on Android). Camera permission is now allowed for this site only.

## Not built
Station routing (separate screens per kitchen station) needs a station column on menu categories and a Supabase SQL step; say if you want it.
