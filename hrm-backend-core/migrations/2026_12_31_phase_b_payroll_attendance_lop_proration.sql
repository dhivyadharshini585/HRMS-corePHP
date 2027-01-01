-- Phase B: Attendance, Leave, LOP & Salary Proration
-- Adds employee exit_date, half-day leave support, and payroll attendance/LOP snapshot columns.

ALTER TABLE employees
  ADD COLUMN exit_date DATE NULL AFTER date_of_joining;

ALTER TABLE leave_requests
  ADD COLUMN is_half_day TINYINT(1) NOT NULL DEFAULT 0 AFTER number_of_days,
  ADD COLUMN half_day_session VARCHAR(20) NULL AFTER is_half_day;

ALTER TABLE payrolls
  ADD COLUMN calendar_days INT NULL AFTER total_overtime_minutes,
  ADD COLUMN payable_days DECIMAL(5,2) NULL AFTER calendar_days,
  ADD COLUMN paid_leave_days DECIMAL(5,2) NULL AFTER payable_days,
  ADD COLUMN unpaid_leave_days DECIMAL(5,2) NULL AFTER paid_leave_days,
  ADD COLUMN absent_days DECIMAL(5,2) NULL AFTER unpaid_leave_days,
  ADD COLUMN lop_days DECIMAL(5,2) NULL AFTER absent_days,
  ADD COLUMN lop_amount DECIMAL(10,2) NULL AFTER lop_days;
