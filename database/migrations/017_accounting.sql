CREATE TABLE accounts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    code VARCHAR(10) NOT NULL,
    name VARCHAR(80) NOT NULL,
    type VARCHAR(10) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_account_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE journal_entries (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    entry_date DATE NOT NULL,
    memo VARCHAR(200) NOT NULL,
    source_type VARCHAR(20) NOT NULL,
    source_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_journal_source (source_type, source_id),
    KEY idx_journal_date (entry_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE journal_lines (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    entry_id BIGINT UNSIGNED NOT NULL,
    account_id INT UNSIGNED NOT NULL,
    debit_paisa BIGINT NOT NULL DEFAULT 0,
    credit_paisa BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_jl_entry (entry_id),
    KEY idx_jl_account (account_id),
    CONSTRAINT fk_jl_entry FOREIGN KEY (entry_id) REFERENCES journal_entries (id) ON DELETE CASCADE,
    CONSTRAINT fk_jl_account FOREIGN KEY (account_id) REFERENCES accounts (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO accounts (code, name, type) VALUES
 ('1000', 'Cash in hand', 'asset'), ('1100', 'Mobile wallets and cards (to receive)', 'asset'), ('1200', 'Inventory', 'asset'),
 ('2000', 'Customer wallet balances', 'liability'), ('2100', 'Sales tax payable', 'liability'), ('2200', 'Supplier payables', 'liability'),
 ('4000', 'Sales', 'income'), ('4100', 'Refunds', 'income'),
 ('6000', 'Operating expenses', 'expense');
