-- AvenPay registered phone verification foundation.
-- Creates new tables only. Does not modify existing users or financial tables.
-- OTP values are stored as hashes, never as plaintext.

CREATE TABLE IF NOT EXISTS user_phone_verifications (
    user_id INT NOT NULL,

    verified_phone_number VARCHAR(15) NOT NULL,
    verified_at DATETIME NOT NULL,

    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (user_id),
    KEY idx_phone_verification_number (verified_phone_number),
    KEY idx_phone_verification_date (verified_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE IF NOT EXISTS user_phone_otp_challenges (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,

    user_id INT NOT NULL,
    phone_number VARCHAR(15) NOT NULL,

    code_hash CHAR(64) NOT NULL,

    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    max_attempts TINYINT UNSIGNED NOT NULL DEFAULT 5,

    request_ip_hash CHAR(64) NULL,

    provider_status ENUM('accepted', 'rejected', 'unknown')
        NOT NULL DEFAULT 'unknown',
    provider_http_code SMALLINT UNSIGNED NULL,

    expires_at DATETIME NOT NULL,
    sent_at DATETIME NULL,
    consumed_at DATETIME NULL,
    invalidated_at DATETIME NULL,

    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    KEY idx_phone_otp_user_created (user_id, created_at),
    KEY idx_phone_otp_phone_created (phone_number, created_at),
    KEY idx_phone_otp_ip_created (request_ip_hash, created_at),
    KEY idx_phone_otp_expiry (expires_at),
    KEY idx_phone_otp_active (user_id, consumed_at, invalidated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
