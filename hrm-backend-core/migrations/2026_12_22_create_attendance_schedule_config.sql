-- Migration: Company-configurable weekly off, shift overrides, absent cutoff, and employee exceptions
-- Single-company PEARLO HRMS instance

CREATE TABLE IF NOT EXISTS company_attendance_settings (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_key VARCHAR(64) NOT NULL UNIQUE DEFAULT 'default',
    weekly_off_days JSON NULL COMMENT 'Array of weekday numbers 0=Sun..6=Sat (NULL means not configured)',
    absent_cutoff_time TIME NULL COMMENT 'Company default absent cutoff time HH:MM:SS (NULL means not configured)',
    updated_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE shifts
    ADD COLUMN weekly_off_days JSON NULL COMMENT 'Shift-specific weekly-off override 0..6 (NULL inherits company default)' AFTER grace_period_minutes,
    ADD COLUMN absent_cutoff_time TIME NULL COMMENT 'Shift-specific absent cutoff override (NULL inherits company default)' AFTER weekly_off_days;

CREATE TABLE IF NOT EXISTS employee_weekly_off_exceptions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id BIGINT UNSIGNED NOT NULL UNIQUE,
    weekly_off_days JSON NOT NULL COMMENT 'Employee-specific weekly-off days 0=Sun..6=Sat',
    reason VARCHAR(255) NULL,
    updated_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_emp_weekly_off_employee
        FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
