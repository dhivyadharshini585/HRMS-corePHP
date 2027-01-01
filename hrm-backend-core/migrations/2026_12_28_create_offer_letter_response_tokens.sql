-- Migration: Create offer_letter_response_tokens table for secure single-use candidate Accept/Reject links
-- Reversible: DROP TABLE IF EXISTS offer_letter_response_tokens;

CREATE TABLE IF NOT EXISTS offer_letter_response_tokens (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    offer_letter_id BIGINT UNSIGNED NOT NULL,
    candidate_id BIGINT UNSIGNED NOT NULL,
    action ENUM('Accept', 'Reject') NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL DEFAULT NULL,
    responded_at DATETIME NULL DEFAULT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_offer_response_token_hash (token_hash),
    INDEX idx_offer_response_offer_action (offer_letter_id, action),
    CONSTRAINT fk_offer_resp_offer FOREIGN KEY (offer_letter_id) REFERENCES offer_letters(id) ON DELETE CASCADE,
    CONSTRAINT fk_offer_resp_candidate FOREIGN KEY (candidate_id) REFERENCES candidates(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
