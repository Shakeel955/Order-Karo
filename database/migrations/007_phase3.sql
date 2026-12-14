-- 007: Phase 3 - wallet, refunds, approvals, shifts and PIN, reconciliation,
-- expenses, tax/discount support, feedback, gateways, scheduled reports.

ALTER TABLE payments
    MODIFY order_id BIGINT UNSIGNED NULL,
    MODIFY status VARCHAR(24) NOT NULL,
    ADD COLUMN purpose VARCHAR(16) NOT NULL DEFAULT 'order',
    ADD COLUMN wallet_user_id INT UNSIGNED NULL,
    ADD COLUMN shift_id BIGINT UNSIGNED NULL,
    ADD COLUMN verification_checked_at DATETIME NULL,
    ADD KEY idx_payments_purpose (purpose, status);

CREATE TABLE payment_methods (
    code VARCHAR(20) NOT NULL,
    name VARCHAR(60) NOT NULL,
    is_enabled TINYINT(1) NOT NULL DEFAULT 1,
    sort_order INT NOT NULL DEFAULT 0,
    PRIMARY KEY (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE wallets (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_wallet_user (user_id),
    CONSTRAINT fk_wallet_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The wallet ledger (P3-WAL-01, BR-06). Balance is the sum of entries.
CREATE TABLE wallet_transactions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    wallet_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    type VARCHAR(12) NOT NULL,
    amount_paisa BIGINT NOT NULL,
    balance_after_paisa BIGINT NOT NULL,
    order_id BIGINT UNSIGNED NULL,
    payment_id BIGINT UNSIGNED NULL,
    refund_id BIGINT UNSIGNED NULL,
    shift_id BIGINT UNSIGNED NULL,
    actor_user_id INT UNSIGNED NULL,
    actor_name VARCHAR(100) NULL,
    reason VARCHAR(200) NULL,
    dedupe_key VARCHAR(120) NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_wallet_dedupe (dedupe_key),
    KEY idx_wallet_user (user_id, id),
    KEY idx_wallet_order (order_id),
    CONSTRAINT fk_wt_wallet FOREIGN KEY (wallet_id) REFERENCES wallets (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TRIGGER wallet_tx_no_update BEFORE UPDATE ON wallet_transactions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Wallet ledger is add-only';
CREATE TRIGGER wallet_tx_no_delete BEFORE DELETE ON wallet_transactions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Wallet ledger is add-only';

CREATE TABLE shifts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    status VARCHAR(14) NOT NULL DEFAULT 'open',
    opening_float_paisa BIGINT NOT NULL DEFAULT 0,
    expected_cash_paisa BIGINT NULL,
    counted_cash_paisa BIGINT NULL,
    difference_paisa BIGINT NULL,
    note VARCHAR(300) NULL,
    flagged TINYINT(1) NOT NULL DEFAULT 0,
    opened_at DATETIME NOT NULL,
    closed_at DATETIME NULL,
    closed_by_user_id INT UNSIGNED NULL,
    force_reason VARCHAR(200) NULL,
    long_shift_alerted_at DATETIME NULL,
    open_user_id INT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_shift_one_open (open_user_id),
    KEY idx_shift_user (user_id, opened_at),
    CONSTRAINT fk_shift_user FOREIGN KEY (user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cash_counts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    shift_id BIGINT UNSIGNED NOT NULL,
    counted_cash_paisa BIGINT NOT NULL,
    expected_cash_paisa BIGINT NOT NULL,
    difference_paisa BIGINT NOT NULL,
    counted_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_count_shift (shift_id),
    CONSTRAINT fk_count_shift FOREIGN KEY (shift_id) REFERENCES shifts (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE approvals (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    type VARCHAR(24) NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'waiting',
    requested_by_user_id INT UNSIGNED NOT NULL,
    requested_by_name VARCHAR(100) NULL,
    reason VARCHAR(300) NULL,
    amount_paisa BIGINT NOT NULL DEFAULT 0,
    order_id BIGINT UNSIGNED NULL,
    payload LONGTEXT NULL,
    decided_by_user_id INT UNSIGNED NULL,
    decided_by_name VARCHAR(100) NULL,
    decision_note VARCHAR(300) NULL,
    decided_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_approval_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE refunds (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    payment_id BIGINT UNSIGNED NULL,
    amount_paisa BIGINT NOT NULL,
    method VARCHAR(16) NOT NULL,
    reason VARCHAR(300) NOT NULL,
    status VARCHAR(18) NOT NULL DEFAULT 'completed',
    authorised_by_user_id INT UNSIGNED NULL,
    authorised_by_name VARCHAR(100) NULL,
    shift_id BIGINT UNSIGNED NULL,
    approval_id BIGINT UNSIGNED NULL,
    item_ids VARCHAR(255) NULL,
    dedupe_key VARCHAR(120) NULL,
    created_at DATETIME NOT NULL,
    completed_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_refund_dedupe (dedupe_key),
    KEY idx_refund_order (order_id),
    KEY idx_refund_created (created_at),
    CONSTRAINT fk_refund_order FOREIGN KEY (order_id) REFERENCES orders (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE expense_categories (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(60) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_expense_category (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE expenses (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    expense_date DATE NOT NULL,
    amount_paisa BIGINT NOT NULL,
    category_id INT UNSIGNED NOT NULL,
    payee VARCHAR(120) NULL,
    description VARCHAR(300) NULL,
    receipt_path VARCHAR(255) NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_expense_date (expense_date),
    CONSTRAINT fk_expense_category FOREIGN KEY (category_id) REFERENCES expense_categories (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE daily_closings (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    closing_date DATE NOT NULL,
    totals LONGTEXT NULL,
    note VARCHAR(300) NULL,
    locked_by_user_id INT UNSIGNED NULL,
    locked_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_closing_date (closing_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE feedback (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    rating TINYINT UNSIGNED NOT NULL,
    comment VARCHAR(500) NULL,
    is_flagged TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_feedback_order (order_id),
    KEY idx_feedback_created (created_at),
    CONSTRAINT fk_feedback_order FOREIGN KEY (order_id) REFERENCES orders (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE feedback_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    feedback_id BIGINT UNSIGNED NOT NULL,
    order_item_id BIGINT UNSIGNED NOT NULL,
    menu_item_id INT UNSIGNED NULL,
    item_name VARCHAR(100) NOT NULL,
    rating TINYINT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    KEY idx_fbi_item (menu_item_id),
    CONSTRAINT fk_fbi_feedback FOREIGN KEY (feedback_id) REFERENCES feedback (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE scheduled_reports (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    report_key VARCHAR(40) NOT NULL,
    format VARCHAR(8) NOT NULL DEFAULT 'pdf',
    day_of_week TINYINT UNSIGNED NOT NULL DEFAULT 1,
    time_local VARCHAR(5) NOT NULL DEFAULT '08:00',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    last_run_at DATETIME NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE report_runs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    schedule_id INT UNSIGNED NULL,
    report_key VARCHAR(40) NOT NULL,
    format VARCHAR(8) NOT NULL,
    file_name VARCHAR(255) NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_report_run (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
