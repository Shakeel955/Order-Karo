-- 011: email-based account verification and password recovery

ALTER TABLE signup_requests ADD COLUMN email VARCHAR(190) NULL AFTER mobile_number;
ALTER TABLE signup_requests ADD INDEX idx_signup_email (email, created_at);

ALTER TABLE otp_codes MODIFY COLUMN mobile_number VARCHAR(16) NULL;
ALTER TABLE otp_codes ADD COLUMN email_address VARCHAR(190) NULL AFTER mobile_number;
ALTER TABLE otp_codes ADD INDEX idx_otp_email_purpose (purpose, email_address, created_at);

ALTER TABLE users ADD UNIQUE KEY uq_users_email (email);
