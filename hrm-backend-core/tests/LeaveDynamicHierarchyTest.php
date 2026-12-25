<?php
declare(strict_types=1);

require_once __DIR__ . '/../core/Router.php';
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Auth.php';
require_once __DIR__ . '/../routes_leave.php';

function assertCond(bool $cond, string $label): void {
    if (!$cond) {
        throw new RuntimeException("FAIL [$label]");
    }
    echo "PASS [$label]\n";
}

function apiCall(string $method, string $path, string $token, ?array $body = null): array {
    $opts = [
        'method' => $method,
        'header' => "Authorization: Bearer $token\r\nAccept: application/json\r\nContent-Type: application/json\r\nConnection: close\r\n",
        'timeout' => 10,
        'ignore_errors' => true,
    ];
    if ($body !== null) {
        $opts['content'] = json_encode($body);
    }
    $raw = file_get_contents('http://127.0.0.1:18098' . $path, false, stream_context_create(['http' => $opts]));
    return [$http_response_header[0] ?? 'NO_STATUS', json_decode((string)$raw, true) ?: [], (string)$raw];
}

$db = Database::getConnection();
$preNotifIds = array_flip($db->query("SELECT id FROM notifications")->fetchAll(PDO::FETCH_COLUMN));

$nullSink = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$proc = proc_open('php -S 127.0.0.1:18098 -t ' . escapeshellarg(realpath(__DIR__ . '/..')), [0 => ['pipe', 'r'], 1 => ['file', $nullSink, 'w'], 2 => ['file', $nullSink, 'w']], $pipes);
usleep(600000);

$synUserIds = [];
$synEmpIds = [];
$synLeaveIds = [];

try {
    $rolesMap = $db->query("SELECT name, id FROM roles")->fetchAll(PDO::FETCH_KEY_PAIR);
    $paidTypeId = (int)$db->query("SELECT id FROM leave_types WHERE is_unpaid = 0 AND is_active = 1 ORDER BY id ASC LIMIT 1")->fetchColumn();
    $unpaidTypeId = (int)$db->query("SELECT id FROM leave_types WHERE is_unpaid = 1 AND is_active = 1 ORDER BY id ASC LIMIT 1")->fetchColumn();

    $createSynActor = function (string $code, string $roleName, ?int $managerEmpId) use ($db, $rolesMap, &$synUserIds, &$synEmpIds): array {
        $email = strtolower($code) . '@hier.test.local';
        $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, 'hash', NOW(), NOW())")->execute([$code, $email]);
        $uid = (int)$db->lastInsertId();
        $synUserIds[] = $uid;

        $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)")->execute([(int)$rolesMap[$roleName], $uid]);

        $db->prepare("INSERT INTO employees (user_id, employee_code, first_name, last_name, email, date_of_joining, manager_id, employment_status, created_at, updated_at) VALUES (?, ?, ?, 'Hier', ?, '2026-01-01', ?, 'Active', NOW(), NOW())")
           ->execute([$uid, $code, $code, $email, $managerEmpId]);
        $eid = (int)$db->lastInsertId();
        $synEmpIds[] = $eid;

        return ['uid' => $uid, 'eid' => $eid, 'token' => Auth::generateToken($uid)];
    };

    // Build synthetic dual-branch hierarchy:
    // Super Admin (existing uid=1, eid=1)
    // Branch 1: HR Admin 1 -> HR Exec 1 -> Mgr 1 -> Emp 1 (3-stage) & HR Admin 1 -> Mgr 1b -> Emp 1b (2-stage)
    // Branch 2: HR Admin 2 -> HR Exec 2 -> Mgr 2 -> Emp 2
    // Edge cases: EmpNoMgr (no manager), EmpNoHr (reports to MgrNoHr -> no HR Admin), EmpCycleA <-> EmpCycleB
    $hrAdm1  = $createSynActor('SYN_HRA1', 'HR Admin', 1);
    $hrAdm2  = $createSynActor('SYN_HRA2', 'HR Admin', 1);
    $hrExec1 = $createSynActor('SYN_HRE1', 'HR Executive', $hrAdm1['eid']);
    $hrExec2 = $createSynActor('SYN_HRE2', 'HR Executive', $hrAdm2['eid']);
    $mgr1    = $createSynActor('SYN_MGR1', 'Manager', $hrExec1['eid']);
    $mgr1b   = $createSynActor('SYN_MGR1B', 'Manager', $hrAdm1['eid']);
    $mgr2    = $createSynActor('SYN_MGR2', 'Manager', $hrExec2['eid']);
    $emp1    = $createSynActor('SYN_EMP1', 'Employee', $mgr1['eid']);
    $emp1b   = $createSynActor('SYN_EMP1B', 'Employee', $mgr1b['eid']);
    $emp2    = $createSynActor('SYN_EMP2', 'Employee', $mgr2['eid']);

    $empNoMgr = $createSynActor('SYN_NOMGR', 'Employee', null);
    $mgrNoHr  = $createSynActor('SYN_MGRNOHR', 'Manager', null);
    $empNoHr  = $createSynActor('SYN_EMPNOHR', 'Employee', $mgrNoHr['eid']);
    $cycA     = $createSynActor('SYN_CYCA', 'Manager', null);
    $cycB     = $createSynActor('SYN_CYCB', 'Manager', $cycA['eid']);
    $db->prepare("UPDATE employees SET manager_id = ? WHERE id = ?")->execute([$cycB['eid'], $cycA['eid']]);
    $empCyc   = $createSynActor('SYN_EMPCYC', 'Employee', $cycA['eid']);

    // Give Emp1 and Emp1b paid leave balance = 10
    foreach ([$emp1['eid'], $emp1b['eid'], $emp2['eid']] as $eid) {
        $db->prepare("INSERT INTO leave_balances (employee_id, leave_type_id, year, allocated_days, used_days, remaining_days, created_at, updated_at) VALUES (?, ?, 2026, 10, 0, 10, NOW(), NOW())")
           ->execute([$eid, $paidTypeId]);
    }

    $superToken = Auth::generateToken(1);

    // 1. Test 11, 12, 13: Missing manager, missing HR Admin, circular reporting
    [$st] = apiCall('POST', '/api/leave-requests', $empNoMgr['token'], ['leave_type_id' => $unpaidTypeId, 'from_date' => '2026-12-28', 'to_date' => '2026-12-28', 'reason' => 'No mgr']);
    assertCond(strpos($st, '422') !== false, 'Missing reporting manager rejected with 422');
    [$st] = apiCall('POST', '/api/leave-requests', $empNoHr['token'], ['leave_type_id' => $unpaidTypeId, 'from_date' => '2026-12-28', 'to_date' => '2026-12-28', 'reason' => 'No HR']);
    assertCond(strpos($st, '422') !== false, 'Missing HR Admin in hierarchy rejected with 422');
    [$st] = apiCall('POST', '/api/leave-requests', $empCyc['token'], ['leave_type_id' => $unpaidTypeId, 'from_date' => '2026-12-28', 'to_date' => '2026-12-28', 'reason' => 'Cycle']);
    assertCond(strpos($st, '422') !== false, 'Circular reporting hierarchy rejected with 422');

    // 2. Test 1: 2-stage Employee 1b -> Mgr 1b -> HR Admin 1 (paid leave, 2 days)
    [$st, $r1b] = apiCall('POST', '/api/leave-requests', $emp1b['token'], ['leave_type_id' => $paidTypeId, 'from_date' => '2026-12-24', 'to_date' => '2026-12-25', 'reason' => '2-stage']);
    assertCond(strpos($st, '200') !== false, 'Emp1b submit leave returns 200');
    $id1b = (int)$r1b['id'];
    $synLeaveIds[] = $id1b;

    // Self-approval blocked
    [$stSelf] = apiCall('POST', "/api/leave-requests/$id1b/manager-approve", $emp1b['token'], []);
    assertCond(strpos($stSelf, '403') !== false, 'Employee cannot approve own leave request (403)');

    // Unrelated manager/HR Admin cannot skip/approve
    [$stSkipHr] = apiCall('POST', "/api/leave-requests/$id1b/hr-approve", $hrAdm1['token'], []);
    assertCond(strpos($stSkipHr, '403') !== false, 'HR Admin 1 cannot skip Mgr 1b stage (403)');

    // Mgr 1b approves -> advances to HR Admin 1
    [$stM1b] = apiCall('POST', "/api/leave-requests/$id1b/manager-approve", $mgr1b['token'], ['manager_remarks' => 'Mgr1b ok']);
    assertCond(strpos($stM1b, '200') !== false, 'Mgr 1b approves and forwards to HR Admin 1');

    // HR Admin 2 cannot approve HR Admin 1's request (403)
    [$stCrossHr] = apiCall('POST', "/api/leave-requests/$id1b/hr-approve", $hrAdm2['token'], []);
    assertCond(strpos($stCrossHr, '403') !== false, 'HR Admin 2 cannot approve HR Admin 1 request (403)');

    // HR Admin 1 final approves -> balance deducted once (10 -> 8)
    [$stF1b] = apiCall('POST', "/api/leave-requests/$id1b/hr-approve", $hrAdm1['token'], ['hr_remarks' => 'Final ok']);
    assertCond(strpos($stF1b, '200') !== false, 'HR Admin 1 final approval succeeds');
    $rem = (float)$db->query("SELECT remaining_days FROM leave_balances WHERE employee_id = {$emp1b['eid']} AND leave_type_id = $paidTypeId")->fetchColumn();
    assertCond($rem === 8.0, 'Balance deducted once (10 -> 8)');

    // Double approval blocked (409)
    [$stDup] = apiCall('POST', "/api/leave-requests/$id1b/hr-approve", $hrAdm1['token'], []);
    assertCond(strpos($stDup, '409') !== false, 'Re-approving final leave returns 409 (no double deduction)');

    // 3. Test 2, 5, 8, 14: 3-stage Emp1 -> Mgr1 -> HR Exec 1 -> HR Admin 1
    [$st, $r1] = apiCall('POST', '/api/leave-requests', $emp1['token'], ['leave_type_id' => $paidTypeId, 'from_date' => '2026-12-26', 'to_date' => '2026-12-26', 'reason' => '3-stage']);
    assertCond(strpos($st, '200') !== false, 'Emp1 submit 3-stage leave returns 200');
    $id1 = (int)$r1['id'];
    $synLeaveIds[] = $id1;

    // Notification check: Mgr1 notified, HR Exec 1 NOT notified yet, HR Admin 2 NOT notified
    $cntMgr1 = (int)$db->query("SELECT COUNT(*) FROM notifications WHERE notifiable_id = {$mgr1['uid']} AND read_at IS NULL")->fetchColumn();
    $cntHre1 = (int)$db->query("SELECT COUNT(*) FROM notifications WHERE notifiable_id = {$hrExec1['uid']} AND read_at IS NULL")->fetchColumn();
    $cntHra2 = (int)$db->query("SELECT COUNT(*) FROM notifications WHERE notifiable_id = {$hrAdm2['uid']} AND read_at IS NULL")->fetchColumn();
    assertCond($cntMgr1 === 1 && $cntHre1 === 0 && $cntHra2 === 0, 'Only immediate Mgr1 notified on submit (not HR Exec 1 or HR Admin 2)');

    // Unrelated HR Exec 2 cannot approve
    [$stUnrelHre] = apiCall('POST', "/api/leave-requests/$id1/manager-approve", $hrExec2['token'], []);
    assertCond(strpos($stUnrelHre, '403') !== false, 'Unrelated HR Exec 2 cannot approve (403)');

    // Mgr 1 approves -> moves to HR Exec 1 (not HR Admin 1 yet!)
    [$stM1] = apiCall('POST', "/api/leave-requests/$id1/manager-approve", $mgr1['token'], []);
    assertCond(strpos($stM1, '200') !== false, 'Mgr 1 approves -> forwards to HR Exec 1');
    [$stSkipHre] = apiCall('POST', "/api/leave-requests/$id1/hr-approve", $hrAdm1['token'], []);
    assertCond(strpos($stSkipHre, '403') !== false, 'HR Admin 1 cannot skip HR Exec 1 stage (403)');

    // HR Exec 1 notified now
    $cntHre1After = (int)$db->query("SELECT COUNT(*) FROM notifications WHERE notifiable_id = {$hrExec1['uid']} AND read_at IS NULL")->fetchColumn();
    assertCond($cntHre1After === 1, 'HR Exec 1 notified after Mgr 1 approval');

    // HR Exec 1 approves -> moves to HR Admin 1 -> HR Admin 1 final approves
    [$stHre1] = apiCall('POST', "/api/leave-requests/$id1/manager-approve", $hrExec1['token'], []);
    assertCond(strpos($stHre1, '200') !== false, 'HR Exec 1 approves -> forwards to HR Admin 1');
    [$stF1] = apiCall('POST', "/api/leave-requests/$id1/hr-approve", $hrAdm1['token'], []);
    assertCond(strpos($stF1, '200') !== false, 'HR Admin 1 final approves 3-stage request');

    // 4. Test 6 & 9: Super Admin visibility + override + rejection
    [$st, $r2] = apiCall('POST', '/api/leave-requests', $emp2['token'], ['leave_type_id' => $paidTypeId, 'from_date' => '2026-12-27', 'to_date' => '2026-12-27', 'reason' => 'Override test']);
    $id2 = (int)$r2['id'];
    $synLeaveIds[] = $id2;
    [, $supTeam] = apiCall('GET', '/api/leave-requests?scope=team', $superToken);
    $supIds = array_map(fn($x) => (int)$x['id'], $supTeam['data'] ?? []);
    assertCond(in_array($id2, $supIds, true), 'Super Admin sees all organization leave requests');

    [$stSupOv] = apiCall('POST', "/api/leave-requests/$id2/reject", $superToken, ['remarks' => 'Super admin override reject']);
    assertCond(strpos($stSupOv, '200') !== false, 'Super Admin override reject succeeds (200)');

    echo "ALL_DYNAMIC_HIERARCHY_TESTS_PASSED\n";
} finally {
    proc_terminate($proc);

    if (!empty($synLeaveIds)) {
        $ph = implode(',', array_fill(0, count($synLeaveIds), '?'));
        $db->prepare("DELETE FROM leave_requests WHERE id IN ($ph)")->execute($synLeaveIds);
    }
    if (!empty($synEmpIds)) {
        $ph = implode(',', array_fill(0, count($synEmpIds), '?'));
        $db->prepare("DELETE FROM leave_balances WHERE employee_id IN ($ph)")->execute($synEmpIds);
        $db->prepare("UPDATE employees SET manager_id = NULL WHERE id IN ($ph)")->execute($synEmpIds);
        $db->prepare("DELETE FROM employees WHERE id IN ($ph)")->execute($synEmpIds);
    }
    if (!empty($synUserIds)) {
        $ph = implode(',', array_fill(0, count($synUserIds), '?'));
        $db->prepare("DELETE FROM model_has_roles WHERE model_id IN ($ph) AND model_type = 'App\\\\Models\\\\User'")->execute($synUserIds);
        $db->prepare("DELETE FROM users WHERE id IN ($ph)")->execute($synUserIds);
    }
    $allNotifs = $db->query("SELECT id FROM notifications")->fetchAll(PDO::FETCH_COLUMN);
    $toDel = array_values(array_filter($allNotifs, fn($nid) => !isset($preNotifIds[$nid])));
    if (!empty($toDel)) {
        $ph = implode(',', array_fill(0, count($toDel), '?'));
        $db->prepare("DELETE FROM notifications WHERE id IN ($ph)")->execute($toDel);
    }
}
