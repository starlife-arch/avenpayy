-- AvenPay KYC and wallet-ID screening
-- Schema migration for the merchant KYC workflow.
-- Apply to staging first. Do not execute in production until staging verification
-- and explicit production approval are complete.
-- Existing wallet_id values remain historical and are reserved.
-- New active wallet IDs are represented by wallet reservations.

CREATE TABLE merchant_kyc_submissions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT NOT NULL,
    version_no INT UNSIGNED NOT NULL,
    entity_type ENUM('individual','sole_proprietor','registered_company') NOT NULL,
    legal_name VARCHAR(200) NOT NULL,
    trading_name VARCHAR(200) DEFAULT NULL,
    business_activity VARCHAR(500) NOT NULL,
    contact_email VARCHAR(255) NOT NULL,
    contact_phone VARCHAR(20) NOT NULL,
    status ENUM('pending_review','approved','rejected','resubmission_required') NOT NULL DEFAULT 'pending_review',
    submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_kyc_user_version (user_id, version_no),
    KEY idx_kyc_user_status (user_id, status),
    KEY idx_kyc_status_submitted (status, submitted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE merchant_kyc_documents (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    submission_id BIGINT UNSIGNED NOT NULL,
    document_type VARCHAR(50) NOT NULL,
    original_filename VARCHAR(255) NOT NULL,
    storage_key VARCHAR(190) NOT NULL,
    detected_mime VARCHAR(100) NOT NULL,
    file_size_bytes BIGINT UNSIGNED NOT NULL,
    sha256 CHAR(64) NOT NULL,
    uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_kyc_document_storage_key (storage_key),
    KEY idx_kyc_documents_submission (submission_id),
    CONSTRAINT fk_kyc_documents_submission FOREIGN KEY (submission_id)
        REFERENCES merchant_kyc_submissions (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE merchant_kyc_reviews (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    submission_id BIGINT UNSIGNED NOT NULL,
    admin_id INT NOT NULL,
    action ENUM('approved','rejected','resubmission_required','additional_information_requested') NOT NULL,
    reason TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_kyc_reviews_submission (submission_id, created_at),
    KEY idx_kyc_reviews_admin (admin_id),
    CONSTRAINT fk_kyc_reviews_submission FOREIGN KEY (submission_id)
        REFERENCES merchant_kyc_submissions (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE merchant_name_screenings (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    settlement_id INT NOT NULL,
    revision_no INT UNSIGNED NOT NULL,
    merchant_name_snapshot VARCHAR(100) NOT NULL,
    normalized_name VARCHAR(200) NOT NULL,
    name_sha256 CHAR(64) NOT NULL,
    status ENUM('pending_review','approved','rejected','superseded') NOT NULL DEFAULT 'pending_review',
    flags_json LONGTEXT DEFAULT NULL,
    screened_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_by INT DEFAULT NULL,
    reviewed_at DATETIME DEFAULT NULL,
    review_reason TEXT DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_merchant_screening_revision (settlement_id, revision_no),
    KEY idx_merchant_screening_status (status, screened_at),
    KEY idx_merchant_screening_hash (name_sha256)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE wallet_id_reservations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT NOT NULL,
    wallet_id VARCHAR(50) NOT NULL,
    normalized_wallet_id VARCHAR(50) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    reservation_type ENUM('legacy','customer_request') NOT NULL,
    status ENUM('legacy_reserved','pending_review','approved','rejected','retired') NOT NULL,
    flags_json LONGTEXT DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_by INT DEFAULT NULL,
    reviewed_at DATETIME DEFAULT NULL,
    review_reason TEXT DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_wallet_normalized_global (normalized_wallet_id),
    UNIQUE KEY uq_wallet_owner_reservation (user_id, id),
    KEY idx_wallet_reservation_user (user_id, created_at),
    KEY idx_wallet_reservation_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO wallet_id_reservations (user_id,wallet_id,normalized_wallet_id,reservation_type,status)
SELECT id,wallet_id,UPPER(REGEXP_REPLACE(CAST(wallet_id AS CHAR),'[^A-Za-z0-9]','')),'legacy','legacy_reserved'
FROM users
WHERE wallet_id IS NOT NULL AND TRIM(wallet_id) <> ''
  AND REGEXP_REPLACE(CAST(wallet_id AS CHAR),'[^A-Za-z0-9]','') <> '';

ALTER TABLE users
    ADD COLUMN active_wallet_reservation_id BIGINT UNSIGNED DEFAULT NULL,
    ADD UNIQUE KEY uq_users_active_wallet_reservation (active_wallet_reservation_id),
    ADD KEY idx_users_active_wallet_owner (id, active_wallet_reservation_id),
    ADD CONSTRAINT fk_users_active_wallet_reservation_owner
        FOREIGN KEY (id, active_wallet_reservation_id)
        REFERENCES wallet_id_reservations (user_id, id)
        ON UPDATE RESTRICT ON DELETE RESTRICT;

CREATE TABLE approved_funding_phones (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT NOT NULL,
    phone_number VARCHAR(15) NOT NULL,
    status ENUM('pending_review','approved','revoked') NOT NULL DEFAULT 'pending_review',
    requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_by INT DEFAULT NULL,
    reviewed_at DATETIME DEFAULT NULL,
    review_reason TEXT DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_funding_phone_user (user_id, phone_number),
    KEY idx_funding_phone_status (status, requested_at),
    KEY idx_funding_phone_number (phone_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE paybill_reconciliation (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    trans_id VARCHAR(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_uca1400_ai_ci NOT NULL,
    user_id INT DEFAULT NULL,
    wallet_id_received VARCHAR(100) DEFAULT NULL,
    sender_phone VARCHAR(20) DEFAULT NULL,
    amount DECIMAL(10,2) NOT NULL,
    credit_status ENUM('unmatched','ineligible','awaiting_review','approved','credited','rejected') NOT NULL DEFAULT 'unmatched',
    reason TEXT DEFAULT NULL,
    reviewed_by INT DEFAULT NULL,
    reviewed_at DATETIME DEFAULT NULL,
    review_reason TEXT DEFAULT NULL,
    credit_attempts INT UNSIGNED NOT NULL DEFAULT 0,
    last_credit_error TEXT DEFAULT NULL,
    credited_at DATETIME DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_paybill_reconciliation_trans (trans_id),
    KEY idx_paybill_reconciliation_status (credit_status, created_at),
    KEY idx_paybill_reconciliation_user (user_id, created_at),
    CONSTRAINT fk_paybill_reconciliation_log FOREIGN KEY (trans_id)
        REFERENCES paybill_logs (trans_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO merchant_name_screenings (
    settlement_id,revision_no,merchant_name_snapshot,normalized_name,name_sha256,status
)
SELECT s.id,1,s.merchant_name,
       UPPER(REGEXP_REPLACE(CAST(s.merchant_name AS CHAR),'[^A-Za-z0-9]','')),
       SHA2(CAST(s.merchant_name AS CHAR),256),'pending_review'
FROM settlements AS s
WHERE s.merchant_name IS NOT NULL AND TRIM(s.merchant_name) <> '';

-- This migration preserves all balances, wallet ledger entries, PayBill logs,
-- and historical transaction records. It does not activate any legacy token
-- or automatically credit historical PayBill transactions.
