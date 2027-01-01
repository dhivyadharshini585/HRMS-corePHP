-- Migration: Create offer_letter_dispatches outbox table for durable, non-blocking offer email dispatch
-- Reversible: DROP TABLE IF EXISTS offer_letter_dispatches;

CREATE TABLE IF NOT EXISTS offer_letter_dispatches (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    offer_letter_id BIGINT UNSIGNED NOT NULL,
    candidate_id BIGINT UNSIGNED NOT NULL,
    recipient_email VARCHAR(255) NOT NULL,
    dispatch_status ENUM('Pending', 'Sent', 'Failed', 'Uncertain') NOT NULL DEFAULT 'Pending',
    attempt_count INT UNSIGNED NOT NULL DEFAULT 1,
    error_message TEXT NULL,
    dispatched_at DATETIME NULL DEFAULT NULL,
    created_by BIGINT UNSIGNED NULL DEFAULT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_offer_dispatch_offer (offer_letter_id),
    INDEX idx_offer_dispatch_status (dispatch_status),
    CONSTRAINT fk_offer_disp_offer FOREIGN KEY (offer_letter_id) REFERENCES offer_letters(id) ON DELETE CASCADE,
    CONSTRAINT fk_offer_disp_candidate FOREIGN KEY (candidate_id) REFERENCES candidates(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
