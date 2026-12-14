-- 003: carts, orders and their history (SRS 11.1, Cart and orders)

-- The cart is saved on the server for the signed-in customer (P1-CART-03).
CREATE TABLE carts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cart_user (user_id),
    CONSTRAINT fk_cart_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cart_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    cart_id INT UNSIGNED NOT NULL,
    menu_item_id INT UNSIGNED NOT NULL,
    quantity SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    note VARCHAR(200) NULL,
    option_ids VARCHAR(255) NOT NULL DEFAULT '',
    line_key CHAR(40) NOT NULL,
    added_unit_paisa BIGINT NOT NULL,
    price_accepted TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cart_line (cart_id, menu_item_id, line_key),
    CONSTRAINT fk_ci_cart FOREIGN KEY (cart_id) REFERENCES carts (id) ON DELETE CASCADE,
    CONSTRAINT fk_ci_item FOREIGN KEY (menu_item_id) REFERENCES menu_items (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One counter per day, so order numbers restart each day (BR-13).
CREATE TABLE order_counters (
    order_date DATE NOT NULL,
    last_number INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (order_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE orders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    public_id CHAR(32) NOT NULL,
    number VARCHAR(10) NOT NULL,
    order_date DATE NOT NULL,
    customer_user_id INT UNSIGNED NULL,
    customer_name VARCHAR(100) NULL,
    channel VARCHAR(10) NOT NULL,
    table_id INT UNSIGNED NULL,
    table_number VARCHAR(20) NULL,
    created_by_user_id INT UNSIGNED NULL,
    status VARCHAR(20) NOT NULL,
    payment_method VARCHAR(20) NULL,
    manual_confirmation TINYINT(1) NOT NULL DEFAULT 0,
    subtotal_paisa BIGINT NOT NULL DEFAULT 0,
    discount_paisa BIGINT NOT NULL DEFAULT 0,
    tax_paisa BIGINT NOT NULL DEFAULT 0,
    total_paisa BIGINT NOT NULL DEFAULT 0,
    customer_note VARCHAR(300) NULL,
    is_rush TINYINT(1) NOT NULL DEFAULT 0,
    placed_at DATETIME NOT NULL,
    confirmed_at DATETIME NULL,
    ready_at DATETIME NULL,
    completed_at DATETIME NULL,
    completed_by_user_id INT UNSIGNED NULL,
    cancelled_at DATETIME NULL,
    cancelled_by_user_id INT UNSIGNED NULL,
    cancel_reason VARCHAR(200) NULL,
    expires_at DATETIME NULL,
    unpaid_alerted_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_order_public (public_id),
    UNIQUE KEY uq_order_number (order_date, number),
    KEY idx_orders_status (status, placed_at),
    KEY idx_orders_customer (customer_user_id, placed_at),
    KEY idx_orders_table (table_id, status),
    CONSTRAINT fk_order_customer FOREIGN KEY (customer_user_id) REFERENCES users (id),
    CONSTRAINT fk_order_table FOREIGN KEY (table_id) REFERENCES cafe_tables (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Each line keeps its own copy of name, price, options and source (BR-02).
CREATE TABLE order_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    menu_item_id INT UNSIGNED NULL,
    name VARCHAR(100) NOT NULL,
    unit_price_paisa BIGINT NOT NULL,
    quantity SMALLINT UNSIGNED NOT NULL,
    options_paisa BIGINT NOT NULL DEFAULT 0,
    line_total_paisa BIGINT NOT NULL,
    note VARCHAR(200) NULL,
    fulfilment_source VARCHAR(10) NOT NULL,
    is_counter_shelf TINYINT(1) NOT NULL DEFAULT 0,
    status VARCHAR(10) NOT NULL DEFAULT 'pending',
    started_at DATETIME NULL,
    started_by_user_id INT UNSIGNED NULL,
    ready_at DATETIME NULL,
    ready_by_user_id INT UNSIGNED NULL,
    sort_order INT NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_oi_order (order_id, sort_order),
    CONSTRAINT fk_oi_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE order_item_options (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_item_id BIGINT UNSIGNED NOT NULL,
    group_name VARCHAR(60) NOT NULL,
    option_name VARCHAR(60) NOT NULL,
    price_add_on_paisa BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_oio_item (order_item_id),
    CONSTRAINT fk_oio_item FOREIGN KEY (order_item_id) REFERENCES order_items (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every order and item status change, with who made it and when (P1-ORD-06).
CREATE TABLE order_status_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    order_item_id BIGINT UNSIGNED NULL,
    from_status VARCHAR(20) NULL,
    to_status VARCHAR(20) NOT NULL,
    actor_user_id INT UNSIGNED NULL,
    actor_name VARCHAR(100) NULL,
    actor_role VARCHAR(20) NULL,
    reason VARCHAR(200) NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_osh_order (order_id, created_at),
    CONSTRAINT fk_osh_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Internal staff notes on an order. Customers never see these (COM-01).
CREATE TABLE order_notes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    author_user_id INT UNSIGNED NULL,
    author_name VARCHAR(100) NOT NULL,
    author_role VARCHAR(20) NOT NULL,
    note VARCHAR(500) NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_notes_order (order_id, created_at),
    CONSTRAINT fk_notes_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
