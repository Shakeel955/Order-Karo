-- 004: payments (SRS 11.1, Payments)

CREATE TABLE payments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    public_id CHAR(32) NOT NULL,
    order_id BIGINT UNSIGNED NOT NULL,
    method VARCHAR(20) NOT NULL,
    status VARCHAR(12) NOT NULL,
    amount_paisa BIGINT NOT NULL,
    amount_received_paisa BIGINT NULL,
    change_due_paisa BIGINT NULL,
    gateway VARCHAR(30) NULL,
    gateway_reference VARCHAR(100) NULL,
    confirmation_type VARCHAR(10) NULL,
    confirmed_by_user_id INT UNSIGNED NULL,
    confirmed_by_name VARCHAR(100) NULL,
    confirmed_at DATETIME NULL,
    reason VARCHAR(200) NULL,
    failure_reason VARCHAR(200) NULL,
    -- Set to the order id when the payment is paid. Unique, so an order can have
    -- exactly one successful payment (P1-PAY-01, BR-14).
    paid_order_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_payment_public (public_id),
    UNIQUE KEY uq_payment_paid_order (paid_order_id),
    KEY idx_payments_order (order_id),
    KEY idx_payments_status (status, created_at),
    KEY idx_payments_reference (gateway, gateway_reference),
    CONSTRAINT fk_payment_order FOREIGN KEY (order_id) REFERENCES orders (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What happened to a payment at the gateway, for tracing (no card data is ever stored, P1-PAY-08).
CREATE TABLE payment_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    payment_id BIGINT UNSIGNED NOT NULL,
    event_type VARCHAR(40) NOT NULL,
    payload LONGTEXT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_pe_payment (payment_id),
    CONSTRAINT fk_pe_payment FOREIGN KEY (payment_id) REFERENCES payments (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
