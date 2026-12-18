-- Durable B2C callback inbox.
-- Safe to apply when the production table already exists.
CREATE TABLE IF NOT EXISTS mpesa_b2c_callback_inbox (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    callback_hash CHAR(64) NOT NULL,
    callback_type ENUM('result', 'timeout') NOT NULL,
    conversation_id VARCHAR(100) NULL,
    originator_conversation_id VARCHAR(100) NULL,
    result_code VARCHAR(64) NULL,
    result_desc TEXT NULL,
    transaction_id VARCHAR(50) NULL,
    b2c_transaction_id INT NULL,
    raw_payload MEDIUMTEXT NOT NULL,
    processing_status ENUM('pending', 'processed', 'needs_review') NOT NULL DEFAULT 'pending',
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    last_error VARCHAR(500) NULL,
    received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    processed_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_b2c_callback_hash (callback_hash),
    KEY idx_b2c_callback_conversation (conversation_id),
    KEY idx_b2c_callback_originator (originator_conversation_id),
    KEY idx_b2c_callback_status_received (processing_status, received_at),
    KEY idx_b2c_callback_transaction (b2c_transaction_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
