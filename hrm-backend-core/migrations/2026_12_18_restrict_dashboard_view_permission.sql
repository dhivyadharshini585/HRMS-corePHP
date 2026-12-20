-- Migration: Restrict dashboard.view permission to Super Admin and HR Admin only (TC_000)
DELETE rhp
FROM role_has_permissions rhp
JOIN roles r ON r.id = rhp.role_id
JOIN permissions p ON p.id = rhp.permission_id
WHERE p.name = 'dashboard.view'
  AND r.name IN ('HR Executive', 'Manager', 'Employee', 'Finance/Payroll Admin');
