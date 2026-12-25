<?php
// routes_recruitment.php

if (!function_exists('callerHasRecruitmentPermission')) {
    function callerHasRecruitmentPermission(PDO $db, array $caller, $requiredPermissions): bool {
        $required = is_array($requiredPermissions) ? $requiredPermissions : [$requiredPermissions];
        $roles = $caller['roles'] ?? [];
        if (!empty($caller['role']) && !in_array($caller['role'], $roles, true)) {
            $roles[] = $caller['role'];
        }
        if (in_array('Super Admin', $roles, true)) {
            return true;
        }

        $userId = (int)($caller['id'] ?? $caller['user_id'] ?? 0);
        if ($userId <= 0 || empty($roles)) {
            return false;
        }

        static $hasSeededRecruitmentPerms = null;
        if ($hasSeededRecruitmentPerms === null) {
            try {
                $cntStmt = $db->query("SELECT COUNT(*) FROM role_has_permissions rhp JOIN permissions p ON rhp.permission_id = p.id WHERE p.name LIKE 'recruitment.%'");
                $hasSeededRecruitmentPerms = ((int)$cntStmt->fetchColumn()) > 0;
            } catch (\Throwable $e) {
                $hasSeededRecruitmentPerms = false;
            }
        }

        if ($hasSeededRecruitmentPerms) {
            $inRoles = implode(',', array_fill(0, count($roles), '?'));
            $inPerms = implode(',', array_fill(0, count($required), '?'));
            $stmt = $db->prepare("
                SELECT 1
                FROM role_has_permissions rhp
                JOIN roles r ON rhp.role_id = r.id
                JOIN permissions p ON rhp.permission_id = p.id
                WHERE r.name IN ($inRoles) AND p.name IN ($inPerms)
                LIMIT 1
            ");
            $stmt->execute(array_merge(array_values($roles), array_values($required)));
            if ($stmt->fetchColumn()) {
                return true;
            }

            $uInPerms = implode(',', array_fill(0, count($required), '?'));
            $uStmt = $db->prepare("
                SELECT 1
                FROM model_has_permissions mhp
                JOIN permissions p ON mhp.permission_id = p.id
                WHERE mhp.model_id = ? AND mhp.model_type = 'App\\\\Models\\\\User' AND p.name IN ($uInPerms)
                LIMIT 1
            ");
            $uStmt->execute(array_merge([$userId], array_values($required)));
            return (bool)$uStmt->fetchColumn();
        }

        // Authoritative fallback matrix when role_has_permissions is unseeded (e.g. hrms_backend_test)
        $matrix = [
            'HR Admin' => [
                'recruitment.candidates.create', 'recruitment.candidates.delete', 'recruitment.candidates.update', 'recruitment.candidates.view',
                'recruitment.interview_feedback.create', 'recruitment.interview_feedback.delete', 'recruitment.interview_feedback.update', 'recruitment.interview_feedback.view',
                'recruitment.interviews.create', 'recruitment.interviews.delete', 'recruitment.interviews.update', 'recruitment.interviews.view',
                'recruitment.jobs.create', 'recruitment.jobs.delete', 'recruitment.jobs.update', 'recruitment.jobs.view',
                'recruitment.manage',
                'recruitment.offer_letters.create', 'recruitment.offer_letters.delete', 'recruitment.offer_letters.download',
                'recruitment.offer_letters.respond', 'recruitment.offer_letters.send', 'recruitment.offer_letters.update', 'recruitment.offer_letters.view',
                'recruitment.onboarding.complete', 'recruitment.onboarding.create', 'recruitment.onboarding.delete',
                'recruitment.onboarding.update', 'recruitment.onboarding.verify', 'recruitment.onboarding.view',
                'recruitment.reports.view', 'recruitment.view',
            ],
            'HR Executive' => [
                'recruitment.candidates.create', 'recruitment.candidates.update', 'recruitment.candidates.view',
                'recruitment.interview_feedback.create', 'recruitment.interview_feedback.update', 'recruitment.interview_feedback.view',
                'recruitment.interviews.create', 'recruitment.interviews.update', 'recruitment.interviews.view',
                'recruitment.jobs.create', 'recruitment.jobs.update', 'recruitment.jobs.view',
                'recruitment.manage',
                'recruitment.offer_letters.create', 'recruitment.offer_letters.download', 'recruitment.offer_letters.respond',
                'recruitment.offer_letters.send', 'recruitment.offer_letters.update', 'recruitment.offer_letters.view',
                'recruitment.onboarding.create', 'recruitment.onboarding.update', 'recruitment.onboarding.verify', 'recruitment.onboarding.view',
                'recruitment.reports.view', 'recruitment.view',
            ],
            'Manager' => [
                'recruitment.interviews.view',
                'recruitment.interview_feedback.view',
                'recruitment.interview_feedback.create',
                'recruitment.interview_feedback.update',
            ],
        ];
        foreach ($roles as $role) {
            $granted = $matrix[$role] ?? [];
            foreach ($required as $perm) {
                if (in_array($perm, $granted, true)) {
                    return true;
                }
            }
        }
        return false;
    }
}

if (!function_exists('requireRecruitmentPermission')) {
    function requireRecruitmentPermission(PDO $db, $requiredPermissions, string $message = 'Unauthorized: Insufficient recruitment permissions.'): ?array {
        $caller = Auth::user();
        if (!callerHasRecruitmentPermission($db, $caller, $requiredPermissions)) {
            http_response_code(403);
            echo json_encode(['message' => $message]);
            return null;
        }
        return $caller;
    }
}

if (!function_exists('resolveInterviewHierarchyScope')) {
    function resolveInterviewHierarchyScope(PDO $db, array $caller): ?array {
        $scope = (function_exists('resolveHrAdminHierarchyScope') ? resolveHrAdminHierarchyScope($db, $caller) : null)
            ?? (function_exists('resolveHrExecutiveHierarchyScope') ? resolveHrExecutiveHierarchyScope($db, $caller) : null)
            ?? (function_exists('resolveManagerHierarchyScope') ? resolveManagerHierarchyScope($db, $caller) : null);

        if ($scope === null) {
            return null;
        }
        if (($scope['caller_emp_id'] ?? 0) <= 0) {
            return [];
        }
        return array_values(array_unique(array_merge([(int)$scope['caller_emp_id']], array_map('intval', $scope['team_ids'] ?? []))));
    }
}

if (!function_exists('authorizeInterviewTargetEmployee')) {
    function authorizeInterviewTargetEmployee(PDO $db, array $caller, int $targetEmpId): array {
        if (function_exists('authorizeHrAdminTargetEmployee')) {
            $check = authorizeHrAdminTargetEmployee($db, $caller, $targetEmpId, true);
            if (!$check['ok']) {
                return $check;
            }
        }
        if (function_exists('authorizeHrExecutiveTargetEmployee')) {
            $check = authorizeHrExecutiveTargetEmployee($db, $caller, $targetEmpId, true);
            if (!$check['ok']) {
                return $check;
            }
        }
        return ['ok' => true];
    }
}

if (!function_exists('getAllowedDocumentMimeMap')) {
    function getAllowedDocumentMimeMap(): array {
        return [
            'pdf'  => ['application/pdf', 'application/x-pdf'],
            'doc'  => ['application/msword', 'application/vnd.ms-word', 'application/x-msword', 'application/vnd.ms-office', 'application/cdfv2', 'application/x-ole-storage'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/x-zip-compressed', 'application/octet-stream'],
            'jpg'  => ['image/jpeg', 'image/pjpeg'],
            'jpeg' => ['image/jpeg', 'image/pjpeg'],
            'png'  => ['image/png'],
        ];
    }
}

if (!function_exists('validateAndStoreUploadedDocument')) {
    /**
     * Validates an uploaded file (UPLOAD_ERR_OK, size, extension, finfo MIME) and moves it safely.
     *
     * @return array{ok:bool, status?:int, message?:string, filename?:string, full_path?:string, mime?:string, size?:int, original_name?:string}
     */
    function validateAndStoreUploadedDocument(array $file, array $allowedExts, int $maxBytes, string $targetDir, string $filenamePrefix): array {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return ['ok' => false, 'status' => 400, 'message' => 'File upload error code: ' . (int)($file['error'] ?? -1)];
        }
        $tmpPath = (string)($file['tmp_name'] ?? '');
        if ($tmpPath === '' || !file_exists($tmpPath)) {
            return ['ok' => false, 'status' => 400, 'message' => 'Uploaded temporary file is missing.'];
        }
        $size = (int)($file['size'] ?? filesize($tmpPath));
        if ($size <= 0 || $size > $maxBytes) {
            $maxMb = (int)round($maxBytes / (1024 * 1024));
            return ['ok' => false, 'status' => 400, 'message' => "File size must be between 1 byte and {$maxMb} MB."];
        }

        $origName = basename((string)($file['name'] ?? 'document'));
        $ext = strtolower((string)pathinfo($origName, PATHINFO_EXTENSION));
        if ($ext === '' || !in_array($ext, $allowedExts, true)) {
            return ['ok' => false, 'status' => 400, 'message' => 'Invalid file format. Allowed: ' . implode(', ', $allowedExts)];
        }

        $mimeMap = getAllowedDocumentMimeMap();
        $allowedMimes = $mimeMap[$ext] ?? [];
        $detectedMime = '';
        if (function_exists('finfo_open')) {
            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $detectedMime = strtolower((string)@finfo_file($finfo, $tmpPath));
                @finfo_close($finfo);
            }
        }
        if ($detectedMime === '' || !in_array($detectedMime, $allowedMimes, true)) {
            return ['ok' => false, 'status' => 400, 'message' => 'File content MIME type does not match its extension.'];
        }
        $header = @file_get_contents($tmpPath, false, null, 0, 8);
        if ($ext === 'pdf' && ($header === false || strpos($header, '%PDF-') !== 0)) {
            return ['ok' => false, 'status' => 400, 'message' => 'Invalid PDF file signature.'];
        }
        if ($ext === 'png' && ($header === false || substr($header, 0, 8) !== "\x89PNG\r\n\x1a\n")) {
            return ['ok' => false, 'status' => 400, 'message' => 'Invalid PNG file signature.'];
        }
        if (($ext === 'jpg' || $ext === 'jpeg') && ($header === false || substr($header, 0, 3) !== "\xFF\xD8\xFF")) {
            return ['ok' => false, 'status' => 400, 'message' => 'Invalid JPEG file signature.'];
        }
        if ($ext === 'docx' && ($header === false || substr($header, 0, 2) !== 'PK')) {
            return ['ok' => false, 'status' => 400, 'message' => 'Invalid DOCX archive signature.'];
        }

        if (!is_dir($targetDir) && !@mkdir($targetDir, 0750, true) && !is_dir($targetDir)) {
            return ['ok' => false, 'status' => 500, 'message' => 'Failed to initialize upload directory.'];
        }

        $safePrefix = preg_replace('/[^a-zA-Z0-9_-]/', '', $filenamePrefix) ?: 'doc';
        $filename = $safePrefix . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        $destPath = rtrim($targetDir, '/\\') . DIRECTORY_SEPARATOR . $filename;

        $moved = is_uploaded_file($tmpPath) ? @move_uploaded_file($tmpPath, $destPath) : @rename($tmpPath, $destPath);
        if (!$moved) {
            return ['ok' => false, 'status' => 500, 'message' => 'Failed to save uploaded file.'];
        }

        return [
            'ok'            => true,
            'filename'      => $filename,
            'full_path'     => $destPath,
            'mime'          => $detectedMime,
            'size'          => $size,
            'original_name' => preg_replace('/[^\w.\- ()]/', '_', $origName) ?: $filename,
        ];
    }
}

if (!function_exists('resolveSafePathWithinBase')) {
    function resolveSafePathWithinBase(string $baseDir, string $fullCandidatePath): ?string {
        $realBase = realpath($baseDir);
        $realFile = realpath($fullCandidatePath);
        if ($realBase === false || $realFile === false || !is_file($realFile)) {
            return null;
        }
        $normBase = rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (strpos($realFile, $normBase) !== 0) {
            return null;
        }
        return $realFile;
    }
}

if (!function_exists('sanitizeDownloadFilename')) {
    function sanitizeDownloadFilename(string $name, string $fallback = 'document'): string {
        $base = basename(str_replace(["\r", "\n", "\0", '"', '\\', '/'], '', $name));
        $base = trim($base);
        return $base !== '' ? $base : $fallback;
    }
}

// ==========================================
// JOB OPENINGS
// ==========================================

Router::get('/api/job-openings', function() {
    $db = Database::getConnection();
    if (!requireRecruitmentPermission($db, 'recruitment.jobs.view', 'Unauthorized: You do not have permission to view job openings.')) {
        return;
    }
    
    $status = $_GET['status'] ?? null;
    $departmentId = $_GET['department_id'] ?? null;
    $employmentType = $_GET['employment_type'] ?? null;
    
    $query = "
        SELECT j.*, d.name as department_name, des.title as designation_name
        FROM job_openings j
        LEFT JOIN departments d ON j.department_id = d.id
        LEFT JOIN designations des ON j.designation_id = des.id
        WHERE j.deleted_at IS NULL
    ";
    
    $params = [];
    if ($status) { $query .= " AND j.status = :status"; $params['status'] = $status; }
    if ($departmentId) { $query .= " AND j.department_id = :dept_id"; $params['dept_id'] = $departmentId; }
    if ($employmentType) { $query .= " AND j.employment_type = :emp_type"; $params['emp_type'] = $employmentType; }
    
    $query .= " ORDER BY j.created_at DESC";
    
    $stmt = $db->prepare($query);
    $stmt->execute($params);
    $records = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Structure data
    $data = array_map(function($row) {
        $row['department'] = $row['department_name'] ? ['id' => $row['department_id'], 'name' => $row['department_name']] : null;
        $row['designation'] = $row['designation_name'] ? ['id' => $row['designation_id'], 'name' => $row['designation_name']] : null;
        return $row;
    }, $records);
    
    echo json_encode([
        'data' => $data,
        'current_page' => 1,
        'last_page' => 1,
        'total' => count($data)
    ]);
});

Router::get('/api/job-openings/{id}', function($id) {
    $db = Database::getConnection();
    if (!requireRecruitmentPermission($db, 'recruitment.jobs.view', 'Unauthorized: You do not have permission to view job opening details.')) {
        return;
    }
    
    $stmt = $db->prepare("
        SELECT j.*, d.name as department_name, des.title as designation_name
        FROM job_openings j
        LEFT JOIN departments d ON j.department_id = d.id
        LEFT JOIN designations des ON j.designation_id = des.id
        WHERE j.id = :id AND j.deleted_at IS NULL
    ");
    $stmt->execute(['id' => $id]);
    $job = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$job) {
        http_response_code(404);
        echo json_encode(['message' => 'Job opening not found']);
        return;
    }
    
    $job['department'] = $job['department_name'] ? ['id' => $job['department_id'], 'name' => $job['department_name']] : null;
    $job['designation'] = $job['designation_name'] ? ['id' => $job['designation_id'], 'name' => $job['designation_name']] : null;
    
    echo json_encode(['data' => $job]);
});

Router::post('/api/job-openings', function() {
    $db = Database::getConnection();
    $caller = requireRecruitmentPermission($db, 'recruitment.jobs.create', 'Unauthorized: You do not have permission to create job openings.');
    if (!$caller) {
        return;
    }
    $userId = (int)($caller['id'] ?? $caller['user_id'] ?? 0);
    global $input;
    
    // Required fields: title, department_id, employment_type, location, description
    if (empty($input['title']) || empty($input['department_id']) || empty($input['employment_type']) || empty($input['location']) || empty($input['description'])) {
        http_response_code(400);
        echo json_encode(['message' => 'Missing required fields']);
        return;
    }
    
    // Generate a unique job_code
    $jobCode = 'JOB-' . strtoupper(substr(uniqid(), -6));
    
    $stmt = $db->prepare("
        INSERT INTO job_openings (
            job_code, title, department_id, designation_id, employment_type,
            location, openings_count, description, requirements, responsibilities,
            experience_min, experience_max, salary_min, salary_max, application_deadline,
            status, created_by, created_at, updated_at
        ) VALUES (
            :job_code, :title, :department_id, :designation_id, :employment_type,
            :location, :openings_count, :description, :requirements, :responsibilities,
            :experience_min, :experience_max, :salary_min, :salary_max, :application_deadline,
            :status, :created_by, NOW(), NOW()
        )
    ");
    
    $jobStatus = $input['status'] ?? 'Draft';
    if (!in_array($jobStatus, ['Draft', 'Open', 'Closed'], true)) {
        http_response_code(400);
        echo json_encode(['message' => 'Invalid job opening status.']);
        return;
    }

    $stmt->execute([
        'job_code' => $jobCode,
        'title' => $input['title'],
        'department_id' => $input['department_id'],
        'designation_id' => $input['designation_id'] ?? null,
        'employment_type' => $input['employment_type'],
        'location' => $input['location'],
        'openings_count' => $input['openings_count'] ?? 1,
        'description' => $input['description'],
        'requirements' => $input['requirements'] ?? null,
        'responsibilities' => $input['responsibilities'] ?? null,
        'experience_min' => $input['experience_min'] ?? 0,
        'experience_max' => $input['experience_max'] ?? null,
        'salary_min' => $input['salary_min'] ?? null,
        'salary_max' => $input['salary_max'] ?? null,
        'application_deadline' => !empty($input['application_deadline']) ? $input['application_deadline'] : null,
        'status' => $jobStatus,
        'created_by' => $userId
    ]);
    
    $id = $db->lastInsertId();
    echo json_encode(['message' => 'Job opening created successfully', 'id' => $id]);
});

Router::put('/api/job-openings/{id}', function($id) {
    $db = Database::getConnection();
    if (!requireRecruitmentPermission($db, 'recruitment.jobs.update', 'Unauthorized: You do not have permission to update job openings.')) {
        return;
    }
    global $input;
    $jobId = (int)$id;

    $checkStmt = $db->prepare("SELECT id FROM job_openings WHERE id = :id AND deleted_at IS NULL");
    $checkStmt->execute(['id' => $jobId]);
    if (!$checkStmt->fetchColumn()) {
        http_response_code(404);
        echo json_encode(['message' => 'Job opening not found']);
        return;
    }
    if (array_key_exists('status', $input) && !in_array($input['status'], ['Draft', 'Open', 'Closed'], true)) {
        http_response_code(400);
        echo json_encode(['message' => 'Invalid job opening status.']);
        return;
    }
    
    $updates = [];
    $params = ['id' => $jobId];
    
    $fields = ['title', 'department_id', 'designation_id', 'employment_type', 'location', 'openings_count', 'description', 'requirements', 'responsibilities', 'experience_min', 'experience_max', 'salary_min', 'salary_max', 'application_deadline', 'status'];
    
    foreach ($fields as $field) {
        if (array_key_exists($field, $input)) {
            $updates[] = "$field = :$field";
            $params[$field] = ($field === 'application_deadline' && empty($input[$field])) ? null : $input[$field];
        }
    }
    
    if (empty($updates)) {
        http_response_code(400);
        echo json_encode(['message' => 'No data provided to update']);
        return;
    }
    
    $updates[] = "updated_at = NOW()";
    
    $sql = "UPDATE job_openings SET " . implode(', ', $updates) . " WHERE id = :id AND deleted_at IS NULL";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    
    echo json_encode(['message' => 'Job opening updated successfully']);
});

Router::delete('/api/job-openings/{id}', function($id) {
    $db = Database::getConnection();
    if (!requireRecruitmentPermission($db, 'recruitment.jobs.delete', 'Unauthorized: You do not have permission to delete job openings.')) {
        return;
    }
    $jobId = (int)$id;
    
    // Soft delete
    $stmt = $db->prepare("UPDATE job_openings SET deleted_at = NOW() WHERE id = :id AND deleted_at IS NULL");
    $stmt->execute(['id' => $jobId]);
    if ($stmt->rowCount() === 0) {
        http_response_code(404);
        echo json_encode(['message' => 'Job opening not found']);
        return;
    }
    
    echo json_encode(['message' => 'Job opening deleted successfully']);
});

// ==========================================
// CANDIDATES
// ==========================================

Router::get('/api/candidates', function() {
    $db = Database::getConnection();
    if (!requireRecruitmentPermission($db, 'recruitment.candidates.view', 'Unauthorized: You do not have permission to view candidates.')) {
        return;
    }
    
    $status = $_GET['status'] ?? null;
    $jobOpeningId = $_GET['job_opening_id'] ?? null;
    $search = $_GET['search'] ?? null;
    
    $query = "
        SELECT c.*, j.title as job_title, j.job_code
        FROM candidates c
        LEFT JOIN job_openings j ON c.job_opening_id = j.id
        WHERE c.deleted_at IS NULL
    ";
    
    $params = [];
    if ($status) { $query .= " AND c.status = :status"; $params['status'] = $status; }
    if ($jobOpeningId) { $query .= " AND c.job_opening_id = :job_id"; $params['job_id'] = $jobOpeningId; }
    if ($search) {
        $query .= " AND (c.first_name LIKE :search OR c.last_name LIKE :search OR c.email LIKE :search OR c.candidate_code LIKE :search)";
        $params['search'] = "%$search%";
    }
    
    $query .= " ORDER BY c.created_at DESC";
    
    $stmt = $db->prepare($query);
    $stmt->execute($params);
    $records = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $data = array_map(function($row) {
        $row['job_opening'] = $row['job_title'] ? ['id' => $row['job_opening_id'], 'title' => $row['job_title'], 'job_code' => $row['job_code']] : null;
        $row['resume'] = $row['resume_path'] ? [
            'exists' => true,
            'original_name' => $row['resume_original_name'],
            'mime_type' => $row['resume_mime_type'],
            'size' => $row['resume_size'],
            'uploaded_at' => $row['resume_uploaded_at']
        ] : null;
        return $row;
    }, $records);
    
    echo json_encode([
        'data' => $data,
        'current_page' => 1,
        'last_page' => 1,
        'total' => count($data)
    ]);
});

Router::get('/api/candidates/{id}', function($id) {
    $db = Database::getConnection();
    if (!requireRecruitmentPermission($db, 'recruitment.candidates.view', 'Unauthorized: You do not have permission to view candidate details.')) {
        return;
    }
    
    $stmt = $db->prepare("
        SELECT c.*, j.title as job_title, j.job_code
        FROM candidates c
        LEFT JOIN job_openings j ON c.job_opening_id = j.id
        WHERE c.id = :id AND c.deleted_at IS NULL
    ");
    $stmt->execute(['id' => $id]);
    $candidate = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$candidate) {
        http_response_code(404);
        echo json_encode(['message' => 'Candidate not found']);
        return;
    }
    
    $candidate['job_opening'] = $candidate['job_title'] ? ['id' => $candidate['job_opening_id'], 'title' => $candidate['job_title'], 'job_code' => $candidate['job_code']] : null;
    $candidate['resume'] = $candidate['resume_path'] ? [
        'exists' => true,
        'original_name' => $candidate['resume_original_name'],
        'mime_type' => $candidate['resume_mime_type'],
        'size' => $candidate['resume_size'],
        'uploaded_at' => $candidate['resume_uploaded_at']
    ] : null;
    
    echo json_encode(['data' => $candidate]);
});

Router::post('/api/candidates', function() {
    $db = Database::getConnection();
    $caller = requireRecruitmentPermission($db, 'recruitment.candidates.create', 'Unauthorized: You do not have permission to create candidates.');
    if (!$caller) {
        return;
    }
    $userId = (int)($caller['id'] ?? $caller['user_id'] ?? 0);
    global $input;
    
    if (empty($input['first_name']) || empty($input['last_name']) || empty($input['email']) || empty($input['job_opening_id'])) {
        http_response_code(400);
        echo json_encode(['message' => 'Missing required fields']);
        return;
    }
    
    $candidateCode = 'CAN-' . strtoupper(substr(uniqid(), -6));
    
    $stmt = $db->prepare("
        INSERT INTO candidates (
            candidate_code, first_name, last_name, email, phone, alternate_phone,
            date_of_birth, gender, current_location, address, highest_qualification,
            total_experience_years, current_company, current_designation, expected_salary,
            notice_period_days, source, job_opening_id, status, notes, created_by, created_at, updated_at
        ) VALUES (
            :code, :first_name, :last_name, :email, :phone, :alternate_phone,
            :dob, :gender, :loc, :addr, :qual,
            :exp, :comp, :desig, :sal,
            :np, :source, :job_id, :status, :notes, :created_by, NOW(), NOW()
        )
    ");
    
    $stmt->execute([
        'code' => $candidateCode,
        'first_name' => $input['first_name'],
        'last_name' => $input['last_name'],
        'email' => $input['email'],
        'phone' => $input['phone'] ?? null,
        'alternate_phone' => $input['alternate_phone'] ?? null,
        'dob' => !empty($input['date_of_birth']) ? $input['date_of_birth'] : null,
        'gender' => $input['gender'] ?? null,
        'loc' => $input['current_location'] ?? null,
        'addr' => $input['address'] ?? null,
        'qual' => $input['highest_qualification'] ?? null,
        'exp' => $input['total_experience_years'] ?? 0,
        'comp' => $input['current_company'] ?? null,
        'desig' => $input['current_designation'] ?? null,
        'sal' => $input['expected_salary'] ?? null,
        'np' => $input['notice_period_days'] ?? null,
        'source' => $input['source'] ?? null,
        'job_id' => $input['job_opening_id'],
        'status' => $input['status'] ?? 'New',
        'notes' => $input['notes'] ?? null,
        'created_by' => $userId
    ]);
    
    $id = $db->lastInsertId();
    echo json_encode(['message' => 'Candidate created successfully', 'id' => $id]);
});

Router::put('/api/candidates/{id}', function($id) {
    $db = Database::getConnection();
    if (!requireRecruitmentPermission($db, 'recruitment.candidates.update', 'Unauthorized: You do not have permission to update candidates.')) {
        return;
    }
    global $input;
    $candId = (int)$id;

    $checkStmt = $db->prepare("SELECT id FROM candidates WHERE id = :id AND deleted_at IS NULL");
    $checkStmt->execute(['id' => $candId]);
    if (!$checkStmt->fetchColumn()) {
        http_response_code(404);
        echo json_encode(['message' => 'Candidate not found']);
        return;
    }
    if (array_key_exists('status', $input) && !in_array($input['status'], ['New', 'Screening', 'Shortlisted', 'Rejected', 'Hired'], true)) {
        http_response_code(400);
        echo json_encode(['message' => 'Invalid candidate status.']);
        return;
    }
    
    $updates = [];
    $params = ['id' => $candId];
    
    $fields = ['first_name', 'last_name', 'email', 'phone', 'alternate_phone', 'date_of_birth', 'gender', 'current_location', 'address', 'highest_qualification', 'total_experience_years', 'current_company', 'current_designation', 'expected_salary', 'notice_period_days', 'source', 'job_opening_id', 'status', 'notes'];
    
    foreach ($fields as $field) {
        if (array_key_exists($field, $input)) {
            $updates[] = "$field = :$field";
            $params[$field] = ($field === 'date_of_birth' && empty($input[$field])) ? null : $input[$field];
        }
    }
    
    if (empty($updates)) {
        http_response_code(400);
        echo json_encode(['message' => 'No data provided to update']);
        return;
    }
    
    $updates[] = "updated_at = NOW()";
    $sql = "UPDATE candidates SET " . implode(', ', $updates) . " WHERE id = :id AND deleted_at IS NULL";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    
    echo json_encode(['message' => 'Candidate updated successfully']);
});

Router::delete('/api/candidates/{id}', function($id) {
    $db = Database::getConnection();
    if (!requireRecruitmentPermission($db, 'recruitment.candidates.delete', 'Unauthorized: You do not have permission to delete candidates.')) {
        return;
    }
    $candId = (int)$id;
    
    $stmt = $db->prepare("UPDATE candidates SET deleted_at = NOW() WHERE id = :id AND deleted_at IS NULL");
    $stmt->execute(['id' => $candId]);
    if ($stmt->rowCount() === 0) {
        http_response_code(404);
        echo json_encode(['message' => 'Candidate not found']);
        return;
    }
    
    echo json_encode(['message' => 'Candidate deleted successfully']);
});

// RESUME ACTIONS
Router::post('/api/candidates/{id}/resume', function($id) {
    $db = Database::getConnection();
    if (!requireRecruitmentPermission($db, ['recruitment.candidates.update', 'recruitment.candidates.create'], 'Unauthorized: You do not have permission to upload candidate resumes.')) {
        return;
    }
    $candId = (int)$id;
    if ($candId <= 0) {
        http_response_code(400);
        echo json_encode(['message' => 'Invalid candidate ID']);
        return;
    }

    $existStmt = $db->prepare("SELECT id, resume_path FROM candidates WHERE id = :id AND deleted_at IS NULL");
    $existStmt->execute(['id' => $candId]);
    $existingCand = $existStmt->fetch(PDO::FETCH_ASSOC);
    if (!$existingCand) {
        http_response_code(404);
        echo json_encode(['message' => 'Candidate not found']);
        return;
    }

    if (!isset($_FILES['resume'])) {
        http_response_code(400);
        echo json_encode(['message' => 'Valid resume file is required']);
        return;
    }

    $uploadDir = __DIR__ . '/uploads/resumes';
    $stored = validateAndStoreUploadedDocument($_FILES['resume'], ['pdf', 'doc', 'docx'], 5 * 1024 * 1024, $uploadDir, 'resume_' . $candId);
    if (!$stored['ok']) {
        http_response_code($stored['status'] ?? 400);
        echo json_encode(['message' => $stored['message']]);
        return;
    }

    $oldResumePath = $existingCand['resume_path'] ?? null;

    try {
        $stmt = $db->prepare("
            UPDATE candidates SET
                resume_path = :path,
                resume_original_name = :name,
                resume_mime_type = :mime,
                resume_size = :size,
                resume_uploaded_at = NOW(),
                updated_at = NOW()
            WHERE id = :id AND deleted_at IS NULL
        ");

        $stmt->execute([
            'path' => 'uploads/resumes/' . $stored['filename'],
            'name' => $stored['original_name'],
            'mime' => $stored['mime'],
            'size' => $stored['size'],
            'id' => $candId
        ]);
    } catch (\Throwable $e) {
        @unlink($stored['full_path']);
        http_response_code(500);
        echo json_encode(['message' => 'Failed to save resume metadata.']);
        return;
    }

    // Safe cleanup of old file only after DB update succeeds
    if (!empty($oldResumePath)) {
        $oldSafe = resolveSafePathWithinBase($uploadDir, __DIR__ . '/' . $oldResumePath);
        if ($oldSafe && $oldSafe !== $stored['full_path']) {
            @unlink($oldSafe);
        }
    }

    // Fetch updated candidate
    $cStmt = $db->prepare("SELECT * FROM candidates WHERE id = :id AND deleted_at IS NULL");
    $cStmt->execute(['id' => $candId]);
    $candidate = $cStmt->fetch(PDO::FETCH_ASSOC);

    $candidate['resume'] = $candidate['resume_path'] ? [
        'exists' => true,
        'original_name' => $candidate['resume_original_name'],
        'mime_type' => $candidate['resume_mime_type'],
        'size' => $candidate['resume_size'],
        'uploaded_at' => $candidate['resume_uploaded_at']
    ] : null;

    echo json_encode([
        'message' => 'Resume uploaded successfully',
        'data' => $candidate,
        'extraction' => [
            'status' => 'completed',
            'fields' => []
        ]
    ]);
});

Router::get('/api/candidates/{id}/resume', function($id) {
    $db = Database::getConnection();
    if (!requireRecruitmentPermission($db, 'recruitment.candidates.view', 'Unauthorized: You do not have permission to download candidate resumes.')) {
        return;
    }
    $candId = (int)$id;

    $stmt = $db->prepare("SELECT resume_path, resume_original_name, resume_mime_type FROM candidates WHERE id = :id AND deleted_at IS NULL");
    $stmt->execute(['id' => $candId]);
    $cand = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$cand || empty($cand['resume_path'])) {
        http_response_code(404);
        echo json_encode(['message' => 'Resume not found']);
        return;
    }

    $uploadDir = __DIR__ . '/uploads/resumes';
    $filePath = resolveSafePathWithinBase($uploadDir, __DIR__ . '/' . $cand['resume_path']);
    if (!$filePath) {
        http_response_code(404);
        echo json_encode(['message' => 'File missing from server']);
        return;
    }

    $downloadName = sanitizeDownloadFilename((string)($cand['resume_original_name'] ?? ''), 'resume.pdf');
    header('X-Content-Type-Options: nosniff');
    header('Content-Type: ' . ($cand['resume_mime_type'] ?: 'application/octet-stream'));
    header('Content-Disposition: attachment; filename="' . $downloadName . '"');
    header('Content-Length: ' . filesize($filePath));
    readfile($filePath);
});

Router::delete('/api/candidates/{id}/resume', function($id) {
    $db = Database::getConnection();
    if (!requireRecruitmentPermission($db, ['recruitment.candidates.update', 'recruitment.candidates.delete'], 'Unauthorized: You do not have permission to delete candidate resumes.')) {
        return;
    }
    $candId = (int)$id;

    $existStmt = $db->prepare("SELECT id, resume_path FROM candidates WHERE id = :id AND deleted_at IS NULL");
    $existStmt->execute(['id' => $candId]);
    $existing = $existStmt->fetch(PDO::FETCH_ASSOC);
    if (!$existing) {
        http_response_code(404);
        echo json_encode(['message' => 'Candidate not found']);
        return;
    }

    $stmt = $db->prepare("UPDATE candidates SET resume_path = NULL, resume_original_name = NULL, resume_mime_type = NULL, resume_size = NULL, resume_uploaded_at = NULL, updated_at = NOW() WHERE id = :id AND deleted_at IS NULL");
    $stmt->execute(['id' => $candId]);

    if (!empty($existing['resume_path'])) {
        $oldSafe = resolveSafePathWithinBase(__DIR__ . '/uploads/resumes', __DIR__ . '/' . $existing['resume_path']);
        if ($oldSafe) {
            @unlink($oldSafe);
        }
    }

    $cStmt = $db->prepare("SELECT * FROM candidates WHERE id = :id AND deleted_at IS NULL");
    $cStmt->execute(['id' => $candId]);
    $candidate = $cStmt->fetch(PDO::FETCH_ASSOC);
    $candidate['resume'] = null;
    
    echo json_encode(['message' => 'Resume deleted successfully', 'data' => $candidate]);
});

// STATUS UPDATE (PATCH)
Router::patch('/api/candidates/{id}/status', function($id) {
    $db = Database::getConnection();
    $caller = requireRecruitmentPermission($db, 'recruitment.candidates.update', 'Unauthorized: You do not have permission to update candidate status.');
    if (!$caller) {
        return;
    }
    $userId = (int)($caller['id'] ?? $caller['user_id'] ?? 0);
    global $input;
    $candId = (int)$id;
    
    $toStatus = $input['status'] ?? null;
    $remarks = $input['remarks'] ?? null;
    
    if (!$toStatus || !in_array($toStatus, ['New', 'Screening', 'Shortlisted', 'Rejected', 'Hired'], true)) {
        http_response_code(400);
        echo json_encode(['message' => 'Valid candidate status is required']);
        return;
    }
    
    // Get current status
    $stmt = $db->prepare("SELECT status FROM candidates WHERE id = :id AND deleted_at IS NULL");
    $stmt->execute(['id' => $candId]);
    $current = $stmt->fetchColumn();
    
    if (!$current) {
        http_response_code(404);
        echo json_encode(['message' => 'Candidate not found']);
        return;
    }
    
    // Update status
    $stmt = $db->prepare("UPDATE candidates SET status = :status, updated_at = NOW() WHERE id = :id AND deleted_at IS NULL");
    $stmt->execute(['status' => $toStatus, 'id' => $candId]);
    
    // Log history
    $stmt = $db->prepare("
        INSERT INTO candidate_status_histories (candidate_id, from_status, to_status, changed_by, remarks, changed_at, created_at, updated_at)
        VALUES (:id, :from, :to, :by, :rem, NOW(), NOW(), NOW())
    ");
    $stmt->execute([
        'id' => $candId,
        'from' => $current,
        'to' => $toStatus,
        'by' => $userId,
        'rem' => $remarks
    ]);
    
    echo json_encode(['message' => 'Candidate status updated successfully']);
});

// STATUS HISTORY
Router::get('/api/candidates/{id}/status-history', function($id) {
    $db = Database::getConnection();
    if (!requireRecruitmentPermission($db, 'recruitment.candidates.view', 'Unauthorized: You do not have permission to view candidate status history.')) {
        return;
    }
    $candId = (int)$id;
    $existStmt = $db->prepare("SELECT id FROM candidates WHERE id = :id AND deleted_at IS NULL");
    $existStmt->execute(['id' => $candId]);
    if (!$existStmt->fetchColumn()) {
        http_response_code(404);
        echo json_encode(['message' => 'Candidate not found']);
        return;
    }
    
    $stmt = $db->prepare("
        SELECT h.*, u.name as changed_by_name
        FROM candidate_status_histories h
        LEFT JOIN users u ON h.changed_by = u.id
        WHERE h.candidate_id = :id
        ORDER BY h.changed_at DESC
    ");
    $stmt->execute(['id' => $id]);
    
    echo json_encode(['data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
});

// ==========================================
// INTERVIEWS
// ==========================================

Router::get('/api/interviews', function() {
    $db = Database::getConnection();
    $caller = requireRecruitmentPermission($db, 'recruitment.interviews.view', 'Unauthorized: You do not have permission to view interviews.');
    if (!$caller) {
        return;
    }

    $scopeIds = resolveInterviewHierarchyScope($db, $caller);
    if ($scopeIds !== null && empty($scopeIds)) {
        echo json_encode([
            'data' => [],
            'current_page' => 1,
            'last_page' => 1,
            'total' => 0
        ]);
        return;
    }
    
    $status = $_GET['status'] ?? null;
    $candidateId = $_GET['candidate_id'] ?? null;
    $jobOpeningId = $_GET['job_opening_id'] ?? null;
    $interviewerId = $_GET['interviewer_employee_id'] ?? null;
    
    $query = "
        SELECT i.*, 
               c.first_name as candidate_first_name, c.last_name as candidate_last_name,
               j.title as job_title, j.job_code,
               e.first_name as interviewer_first_name, e.last_name as interviewer_last_name
        FROM interviews i
        LEFT JOIN candidates c ON i.candidate_id = c.id
        LEFT JOIN job_openings j ON i.job_opening_id = j.id
        LEFT JOIN employees e ON i.interviewer_employee_id = e.id
        WHERE i.deleted_at IS NULL
    ";
    
    $params = [];
    if ($status) { $query .= " AND i.status = :status"; $params['status'] = $status; }
    if ($candidateId) { $query .= " AND i.candidate_id = :can_id"; $params['can_id'] = $candidateId; }
    if ($jobOpeningId) { $query .= " AND i.job_opening_id = :job_id"; $params['job_id'] = $jobOpeningId; }
    if ($interviewerId) { $query .= " AND i.interviewer_employee_id = :int_id"; $params['int_id'] = $interviewerId; }
    if ($scopeIds !== null) {
        $scopePlaceholders = [];
        foreach (array_values($scopeIds) as $idx => $sid) {
            $key = "scope_int_$idx";
            $scopePlaceholders[] = ":$key";
            $params[$key] = (int)$sid;
        }
        $query .= " AND i.interviewer_employee_id IN (" . implode(',', $scopePlaceholders) . ")";
    }
    
    $query .= " ORDER BY i.scheduled_at ASC";
    
    $stmt = $db->prepare($query);
    $stmt->execute($params);
    $records = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $data = array_map(function($row) {
        $row['candidate'] = $row['candidate_first_name'] ? ['id' => $row['candidate_id'], 'first_name' => $row['candidate_first_name'], 'last_name' => $row['candidate_last_name']] : null;
        $row['job_opening'] = $row['job_title'] ? ['id' => $row['job_opening_id'], 'title' => $row['job_title'], 'job_code' => $row['job_code']] : null;
        $row['interviewer'] = $row['interviewer_first_name'] ? ['id' => $row['interviewer_employee_id'], 'first_name' => $row['interviewer_first_name'], 'last_name' => $row['interviewer_last_name']] : null;
        return $row;
    }, $records);
    
    echo json_encode([
        'data' => $data,
        'current_page' => 1,
        'last_page' => 1,
        'total' => count($data)
    ]);
});

Router::get('/api/interviews/{id}', function($id) {
    $db = Database::getConnection();
    $caller = requireRecruitmentPermission($db, 'recruitment.interviews.view', 'Unauthorized: You do not have permission to view interview details.');
    if (!$caller) {
        return;
    }
    
    $stmt = $db->prepare("
        SELECT i.*, 
               c.first_name as candidate_first_name, c.last_name as candidate_last_name,
               j.title as job_title, j.job_code,
               e.first_name as interviewer_first_name, e.last_name as interviewer_last_name
        FROM interviews i
        LEFT JOIN candidates c ON i.candidate_id = c.id
        LEFT JOIN job_openings j ON i.job_opening_id = j.id
        LEFT JOIN employees e ON i.interviewer_employee_id = e.id
        WHERE i.id = :id AND i.deleted_at IS NULL
    ");
    $stmt->execute(['id' => $id]);
    $interview = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$interview) {
        http_response_code(404);
        echo json_encode(['message' => 'Interview not found']);
        return;
    }

    $scopeIds = resolveInterviewHierarchyScope($db, $caller);
    if ($scopeIds !== null && !in_array((int)($interview['interviewer_employee_id'] ?? 0), $scopeIds, true)) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: You can only view interviews assigned to yourself or your reportees.']);
        return;
    }
    
    $interview['candidate'] = $interview['candidate_first_name'] ? ['id' => $interview['candidate_id'], 'first_name' => $interview['candidate_first_name'], 'last_name' => $interview['candidate_last_name']] : null;
    $interview['job_opening'] = $interview['job_title'] ? ['id' => $interview['job_opening_id'], 'title' => $interview['job_title'], 'job_code' => $interview['job_code']] : null;
    $interview['interviewer'] = $interview['interviewer_first_name'] ? ['id' => $interview['interviewer_employee_id'], 'first_name' => $interview['interviewer_first_name'], 'last_name' => $interview['interviewer_last_name']] : null;
    
    echo json_encode(['data' => $interview]);
});

Router::post('/api/interviews', function() {
    $db = Database::getConnection();
    $caller = requireRecruitmentPermission($db, 'recruitment.interviews.create', 'Unauthorized: You do not have permission to schedule interviews.');
    if (!$caller) {
        return;
    }
    $userId = (int)($caller['id'] ?? $caller['user_id'] ?? 0);
    global $input;
    
    if (empty($input['candidate_id']) || empty($input['job_opening_id']) || empty($input['interviewer_employee_id']) || empty($input['scheduled_at'])) {
        http_response_code(400);
        echo json_encode(['message' => 'Missing required fields']);
        return;
    }

    $authTarget = authorizeInterviewTargetEmployee($db, $caller, (int)$input['interviewer_employee_id']);
    if (!$authTarget['ok']) {
        http_response_code($authTarget['status'] ?? 403);
        echo json_encode(['message' => $authTarget['message'] ?? 'Unauthorized: Interviewer is outside your reporting hierarchy.']);
        return;
    }
    
    $stmt = $db->prepare("
        INSERT INTO interviews (
            candidate_id, job_opening_id, interviewer_employee_id, interview_type,
            interview_round, scheduled_at, duration_minutes, mode, location_or_link,
            status, remarks, created_by, created_at, updated_at
        ) VALUES (
            :can_id, :job_id, :int_id, :type,
            :round, :scheduled_at, :duration, :mode, :loc,
            :status, :remarks, :created_by, NOW(), NOW()
        )
    ");
    
    $stmt->execute([
        'can_id' => $input['candidate_id'],
        'job_id' => $input['job_opening_id'],
        'int_id' => $input['interviewer_employee_id'],
        'type' => $input['interview_type'] ?? 'Technical',
        'round' => $input['interview_round'] ?? 1,
        'scheduled_at' => $input['scheduled_at'],
        'duration' => $input['duration_minutes'] ?? 45,
        'mode' => $input['mode'] ?? 'Online',
        'loc' => $input['location_or_link'] ?? null,
        'status' => $input['status'] ?? 'Scheduled',
        'remarks' => $input['remarks'] ?? null,
        'created_by' => $userId
    ]);
    
    $id = $db->lastInsertId();
    echo json_encode(['message' => 'Interview scheduled successfully', 'id' => $id]);
});

Router::put('/api/interviews/{id}', function($id) {
    $db = Database::getConnection();
    $caller = requireRecruitmentPermission($db, 'recruitment.interviews.update', 'Unauthorized: You do not have permission to update interviews.');
    if (!$caller) {
        return;
    }
    global $input;

    $existingStmt = $db->prepare("SELECT id, interviewer_employee_id FROM interviews WHERE id = :id AND deleted_at IS NULL");
    $existingStmt->execute(['id' => $id]);
    $existingInterview = $existingStmt->fetch(PDO::FETCH_ASSOC);
    if (!$existingInterview) {
        http_response_code(404);
        echo json_encode(['message' => 'Interview not found']);
        return;
    }

    $authExisting = authorizeInterviewTargetEmployee($db, $caller, (int)($existingInterview['interviewer_employee_id'] ?? 0));
    if (!$authExisting['ok']) {
        http_response_code($authExisting['status'] ?? 403);
        echo json_encode(['message' => $authExisting['message'] ?? 'Unauthorized: Interview is outside your reporting hierarchy.']);
        return;
    }
    if (array_key_exists('interviewer_employee_id', $input)) {
        $authNew = authorizeInterviewTargetEmployee($db, $caller, (int)$input['interviewer_employee_id']);
        if (!$authNew['ok']) {
            http_response_code($authNew['status'] ?? 403);
            echo json_encode(['message' => $authNew['message'] ?? 'Unauthorized: Interviewer is outside your reporting hierarchy.']);
            return;
        }
    }
    
    $updates = [];
    $params = ['id' => $id];
    
    $fields = ['candidate_id', 'job_opening_id', 'interviewer_employee_id', 'interview_type', 'interview_round', 'scheduled_at', 'duration_minutes', 'mode', 'location_or_link', 'status', 'remarks'];
    
    foreach ($fields as $field) {
        if (array_key_exists($field, $input)) {
            $updates[] = "$field = :$field";
            $params[$field] = $input[$field];
        }
    }
    
    if (empty($updates)) {
        http_response_code(400);
        echo json_encode(['message' => 'No data provided to update']);
        return;
    }
    
    $updates[] = "updated_at = NOW()";
    $sql = "UPDATE interviews SET " . implode(', ', $updates) . " WHERE id = :id";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    
    echo json_encode(['message' => 'Interview updated successfully']);
});

Router::delete('/api/interviews/{id}', function($id) {
    $db = Database::getConnection();
    $caller = requireRecruitmentPermission($db, 'recruitment.interviews.delete', 'Unauthorized: You do not have permission to delete interviews.');
    if (!$caller) {
        return;
    }

    $existingStmt = $db->prepare("SELECT id, interviewer_employee_id FROM interviews WHERE id = :id AND deleted_at IS NULL");
    $existingStmt->execute(['id' => $id]);
    $existingInterview = $existingStmt->fetch(PDO::FETCH_ASSOC);
    if (!$existingInterview) {
        http_response_code(404);
        echo json_encode(['message' => 'Interview not found']);
        return;
    }
    $authExisting = authorizeInterviewTargetEmployee($db, $caller, (int)($existingInterview['interviewer_employee_id'] ?? 0));
    if (!$authExisting['ok']) {
        http_response_code($authExisting['status'] ?? 403);
        echo json_encode(['message' => $authExisting['message'] ?? 'Unauthorized: Interview is outside your reporting hierarchy.']);
        return;
    }
    
    $stmt = $db->prepare("UPDATE interviews SET deleted_at = NOW() WHERE id = :id");
    $stmt->execute(['id' => $id]);
    
    echo json_encode(['message' => 'Interview deleted successfully']);
});

// ==========================================
// INTERVIEW FEEDBACK
// ==========================================

Router::get('/api/interviews/{id}/feedback', function($id) {
    $db = Database::getConnection();
    $caller = requireRecruitmentPermission($db, 'recruitment.interview_feedback.view', 'Unauthorized: You do not have permission to view interview feedback.');
    if (!$caller) {
        return;
    }

    $intStmt = $db->prepare("SELECT id, interviewer_employee_id FROM interviews WHERE id = :id AND deleted_at IS NULL");
    $intStmt->execute(['id' => $id]);
    $interviewRow = $intStmt->fetch(PDO::FETCH_ASSOC);
    if (!$interviewRow) {
        http_response_code(404);
        echo json_encode(['message' => 'Interview not found']);
        return;
    }
    $scopeIds = resolveInterviewHierarchyScope($db, $caller);
    if ($scopeIds !== null && !in_array((int)($interviewRow['interviewer_employee_id'] ?? 0), $scopeIds, true)) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: You can only view feedback for interviews assigned to yourself or your reportees.']);
        return;
    }
    
    $stmt = $db->prepare("
        SELECT f.*, e.first_name as interviewer_first_name, e.last_name as interviewer_last_name
        FROM interview_feedback f
        LEFT JOIN employees e ON f.interviewer_employee_id = e.id
        WHERE f.interview_id = :id AND f.deleted_at IS NULL
    ");
    $stmt->execute(['id' => $id]);
    $feedback = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$feedback) {
        http_response_code(404);
        echo json_encode(['message' => 'Feedback not found']);
        return;
    }
    
    $feedback['interviewer'] = $feedback['interviewer_first_name'] ? ['id' => $feedback['interviewer_employee_id'], 'first_name' => $feedback['interviewer_first_name'], 'last_name' => $feedback['interviewer_last_name']] : null;
    
    echo json_encode(['data' => $feedback]);
});

Router::post('/api/interviews/{id}/feedback', function($id) {
    $db = Database::getConnection();
    $caller = requireRecruitmentPermission($db, 'recruitment.interview_feedback.create', 'Unauthorized: You do not have permission to submit interview feedback.');
    if (!$caller) {
        return;
    }
    global $input;
    
    // Check if interview exists
    $stmt = $db->prepare("SELECT interviewer_employee_id, status FROM interviews WHERE id = :id AND deleted_at IS NULL");
    $stmt->execute(['id' => $id]);
    $interviewRow = $stmt->fetch(PDO::FETCH_ASSOC);
    $interviewerId = $interviewRow['interviewer_employee_id'] ?? null;
    
    if (!$interviewRow || !$interviewerId) {
        http_response_code(404);
        echo json_encode(['message' => 'Interview not found']);
        return;
    }

    $mgrScope = function_exists('resolveManagerHierarchyScope') ? resolveManagerHierarchyScope($db, $caller) : null;
    if ($mgrScope !== null) {
        $callerEmpId = (int)$mgrScope['caller_emp_id'];
        if ($callerEmpId <= 0 || (int)$interviewerId !== $callerEmpId) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: You can only submit feedback for interviews assigned to yourself.']);
            return;
        }
        if (($interviewRow['status'] ?? '') !== 'Completed') {
            http_response_code(400);
            echo json_encode(['message' => 'Feedback can only be submitted after the interview is completed.']);
            return;
        }
        $interviewerId = $callerEmpId;
    } else {
        $authTarget = authorizeInterviewTargetEmployee($db, $caller, (int)$interviewerId);
        if (!$authTarget['ok']) {
            http_response_code($authTarget['status'] ?? 403);
            echo json_encode(['message' => $authTarget['message'] ?? 'Unauthorized: Interview is outside your reporting hierarchy.']);
            return;
        }
    }

    // Check if feedback already exists
    $stmt = $db->prepare("SELECT id FROM interview_feedback WHERE interview_id = :id AND deleted_at IS NULL");
    $stmt->execute(['id' => $id]);
    if ($stmt->fetchColumn()) {
        http_response_code(400);
        echo json_encode(['message' => 'Feedback already exists for this interview']);
        return;
    }
    
    if (empty($input['overall_rating']) || empty($input['recommendation'])) {
        http_response_code(400);
        echo json_encode(['message' => 'Overall rating and recommendation are required']);
        return;
    }
    
    $stmt = $db->prepare("
        INSERT INTO interview_feedback (
            interview_id, interviewer_employee_id, overall_rating, technical_rating,
            communication_rating, problem_solving_rating, cultural_fit_rating,
            strengths, weaknesses, comments, recommendation, submitted_at,
            created_at, updated_at
        ) VALUES (
            :id, :int_id, :overall, :tech,
            :comm, :prob, :cult,
            :str, :weak, :com, :rec, NOW(),
            NOW(), NOW()
        )
    ");
    
    $stmt->execute([
        'id' => $id,
        'int_id' => $interviewerId,
        'overall' => $input['overall_rating'],
        'tech' => $input['technical_rating'] ?? null,
        'comm' => $input['communication_rating'] ?? null,
        'prob' => $input['problem_solving_rating'] ?? null,
        'cult' => $input['cultural_fit_rating'] ?? null,
        'str' => $input['strengths'] ?? null,
        'weak' => $input['weaknesses'] ?? null,
        'com' => $input['comments'] ?? null,
        'rec' => $input['recommendation']
    ]);
    
    // Automatically update interview status to Completed
    $db->prepare("UPDATE interviews SET status = 'Completed', updated_at = NOW() WHERE id = :id")
       ->execute(['id' => $id]);
       
    echo json_encode(['message' => 'Feedback submitted successfully']);
});

Router::put('/api/interviews/{id}/feedback', function($id) {
    $db = Database::getConnection();
    $caller = requireRecruitmentPermission($db, 'recruitment.interview_feedback.update', 'Unauthorized: You do not have permission to update interview feedback.');
    if (!$caller) {
        return;
    }
    global $input;

    $intStmt = $db->prepare("SELECT id, interviewer_employee_id FROM interviews WHERE id = :id AND deleted_at IS NULL");
    $intStmt->execute(['id' => $id]);
    $interviewRow = $intStmt->fetch(PDO::FETCH_ASSOC);
    if (!$interviewRow) {
        http_response_code(404);
        echo json_encode(['message' => 'Interview not found']);
        return;
    }
    $mgrScope = function_exists('resolveManagerHierarchyScope') ? resolveManagerHierarchyScope($db, $caller) : null;
    if ($mgrScope !== null) {
        $callerEmpId = (int)$mgrScope['caller_emp_id'];
        if ($callerEmpId <= 0 || (int)($interviewRow['interviewer_employee_id'] ?? 0) !== $callerEmpId) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: You can only edit feedback for interviews assigned to yourself.']);
            return;
        }
    } else {
        $authTarget = authorizeInterviewTargetEmployee($db, $caller, (int)($interviewRow['interviewer_employee_id'] ?? 0));
        if (!$authTarget['ok']) {
            http_response_code($authTarget['status'] ?? 403);
            echo json_encode(['message' => $authTarget['message'] ?? 'Unauthorized: Interview is outside your reporting hierarchy.']);
            return;
        }
    }
    
    $updates = [];
    $params = ['id' => $id];
    
    $fields = ['overall_rating', 'technical_rating', 'communication_rating', 'problem_solving_rating', 'cultural_fit_rating', 'strengths', 'weaknesses', 'comments', 'recommendation'];
    
    foreach ($fields as $field) {
        if (array_key_exists($field, $input)) {
            $updates[] = "$field = :$field";
            $params[$field] = $input[$field];
        }
    }
    
    if (empty($updates)) {
        http_response_code(400);
        echo json_encode(['message' => 'No data provided to update']);
        return;
    }
    
    $updates[] = "updated_at = NOW()";
    $sql = "UPDATE interview_feedback SET " . implode(', ', $updates) . " WHERE interview_id = :id AND deleted_at IS NULL";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    if ($stmt->rowCount() === 0) {
        http_response_code(404);
        echo json_encode(['message' => 'Feedback not found']);
        return;
    }
    
    echo json_encode(['message' => 'Feedback updated successfully']);
});

Router::delete('/api/interviews/{id}/feedback', function($id) {
    $db = Database::getConnection();
    $caller = requireRecruitmentPermission($db, 'recruitment.interview_feedback.delete', 'Unauthorized: You do not have permission to delete interview feedback.');
    if (!$caller) {
        return;
    }

    $intStmt = $db->prepare("SELECT id, interviewer_employee_id FROM interviews WHERE id = :id AND deleted_at IS NULL");
    $intStmt->execute(['id' => $id]);
    $interviewRow = $intStmt->fetch(PDO::FETCH_ASSOC);
    if (!$interviewRow) {
        http_response_code(404);
        echo json_encode(['message' => 'Interview not found']);
        return;
    }
    $authTarget = authorizeInterviewTargetEmployee($db, $caller, (int)($interviewRow['interviewer_employee_id'] ?? 0));
    if (!$authTarget['ok']) {
        http_response_code($authTarget['status'] ?? 403);
        echo json_encode(['message' => $authTarget['message'] ?? 'Unauthorized: Interview is outside your reporting hierarchy.']);
        return;
    }
    
    $stmt = $db->prepare("UPDATE interview_feedback SET deleted_at = NOW() WHERE interview_id = :id AND deleted_at IS NULL");
    $stmt->execute(['id' => $id]);
    if ($stmt->rowCount() === 0) {
        http_response_code(404);
        echo json_encode(['message' => 'Feedback not found']);
        return;
    }
    
    echo json_encode(['message' => 'Feedback deleted successfully']);
});

// ==========================================
// OFFER LETTERS
// ==========================================

Router::get('/api/offer-letters', function() {
    $db = Database::getConnection();
    if (!requireRecruitmentPermission($db, 'recruitment.offer_letters.view', 'Unauthorized: You do not have permission to view offer letters.')) {
        return;
    }
    
    $status = $_GET['offer_status'] ?? null;
    $candidateId = $_GET['candidate_id'] ?? null;
    
    $query = "
        SELECT o.*, 
               c.first_name as candidate_first_name, c.last_name as candidate_last_name,
               j.title as job_title, d.name as department_name
        FROM offer_letters o
        LEFT JOIN candidates c ON o.candidate_id = c.id
        LEFT JOIN job_openings j ON o.job_opening_id = j.id
        LEFT JOIN departments d ON o.department_id = d.id
        WHERE o.deleted_at IS NULL
    ";
    
    $params = [];
    if ($status) { $query .= " AND o.offer_status = :status"; $params['status'] = $status; }
    if ($candidateId) { $query .= " AND o.candidate_id = :can_id"; $params['can_id'] = $candidateId; }
    
    $query .= " ORDER BY o.created_at DESC";
    
    $stmt = $db->prepare($query);
    $stmt->execute($params);
    $records = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $data = array_map(function($row) {
        $row['candidate'] = $row['candidate_first_name'] ? ['id' => $row['candidate_id'], 'first_name' => $row['candidate_first_name'], 'last_name' => $row['candidate_last_name']] : null;
        $row['job_opening'] = $row['job_title'] ? ['id' => $row['job_opening_id'], 'title' => $row['job_title']] : null;
        $row['department'] = $row['department_name'] ? ['id' => $row['department_id'], 'name' => $row['department_name']] : null;
        return $row;
    }, $records);
    
    echo json_encode([
        'data' => $data,
        'current_page' => 1,
        'last_page' => 1,
        'total' => count($data)
    ]);
});

Router::get('/api/offer-letters/{id}', function($id) {
    $db = Database::getConnection();
    if (!requireRecruitmentPermission($db, 'recruitment.offer_letters.view', 'Unauthorized: You do not have permission to view offer letter details.')) {
        return;
    }
    
    $stmt = $db->prepare("
        SELECT o.*, 
               c.first_name as candidate_first_name, c.last_name as candidate_last_name,
               j.title as job_title, d.name as department_name
        FROM offer_letters o
        LEFT JOIN candidates c ON o.candidate_id = c.id
        LEFT JOIN job_openings j ON o.job_opening_id = j.id
        LEFT JOIN departments d ON o.department_id = d.id
        WHERE o.id = :id AND o.deleted_at IS NULL
    ");
    $stmt->execute(['id' => $id]);
    $offer = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$offer) {
        http_response_code(404);
        echo json_encode(['message' => 'Offer letter not found']);
        return;
    }
    
    $offer['candidate'] = $offer['candidate_first_name'] ? ['id' => $offer['candidate_id'], 'first_name' => $offer['candidate_first_name'], 'last_name' => $offer['candidate_last_name']] : null;
    $offer['job_opening'] = $offer['job_title'] ? ['id' => $offer['job_opening_id'], 'title' => $offer['job_title']] : null;
    $offer['department'] = $offer['department_name'] ? ['id' => $offer['department_id'], 'name' => $offer['department_name']] : null;
    
    echo json_encode(['data' => $offer]);
});

Router::post('/api/offer-letters', function() {
    $db = Database::getConnection();
    $caller = requireRecruitmentPermission($db, 'recruitment.offer_letters.create', 'Unauthorized: You do not have permission to create offer letters.');
    if (!$caller) {
        return;
    }
    $userId = (int)($caller['id'] ?? $caller['user_id'] ?? 0);
    global $input;
    
    if (empty($input['candidate_id']) || empty($input['job_opening_id']) || empty($input['offer_date']) || empty($input['joining_date']) || empty($input['salary_amount']) || empty($input['designation'])) {
        http_response_code(400);
        echo json_encode(['message' => 'Missing required fields']);
        return;
    }
    
    $offerCode = 'OFF-' . strtoupper(substr(uniqid(), -6));
    
    $stmt = $db->prepare("
        INSERT INTO offer_letters (
            offer_code, candidate_id, job_opening_id, department_id, offer_date, joining_date, expiry_date,
            designation, employment_type, work_location, salary_amount, salary_currency, salary_frequency,
            probation_period_months, notice_period_days, benefits, terms_and_conditions, offer_status,
            created_by, created_at, updated_at
        ) VALUES (
            :code, :can_id, :job_id, :dept_id, :od, :jd, :ed,
            :des, :type, :loc, :sal, :cur, :freq,
            :prob, :notice, :ben, :terms, :status,
            :created_by, NOW(), NOW()
        )
    ");
    
    $stmt->execute([
        'code' => $offerCode,
        'can_id' => $input['candidate_id'],
        'job_id' => $input['job_opening_id'],
        'dept_id' => $input['department_id'] ?? null,
        'od' => $input['offer_date'],
        'jd' => $input['joining_date'],
        'ed' => !empty($input['expiry_date']) ? $input['expiry_date'] : null,
        'des' => $input['designation'],
        'type' => $input['employment_type'] ?? 'Full-time',
        'loc' => $input['work_location'] ?? null,
        'sal' => $input['salary_amount'],
        'cur' => $input['salary_currency'] ?? 'USD',
        'freq' => $input['salary_frequency'] ?? 'Annual',
        'prob' => $input['probation_period_months'] ?? null,
        'notice' => $input['notice_period_days'] ?? null,
        'ben' => $input['benefits'] ?? null,
        'terms' => $input['terms_and_conditions'] ?? null,
        'status' => $input['offer_status'] ?? 'Draft',
        'created_by' => $userId
    ]);
    
    $id = $db->lastInsertId();
    echo json_encode(['message' => 'Offer letter created successfully', 'id' => $id]);
});

Router::put('/api/offer-letters/{id}', function($id) {
    $db = Database::getConnection();
    if (!requireRecruitmentPermission($db, 'recruitment.offer_letters.update', 'Unauthorized: You do not have permission to update offer letters.')) {
        return;
    }
    global $input;
    $offerId = (int)$id;

    $existStmt = $db->prepare("SELECT id, offer_status FROM offer_letters WHERE id = :id AND deleted_at IS NULL");
    $existStmt->execute(['id' => $offerId]);
    $existingOffer = $existStmt->fetch(PDO::FETCH_ASSOC);
    if (!$existingOffer) {
        http_response_code(404);
        echo json_encode(['message' => 'Offer letter not found']);
        return;
    }
    if (array_key_exists('offer_status', $input) && $input['offer_status'] !== $existingOffer['offer_status']) {
        http_response_code(400);
        echo json_encode(['message' => 'Offer status cannot be overwritten directly; use status transition endpoints.']);
        return;
    }
    
    $updates = [];
    $params = ['id' => $offerId];
    
    $fields = ['candidate_id', 'job_opening_id', 'department_id', 'offer_date', 'joining_date', 'expiry_date', 'designation', 'employment_type', 'work_location', 'salary_amount', 'salary_currency', 'salary_frequency', 'probation_period_months', 'notice_period_days', 'benefits', 'terms_and_conditions'];
    
    foreach ($fields as $field) {
        if (array_key_exists($field, $input)) {
            $updates[] = "$field = :$field";
            $params[$field] = ($field === 'expiry_date' && empty($input[$field])) ? null : $input[$field];
        }
    }
    
    if (empty($updates)) {
        http_response_code(400);
        echo json_encode(['message' => 'No data provided to update']);
        return;
    }
    
    $updates[] = "updated_at = NOW()";
    $sql = "UPDATE offer_letters SET " . implode(', ', $updates) . " WHERE id = :id AND deleted_at IS NULL";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    
    echo json_encode(['message' => 'Offer letter updated successfully']);
});

Router::delete('/api/offer-letters/{id}', function($id) {
    $db = Database::getConnection();
    if (!requireRecruitmentPermission($db, 'recruitment.offer_letters.delete', 'Unauthorized: You do not have permission to delete offer letters.')) {
        return;
    }
    $offerId = (int)$id;
    
    $stmt = $db->prepare("UPDATE offer_letters SET deleted_at = NOW() WHERE id = :id AND deleted_at IS NULL");
    $stmt->execute(['id' => $offerId]);
    if ($stmt->rowCount() === 0) {
        http_response_code(404);
        echo json_encode(['message' => 'Offer letter not found']);
        return;
    }
    
    echo json_encode(['message' => 'Offer letter deleted successfully']);
});

// STATUS ACTIONS
function updateOfferStatus($id, $targetStatus, $input, $allowedFromStatuses, $setSentAt = false, $setRespondedAt = false): array {
    $db = Database::getConnection();
    $offerId = (int)$id;

    $checkStmt = $db->prepare("SELECT id, offer_status, candidate_id FROM offer_letters WHERE id = :id AND deleted_at IS NULL");
    $checkStmt->execute(['id' => $offerId]);
    $offer = $checkStmt->fetch(PDO::FETCH_ASSOC);
    if (!$offer) {
        return ['ok' => false, 'status' => 404, 'message' => 'Offer letter not found'];
    }
    $currentStatus = (string)($offer['offer_status'] ?? '');
    if (!in_array($currentStatus, $allowedFromStatuses, true)) {
        return ['ok' => false, 'status' => 400, 'message' => "Invalid offer status transition from '$currentStatus' to '$targetStatus'."];
    }

    $remarks = $input['response_remarks'] ?? null;
    $sql = "UPDATE offer_letters SET offer_status = :status, updated_at = NOW()";
    $params = ['status' => $targetStatus, 'id' => $offerId];
    
    if ($setSentAt) {
        $sql .= ", sent_at = NOW()";
    }
    if ($setRespondedAt) {
        $sql .= ", responded_at = NOW()";
        if ($remarks !== null) {
            $sql .= ", response_remarks = :remarks";
            $params['remarks'] = $remarks;
        }
    }
    
    $sql .= " WHERE id = :id AND deleted_at IS NULL";
    
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return ['ok' => true, 'candidate_id' => (int)($offer['candidate_id'] ?? 0)];
}

Router::patch('/api/offer-letters/{id}/send', function($id) {
    $db = Database::getConnection();
    if (!requireRecruitmentPermission($db, 'recruitment.offer_letters.send', 'Unauthorized: You do not have permission to send offer letters.')) {
        return;
    }
    global $input;
    $res = updateOfferStatus($id, 'Sent', $input, ['Draft'], true, false);
    if (!$res['ok']) {
        http_response_code($res['status']);
        echo json_encode(['message' => $res['message']]);
        return;
    }
    echo json_encode(['message' => 'Offer letter marked as sent']);
});

Router::patch('/api/offer-letters/{id}/accept', function($id) {
    $db = Database::getConnection();
    if (!requireRecruitmentPermission($db, 'recruitment.offer_letters.respond', 'Unauthorized: You do not have permission to accept offer letters.')) {
        return;
    }
    global $input;
    $db->beginTransaction();
    try {
        $res = updateOfferStatus($id, 'Accepted', $input, ['Sent'], false, true);
        if (!$res['ok']) {
            $db->rollBack();
            http_response_code($res['status']);
            echo json_encode(['message' => $res['message']]);
            return;
        }
        $candidateId = $res['candidate_id'] ?? 0;
        if ($candidateId > 0) {
            $db->prepare("UPDATE candidates SET status = 'Hired', updated_at = NOW() WHERE id = :cid AND deleted_at IS NULL")
               ->execute(['cid' => $candidateId]);
        }
        $db->commit();
        echo json_encode(['message' => 'Offer letter accepted']);
    } catch (\Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        http_response_code(500);
        echo json_encode(['message' => 'Failed to accept offer letter']);
    }
});

Router::post('/api/offer-letters/{id}/reject', function($id) {
    $db = Database::getConnection();
    if (!requireRecruitmentPermission($db, 'recruitment.offer_letters.respond', 'Unauthorized: You do not have permission to reject offer letters.')) {
        return;
    }
    global $input;
    $res = updateOfferStatus($id, 'Rejected', $input, ['Sent'], false, true);
    if (!$res['ok']) {
        http_response_code($res['status']);
        echo json_encode(['message' => $res['message']]);
        return;
    }
    echo json_encode(['message' => 'Offer letter rejected']);
});

Router::post('/api/offer-letters/{id}/withdraw', function($id) {
    $db = Database::getConnection();
    if (!requireRecruitmentPermission($db, 'recruitment.offer_letters.respond', 'Unauthorized: You do not have permission to withdraw offer letters.')) {
        return;
    }
    global $input;
    $res = updateOfferStatus($id, 'Withdrawn', $input, ['Draft', 'Sent'], false, true);
    if (!$res['ok']) {
        http_response_code($res['status']);
        echo json_encode(['message' => $res['message']]);
        return;
    }
    echo json_encode(['message' => 'Offer letter withdrawn']);
});

Router::post('/api/offer-letters/{id}/expire', function($id) {
    $db = Database::getConnection();
    if (!requireRecruitmentPermission($db, 'recruitment.offer_letters.respond', 'Unauthorized: You do not have permission to expire offer letters.')) {
        return;
    }
    global $input;
    $res = updateOfferStatus($id, 'Expired', $input, ['Sent'], false, true);
    if (!$res['ok']) {
        http_response_code($res['status']);
        echo json_encode(['message' => $res['message']]);
        return;
    }
    echo json_encode(['message' => 'Offer letter expired']);
});

Router::get('/api/offer-letters/{id}/download', function($id) {
    $db = Database::getConnection();
    if (!requireRecruitmentPermission($db, 'recruitment.offer_letters.download', 'Unauthorized: You do not have permission to download offer letters.')) {
        return;
    }
    $offerId = (int)$id;
    $stmt = $db->prepare("SELECT id, offer_code FROM offer_letters WHERE id = :id AND deleted_at IS NULL");
    $stmt->execute(['id' => $offerId]);
    $offer = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$offer) {
        http_response_code(404);
        echo json_encode(['message' => 'Offer letter not found']);
        return;
    }
    $safeFilename = sanitizeDownloadFilename('offer_letter_' . $offerId . '.pdf', 'offer_letter.pdf');
    header('X-Content-Type-Options: nosniff');
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $safeFilename . '"');
    echo "%PDF-1.4\n% Dummy PDF for offer letter $offerId\n";
});


// Onboarding routes are registered in routes_onboarding.php.
