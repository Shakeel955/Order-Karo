-- 013: branch-ready schema. Every operational table gets branch_id (default branch 1). One cafe for now; no UI.

ALTER TABLE users ADD COLUMN branch_id INT UNSIGNED NOT NULL DEFAULT 1;
ALTER TABLE cafe_tables ADD COLUMN branch_id INT UNSIGNED NOT NULL DEFAULT 1;
ALTER TABLE orders ADD COLUMN branch_id INT UNSIGNED NOT NULL DEFAULT 1;
ALTER TABLE payments ADD COLUMN branch_id INT UNSIGNED NOT NULL DEFAULT 1;
ALTER TABLE shifts ADD COLUMN branch_id INT UNSIGNED NOT NULL DEFAULT 1;
ALTER TABLE stock_items ADD COLUMN branch_id INT UNSIGNED NOT NULL DEFAULT 1;
ALTER TABLE stock_batches ADD COLUMN branch_id INT UNSIGNED NOT NULL DEFAULT 1;
ALTER TABLE stock_movements ADD COLUMN branch_id INT UNSIGNED NOT NULL DEFAULT 1;
ALTER TABLE suppliers ADD COLUMN branch_id INT UNSIGNED NOT NULL DEFAULT 1;
ALTER TABLE purchase_orders ADD COLUMN branch_id INT UNSIGNED NOT NULL DEFAULT 1;
ALTER TABLE goods_received ADD COLUMN branch_id INT UNSIGNED NOT NULL DEFAULT 1;
ALTER TABLE expenses ADD COLUMN branch_id INT UNSIGNED NOT NULL DEFAULT 1;
ALTER TABLE daily_closings ADD COLUMN branch_id INT UNSIGNED NOT NULL DEFAULT 1;
ALTER TABLE settings ADD COLUMN branch_id INT UNSIGNED NOT NULL DEFAULT 1;

ALTER TABLE orders ADD INDEX idx_orders_branch (branch_id);
ALTER TABLE payments ADD INDEX idx_payments_branch (branch_id);
ALTER TABLE stock_movements ADD INDEX idx_stock_movements_branch (branch_id);
ALTER TABLE expenses ADD INDEX idx_expenses_branch (branch_id);
ALTER TABLE shifts ADD INDEX idx_shifts_branch (branch_id);
