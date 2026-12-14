-- 006: Phase 2 - real-time, stock and recipes, receipts, pre-orders, QR, rate limits.
-- Quantities are stored as integer milli-units (1000 = 1 kg / 1 litre / 1 piece)
-- so ledger sums are exact, never floating point (BR-06).

ALTER TABLE orders
    ADD COLUMN scheduled_for DATETIME NULL,
    ADD COLUMN queue_entry_at DATETIME NULL,
    ADD COLUMN is_preorder TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN stock_problem TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN stock_deducted_at DATETIME NULL,
    ADD COLUMN stock_returned_at DATETIME NULL,
    ADD COLUMN refunded_paisa BIGINT NOT NULL DEFAULT 0,
    ADD COLUMN group_id BIGINT UNSIGNED NULL,
    ADD COLUMN promo_code_id INT UNSIGNED NULL,
    ADD COLUMN promo_discount_paisa BIGINT NOT NULL DEFAULT 0,
    ADD COLUMN loyalty_discount_paisa BIGINT NOT NULL DEFAULT 0,
    ADD COLUMN loyalty_points_redeemed INT NOT NULL DEFAULT 0,
    ADD COLUMN account_discount_paisa BIGINT NOT NULL DEFAULT 0,
    ADD COLUMN happy_hour_discount_paisa BIGINT NOT NULL DEFAULT 0,
    ADD COLUMN tax_rate_bp INT NOT NULL DEFAULT 0,
    ADD COLUMN prices_include_tax TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN offline_client_id VARCHAR(64) NULL,
    ADD COLUMN provisional_number VARCHAR(20) NULL,
    ADD UNIQUE KEY uq_order_offline_client (offline_client_id),
    ADD KEY idx_orders_scheduled (status, queue_entry_at);

ALTER TABLE order_items
    ADD COLUMN combo_id INT UNSIGNED NULL,
    ADD COLUMN combo_snapshot LONGTEXT NULL;

ALTER TABLE cart_items
    MODIFY menu_item_id INT UNSIGNED NULL,
    ADD COLUMN combo_id INT UNSIGNED NULL,
    ADD COLUMN combo_choices LONGTEXT NULL;

ALTER TABLE users
    ADD COLUMN order_blocked TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN order_block_reason VARCHAR(200) NULL,
    ADD COLUMN pin_failed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    ADD COLUMN pin_locked_until DATETIME NULL,
    ADD COLUMN pin_verified_until DATETIME NULL;

ALTER TABLE menu_categories ADD COLUMN name_ur VARCHAR(120) NULL;
ALTER TABLE menu_items
    ADD COLUMN name_ur VARCHAR(160) NULL,
    ADD COLUMN description_ur VARCHAR(800) NULL,
    ADD COLUMN stock_item_id INT UNSIGNED NULL;
ALTER TABLE options ADD COLUMN name_ur VARCHAR(120) NULL;
ALTER TABLE item_tags ADD COLUMN name_ur VARCHAR(80) NULL;

CREATE TABLE stock_items (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    unit VARCHAR(10) NOT NULL,
    low_threshold_milli BIGINT NOT NULL DEFAULT 0,
    is_perishable TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    low_notified_at DATETIME NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_stock_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE menu_items
    ADD CONSTRAINT fk_item_stock FOREIGN KEY (stock_item_id) REFERENCES stock_items (id) ON DELETE SET NULL;

CREATE TABLE stock_batches (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    stock_item_id INT UNSIGNED NOT NULL,
    batch_number VARCHAR(60) NOT NULL,
    expiry_date DATE NULL,
    quantity_received_milli BIGINT NOT NULL,
    quantity_remaining_milli BIGINT NOT NULL,
    unit_cost_paisa BIGINT NOT NULL DEFAULT 0,
    supplier_id INT UNSIGNED NULL,
    received_at DATETIME NOT NULL,
    written_off_at DATETIME NULL,
    expiry_alerted_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_batch_item_expiry (stock_item_id, expiry_date),
    CONSTRAINT fk_batch_item FOREIGN KEY (stock_item_id) REFERENCES stock_items (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The stock ledger. On hand is always the sum of movements (P2-STK-08, BR-06).
CREATE TABLE stock_movements (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    stock_item_id INT UNSIGNED NOT NULL,
    batch_id BIGINT UNSIGNED NULL,
    type VARCHAR(12) NOT NULL,
    quantity_milli BIGINT NOT NULL,
    balance_after_milli BIGINT NOT NULL,
    order_id BIGINT UNSIGNED NULL,
    user_id INT UNSIGNED NULL,
    user_name VARCHAR(100) NULL,
    reason VARCHAR(200) NULL,
    dedupe_key VARCHAR(120) NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_movement_dedupe (dedupe_key),
    KEY idx_movement_item (stock_item_id, id),
    KEY idx_movement_order (order_id),
    KEY idx_movement_type (type, created_at),
    CONSTRAINT fk_movement_item FOREIGN KEY (stock_item_id) REFERENCES stock_items (id),
    CONSTRAINT fk_movement_batch FOREIGN KEY (batch_id) REFERENCES stock_batches (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TRIGGER stock_movements_no_update BEFORE UPDATE ON stock_movements FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Stock movements are add-only';
CREATE TRIGGER stock_movements_no_delete BEFORE DELETE ON stock_movements FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Stock movements are add-only';

CREATE TABLE recipes (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    menu_item_id INT UNSIGNED NOT NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_recipe_item (menu_item_id),
    CONSTRAINT fk_recipe_item FOREIGN KEY (menu_item_id) REFERENCES menu_items (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE recipe_ingredients (
    recipe_id INT UNSIGNED NOT NULL,
    stock_item_id INT UNSIGNED NOT NULL,
    quantity_milli BIGINT NOT NULL,
    PRIMARY KEY (recipe_id, stock_item_id),
    CONSTRAINT fk_ri_recipe FOREIGN KEY (recipe_id) REFERENCES recipes (id) ON DELETE CASCADE,
    CONSTRAINT fk_ri_stock FOREIGN KEY (stock_item_id) REFERENCES stock_items (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE option_ingredients (
    option_id INT UNSIGNED NOT NULL,
    stock_item_id INT UNSIGNED NOT NULL,
    quantity_milli BIGINT NOT NULL,
    PRIMARY KEY (option_id, stock_item_id),
    CONSTRAINT fk_oi_option FOREIGN KEY (option_id) REFERENCES options (id) ON DELETE CASCADE,
    CONSTRAINT fk_oi_stock FOREIGN KEY (stock_item_id) REFERENCES stock_items (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE favourites (
    user_id INT UNSIGNED NOT NULL,
    menu_item_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (user_id, menu_item_id),
    CONSTRAINT fk_fav_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_fav_item FOREIGN KEY (menu_item_id) REFERENCES menu_items (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One receipt per confirmed order, snapshotted so re-opening is identical (P2-RCP-01).
CREATE TABLE receipts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    number VARCHAR(30) NOT NULL,
    snapshot LONGTEXT NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_receipt_order (order_id),
    UNIQUE KEY uq_receipt_number (number),
    CONSTRAINT fk_receipt_order FOREIGN KEY (order_id) REFERENCES orders (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE rate_limit_hits (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    bucket_key VARCHAR(120) NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_rate_bucket (bucket_key, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
