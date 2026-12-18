-- AvenPay MFA foundation
-- Creates new tables only. Does not modify existing account or financial data.

CREATE TABLE IF NOT EXISTS account_mfa (
    account_type ENUM('customer', 'admin') NOT NULL,
    account_id BIGINT UNSIGNED NOT NULL,

    email_verified_at DATETIME NULL,

    totp_secret_encrypted VARCHAR(512) NULL,
    totp_enabled_at DATETIME NULL,
    last_totp_counter BIGINT UNSIGNED NULL,

    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (account_type, account_id),
    KEY idx_account_mfa_email_verified (account_type, email_verified_at),
    KEY idx_account_mfa_totp_enabled (account_type, totp_enabled_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE IF NOT EXISTS mfa_recovery_codes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,

    account_type ENUM('customer', 'admin') NOT NULL,
    account_id BIGINT UNSIGNED NOT NULL,

    code_hash CHAR(64) NOT NULL,
    used_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uniq_mfa_recovery_code (
        account_type,
        account_id,
        code_hash
    ),
    KEY idx_mfa_recovery_account (
        account_type,
        account_id,
        used_at
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE IF NOT EXISTS mfa_email_verification_tokens (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,

    account_type ENUM('customer', 'admin') NOT NULL,
    account_id BIGINT UNSIGNED NOT NULL,

    email VARCHAR(255) NOT NULL,
    token_hash CHAR(64) NOT NULL,

    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,

    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uniq_mfa_email_token_hash (token_hash),
    KEY idx_mfa_email_account (
        account_type,
        account_id,
        used_at
    ),
    KEY idx_mfa_email_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
