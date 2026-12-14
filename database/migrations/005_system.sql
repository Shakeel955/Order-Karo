-- 005: audit log, live events, notifications, staff communication and backups (SRS 11.1, System)

CREATE TABLE audit_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    actor_user_id INT UNSIGNED NULL,
    actor_name VARCHAR(100) NULL,
    actor_role VARCHAR(20) NULL,
    action VARCHAR(60) NOT NULL,
    record_type VARCHAR(40) NULL,
    record_id VARCHAR(64) NULL,
    old_value LONGTEXT NULL,
    new_value LONGTEXT NULL,
    ip_address VARCHAR(45) NULL,
    created_at DATETIME(3) NOT NULL,
    PRIMARY KEY (id),
    KEY idx_audit_created (created_at),
    KEY idx_audit_action (action, created_at),
    KEY idx_audit_record (record_type, record_id),
    KEY idx_audit_actor (actor_user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The audit log is add-only (P1-AUD-02): the database itself refuses changes and deletes.
CREATE TRIGGER audit_log_no_update BEFORE UPDATE ON audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The audit log is add-only';
CREATE TRIGGER audit_log_no_delete BEFORE DELETE ON audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The audit log is add-only';

-- The live event feed that screens poll.
CREATE TABLE events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    type VARCHAR(40) NOT NULL,
    audience VARCHAR(20) NOT NULL,
    user_id INT UNSIGNED NULL,
    payload LONGTEXT NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_events_audience (audience, id),
    KEY idx_events_user (user_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    type VARCHAR(40) NOT NULL,
    audience VARCHAR(20) NOT NULL DEFAULT 'admin',
    user_id INT UNSIGNED NULL,
    order_id BIGINT UNSIGNED NULL,
    dedupe_key VARCHAR(100) NULL,
    title VARCHAR(160) NOT NULL,
    body VARCHAR(500) NOT NULL,
    link VARCHAR(255) NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    read_by_user_id INT UNSIGNED NULL,
    read_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_notification_dedupe (dedupe_key),
    KEY idx_notifications_list (audience, is_read, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Short messages between the counter and the kitchen (COM-02).
CREATE TABLE staff_messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    sender_user_id INT UNSIGNED NOT NULL,
    sender_name VARCHAR(100) NOT NULL,
    sender_role VARCHAR(20) NOT NULL,
    to_screen VARCHAR(10) NOT NULL,
    body VARCHAR(200) NOT NULL,
    read_at DATETIME NULL,
    read_by_user_id INT UNSIGNED NULL,
    read_by_name VARCHAR(100) NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_messages_screen (to_screen, read_at, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A "Call" alert asking the kitchen for one order (COM-03).
CREATE TABLE order_call_alerts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    requested_by_user_id INT UNSIGNED NULL,
    requested_by_name VARCHAR(100) NOT NULL,
    reason VARCHAR(100) NOT NULL,
    created_at DATETIME NOT NULL,
    acknowledged_at DATETIME NULL,
    acknowledged_by_user_id INT UNSIGNED NULL,
    PRIMARY KEY (id),
    KEY idx_call_order (order_id, acknowledged_at),
    CONSTRAINT fk_call_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kitchen reports that an item cannot be made right now (COM-04).
CREATE TABLE item_reports (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    menu_item_id INT UNSIGNED NULL,
    item_name VARCHAR(100) NOT NULL,
    reason VARCHAR(100) NOT NULL,
    reported_by_user_id INT UNSIGNED NULL,
    reported_by_name VARCHAR(100) NOT NULL,
    created_at DATETIME NOT NULL,
    resolved_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_reports_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A note left for the person on the next shift (COM-05).
CREATE TABLE handover_notes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    author_user_id INT UNSIGNED NOT NULL,
    author_name VARCHAR(100) NOT NULL,
    author_role VARCHAR(20) NOT NULL,
    audience VARCHAR(20) NOT NULL,
    body VARCHAR(500) NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_handover_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE handover_note_reads (
    note_id BIGINT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    read_at DATETIME NOT NULL,
    PRIMARY KEY (note_id, user_id),
    CONSTRAINT fk_hnr_note FOREIGN KEY (note_id) REFERENCES handover_notes (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every backup attempt (P1-SYS-03, P1-SYS-04).
CREATE TABLE backup_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    started_at DATETIME NOT NULL,
    finished_at DATETIME NULL,
    status VARCHAR(10) NOT NULL,
    file_name VARCHAR(255) NULL,
    file_size BIGINT NULL,
    offsite_location VARCHAR(255) NULL,
    message VARCHAR(500) NULL,
    trigger_type VARCHAR(10) NOT NULL,
    PRIMARY KEY (id),
    KEY idx_backup_started (started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- OTP messages sent through the provider, with their delivery status (NFR-13, NFR-16).
-- The code itself is never stored here.
CREATE TABLE messages_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    channel VARCHAR(10) NOT NULL,
    recipient VARCHAR(16) NOT NULL,
    purpose VARCHAR(20) NOT NULL,
    provider VARCHAR(20) NOT NULL,
    status VARCHAR(10) NOT NULL,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    provider_message_id VARCHAR(100) NULL,
    error VARCHAR(255) NULL,
    created_at DATETIME NOT NULL,
    sent_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_msglog_created (created_at),
    KEY idx_msglog_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
