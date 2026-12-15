-- Migration: Add missing Employee Master & Statutory fields to employees table
-- Compatible with MySQL 8.0+

ALTER TABLE `employees`
    ADD COLUMN `mobile_test_id` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `phone`,
    ADD COLUMN `business_unit` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `work_location`,
    ADD COLUMN `grade` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `job_level`,
    ADD COLUMN `demo_uan` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `emergency_contact_phone`,
    ADD COLUMN `pf_member` enum('Yes','No') COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `demo_uan`,
    ADD COLUMN `pf_contribution_basis` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `pf_member`,
    ADD COLUMN `esi_member` enum('Yes','No') COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `pf_contribution_basis`,
    ADD COLUMN `gratuity_eligible` enum('Yes','No') COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `esi_member`,
    ADD COLUMN `demo_pan` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `gratuity_eligible`,
    ADD COLUMN `masked_aadhaar` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `demo_pan`,
    ADD COLUMN `masked_bank_account` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `masked_aadhaar`,
    ADD COLUMN `demo_ifsc` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `masked_bank_account`;
