<?php
require_once __DIR__ . '/core/Router.php';
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Auth.php';

// ==========================================
// ONBOARDING MODULE
// ==========================================

if (!function_exists('validateOnboardingIsoDate')) {
    /**
     * Validates a strict YYYY-MM-DD calendar date and rejects empty, zero, or invalid dates.
     */
    function validateOnboardingIsoDate($rawDate): ?string {
        if (!is_string($rawDate)) {
            return null;
        }
        $trimmed = trim($rawDate);
        if ($trimmed === '' || $trimmed === '0000-00-00' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
            return null;
        }
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed);
        if (!$dt || $dt->format('Y-m-d') !== $trimmed) {
            return null;
        }
        return $trimmed;
    }
}

if (!function_exists('markOnboardingInProgressIfNotStarted')) {
    /**
     * Transitions an onboarding record from 'Not Started' to 'In Progress'
     * on its first successful activity, preserving started_at and terminal states.
     */
    function markOnboardingInProgressIfNotStarted(PDO $db, int $onboardingId): void {
        $stmt = $db->prepare("
            UPDATE onboardings
            SET status = 'In Progress',
                started_at = COALESCE(started_at, NOW()),
                updated_at = NOW()
            WHERE id = :id
              AND status = 'Not Started'
              AND deleted_at IS NULL
        ");
        $stmt->execute(['id' => $onboardingId]);
    }
}

Router::get('/api/onboarding', function() {
    $db = Database::getConnection();
    if (!function_exists('requireRecruitmentPermission') || !requireRecruitmentPermission($db, 'recruitment.onboarding.view', 'Unauthorized: You do not have permission to view onboarding records.')) {
        return;
    }
    
    // Support filtering and pagination
    $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
    $limit = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 15;
    $offset = ($page - 1) * $limit;
    
    $where = ["o.deleted_at IS NULL"];
    $params = [];
    
    if (!empty($_GET['status'])) {
        $where[] = "o.status = ?";
        $params[] = $_GET['status'];
    }
    if (!empty($_GET['search'])) {
        $where[] = "(c.first_name LIKE ? OR c.last_name LIKE ? OR c.email LIKE ?)";
        $search = "%" . $_GET['search'] . "%";
        $params = array_merge($params, [$search, $search, $search]);
    }
    
    $whereClause = implode(' AND ', $where);
    
    $countStmt = $db->prepare("
        SELECT COUNT(*) FROM onboardings o
        JOIN candidates c ON o.candidate_id = c.id
        WHERE $whereClause
    ");
    $countStmt->execute($params);
    $total = $countStmt->fetchColumn();
    $last_page = ceil($total / $limit);
    
    $query = "
        SELECT 
            o.*,
            c.candidate_code, c.first_name, c.last_name, c.email, c.phone,
            ol.offer_code, ol.designation as offer_designation,
            job.title as job_title,
            d.name as department_name,
            e.employee_code
        FROM onboardings o
        JOIN candidates c ON o.candidate_id = c.id
        LEFT JOIN offer_letters ol ON o.offer_letter_id = ol.id
        LEFT JOIN job_openings job ON c.job_opening_id = job.id
        LEFT JOIN departments d ON job.department_id = d.id
        LEFT JOIN employees e ON o.employee_id = e.id
        WHERE $whereClause
        ORDER BY o.created_at DESC
        LIMIT $limit OFFSET $offset
    ";
    
    $stmt = $db->prepare($query);
    $stmt->execute($params);
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $results = array_map(function($row) {
        $fullName = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
        $row['candidate'] = [
            'id' => $row['candidate_id'],
            'candidate_code' => $row['candidate_code'],
            'full_name' => $fullName,
            'first_name' => $row['first_name'],
            'last_name' => $row['last_name'],
            'email' => $row['email'],
            'phone' => $row['phone']
        ];
        $row['offer_letter'] = [
            'id' => $row['offer_letter_id'],
            'offer_code' => $row['offer_code'],
            'designation' => $row['offer_designation'],
            'job_opening' => ['title' => $row['job_title']]
        ];
        return $row;
    }, $results);
    
    echo json_encode([
        'data' => $results,
        'current_page' => $page,
        'last_page' => $last_page,
        'total' => $total
    ]);
});

Router::get('/api/onboarding/{id}', function($id) {
    $db = Database::getConnection();
    if (!function_exists('requireRecruitmentPermission') || !requireRecruitmentPermission($db, 'recruitment.onboarding.view', 'Unauthorized: You do not have permission to view onboarding details.')) {
        return;
    }
    
    $stmt = $db->prepare("
        SELECT 
            o.*,
            c.candidate_code, c.first_name, c.last_name, c.email, c.phone,
            ol.offer_code,
            job.title as job_title,
            d.name as department_name,
            e.employee_code, e.id as emp_id
        FROM onboardings o
        JOIN candidates c ON o.candidate_id = c.id
        LEFT JOIN offer_letters ol ON o.offer_letter_id = ol.id
        LEFT JOIN job_openings job ON c.job_opening_id = job.id
        LEFT JOIN departments d ON job.department_id = d.id
        LEFT JOIN employees e ON o.employee_id = e.id
        WHERE o.id = ? AND o.deleted_at IS NULL
    ");
    $stmt->execute([$id]);
    $onboarding = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$onboarding) {
        http_response_code(404);
        echo json_encode(['message' => 'Onboarding record not found']);
        return;
    }
    
    // Fetch checklist items
    $clStmt = $db->prepare("
        SELECT ci.*, d.file_path as document_url, d.original_name as document_name, u.name as verifier_name
        FROM onboarding_checklist_items ci
        LEFT JOIN onboarding_documents d ON ci.document_id = d.id
        LEFT JOIN users u ON ci.verified_by = u.id
        WHERE ci.onboarding_id = ?
        ORDER BY ci.id ASC
    ");
    $clStmt->execute([$id]);
    $checklist_items = $clStmt->fetchAll(PDO::FETCH_ASSOC);
    
    $completedCount = 0;
    foreach ($checklist_items as $item) {
        if ($item['status'] === 'Verified' || $item['status'] === 'Not Applicable') {
            $completedCount++;
        }
    }
    $totalCount = count($checklist_items);
    
    // IT & Laptop tasks
    if ($onboarding['it_account_status'] === 'Completed' || $onboarding['it_account_status'] === 'Not Applicable') $completedCount++;
    if ($onboarding['laptop_allocation_status'] === 'Completed' || $onboarding['laptop_allocation_status'] === 'Not Applicable') $completedCount++;
    $totalCount += 2;
    
    $progress_percentage = $totalCount > 0 ? round(($completedCount / $totalCount) * 100) : 0;
    
    $formatted = [
        'id' => $onboarding['id'],
        'status' => $onboarding['status'],
        'joining_date' => $onboarding['joining_date'],
        'progress_percentage' => $progress_percentage,
        'it_account_status' => $onboarding['it_account_status'],
        'it_account_remarks' => $onboarding['it_account_remarks'],
        'laptop_allocation_status' => $onboarding['laptop_allocation_status'],
        'laptop_allocation_remarks' => $onboarding['laptop_allocation_remarks'],
        'employee_id' => $onboarding['employee_id'],
        'candidate' => [
            'candidate_code' => $onboarding['candidate_code'],
            'full_name' => $onboarding['first_name'] . ' ' . $onboarding['last_name'],
            'email' => $onboarding['email'],
            'phone' => $onboarding['phone']
        ],
        'offer_letter' => [
            'offer_code' => $onboarding['offer_code'],
            'job_opening' => ['title' => $onboarding['job_title']]
        ],
        'employee' => [
            'employee_code' => $onboarding['employee_code'],
            'department' => ['name' => $onboarding['department_name']]
        ],
        'checklist_items' => $checklist_items
    ];
    
    echo json_encode(['data' => $formatted]);
});

Router::post('/api/onboarding', function() {
    $db = Database::getConnection();
    $caller = function_exists('requireRecruitmentPermission') ? requireRecruitmentPermission($db, 'recruitment.onboarding.create', 'Unauthorized: You do not have permission to initiate onboarding.') : null;
    if (!$caller) {
        return;
    }
    $user_id = (int)($caller['id'] ?? $caller['user_id'] ?? 0);
    global $input;
    $data = $input ?: [];

    if (empty($data['offer_letter_id'])) {
        http_response_code(400);
        echo json_encode(['message' => 'offer_letter_id is required']);
        return;
    }

    $olStmt = $db->prepare("SELECT ol.candidate_id, ol.offer_status, ol.joining_date, c.deleted_at AS candidate_deleted_at FROM offer_letters ol LEFT JOIN candidates c ON ol.candidate_id = c.id WHERE ol.id = ? AND ol.deleted_at IS NULL");
    $olStmt->execute([(int)$data['offer_letter_id']]);
    $offerLetter = $olStmt->fetch(PDO::FETCH_ASSOC);

    if (!$offerLetter || $offerLetter['candidate_deleted_at'] !== null) {
        http_response_code(404);
        echo json_encode(['message' => 'Offer letter or candidate not found']);
        return;
    }
    if (($offerLetter['offer_status'] ?? '') !== 'Accepted') {
        http_response_code(400);
        echo json_encode(['message' => 'Onboarding can only be started for an Accepted offer letter.']);
        return;
    }

    $joiningDate = validateOnboardingIsoDate($offerLetter['joining_date'] ?? null);
    if ($joiningDate === null) {
        http_response_code(400);
        echo json_encode(['message' => 'Accepted offer letter must have a valid joining_date in YYYY-MM-DD format.']);
        return;
    }

    // Duplicate Onboarding Protection: check for active existing onboarding record
    $dupStmt = $db->prepare("
        SELECT id FROM onboardings
        WHERE (offer_letter_id = ? OR candidate_id = ?) AND deleted_at IS NULL
        LIMIT 1
    ");
    $dupStmt->execute([(int)$data['offer_letter_id'], (int)$offerLetter['candidate_id']]);
    if ($dupStmt->fetch()) {
        http_response_code(400);
        echo json_encode(['message' => 'Onboarding has already been started for this offer letter.']);
        return;
    }

    $db->beginTransaction();
    try {
        $stmt = $db->prepare("
            INSERT INTO onboardings (candidate_id, offer_letter_id, joining_date, status, created_by, created_at)
            VALUES (?, ?, ?, 'Not Started', ?, NOW())
        ");
        $stmt->execute([$offerLetter['candidate_id'], $data['offer_letter_id'], $joiningDate, $user_id]);
        $onboarding_id = $db->lastInsertId();

        // Seed default checklist items
        $items = ['Offer Letter','ID Proof','Address Proof','PAN','Bank Details','Educational Certificates','Photograph','Company Policy Acceptance'];
        $insertItems = $db->prepare("INSERT INTO onboarding_checklist_items (onboarding_id, item_type, status) VALUES (?, ?, 'Pending')");
        foreach ($items as $item) {
            $insertItems->execute([$onboarding_id, $item]);
        }

        $db->commit();
        echo json_encode(['message' => 'Onboarding started successfully', 'id' => $onboarding_id]);
    } catch (PDOException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        // Integrity check: catch duplicate entry error (MySQL 1062 / SQLSTATE 23000)
        if ($e->getCode() === '23000' || strpos($e->getMessage(), '1062') !== false || strpos($e->getMessage(), 'Duplicate entry') !== false) {
            http_response_code(400);
            echo json_encode(['message' => 'Onboarding has already been started for this offer letter.']);
            return;
        }
        http_response_code(500);
        echo json_encode(['message' => 'Failed to start onboarding: Database error occurred.']);
    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        http_response_code(500);
        echo json_encode(['message' => 'Failed to start onboarding: ' . $e->getMessage()]);
    }
});

Router::put('/api/onboarding/{id}/cancel', function($id) {
    $db = Database::getConnection();
    if (!function_exists('requireRecruitmentPermission') || !requireRecruitmentPermission($db, 'recruitment.onboarding.update', 'Unauthorized: You do not have permission to cancel onboarding.')) {
        return;
    }
    $onbId = (int)$id;
    $checkStmt = $db->prepare("SELECT status FROM onboardings WHERE id = ? AND deleted_at IS NULL");
    $checkStmt->execute([$onbId]);
    $currentStatus = $checkStmt->fetchColumn();
    if ($currentStatus === false) {
        http_response_code(404);
        echo json_encode(['message' => 'Onboarding record not found']);
        return;
    }
    if (in_array($currentStatus, ['Completed', 'Cancelled'], true)) {
        http_response_code(400);
        echo json_encode(['message' => "Cannot cancel onboarding in '$currentStatus' status."]);
        return;
    }
    $stmt = $db->prepare("UPDATE onboardings SET status = 'Cancelled', updated_at = NOW() WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$onbId]);
    echo json_encode(['message' => 'Onboarding cancelled']);
});

Router::post('/api/onboarding/{id}/checklist/{itemId}/submit', function($id, $itemId) {
    $db = Database::getConnection();
    if (!function_exists('requireRecruitmentPermission') || !requireRecruitmentPermission($db, 'recruitment.onboarding.update', 'Unauthorized: You do not have permission to submit onboarding documents.')) {
        return;
    }
    $onbId = (int)$id;
    $cItemId = (int)$itemId;

    $onbStmt = $db->prepare("SELECT status FROM onboardings WHERE id = ? AND deleted_at IS NULL");
    $onbStmt->execute([$onbId]);
    $onbStatus = $onbStmt->fetchColumn();
    if ($onbStatus === false) {
        http_response_code(404);
        echo json_encode(['message' => 'Onboarding record not found']);
        return;
    }
    if (in_array($onbStatus, ['Cancelled', 'Completed'], true)) {
        http_response_code(400);
        echo json_encode(['message' => "Cannot upload documents when onboarding is '$onbStatus'."]);
        return;
    }

    $itemStmt = $db->prepare("SELECT ci.id, d.file_path AS old_file_path FROM onboarding_checklist_items ci LEFT JOIN onboarding_documents d ON ci.document_id = d.id WHERE ci.id = ? AND ci.onboarding_id = ?");
    $itemStmt->execute([$cItemId, $onbId]);
    $itemRow = $itemStmt->fetch(PDO::FETCH_ASSOC);
    if (!$itemRow) {
        http_response_code(404);
        echo json_encode(['message' => 'Checklist item not found for this onboarding record']);
        return;
    }

    if (!isset($_FILES['document'])) {
        http_response_code(400);
        echo json_encode(['message' => 'Document file is required']);
        return;
    }

    $uploadDir = __DIR__ . '/../storage/onboarding';
    $stored = validateAndStoreUploadedDocument($_FILES['document'], ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx'], 10 * 1024 * 1024, $uploadDir, 'doc_' . $onbId . '_' . $cItemId);
    if (!$stored['ok']) {
        http_response_code($stored['status'] ?? 400);
        echo json_encode(['message' => $stored['message']]);
        return;
    }

    $db->beginTransaction();
    try {
        $relPath = 'storage/onboarding/' . $stored['filename'];
        $docStmt = $db->prepare("
            INSERT INTO onboarding_documents (onboarding_id, checklist_item_id, original_name, file_path, mime_type, file_size)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $docStmt->execute([$onbId, $cItemId, $stored['original_name'], $relPath, $stored['mime'], $stored['size']]);
        $docId = $db->lastInsertId();

        $updStmt = $db->prepare("
            UPDATE onboarding_checklist_items
            SET status = 'Submitted', document_id = ?
            WHERE id = ? AND onboarding_id = ?
        ");
        $updStmt->execute([$docId, $cItemId, $onbId]);

        markOnboardingInProgressIfNotStarted($db, $onbId);

        $db->commit();
    } catch (\Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        @unlink($stored['full_path']);
        http_response_code(500);
        echo json_encode(['message' => 'DB error: ' . $e->getMessage()]);
        return;
    }

    if (!empty($itemRow['old_file_path'])) {
        $oldSafe = resolveSafePathWithinBase($uploadDir, __DIR__ . '/../' . $itemRow['old_file_path']);
        if ($oldSafe && $oldSafe !== $stored['full_path']) {
            @unlink($oldSafe);
        }
    }

    echo json_encode(['message' => 'Document submitted successfully']);
});

Router::put('/api/onboarding/{id}/checklist/{itemId}/verify', function($id, $itemId) {
    $db = Database::getConnection();
    $caller = function_exists('requireRecruitmentPermission') ? requireRecruitmentPermission($db, 'recruitment.onboarding.verify', 'Unauthorized: You do not have permission to verify onboarding items.') : null;
    if (!$caller) {
        return;
    }
    $user_id = (int)($caller['id'] ?? $caller['user_id'] ?? 0);
    $onbId = (int)$id;
    $cItemId = (int)$itemId;

    $checkStmt = $db->prepare("SELECT o.status AS onb_status, ci.status AS item_status FROM onboardings o JOIN onboarding_checklist_items ci ON ci.onboarding_id = o.id WHERE o.id = ? AND o.deleted_at IS NULL AND ci.id = ?");
    $checkStmt->execute([$onbId, $cItemId]);
    $row = $checkStmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        http_response_code(404);
        echo json_encode(['message' => 'Onboarding checklist item not found']);
        return;
    }
    if (in_array($row['onb_status'], ['Cancelled', 'Completed'], true)) {
        http_response_code(400);
        echo json_encode(['message' => "Cannot verify items when onboarding is '{$row['onb_status']}'."]);
        return;
    }
    if ($row['item_status'] !== 'Submitted') {
        http_response_code(400);
        echo json_encode(['message' => 'Only Submitted checklist items can be verified.']);
        return;
    }
    
    $stmt = $db->prepare("
        UPDATE onboarding_checklist_items 
        SET status = 'Verified', verified_by = ?, verified_at = NOW(), completed_at = NOW()
        WHERE id = ? AND onboarding_id = ?
    ");
    $stmt->execute([$user_id, $cItemId, $onbId]);
    markOnboardingInProgressIfNotStarted($db, $onbId);
    echo json_encode(['message' => 'Item verified']);
});

Router::put('/api/onboarding/{id}/checklist/{itemId}/reject', function($id, $itemId) {
    $db = Database::getConnection();
    if (!function_exists('requireRecruitmentPermission') || !requireRecruitmentPermission($db, 'recruitment.onboarding.verify', 'Unauthorized: You do not have permission to reject onboarding items.')) {
        return;
    }
    global $input;
    $data = $input ?: [];
    $onbId = (int)$id;
    $cItemId = (int)$itemId;

    $checkStmt = $db->prepare("SELECT o.status AS onb_status, ci.status AS item_status FROM onboardings o JOIN onboarding_checklist_items ci ON ci.onboarding_id = o.id WHERE o.id = ? AND o.deleted_at IS NULL AND ci.id = ?");
    $checkStmt->execute([$onbId, $cItemId]);
    $row = $checkStmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        http_response_code(404);
        echo json_encode(['message' => 'Onboarding checklist item not found']);
        return;
    }
    if (in_array($row['onb_status'], ['Cancelled', 'Completed'], true)) {
        http_response_code(400);
        echo json_encode(['message' => "Cannot reject items when onboarding is '{$row['onb_status']}'."]);
        return;
    }
    if ($row['item_status'] !== 'Submitted') {
        http_response_code(400);
        echo json_encode(['message' => 'Only Submitted checklist items can be rejected.']);
        return;
    }
    
    $stmt = $db->prepare("
        UPDATE onboarding_checklist_items 
        SET status = 'Rejected', remarks = ?
        WHERE id = ? AND onboarding_id = ?
    ");
    $stmt->execute([$data['remarks'] ?? '', $cItemId, $onbId]);
    markOnboardingInProgressIfNotStarted($db, $onbId);
    echo json_encode(['message' => 'Item rejected']);
});

Router::put('/api/onboarding/{id}/it-account', function($id) {
    $db = Database::getConnection();
    if (!function_exists('requireRecruitmentPermission') || !requireRecruitmentPermission($db, 'recruitment.onboarding.update', 'Unauthorized: You do not have permission to update IT account tracking.')) {
        return;
    }
    global $input;
    $data = $input ?: [];
    $onbId = (int)$id;
    $newStatus = $data['status'] ?? '';
    if (!in_array($newStatus, ['Pending', 'Completed', 'Not Applicable'], true)) {
        http_response_code(400);
        echo json_encode(['message' => 'Invalid IT account status.']);
        return;
    }
    $checkStmt = $db->prepare("SELECT status FROM onboardings WHERE id = ? AND deleted_at IS NULL");
    $checkStmt->execute([$onbId]);
    $onbStatus = $checkStmt->fetchColumn();
    if ($onbStatus === false) {
        http_response_code(404);
        echo json_encode(['message' => 'Onboarding record not found']);
        return;
    }
    if (in_array($onbStatus, ['Cancelled', 'Completed'], true)) {
        http_response_code(400);
        echo json_encode(['message' => "Cannot update IT account tracking when onboarding is '$onbStatus'."]);
        return;
    }
    
    $stmt = $db->prepare("UPDATE onboardings SET it_account_status = ?, it_account_remarks = ? WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$newStatus, $data['remarks'] ?? '', $onbId]);
    markOnboardingInProgressIfNotStarted($db, $onbId);
    echo json_encode(['message' => 'IT Account tracking updated']);
});

Router::put('/api/onboarding/{id}/laptop-allocation', function($id) {
    $db = Database::getConnection();
    if (!function_exists('requireRecruitmentPermission') || !requireRecruitmentPermission($db, 'recruitment.onboarding.update', 'Unauthorized: You do not have permission to update laptop allocation.')) {
        return;
    }
    global $input;
    $data = $input ?: [];
    $onbId = (int)$id;
    $newStatus = $data['status'] ?? '';
    if (!in_array($newStatus, ['Pending', 'Completed', 'Not Applicable'], true)) {
        http_response_code(400);
        echo json_encode(['message' => 'Invalid laptop allocation status.']);
        return;
    }
    $checkStmt = $db->prepare("SELECT status FROM onboardings WHERE id = ? AND deleted_at IS NULL");
    $checkStmt->execute([$onbId]);
    $onbStatus = $checkStmt->fetchColumn();
    if ($onbStatus === false) {
        http_response_code(404);
        echo json_encode(['message' => 'Onboarding record not found']);
        return;
    }
    if (in_array($onbStatus, ['Cancelled', 'Completed'], true)) {
        http_response_code(400);
        echo json_encode(['message' => "Cannot update laptop allocation when onboarding is '$onbStatus'."]);
        return;
    }
    
    $stmt = $db->prepare("UPDATE onboardings SET laptop_allocation_status = ?, laptop_allocation_remarks = ? WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$newStatus, $data['remarks'] ?? '', $onbId]);
    markOnboardingInProgressIfNotStarted($db, $onbId);
    echo json_encode(['message' => 'Laptop Allocation tracking updated']);
});

Router::post('/api/onboarding/{id}/create-employee', function($id) {
    $db = Database::getConnection();
    $caller = function_exists('requireRecruitmentPermission') ? requireRecruitmentPermission($db, 'recruitment.onboarding.create', 'Unauthorized: You do not have permission to create employees from onboarding.') : null;
    if (!$caller) {
        return;
    }
    if (!function_exists('callerHasAnyRole') || !callerHasAnyRole($caller, ['Super Admin', 'HR Admin', 'HR Executive'])) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: Insufficient employee creation permissions.']);
        return;
    }
    $onbId = (int)$id;
    
    $stmt = $db->prepare("SELECT o.status AS onb_status, o.employee_id AS existing_employee_id, o.joining_date AS onb_joining_date, c.* FROM onboardings o JOIN candidates c ON o.candidate_id = c.id WHERE o.id = ? AND o.deleted_at IS NULL AND c.deleted_at IS NULL");
    $stmt->execute([$onbId]);
    $candidate = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$candidate) {
        http_response_code(404);
        echo json_encode(['message' => 'Onboarding or candidate not found']);
        return;
    }
    if (in_array($candidate['onb_status'], ['Cancelled', 'Completed'], true)) {
        http_response_code(400);
        echo json_encode(['message' => "Cannot create employee from '{$candidate['onb_status']}' onboarding."]);
        return;
    }
    if (!empty($candidate['existing_employee_id'])) {
        http_response_code(400);
        echo json_encode(['message' => 'Employee record has already been created for this onboarding.']);
        return;
    }
    
    $db->beginTransaction();
    try {
        $checkStmt = $db->prepare("SELECT id FROM employees WHERE email = ? AND deleted_at IS NULL");
        $checkStmt->execute([$candidate['email']]);
        $existingEmp = $checkStmt->fetch(PDO::FETCH_ASSOC);
        
        if ($existingEmp) {
            $empId = $existingEmp['id'];
        } else {
            $joiningDate = validateOnboardingIsoDate($candidate['onb_joining_date'] ?? null);
            if ($joiningDate === null) {
                $db->rollBack();
                http_response_code(400);
                echo json_encode(['message' => 'Onboarding record must have a valid joining_date in YYYY-MM-DD format before creating an employee.']);
                return;
            }
            $empStmt = $db->prepare("
                INSERT INTO employees (first_name, last_name, email, phone, designation_id, department_id, employee_code, employment_status, date_of_joining, created_at)
                VALUES (?, ?, ?, ?, (SELECT designation_id FROM job_openings WHERE id = ?), (SELECT department_id FROM job_openings WHERE id = ?), ?, 'Active', ?, NOW())
            ");
            $empCode = 'EMP-' . str_pad((string)random_int(1000, 9999), 4, '0', STR_PAD_LEFT);
            $empStmt->execute([
                $candidate['first_name'], $candidate['last_name'], $candidate['email'], $candidate['phone'], 
                $candidate['job_opening_id'], $candidate['job_opening_id'], $empCode, $joiningDate
            ]);
            $empId = $db->lastInsertId();
        }
        
        $updStmt = $db->prepare("UPDATE onboardings SET employee_id = ?, updated_at = NOW() WHERE id = ? AND deleted_at IS NULL");
        $updStmt->execute([$empId, $onbId]);

        markOnboardingInProgressIfNotStarted($db, $onbId);
        
        $db->commit();
        echo json_encode(['message' => 'Employee record linked successfully', 'employee_id' => $empId]);
    } catch(Exception $e) {
        $db->rollBack();
        http_response_code(500);
        echo json_encode(['message' => 'Error creating employee: ' . $e->getMessage()]);
    }
});

Router::put('/api/onboarding/{id}/complete', function($id) {
    $db = Database::getConnection();
    if (!function_exists('requireRecruitmentPermission') || !requireRecruitmentPermission($db, 'recruitment.onboarding.complete', 'Unauthorized: You do not have permission to complete onboarding.')) {
        return;
    }
    $onbId = (int)$id;
    $checkStmt = $db->prepare("SELECT status, employee_id, it_account_status, laptop_allocation_status FROM onboardings WHERE id = ? AND deleted_at IS NULL");
    $checkStmt->execute([$onbId]);
    $onb = $checkStmt->fetch(PDO::FETCH_ASSOC);
    if (!$onb) {
        http_response_code(404);
        echo json_encode(['message' => 'Onboarding record not found']);
        return;
    }
    if (in_array($onb['status'], ['Cancelled', 'Completed'], true)) {
        http_response_code(400);
        echo json_encode(['message' => "Cannot complete onboarding in '{$onb['status']}' status."]);
        return;
    }
    if (empty($onb['employee_id'])) {
        http_response_code(400);
        echo json_encode(['message' => 'Employee record must be created before completing onboarding.']);
        return;
    }
    if (!in_array($onb['it_account_status'], ['Completed', 'Not Applicable'], true)
        || !in_array($onb['laptop_allocation_status'], ['Completed', 'Not Applicable'], true)) {
        http_response_code(400);
        echo json_encode(['message' => 'IT account and laptop allocation must be Completed or Not Applicable before completing onboarding.']);
        return;
    }
    $pendingStmt = $db->prepare("SELECT COUNT(*) FROM onboarding_checklist_items WHERE onboarding_id = ? AND status NOT IN ('Verified', 'Not Applicable')");
    $pendingStmt->execute([$onbId]);
    if ((int)$pendingStmt->fetchColumn() > 0) {
        http_response_code(400);
        echo json_encode(['message' => 'All checklist items must be Verified or Not Applicable before completing onboarding.']);
        return;
    }

    $stmt = $db->prepare("UPDATE onboardings SET status = 'Completed', completed_at = NOW(), updated_at = NOW() WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$onbId]);
    echo json_encode(['message' => 'Onboarding completed']);
});

Router::get('/api/onboarding/{id}/checklist/{itemId}/download', function($id, $itemId) {
    $db = Database::getConnection();
    if (!function_exists('requireRecruitmentPermission') || !requireRecruitmentPermission($db, 'recruitment.onboarding.view', 'Unauthorized: You do not have permission to download onboarding documents.')) {
        return;
    }
    $onbId = (int)$id;
    $cItemId = (int)$itemId;
    
    $stmt = $db->prepare("SELECT d.file_path, d.original_name, d.mime_type FROM onboarding_documents d JOIN onboarding_checklist_items ci ON d.id = ci.document_id JOIN onboardings o ON ci.onboarding_id = o.id WHERE ci.id = ? AND ci.onboarding_id = ? AND o.deleted_at IS NULL");
    $stmt->execute([$cItemId, $onbId]);
    $doc = $stmt->fetch(PDO::FETCH_ASSOC);

    $uploadDir = __DIR__ . '/../storage/onboarding';
    $safePath = ($doc && !empty($doc['file_path'])) ? resolveSafePathWithinBase($uploadDir, __DIR__ . '/../' . $doc['file_path']) : null;
    if (!$safePath) {
        http_response_code(404);
        echo json_encode(['message' => 'Document not found']);
        return;
    }

    $downloadName = sanitizeDownloadFilename((string)($doc['original_name'] ?? ''), 'document');
    header('X-Content-Type-Options: nosniff');
    header('Content-Description: File Transfer');
    header('Content-Type: ' . (!empty($doc['mime_type']) ? $doc['mime_type'] : 'application/octet-stream'));
    header('Content-Disposition: attachment; filename="' . $downloadName . '"');
    header('Expires: 0');
    header('Cache-Control: must-revalidate');
    header('Pragma: public');
    header('Content-Length: ' . filesize($safePath));
    readfile($safePath);
});
