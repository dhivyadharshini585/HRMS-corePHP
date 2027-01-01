<?php
require_once __DIR__ . '/core/Router.php';
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Auth.php';

// ==========================================
// DOCUMENTS CRUD
// ==========================================

if (!function_exists('callerHasDocumentPermission')) {
    /**
     * Checks Spatie RBAC role_has_permissions / model_has_permissions for documents.*
     * with Super Admin bypass and fallback matrix when documents.* is unseeded in test DBs.
     */
    function callerHasDocumentPermission(PDO $db, array $caller, string $permission): bool {
        $roles = $caller['roles'] ?? [];
        if (!empty($caller['role']) && !in_array($caller['role'], $roles, true)) {
            $roles[] = $caller['role'];
        }
        if (in_array('Super Admin', $roles, true)) {
            return true;
        }

        $userId = (int)($caller['user_id'] ?? $caller['id'] ?? 0);
        if ($userId <= 0 || empty($roles)) {
            return false;
        }

        static $hasSeededDocPerms = null;
        if ($hasSeededDocPerms === null) {
            try {
                $cntStmt = $db->query("SELECT COUNT(*) FROM role_has_permissions rhp JOIN permissions p ON rhp.permission_id = p.id WHERE p.name LIKE 'documents.%'");
                $hasSeededDocPerms = ((int)$cntStmt->fetchColumn()) > 0;
            } catch (\Throwable $e) {
                $hasSeededDocPerms = false;
            }
        }

        if ($hasSeededDocPerms) {
            $inRoles = implode(',', array_fill(0, count($roles), '?'));
            $stmt = $db->prepare("
                SELECT 1
                FROM role_has_permissions rhp
                JOIN roles r ON rhp.role_id = r.id
                JOIN permissions p ON rhp.permission_id = p.id
                WHERE r.name IN ($inRoles) AND p.name = ?
                LIMIT 1
            ");
            $stmt->execute(array_merge(array_values($roles), [$permission]));
            if ($stmt->fetchColumn()) {
                return true;
            }

            $uStmt = $db->prepare("
                SELECT 1
                FROM model_has_permissions mhp
                JOIN permissions p ON mhp.permission_id = p.id
                WHERE mhp.model_id = ? AND mhp.model_type = 'App\\\\Models\\\\User' AND p.name = ?
                LIMIT 1
            ");
            $uStmt->execute([$userId, $permission]);
            return (bool)$uStmt->fetchColumn();
        }

        $matrix = [
            'HR Admin'     => ['documents.view', 'documents.create', 'documents.delete'],
            'HR Executive' => ['documents.view', 'documents.create'],
            'Manager'      => ['documents.view', 'documents.create'],
            'Employee'     => ['documents.view', 'documents.create'],
        ];
        foreach ($roles as $role) {
            if (in_array($permission, $matrix[$role] ?? [], true)) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('resolveDocumentAccessScope')) {
    function resolveDocumentAccessScope(PDO $db, array $user): array {
        $roles = $user['roles'] ?? [];
        if (!empty($user['role']) && !in_array($user['role'], $roles, true)) {
            $roles[] = $user['role'];
        }

        if (in_array('Super Admin', $roles, true)) {
            return ['type' => 'all', 'caller_user_id' => (int)($user['user_id'] ?? $user['id'] ?? 0), 'caller_emp_id' => (int)($user['employee_id'] ?? 0), 'allowed_emp_ids' => []];
        }

        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        if (in_array('HR Admin', $roles, true)) {
            $hrScope = function_exists('resolveHrAdminHierarchyScope')
                ? resolveHrAdminHierarchyScope($db, $user)
                : ['caller_emp_id' => 0, 'team_ids' => []];
            $callerEmpId = (int)($hrScope['caller_emp_id'] ?? 0);
            $teamIds = array_values(array_map('intval', $hrScope['team_ids'] ?? []));
            $allowedIds = $callerEmpId > 0 ? array_values(array_unique(array_merge([$callerEmpId], $teamIds))) : [];
            return ['type' => 'hr_admin', 'caller_user_id' => $userId, 'caller_emp_id' => $callerEmpId, 'allowed_emp_ids' => $allowedIds];
        }

        if (in_array('HR Executive', $roles, true)) {
            $hrExecScope = function_exists('resolveHrExecutiveHierarchyScope')
                ? resolveHrExecutiveHierarchyScope($db, $user)
                : ['caller_emp_id' => 0, 'team_ids' => []];
            $callerEmpId = (int)($hrExecScope['caller_emp_id'] ?? 0);
            $teamIds = array_values(array_map('intval', $hrExecScope['team_ids'] ?? []));
            $allowedIds = $callerEmpId > 0 ? array_values(array_unique(array_merge([$callerEmpId], $teamIds))) : [];
            return ['type' => 'hr_executive', 'caller_user_id' => $userId, 'caller_emp_id' => $callerEmpId, 'allowed_emp_ids' => $allowedIds];
        }

        $callerEmpId = !empty($user['employee_id'])
            ? (int)$user['employee_id']
            : (function_exists('getLoggedInEmployeeId') ? (int)getLoggedInEmployeeId($userId, $db) : 0);

        if (in_array('Manager', $roles, true)) {
            $descendants = ($callerEmpId > 0 && function_exists('getEmployeeDescendantIds'))
                ? array_map('intval', getEmployeeDescendantIds($db, $callerEmpId))
                : [];
            $allowedIds = $callerEmpId > 0 ? array_values(array_unique(array_merge([$callerEmpId], $descendants))) : [];
            return ['type' => 'manager', 'caller_user_id' => $userId, 'caller_emp_id' => $callerEmpId, 'allowed_emp_ids' => $allowedIds];
        }

        return [
            'type' => 'self',
            'caller_user_id' => $userId,
            'caller_emp_id' => $callerEmpId,
            'allowed_emp_ids' => $callerEmpId > 0 ? [$callerEmpId] : [],
        ];
    }
}

if (!function_exists('authorizeDocumentRecordAccess')) {
    function authorizeDocumentRecordAccess(PDO $db, array $user, array $scope, array $doc): bool {
        if ($scope['type'] === 'all') {
            return true;
        }
        $docEmpId = (int)($doc['employee_id'] ?? 0);
        $docUploaderUserId = (int)($doc['uploaded_by'] ?? 0);
        $callerEmpId = (int)($scope['caller_emp_id'] ?? 0);
        $callerUserId = (int)($scope['caller_user_id'] ?? 0);

        if ($scope['type'] === 'hr_admin') {
            if (function_exists('authorizeHrAdminTargetEmployee')) {
                $auth = authorizeHrAdminTargetEmployee($db, $user, $docEmpId, true);
                return (bool)($auth['ok'] ?? false);
            }
            return $callerEmpId > 0 && in_array($docEmpId, $scope['allowed_emp_ids'], true);
        }

        if ($scope['type'] === 'hr_executive') {
            if (function_exists('authorizeHrExecutiveTargetEmployee')) {
                $auth = authorizeHrExecutiveTargetEmployee($db, $user, $docEmpId, true);
                return (bool)($auth['ok'] ?? false);
            }
            return $callerEmpId > 0 && in_array($docEmpId, $scope['allowed_emp_ids'], true);
        }

        if ($callerEmpId <= 0) {
            return false;
        }
        if ($scope['type'] === 'manager') {
            return in_array($docEmpId, $scope['allowed_emp_ids'], true) || ($callerUserId > 0 && $docUploaderUserId === $callerUserId);
        }
        return $docEmpId === $callerEmpId || ($callerUserId > 0 && $docUploaderUserId === $callerUserId);
    }
}

Router::get('/api/documents', function() {
    $user = Auth::user();
    $db = Database::getConnection();
    $scope = resolveDocumentAccessScope($db, $user);

    $employee_id = $_GET['employee_id'] ?? null;
    $category = $_GET['category'] ?? null;

    if ($employee_id !== null && $employee_id !== '' && $scope['type'] !== 'all') {
        $reqEmpId = is_numeric($employee_id) ? (int)$employee_id : 0;
        if ($reqEmpId <= 0 || !in_array($reqEmpId, $scope['allowed_emp_ids'], true)) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: Employee is outside your authorized scope.']);
            return;
        }
    }

    if ($scope['type'] !== 'all' && empty($scope['allowed_emp_ids'])) {
        echo json_encode([
            'data' => [],
            'current_page' => 1,
            'last_page' => 1,
            'total' => 0
        ]);
        return;
    }

    $sql = "
        SELECT d.*, 
               e.first_name, e.last_name, e.employee_code,
               u.first_name as uploader_fn, u.last_name as uploader_ln
        FROM documents d
        LEFT JOIN employees e ON d.employee_id = e.id AND e.deleted_at IS NULL
        LEFT JOIN employees u ON d.uploaded_by = u.user_id AND u.deleted_at IS NULL
        WHERE d.deleted_at IS NULL
    ";

    $params = [];

    if ($scope['type'] === 'hr_admin' || $scope['type'] === 'hr_executive') {
        $placeholders = implode(',', array_fill(0, count($scope['allowed_emp_ids']), '?'));
        $sql .= " AND d.employee_id IN ($placeholders)";
        $params = array_merge($params, $scope['allowed_emp_ids']);
    } elseif ($scope['type'] === 'manager') {
        $placeholders = implode(',', array_fill(0, count($scope['allowed_emp_ids']), '?'));
        $sql .= " AND (d.employee_id IN ($placeholders) OR d.uploaded_by = ?)";
        $params = array_merge($params, $scope['allowed_emp_ids'], [$scope['caller_user_id']]);
    } elseif ($scope['type'] === 'self') {
        $sql .= " AND (d.employee_id = ? OR d.uploaded_by = ?)";
        $params[] = $scope['caller_emp_id'];
        $params[] = $scope['caller_user_id'];
    }

    if ($employee_id !== null && $employee_id !== '') {
        $sql .= " AND d.employee_id = ?";
        $params[] = (int)$employee_id;
    }
    
    if ($category) {
        $sql .= " AND d.document_category = ?";
        $params[] = $category;
    }
    
    $sql .= " ORDER BY d.id DESC";
    
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $documents = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $formatted = [];
    foreach ($documents as $d) {
        $formatted[] = [
            'id' => $d['id'],
            'employee_id' => $d['employee_id'],
            'document_name' => $d['document_name'],
            'document_category' => $d['document_category'],
            'document_type' => $d['document_type'],
            'file_size' => $d['file_size'],
            'created_at' => $d['created_at'],
            'employee' => $d['employee_id'] ? [
                'id' => $d['employee_id'],
                'first_name' => $d['first_name'],
                'last_name' => $d['last_name'],
                'employee_code' => $d['employee_code']
            ] : null,
            'uploader' => $d['uploaded_by'] ? [
                'id' => $d['uploaded_by'],
                'first_name' => $d['uploader_fn'],
                'last_name' => $d['uploader_ln']
            ] : null
        ];
    }
    
    echo json_encode([
        'data' => $formatted,
        'current_page' => 1,
        'last_page' => 1,
        'total' => count($formatted)
    ]);
});

Router::post('/api/documents', function() {
    $user = Auth::user();
    $db = Database::getConnection();
    if (!callerHasDocumentPermission($db, $user, 'documents.create')) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: You do not have permission to upload documents.']);
        return;
    }
    $scope = resolveDocumentAccessScope($db, $user);
    
    if (empty($_FILES['file']) || empty($_POST['document_name']) || empty($_POST['document_category'])) {
        http_response_code(422);
        echo json_encode(['message' => 'Validation error', 'errors' => ['fields' => ['File, Name, and Category are required']]]);
        return;
    }
    
    $file = $_FILES['file'];
    $document_name = $_POST['document_name'];
    $document_category = $_POST['document_category'];
    $hasPostedEmp = isset($_POST['employee_id']) && $_POST['employee_id'] !== '';
    $employee_id = $hasPostedEmp ? (int)$_POST['employee_id'] : (int)$scope['caller_emp_id'];

    if ($employee_id <= 0) {
        http_response_code($scope['type'] === 'all' ? 422 : 403);
        echo json_encode(['message' => $scope['type'] === 'all' ? 'employee_id is required when caller has no linked employee profile.' : 'Unauthorized: Your account is not linked to an employee profile.']);
        return;
    }

    $empCheck = $db->prepare("SELECT id FROM employees WHERE id = ? AND deleted_at IS NULL LIMIT 1");
    $empCheck->execute([$employee_id]);
    if (!$empCheck->fetchColumn()) {
        http_response_code(404);
        echo json_encode(['message' => 'Target employee not found']);
        return;
    }

    if ($scope['type'] === 'hr_admin') {
        $auth = function_exists('authorizeHrAdminTargetEmployee')
            ? authorizeHrAdminTargetEmployee($db, $user, $employee_id, true)
            : ['ok' => in_array($employee_id, $scope['allowed_emp_ids'], true)];
        if (empty($auth['ok'])) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: Employee is outside your reporting hierarchy.']);
            return;
        }
    } elseif ($scope['type'] === 'hr_executive') {
        $auth = function_exists('authorizeHrExecutiveTargetEmployee')
            ? authorizeHrExecutiveTargetEmployee($db, $user, $employee_id, true)
            : ['ok' => in_array($employee_id, $scope['allowed_emp_ids'], true)];
        if (empty($auth['ok'])) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: Employee is outside your reporting hierarchy.']);
            return;
        }
    } elseif ($scope['type'] !== 'all' && !in_array($employee_id, $scope['allowed_emp_ids'], true)) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: You cannot upload documents for this employee.']);
        return;
    }

    $uploaded_by = (int)($scope['caller_user_id'] ?? 0);

    // Check for upload errors
    if ($file['error'] !== UPLOAD_ERR_OK) {
        http_response_code(400);
        echo json_encode(['message' => 'File upload error', 'error_code' => $file['error']]);
        return;
    }

    $maxBytes = 10 * 1024 * 1024;
    $tmpPath = (string)($file['tmp_name'] ?? '');
    $fileSize = (int)($file['size'] ?? 0);
    if ($tmpPath === '' || !file_exists($tmpPath)) {
        http_response_code(400);
        echo json_encode(['message' => 'Uploaded temporary file is missing.']);
        return;
    }
    if ($fileSize <= 0 || $fileSize > $maxBytes) {
        http_response_code(422);
        echo json_encode(['message' => 'File size must be between 1 byte and 10 MB.']);
        return;
    }

    $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    $allowedMimeMap = [
        'pdf'  => ['application/pdf', 'application/x-pdf'],
        'doc'  => ['application/msword', 'application/vnd.ms-word', 'application/x-msword', 'application/vnd.ms-office', 'application/cdfv2', 'application/x-ole-storage'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/x-zip-compressed', 'application/octet-stream'],
        'jpg'  => ['image/jpeg', 'image/pjpeg'],
        'jpeg' => ['image/jpeg', 'image/pjpeg'],
        'png'  => ['image/png'],
        'webp' => ['image/webp'],
    ];
    if (!isset($allowedMimeMap[$ext])) {
        http_response_code(422);
        echo json_encode(['message' => 'Unsupported file format. Allowed: PDF, DOC, DOCX, JPG, JPEG, PNG, WEBP.']);
        return;
    }

    $detectedMime = '';
    if (function_exists('finfo_open')) {
        $finfo = @finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo !== false) {
            $detectedMime = strtolower((string)@finfo_file($finfo, $tmpPath));
            @finfo_close($finfo);
        }
    }
    if ($detectedMime === '' || !in_array($detectedMime, $allowedMimeMap[$ext], true)) {
        http_response_code(422);
        echo json_encode(['message' => 'File content MIME type does not match its extension.']);
        return;
    }

    $sig = @file_get_contents($tmpPath, false, null, 0, 12);
    $sig = is_string($sig) ? $sig : '';
    if ($ext === 'pdf' && strpos($sig, '%PDF-') !== 0) {
        http_response_code(422);
        echo json_encode(['message' => 'Invalid PDF file signature.']);
        return;
    }
    if ($ext === 'png' && strpos($sig, "\x89PNG\r\n\x1a\n") !== 0) {
        http_response_code(422);
        echo json_encode(['message' => 'Invalid PNG file signature.']);
        return;
    }
    if (($ext === 'jpg' || $ext === 'jpeg') && strpos($sig, "\xFF\xD8\xFF") !== 0) {
        http_response_code(422);
        echo json_encode(['message' => 'Invalid JPEG file signature.']);
        return;
    }
    if ($ext === 'docx' && strpos($sig, "PK") !== 0) {
        http_response_code(422);
        echo json_encode(['message' => 'Invalid DOCX archive signature.']);
        return;
    }
    if ($ext === 'webp' && (substr($sig, 0, 4) !== 'RIFF' || substr($sig, 8, 4) !== 'WEBP')) {
        http_response_code(422);
        echo json_encode(['message' => 'Invalid WEBP file signature.']);
        return;
    }

    $upload_dir = __DIR__ . '/uploads/documents';
    if (!is_dir($upload_dir)) {
        mkdir($upload_dir, 0755, true);
    }

    $filename = uniqid('doc_') . '.' . $ext;
    $filepath = $upload_dir . '/' . $filename;
    
    if (move_uploaded_file($tmpPath, $filepath)) {
        $stmt = $db->prepare("
            INSERT INTO documents (employee_id, document_name, document_category, document_type, file_path, mime_type, file_size, uploaded_by, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
        ");
        
        try {
            $stmt->execute([
                $employee_id,
                $document_name,
                $document_category,
                $ext,
                'uploads/documents/' . $filename,
                $detectedMime,
                $fileSize,
                $uploaded_by
            ]);
            
            $id = $db->lastInsertId();
            $newRecord = $db->query("SELECT * FROM documents WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
            echo json_encode(['message' => 'Document uploaded successfully', 'data' => $newRecord]);
        } catch (PDOException $e) {
            unlink($filepath); // Remove file if db insert fails
            http_response_code(500);
            echo json_encode(['message' => 'Database error', 'error' => $e->getMessage()]);
        }
    } else {
        http_response_code(500);
        echo json_encode(['message' => 'Failed to save file']);
    }
});

Router::get('/api/documents/{id}/download', function($id) {
    $user = Auth::user();
    $db = Database::getConnection();
    $scope = resolveDocumentAccessScope($db, $user);
    
    $stmt = $db->prepare("SELECT * FROM documents WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$id]);
    $document = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$document) {
        http_response_code(404);
        echo json_encode(['message' => 'Document not found']);
        return;
    }

    if (!authorizeDocumentRecordAccess($db, $user, $scope, $document)) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: You do not have permission to download this document.']);
        return;
    }
    
    $filepath = __DIR__ . '/' . $document['file_path'];
    if (!file_exists($filepath)) {
        http_response_code(404);
        echo json_encode(['message' => 'File not found on server']);
        return;
    }
    
    $safeFilename = preg_replace('/[\r\n"\\\\]/', '_', (string)$document['document_name']) . '.' . $document['document_type'];
    
    header('X-Content-Type-Options: nosniff');
    header('Content-Type: ' . $document['mime_type']);
    header('Content-Disposition: attachment; filename="' . $safeFilename . '"');
    header('Content-Length: ' . filesize($filepath));
    
    readfile($filepath);
});

Router::delete('/api/documents/{id}', function($id) {
    $user = Auth::user();
    $db = Database::getConnection();
    if (!callerHasDocumentPermission($db, $user, 'documents.delete')) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: You do not have permission to delete documents.']);
        return;
    }
    $scope = resolveDocumentAccessScope($db, $user);

    $stmtCheck = $db->prepare("SELECT id, employee_id, uploaded_by FROM documents WHERE id = ? AND deleted_at IS NULL");
    $stmtCheck->execute([$id]);
    $document = $stmtCheck->fetch(PDO::FETCH_ASSOC);
    if (!$document) {
        http_response_code(404);
        echo json_encode(['message' => 'Document not found']);
        return;
    }

    if (!authorizeDocumentRecordAccess($db, $user, $scope, $document)) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: You do not have permission to delete this document.']);
        return;
    }
    
    $stmt = $db->prepare("UPDATE documents SET deleted_at = NOW() WHERE id = ?");
    $stmt->execute([$id]);
    
    http_response_code(204);
});
