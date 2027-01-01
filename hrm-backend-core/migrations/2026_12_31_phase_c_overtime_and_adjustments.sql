-- Phase C: Overtime Management, Approval Workflow & Payroll Integration

CREATE TABLE IF NOT EXISTS company_payroll_settings (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  company_key VARCHAR(100) NOT NULL DEFAULT 'default',
  daily_working_hours_method ENUM('shift','company') NOT NULL,
  standard_daily_working_hours DECIMAL(4,2) NULL,
  hourly_salary_basis ENUM('Basic','Gross') NOT NULL,
  normal_ot_multiplier DECIMAL(4,2) NOT NULL,
  weekly_off_ot_multiplier DECIMAL(4,2) NOT NULL,
  holiday_ot_multiplier DECIMAL(4,2) NOT NULL,
  overtime_cutoff_day TINYINT UNSIGNED NOT NULL,
  ot_approval_deadline_days INT UNSIGNED NOT NULL,
  ot_deadline_unit ENUM('calendar','working') NOT NULL,
  post_payroll_correction_days INT UNSIGNED NOT NULL DEFAULT 7,
  updated_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_company_payroll_settings_key (company_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS overtime_requests (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id BIGINT UNSIGNED NOT NULL,
  attendance_id BIGINT UNSIGNED NOT NULL,
  overtime_date DATE NOT NULL,
  day_type ENUM('Normal','Weekly Off','Holiday') NOT NULL DEFAULT 'Normal',
  shift_id BIGINT UNSIGNED NULL,
  calculated_minutes INT NOT NULL,
  original_calculated_minutes INT NOT NULL,
  status ENUM('Pending','Manager Approved','Approved','Rejected') NOT NULL DEFAULT 'Pending',
  current_approver_id BIGINT UNSIGNED NULL,
  manager_approved_by BIGINT UNSIGNED NULL,
  manager_approved_at TIMESTAMP NULL,
  approved_by BIGINT UNSIGNED NULL,
  approved_at TIMESTAMP NULL,
  rejected_by BIGINT UNSIGNED NULL,
  rejection_reason TEXT NULL,
  resubmission_count INT NOT NULL DEFAULT 0,
  employee_explanation TEXT NOT NULL,
  deadline_at DATETIME NULL,
  reminder_sent_at TIMESTAMP NULL,
  payroll_id BIGINT UNSIGNED NULL,
  adjustment_payroll_id BIGINT UNSIGNED NULL,
  calculated_amount DECIMAL(10,2) NULL,
  created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_overtime_emp_date (employee_id, overtime_date),
  KEY idx_ot_status_approver (status, current_approver_id),
  KEY idx_ot_payroll (payroll_id),
  KEY idx_ot_adj_payroll (adjustment_payroll_id),
  CONSTRAINT fk_ot_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
  CONSTRAINT fk_ot_att FOREIGN KEY (attendance_id) REFERENCES attendances(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS overtime_correction_requests (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  overtime_request_id BIGINT UNSIGNED NOT NULL,
  employee_id BIGINT UNSIGNED NOT NULL,
  original_minutes INT NOT NULL,
  proposed_minutes INT NOT NULL,
  reason TEXT NOT NULL,
  status ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
  current_approver_id BIGINT UNSIGNED NULL,
  decided_by BIGINT UNSIGNED NULL,
  decision_remarks TEXT NULL,
  decided_at TIMESTAMP NULL,
  created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_otc_req (overtime_request_id),
  KEY idx_otc_status (status),
  CONSTRAINT fk_otc_req FOREIGN KEY (overtime_request_id) REFERENCES overtime_requests(id) ON DELETE CASCADE,
  CONSTRAINT fk_otc_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payroll_adjustments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id BIGINT UNSIGNED NOT NULL,
  source_type ENUM('overtime_carryforward','overtime_correction') NOT NULL,
  source_id BIGINT UNSIGNED NOT NULL,
  original_payroll_id BIGINT UNSIGNED NULL,
  target_payroll_id BIGINT UNSIGNED NULL,
  minutes_delta INT NOT NULL DEFAULT 0,
  amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  description VARCHAR(255) NULL,
  created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_pay_adj_source (source_type, source_id),
  KEY idx_pay_adj_emp_target (employee_id, target_payroll_id),
  CONSTRAINT fk_padj_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE payrolls
  ADD COLUMN overtime_amount DECIMAL(10,2) NULL AFTER lop_amount;
