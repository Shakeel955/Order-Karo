-- 008: Phase 4 - combos, promos, happy hour, loyalty, suppliers and purchasing,
-- expiry batches, wastage, group orders, Urdu fields (added in 006).

CREATE TABLE combos (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    name_ur VARCHAR(160) NULL,
    description VARCHAR(500) NULL,
    price_paisa BIGINT NOT NULL,
    image_path VARCHAR(255) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    sort_order INT NOT NULL DEFAULT 0,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_combo_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A combo line is either a fixed item, or a choice of N items from a category.
CREATE TABLE combo_items (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    combo_id INT UNSIGNED NOT NULL,
    menu_item_id INT UNSIGNED NULL,
    category_id INT UNSIGNED NULL,
    quantity SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    choice_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_combo_items (combo_id),
    CONSTRAINT fk_ci_combo FOREIGN KEY (combo_id) REFERENCES combos (id) ON DELETE CASCADE,
    CONSTRAINT fk_ci_menu_item FOREIGN KEY (menu_item_id) REFERENCES menu_items (id),
    CONSTRAINT fk_ci_category FOREIGN KEY (category_id) REFERENCES menu_categories (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE promo_codes (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    code VARCHAR(40) NOT NULL,
    kind VARCHAR(10) NOT NULL,
    value BIGINT NOT NULL,
    starts_at DATETIME NULL,
    ends_at DATETIME NULL,
    total_use_limit INT NULL,
    per_customer_limit INT NULL,
    minimum_order_paisa BIGINT NOT NULL DEFAULT 0,
    menu_item_id INT UNSIGNED NULL,
    category_id INT UNSIGNED NULL,
    combine_with_account_discount TINYINT(1) NOT NULL DEFAULT 0,
    combine_with_happy_hour TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_promo_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE promo_uses (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    promo_code_id INT UNSIGNED NOT NULL,
    order_id BIGINT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    discount_paisa BIGINT NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_promo_use_order (order_id),
    KEY idx_promo_use_code (promo_code_id),
    CONSTRAINT fk_pu_promo FOREIGN KEY (promo_code_id) REFERENCES promo_codes (id),
    CONSTRAINT fk_pu_order FOREIGN KEY (order_id) REFERENCES orders (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE happy_hours (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    menu_item_id INT UNSIGNED NULL,
    category_id INT UNSIGNED NULL,
    discount_pct TINYINT UNSIGNED NOT NULL,
    days VARCHAR(20) NOT NULL DEFAULT '1,2,3,4,5',
    start_time VARCHAR(5) NOT NULL,
    end_time VARCHAR(5) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The loyalty ledger (P4-LOY-02, BR-06). Balance is the sum of entries and may
-- go below zero only when a refund reverses already-spent points (P4-LOY-05).
CREATE TABLE loyalty_ledger (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    type VARCHAR(16) NOT NULL,
    points INT NOT NULL,
    balance_after INT NOT NULL,
    order_id BIGINT UNSIGNED NULL,
    actor_user_id INT UNSIGNED NULL,
    reason VARCHAR(200) NULL,
    expires_at DATETIME NULL,
    expired_at DATETIME NULL,
    dedupe_key VARCHAR(120) NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_loyalty_dedupe (dedupe_key),
    KEY idx_loyalty_user (user_id, id),
    CONSTRAINT fk_loyalty_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TRIGGER loyalty_no_update BEFORE UPDATE ON loyalty_ledger FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Loyalty ledger is add-only';
CREATE TRIGGER loyalty_no_delete BEFORE DELETE ON loyalty_ledger FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Loyalty ledger is add-only';

CREATE TABLE suppliers (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(120) NOT NULL,
    contact VARCHAR(200) NULL,
    payment_terms VARCHAR(120) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_supplier_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE supplier_items (
    supplier_id INT UNSIGNED NOT NULL,
    stock_item_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (supplier_id, stock_item_id),
    CONSTRAINT fk_si_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers (id) ON DELETE CASCADE,
    CONSTRAINT fk_si_stock FOREIGN KEY (stock_item_id) REFERENCES stock_items (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE stock_batches
    ADD CONSTRAINT fk_batch_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers (id) ON DELETE SET NULL;

CREATE TABLE purchase_orders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    number VARCHAR(20) NOT NULL,
    supplier_id INT UNSIGNED NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'draft',
    note VARCHAR(300) NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    sent_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_po_number (number),
    KEY idx_po_status (status, created_at),
    CONSTRAINT fk_po_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE purchase_order_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    purchase_order_id BIGINT UNSIGNED NOT NULL,
    stock_item_id INT UNSIGNED NOT NULL,
    quantity_milli BIGINT NOT NULL,
    received_milli BIGINT NOT NULL DEFAULT 0,
    expected_unit_cost_paisa BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_poi_po (purchase_order_id),
    CONSTRAINT fk_poi_po FOREIGN KEY (purchase_order_id) REFERENCES purchase_orders (id) ON DELETE CASCADE,
    CONSTRAINT fk_poi_stock FOREIGN KEY (stock_item_id) REFERENCES stock_items (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE goods_received (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    purchase_order_item_id BIGINT UNSIGNED NOT NULL,
    stock_item_id INT UNSIGNED NOT NULL,
    batch_id BIGINT UNSIGNED NULL,
    quantity_milli BIGINT NOT NULL,
    unit_cost_paisa BIGINT NOT NULL DEFAULT 0,
    received_by_user_id INT UNSIGNED NULL,
    received_by_name VARCHAR(100) NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_gr_item (purchase_order_item_id),
    CONSTRAINT fk_gr_poi FOREIGN KEY (purchase_order_item_id) REFERENCES purchase_order_items (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE wastage_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    stock_item_id INT UNSIGNED NULL,
    menu_item_id INT UNSIGNED NULL,
    item_name VARCHAR(100) NOT NULL,
    quantity_milli BIGINT NOT NULL DEFAULT 0,
    quantity_units INT NOT NULL DEFAULT 0,
    reason VARCHAR(16) NOT NULL,
    note VARCHAR(300) NULL,
    reported_by_user_id INT UNSIGNED NULL,
    reported_by_name VARCHAR(100) NULL,
    movement_id BIGINT UNSIGNED NULL,
    reviewed_by_user_id INT UNSIGNED NULL,
    reviewed_by_name VARCHAR(100) NULL,
    reviewed_at DATETIME NULL,
    review_comment VARCHAR(300) NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_wastage_created (created_at),
    KEY idx_wastage_reason (reason, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE group_carts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    public_id CHAR(32) NOT NULL,
    join_code VARCHAR(10) NOT NULL,
    host_user_id INT UNSIGNED NOT NULL,
    table_id INT UNSIGNED NULL,
    table_number VARCHAR(20) NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'open',
    last_activity_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    closed_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_group_public (public_id),
    UNIQUE KEY uq_group_code (join_code),
    KEY idx_group_status (status, last_activity_at),
    CONSTRAINT fk_group_host FOREIGN KEY (host_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE group_members (
    group_id BIGINT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    payment_status VARCHAR(10) NOT NULL DEFAULT 'unpaid',
    paid_order_id BIGINT UNSIGNED NULL,
    joined_at DATETIME NOT NULL,
    PRIMARY KEY (group_id, user_id),
    CONSTRAINT fk_gm_group FOREIGN KEY (group_id) REFERENCES group_carts (id) ON DELETE CASCADE,
    CONSTRAINT fk_gm_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE group_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    group_id BIGINT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    menu_item_id INT UNSIGNED NOT NULL,
    quantity SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    option_ids VARCHAR(255) NOT NULL DEFAULT '',
    note VARCHAR(200) NULL,
    unit_paisa BIGINT NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_group_items (group_id, user_id),
    CONSTRAINT fk_gi_group FOREIGN KEY (group_id) REFERENCES group_carts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
