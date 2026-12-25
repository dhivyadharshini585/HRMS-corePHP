<?php
declare(strict_types=1);

require_once __DIR__ . '/../core/Router.php';
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Auth.php';
require_once __DIR__ . '/../routes_notifications.php';

function assertTrue(bool $cond, string $label): void {
    if (!$cond) {
        throw new RuntimeException("FAIL [$label]");
    }
    echo "PASS [$label]\n";
}

function httpJson(string $method, string $path, string $token, ?array $body = null): array {
    $opts = [
        'method' => $method,
        'header' => "Authorization: Bearer $token\r\nAccept: application/json\r\nContent-Type: application/json\r\nConnection: close\r\n",
        'timeout' => 10,
        'ignore_errors' => true,
    ];
    if ($body !== null) {
        $opts['content'] = json_encode($body);
    }
    $raw = file_get_contents('http://127.0.0.1:18097' . $path, false, stream_context_create(['http' => $opts]));
    return [$http_response_header[0] ?? 'NO_STATUS', json_decode((string)$raw, true) ?: [], (string)$raw];
}

// 1. Verify schema compatibility on both hrms_backend and hrms_backend_test
$db = Database::getConnection();
$env = parse_ini_file(__DIR__ . '/../.env');
$port = $env['DB_PORT'] ?? '3306';
$dbTest = new PDO("mysql:host={$env['DB_HOST']};port={$port};dbname=hrms_backend_test", $env['DB_USERNAME'], $env['DB_PASSWORD'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

// Helper unit tests on hrms_backend_test
$testUserRow = $dbTest->query("SELECT id FROM users ORDER BY id ASC LIMIT 1")->fetchColumn();
if ($testUserRow) {
    $ok = createUserNotification($dbTest, (int)$testUserRow, 'unit_test_notif', 'Test Title', 'Test Message', '/leave');
    assertTrue($ok === true, 'Insert notification on hrms_backend_test succeeds');
    // Duplicate unread check
    $okDup = createUserNotification($dbTest, (int)$testUserRow, 'unit_test_notif', 'Test Title', 'Test Message', '/leave');
    assertTrue($okDup === true, 'Duplicate check returns true without creating 2nd row');
    $cnt = (int)$dbTest->query("SELECT COUNT(*) FROM notifications WHERE type = 'unit_test_notif' AND notifiable_id = " . (int)$testUserRow)->fetchColumn();
    assertTrue($cnt === 1, 'Duplicate unread notification prevented (count=1)');
    $dbTest->prepare("DELETE FROM notifications WHERE type = 'unit_test_notif'")->execute();
}

// Invalid recipient & failure-handling tests
assertTrue(createUserNotification($db, 0, 'invalid_uid', 'T', 'M', '/') === false, 'Invalid user_id=0 handled safely');
assertTrue(createUserNotification($db, 99999999, 'missing_uid', 'T', 'M', '/') === false, 'Missing user_id handled safely');

// Capture existing notification IDs in hrms_backend so we only clean up synthetic test records
$preNotifIds = $db->query("SELECT id FROM notifications")->fetchAll(PDO::FETCH_COLUMN);
$preNotifMap = array_flip($preNotifIds);

// Start local PHP server for end-to-end API tests
$serverCmd = 'php -S 127.0.0.1:18097 -t ' . escapeshellarg(realpath(__DIR__ . '/..'));
$nullSink = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$descriptors = [0 => ['pipe', 'r'], 1 => ['file', $nullSink, 'w'], 2 => ['file', $nullSink, 'w']];
$proc = proc_open($serverCmd, $descriptors, $pipes);
usleep(600000);

$createdTmrIds = [];
$createdLeaveIds = [];
$createdAttId = null;
$createdCorrId = null;

try {
    $tokens = [
        'Super Admin' => Auth::generateToken(1),
        'HR Admin'    => Auth::generateToken(2),
        'HR Exec'     => Auth::generateToken(3),
        'Manager'     => Auth::generateToken(4),
        'Employee'    => Auth::generateToken(5),
        'Payroll'     => Auth::generateToken(6),
    ];

    // Baseline unread counts
    $baseUnread = [];
    foreach ($tokens as $role => $tok) {
        [, $res] = httpJson('GET', '/api/notifications/unread-count', $tok);
        $baseUnread[$role] = (int)($res['unread_count'] ?? 0);
    }

    // === A. TEAM MEMBER REQUESTS ===
    [$st, $tmr1] = httpJson('POST', '/api/team-requests', $tokens['Manager'], [
        'department_id' => 1,
        'openings_count' => 1,
        'employment_type' => 'Full-time',
        'business_justification' => 'Notif test request',
        'urgency' => 'Medium',
    ]);
    assertTrue(strpos($st, '201') !== false, 'Team Request POST returns 201');
    $tmrId1 = (int)$tmr1['data']['id'];
    $createdTmrIds[] = $tmrId1;

    // Super Admin & HR Admin unread increased; Employee & Payroll did not
    [, $uSup] = httpJson('GET', '/api/notifications/unread-count', $tokens['Super Admin']);
    [, $uHr]  = httpJson('GET', '/api/notifications/unread-count', $tokens['HR Admin']);
    [, $uEmp] = httpJson('GET', '/api/notifications/unread-count', $tokens['Employee']);
    [, $uPay] = httpJson('GET', '/api/notifications/unread-count', $tokens['Payroll']);
    assertTrue($uSup['unread_count'] === $baseUnread['Super Admin'] + 1, 'Super Admin unread +1 on Team Request submit');
    assertTrue($uHr['unread_count'] === $baseUnread['HR Admin'] + 1, 'HR Admin unread +1 on Team Request submit');
    assertTrue($uEmp['unread_count'] === $baseUnread['Employee'], 'Employee does not see Team Request submit notification');
    assertTrue($uPay['unread_count'] === $baseUnread['Payroll'], 'Payroll Admin does not see Team Request submit notification');

    // Fetch notification, verify title/message/action_url, mark as read
    [, $supList] = httpJson('GET', '/api/notifications?per_page=15', $tokens['Super Admin']);
    $firstNotif = $supList['data'][0] ?? null;
    assertTrue($firstNotif !== null && ($firstNotif['data']['action_url'] ?? '') === '/team-requests', 'Super Admin notification has /team-requests action_url');
    [$stRead, $readRes] = httpJson('PATCH', '/api/notifications/' . $firstNotif['id'] . '/read', $tokens['Super Admin']);
    assertTrue(strpos($stRead, '200') !== false && (int)$readRes['unread_count'] === $baseUnread['Super Admin'], 'Mark notification as read decreases unread_count');

    // Request info -> Manager receives notification
    [$stInfo] = httpJson('PUT', "/api/team-requests/$tmrId1/request-info", $tokens['HR Admin'], ['clarification_notes' => 'Need budget detail']);
    assertTrue(strpos($stInfo, '200') !== false, 'Team Request request-info returns 200');
    [, $uMgr1] = httpJson('GET', '/api/notifications/unread-count', $tokens['Manager']);
    assertTrue($uMgr1['unread_count'] === $baseUnread['Manager'] + 1, 'Manager unread +1 on request-info');

    // Resubmit -> Super Admin & HR Admin & HR Exec receive notification
    [$stResub] = httpJson('PUT', "/api/team-requests/$tmrId1/resubmit", $tokens['Manager'], ['clarification_response' => 'Approved budget']);
    assertTrue(strpos($stResub, '200') !== false, 'Team Request resubmit returns 200');
    [, $uHre] = httpJson('GET', '/api/notifications/unread-count', $tokens['HR Exec']);
    assertTrue($uHre['unread_count'] >= $baseUnread['HR Exec'] + 1, 'HR Executive unread increased on resubmit');

    // Approve -> Manager receives notification
    [$stApp] = httpJson('PUT', "/api/team-requests/$tmrId1/approve", $tokens['HR Admin'], ['reviewer_remarks' => 'Approved']);
    assertTrue(strpos($stApp, '200') !== false, 'Team Request approve returns 200');
    [, $uMgr2] = httpJson('GET', '/api/notifications/unread-count', $tokens['Manager']);
    assertTrue($uMgr2['unread_count'] === $baseUnread['Manager'] + 2, 'Manager unread +2 after approve');

    // Reject a 2nd request -> Manager receives notification
    [, $tmr2] = httpJson('POST', '/api/team-requests', $tokens['Manager'], [
        'department_id' => 1, 'openings_count' => 1, 'employment_type' => 'Contract', 'business_justification' => 'Reject test', 'urgency' => 'Low',
    ]);
    $tmrId2 = (int)$tmr2['data']['id'];
    $createdTmrIds[] = $tmrId2;
    [$stRej] = httpJson('PUT', "/api/team-requests/$tmrId2/reject", $tokens['Super Admin'], ['reviewer_remarks' => 'Not approved']);
    assertTrue(strpos($stRej, '200') !== false, 'Team Request reject returns 200');
    [, $uMgr3] = httpJson('GET', '/api/notifications/unread-count', $tokens['Manager']);
    assertTrue($uMgr3['unread_count'] === $baseUnread['Manager'] + 3, 'Manager unread +3 after reject');

    // Mark all read for Manager
    [$stAll] = httpJson('POST', '/api/notifications/mark-all-read', $tokens['Manager']);
    assertTrue(strpos($stAll, '200') !== false, 'Mark all read returns 200');
    [, $uMgrAfterAll] = httpJson('GET', '/api/notifications/unread-count', $tokens['Manager']);
    assertTrue((int)$uMgrAfterAll['unread_count'] === 0, 'Manager unread_count=0 after mark-all-read');

    // === B. LEAVE MANAGEMENT ===
    $emp5 = $db->query("SELECT manager_id FROM employees WHERE id = 5")->fetchColumn();
    $unpaidTypeId = (int)$db->query("SELECT id FROM leave_types WHERE is_unpaid = 1 LIMIT 1")->fetchColumn();
    [$stL1] = httpJson('POST', '/api/leave-requests', $tokens['Employee'], [
        'leave_type_id' => $unpaidTypeId,
        'from_date' => '2026-12-28',
        'to_date' => '2026-12-28',
        'reason' => 'Notif leave test',
    ]);
    assertTrue(strpos($stL1, '200') !== false, 'Leave apply returns 200');
    $leaveId1 = (int)$db->query("SELECT id FROM leave_requests WHERE employee_id = 5 AND reason = 'Notif leave test' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $createdLeaveIds[] = $leaveId1;

    if ($emp5) {
        $mgrUid = (int)$db->query("SELECT user_id FROM employees WHERE id = " . (int)$emp5)->fetchColumn();
        assertTrue(getUnreadNotificationCount($db, $mgrUid) >= 1, 'Reporting manager received leave application notification');
    }

    // Manager approve -> HR + Employee notified
    [$stLm] = httpJson('POST', "/api/leave-requests/$leaveId1/manager-approve", $tokens['Manager'], ['manager_remarks' => 'OK']);
    assertTrue(strpos($stLm, '200') !== false, 'Leave manager-approve returns 200');
    [, $empListL1] = httpJson('GET', '/api/notifications?per_page=15', $tokens['Employee']);
    assertTrue(count($empListL1['data'] ?? []) >= 1 && ($empListL1['data'][0]['data']['action_url'] ?? '') === '/leave', 'Employee notified on manager leave approval with /leave');

    // HR approve -> Employee notified
    [$stLh] = httpJson('POST', "/api/leave-requests/$leaveId1/hr-approve", $tokens['HR Admin'], ['hr_remarks' => 'Approved']);
    assertTrue(strpos($stLh, '200') !== false, 'Leave hr-approve returns 200');

    // Reject a 2nd leave -> Employee notified
    httpJson('POST', '/api/leave-requests', $tokens['Employee'], [
        'leave_type_id' => $unpaidTypeId, 'from_date' => '2026-12-29', 'to_date' => '2026-12-29', 'reason' => 'Notif leave reject test',
    ]);
    $leaveId2 = (int)$db->query("SELECT id FROM leave_requests WHERE employee_id = 5 AND reason = 'Notif leave reject test' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $createdLeaveIds[] = $leaveId2;
    [$stLr] = httpJson('POST', "/api/leave-requests/$leaveId2/reject", $tokens['HR Admin'], ['remarks' => 'Busy day']);
    assertTrue(strpos($stLr, '200') !== false, 'Leave reject returns 200');
    [, $empListL2] = httpJson('GET', '/api/notifications?per_page=15', $tokens['Employee']);
    $titles = array_map(fn($n) => $n['data']['title'] ?? '', $empListL2['data'] ?? []);
    assertTrue(in_array('Leave Request Approved', $titles, true) && in_array('Leave Request Rejected', $titles, true), 'Employee received both Leave Approved and Leave Rejected notifications');

    // === C. ATTENDANCE CORRECTIONS ===
    // Create temporary attendance row for employee 5 on a safe test date 2027-06-15
    $db->prepare("INSERT INTO attendances (employee_id, attendance_date, check_in, check_out, status, created_at, updated_at) VALUES (5, '2027-06-15', '2027-06-15 09:30:00', '2027-06-15 17:30:00', 'Present', NOW(), NOW())")->execute();
    $createdAttId = (int)$db->lastInsertId();

    [$stAc, $acRes] = httpJson('POST', '/api/attendance/corrections', $tokens['Employee'], [
        'attendance_id' => $createdAttId,
        'requested_check_in' => '2027-06-15 09:00:00',
        'requested_check_out' => '2027-06-15 18:00:00',
        'reason' => 'Notif correction test',
    ]);
    assertTrue(strpos($stAc, '201') !== false, 'Attendance correction POST returns 201');
    $createdCorrId = (int)$acRes['data']['id'];

    // Resolve EMP-005's actual reporting manager dynamically
    $mgrUid = $emp5 ? (int)$db->query("SELECT user_id FROM employees WHERE id = " . (int)$emp5)->fetchColumn() : 0;
    $actualMgrToken = $mgrUid > 0 ? Auth::generateToken($mgrUid) : null;
    if ($actualMgrToken) {
        assertTrue(getUnreadNotificationCount($db, $mgrUid) >= 1, 'Reporting manager received attendance correction submission notification');
        [$stEsc] = httpJson('PUT', "/api/attendance/corrections/$createdCorrId/escalate", $actualMgrToken, ['escalation_reason' => 'Needs HR review']);
        if (strpos($stEsc, '200') !== false) {
            [, $hrListEsc] = httpJson('GET', '/api/notifications?per_page=15', $tokens['HR Admin']);
            $hrTitles = array_map(fn($n) => $n['data']['title'] ?? '', $hrListEsc['data'] ?? []);
            assertTrue(in_array('Attendance Correction Escalated', $hrTitles, true), 'HR Admin received Attendance Correction Escalated notification');
        }
    }
    $approverToken = ($actualMgrToken && strpos($stEsc ?? '', '200') === false) ? $actualMgrToken : $tokens['HR Admin'];
    [$stAcApp, $acAppBody] = httpJson('PUT', "/api/attendance/corrections/$createdCorrId/approve", $approverToken, ['remarks' => 'Approved']);
    assertTrue(strpos($stAcApp, '200') !== false, "Attendance correction approve returns 200 (got $stAcApp)");

    [, $empListAc] = httpJson('GET', '/api/notifications?per_page=15', $tokens['Employee']);
    $acTitles = array_map(fn($n) => $n['data']['title'] ?? '', $empListAc['data'] ?? []);
    assertTrue(in_array('Attendance Correction Approved', $acTitles, true), 'Employee received Attendance Correction Approved notification');

    echo "ALL_NOTIFICATION_E2E_TESTS_PASSED\n";
} finally {
    // Terminate PHP server
    proc_terminate($proc);

    // Clean up ONLY synthetic test records created in this run
    if ($createdCorrId) {
        $db->prepare("DELETE FROM attendance_correction_history WHERE correction_id = ?")->execute([$createdCorrId]);
        $db->prepare("DELETE FROM attendance_corrections WHERE id = ?")->execute([$createdCorrId]);
    }
    if ($createdAttId) {
        $db->prepare("DELETE FROM attendances WHERE id = ?")->execute([$createdAttId]);
    }
    if (!empty($createdLeaveIds)) {
        $ph = implode(',', array_fill(0, count($createdLeaveIds), '?'));
        $db->prepare("DELETE FROM leave_requests WHERE id IN ($ph)")->execute($createdLeaveIds);
    }
    if (!empty($createdTmrIds)) {
        $ph = implode(',', array_fill(0, count($createdTmrIds), '?'));
        $db->prepare("DELETE FROM team_member_requests WHERE id IN ($ph)")->execute($createdTmrIds);
    }
    // Remove only notifications created during this test run
    $allNotifs = $db->query("SELECT id FROM notifications")->fetchAll(PDO::FETCH_COLUMN);
    $toDelete = array_values(array_filter($allNotifs, fn($nid) => !isset($preNotifMap[$nid])));
    if (!empty($toDelete)) {
        $ph = implode(',', array_fill(0, count($toDelete), '?'));
        $db->prepare("DELETE FROM notifications WHERE id IN ($ph)")->execute($toDelete);
    }
}
