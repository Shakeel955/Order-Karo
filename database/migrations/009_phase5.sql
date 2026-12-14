-- 009: Phase 5 - offline counter sync and fraud flags.

CREATE TABLE offline_sync_queue (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    client_order_id VARCHAR(64) NOT NULL,
    device_id VARCHAR(64) NULL,
    user_id INT UNSIGNED NOT NULL,
    provisional_number VARCHAR(20) NULL,
    payload LONGTEXT NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'received',
    order_id BIGINT UNSIGNED NULL,
    error VARCHAR(300) NULL,
    sold_at DATETIME NULL,
    received_at DATETIME NOT NULL,
    processed_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_offline_client (client_order_id),
    KEY idx_offline_status (status, received_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fraud_flags (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    rule_key VARCHAR(40) NOT NULL,
    subject_type VARCHAR(20) NOT NULL,
    subject_id INT UNSIGNED NULL,
    subject_name VARCHAR(120) NULL,
    detail VARCHAR(500) NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'new',
    note VARCHAR(300) NULL,
    dedupe_key VARCHAR(140) NOT NULL,
    reviewed_by_user_id INT UNSIGNED NULL,
    reviewed_by_name VARCHAR(100) NULL,
    reviewed_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fraud_dedupe (dedupe_key),
    KEY idx_fraud_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
