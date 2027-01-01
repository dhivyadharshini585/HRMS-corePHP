INSERT IGNORE INTO role_has_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON p.name = 'documents.create'
WHERE r.name = 'Manager';
