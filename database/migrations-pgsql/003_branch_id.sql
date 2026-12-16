-- 003: branch-ready schema. Mirrors MySQL 013.

ALTER TABLE users ADD COLUMN branch_id INT NOT NULL DEFAULT 1;
ALTER TABLE cafe_tables ADD COLUMN branch_id INT NOT NULL DEFAULT 1;
ALTER TABLE orders ADD COLUMN branch_id INT NOT NULL DEFAULT 1;
ALTER TABLE payments ADD COLUMN branch_id INT NOT NULL DEFAULT 1;
ALTER TABLE shifts ADD COLUMN branch_id INT NOT NULL DEFAULT 1;
ALTER TABLE stock_items ADD COLUMN branch_id INT NOT NULL DEFAULT 1;
ALTER TABLE stock_batches ADD COLUMN branch_id INT NOT NULL DEFAULT 1;
ALTER TABLE stock_movements ADD COLUMN branch_id INT NOT NULL DEFAULT 1;
ALTER TABLE suppliers ADD COLUMN branch_id INT NOT NULL DEFAULT 1;
ALTER TABLE purchase_orders ADD COLUMN branch_id INT NOT NULL DEFAULT 1;
ALTER TABLE goods_received ADD COLUMN branch_id INT NOT NULL DEFAULT 1;
ALTER TABLE expenses ADD COLUMN branch_id INT NOT NULL DEFAULT 1;
ALTER TABLE daily_closings ADD COLUMN branch_id INT NOT NULL DEFAULT 1;
ALTER TABLE settings ADD COLUMN branch_id INT NOT NULL DEFAULT 1;

CREATE INDEX "idx_orders_branch" ON "orders" (branch_id);
CREATE INDEX "idx_payments_branch" ON "payments" (branch_id);
CREATE INDEX "idx_stock_movements_branch" ON "stock_movements" (branch_id);
CREATE INDEX "idx_expenses_branch" ON "expenses" (branch_id);
CREATE INDEX "idx_shifts_branch" ON "shifts" (branch_id);
