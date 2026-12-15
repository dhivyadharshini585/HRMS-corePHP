-- Migration: Self-service password reset tokens for all authenticated roles
-- Separate from admin_password_resets so existing admin recovery data is untouched.

CREATE TABLE IF NOT EXISTS `self_service_password_resets` (
    `id` bigint unsigned NOT NULL AUTO_INCREMENT,
    `user_id` bigint unsigned NOT NULL,
    `token_hash` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
    `expires_at` timestamp NOT NULL,
    `used_at` timestamp NULL DEFAULT NULL,
    `ip_address` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
    `user_agent` text COLLATE utf8mb4_unicode_ci,
    `created_at` timestamp NULL DEFAULT NULL,
    `updated_at` timestamp NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `sspr_token_hash_unique` (`token_hash`),
    KEY `sspr_user_id_index` (`user_id`),
    CONSTRAINT `fk_sspr_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
