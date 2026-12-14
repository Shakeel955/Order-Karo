-- 001: accounts, login methods, verification codes, sessions and settings (SRS 11.1, Core)

CREATE TABLE roles (
    code VARCHAR(20) NOT NULL,
    name VARCHAR(40) NOT NULL,
    PRIMARY KEY (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    role VARCHAR(20) NOT NULL,
    full_name VARCHAR(100) NOT NULL,
    class_name VARCHAR(50) NULL,
    student_id VARCHAR(30) NULL,
    username VARCHAR(30) NULL,
    mobile_number VARCHAR(16) NULL,
    mobile_verified_at DATETIME NULL,
    email VARCHAR(190) NULL,
    password_hash VARCHAR(255) NULL,
    must_change_password TINYINT(1) NOT NULL DEFAULT 0,
    approval_status VARCHAR(10) NOT NULL DEFAULT 'approved',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    is_blocked TINYINT(1) NOT NULL DEFAULT 0,
    blocked_reason VARCHAR(200) NULL,
    language VARCHAR(2) NOT NULL DEFAULT 'en',
    pin_hash VARCHAR(255) NULL,
    failed_sign_ins TINYINT UNSIGNED NOT NULL DEFAULT 0,
    locked_until DATETIME NULL,
    otp_locked_until DATETIME NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    deactivated_at DATETIME NULL,
    PRIMARY KEY (id),
    -- One account per student ID, per username and per verified mobile number (BR-16).
    UNIQUE KEY uq_users_student_id (student_id),
    UNIQUE KEY uq_users_username (username),
    UNIQUE KEY uq_users_mobile (mobile_number),
    KEY idx_users_role_active (role, is_active),
    KEY idx_users_approval (approval_status),
    CONSTRAINT fk_users_role FOREIGN KEY (role) REFERENCES roles (code),
    CONSTRAINT fk_users_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sign-in methods linked to an account, for example a Google account (LOG-04).
CREATE TABLE user_identities (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    provider VARCHAR(20) NOT NULL,
    provider_user_id VARCHAR(191) NOT NULL,
    email VARCHAR(190) NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_identity (provider, provider_user_id),
    KEY idx_identity_user (user_id),
    CONSTRAINT fk_identity_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The sign-in methods the Admin can switch on or off (LOG-05).
CREATE TABLE login_methods (
    code VARCHAR(30) NOT NULL,
    name VARCHAR(60) NOT NULL,
    description VARCHAR(160) NOT NULL DEFAULT '',
    is_enabled TINYINT(1) NOT NULL DEFAULT 1,
    sort_order INT NOT NULL DEFAULT 0,
    PRIMARY KEY (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-user overrides: a method switched off for one user (LOG-05).
CREATE TABLE user_login_methods (
    user_id INT UNSIGNED NOT NULL,
    method_code VARCHAR(30) NOT NULL,
    is_enabled TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (user_id, method_code),
    CONSTRAINT fk_ulm_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_ulm_method FOREIGN KEY (method_code) REFERENCES login_methods (code) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A sign-up waiting for verification. The account is created only after it succeeds (P1-AUTH-09).
CREATE TABLE signup_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    full_name VARCHAR(100) NOT NULL,
    class_name VARCHAR(50) NULL,
    student_id VARCHAR(30) NULL,
    mobile_number VARCHAR(16) NULL,
    password_hash VARCHAR(255) NULL,
    via VARCHAR(10) NOT NULL DEFAULT 'otp',
    google_sub VARCHAR(191) NULL,
    google_email VARCHAR(190) NULL,
    channel VARCHAR(10) NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_signup_mobile (mobile_number, created_at),
    KEY idx_signup_student (student_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One-time codes. Only the hash of the code is stored (P1-AUTH-06).
CREATE TABLE otp_codes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    purpose VARCHAR(20) NOT NULL,
    channel VARCHAR(10) NOT NULL,
    mobile_number VARCHAR(16) NOT NULL,
    user_id INT UNSIGNED NULL,
    subject_id BIGINT UNSIGNED NULL,
    code_hash VARCHAR(255) NOT NULL,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    expires_at DATETIME NOT NULL,
    consumed_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_otp_mobile (mobile_number, purpose, created_at),
    KEY idx_otp_user (user_id, purpose, created_at),
    CONSTRAINT fk_otp_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A password reset in progress (P1-AUTH-11).
CREATE TABLE password_resets (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    method VARCHAR(20) NOT NULL,
    otp_code_id BIGINT UNSIGNED NULL,
    token_hash CHAR(64) NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_reset_token (token_hash),
    KEY idx_reset_user (user_id, created_at),
    CONSTRAINT fk_reset_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Signed-in sessions. id is the SHA-256 hash of the session id in the cookie.
CREATE TABLE sessions (
    id CHAR(64) NOT NULL,
    user_id INT UNSIGNED NULL,
    screen VARCHAR(20) NULL,
    ip_address VARCHAR(45) NOT NULL DEFAULT '',
    user_agent VARCHAR(255) NOT NULL DEFAULT '',
    payload MEDIUMTEXT NOT NULL,
    last_activity_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    revoked_at DATETIME NULL,
    revoked_by INT UNSIGNED NULL,
    PRIMARY KEY (id),
    KEY idx_sessions_user (user_id, last_activity_at),
    KEY idx_sessions_activity (last_activity_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Admin-changeable settings, as JSON (P1-SYS-02).
CREATE TABLE settings (
    setting_key VARCHAR(60) NOT NULL,
    setting_value LONGTEXT NOT NULL,
    updated_by INT UNSIGNED NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
