-- Additive migration for Dynamic Reporting-Hierarchy-Based Attendance Correction Approval
-- Preserves all existing attendance_corrections records and unique pending constraint.
-- Rollback (if needed, after ensuring no rows use 'Stage Approved'):
--   ALTER TABLE attendance_corrections
--     MODIFY COLUMN pending_attendance_id BIGINT UNSIGNED GENERATED ALWAYS AS (IF(status IN ('Pending', 'Escalated'), attendance_id, NULL)) VIRTUAL,
--     MODIFY COLUMN status ENUM('Pending', 'Escalated', 'Approved', 'Rejected') NOT NULL DEFAULT 'Pending',
--     DROP INDEX idx_ac_current_approver,
--     DROP COLUMN current_approver_id;

ALTER TABLE attendance_corrections
    ADD COLUMN current_approver_id BIGINT UNSIGNED NULL AFTER employee_id,
    MODIFY COLUMN status ENUM('Pending', 'Stage Approved', 'Escalated', 'Approved', 'Rejected') NOT NULL DEFAULT 'Pending',
    MODIFY COLUMN pending_attendance_id BIGINT UNSIGNED GENERATED ALWAYS AS (IF(status IN ('Pending', 'Stage Approved', 'Escalated'), attendance_id, NULL)) VIRTUAL,
    ADD INDEX idx_ac_current_approver (current_approver_id);
