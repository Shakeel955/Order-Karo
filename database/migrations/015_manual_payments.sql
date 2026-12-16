-- Phase 4: manual JazzCash / Easypaisa payments verified by the counter.
ALTER TABLE payment_methods
    ADD COLUMN is_manual TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN account_name VARCHAR(100) NULL,
    ADD COLUMN account_number VARCHAR(40) NULL,
    ADD COLUMN qr_key VARCHAR(255) NULL,
    ADD COLUMN instructions_en TEXT NULL,
    ADD COLUMN instructions_ur TEXT NULL;

ALTER TABLE payments
    ADD COLUMN txn_id VARCHAR(60) NULL,
    ADD COLUMN sender_number VARCHAR(20) NULL,
    ADD COLUMN proof_key VARCHAR(255) NULL,
    ADD COLUMN submitted_at DATETIME NULL;

-- One transaction ID can be used once per method (NULLs are allowed many times).
CREATE UNIQUE INDEX uq_payment_txn ON payments (method, txn_id);
CREATE INDEX idx_payments_submitted ON payments (status, submitted_at);
