-- Automatic account suspension for unapproved manual PayBill funding
-- Apply after 2026_12_10_merchant_kyc_wallet_screening.sql.
-- No balances, ledger rows, or historical payment records are changed.

CREATE TABLE paybill_account_suspensions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT NOT NULL,
    trans_id VARCHAR(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_uca1400_ai_ci NOT NULL,
    sender_phone VARCHAR(20) DEFAULT NULL,
    wallet_id_received VARCHAR(100) DEFAULT NULL,
    reason TEXT NOT NULL,
    suspension_applied TINYINT(1) NOT NULL DEFAULT 0,
    review_status ENUM('pending_review','restored','confirmed_suspension') NOT NULL DEFAULT 'pending_review',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_by INT DEFAULT NULL,
    reviewed_at DATETIME DEFAULT NULL,
    review_reason TEXT DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_paybill_suspension_trans (trans_id),
    KEY idx_paybill_suspension_user_status (user_id, review_status, created_at),
    KEY idx_paybill_suspension_status (review_status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
