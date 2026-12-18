-- AvenPay phone OTP atomic rate-limit counters.
-- Separate keyed windows for account, phone and IP.
-- Does not modify existing customer or financial tables.

CREATE TABLE IF NOT EXISTS user_phone_otp_rate_limits (
    scope_type ENUM('account', 'phone', 'ip') NOT NULL,
    scope_hash CHAR(64) NOT NULL,

    window_started_at DATETIME NOT NULL,
    request_count INT UNSIGNED NOT NULL DEFAULT 0,

    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (scope_type, scope_hash),
    KEY idx_phone_otp_rate_updated (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
