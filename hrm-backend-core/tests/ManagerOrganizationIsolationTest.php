<?php
declare(strict_types=1);

/**
 * ManagerOrganizationIsolationTest.php
 *
 * Manager Organization Chart & Reporting Reassignment Hierarchy Isolation.
 * Runs exclusively against hrms_backend_test.
 */

$testDbName = getenv('HRMS_TEST_DB_NAME') ?: 'hrms_backend_test';
$backendDir = dirname(__DIR__);
$envFile = "$backendDir/.env";
$devEnv = file_exists($envFile) ? @parse_ini_file($envFile) : [];
$devDbName = $devEnv['DB_DATABASE'] ?? 'hrms_project';
if (strcasecmp($testDbName, $devDbName) === 0 || stripos($testDbName, 'test') === false) {
    fwrite(STDERR, "FATAL: Unsafe test DB '$testDbName'\n");
    exit(1);
}

$dbHost = getenv('HRMS_TEST_DB_HOST') ?: ($devEnv['DB_HOST'] ?? '127.0.0.1');
$dbPort = getenv('HRMS_TEST_DB_PORT') ?: ($devEnv['DB_PORT'] ?? '3306');
$dbUser = getenv('HRMS_TEST_DB_USERNAME') ?: ($devEnv['DB_USERNAME'] ?? 'root');
$dbPass = getenv('HRMS_TEST_DB_PASSWORD') ?: ($devEnv['DB_PASSWORD'] ?? '');

$db = new PDO("mysql:host=$dbHost;port=$dbPort;dbname=$testDbName;charset=utf8mb4", $dbUser, $dbPass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

require_once __DIR__ . '/TestConnectionBridge.php';
TestConnectionBridge::injectAndVerify($db, $testDbName);
echo "Active Test Database: " . $db->query("SELECT DATABASE()")->fetchColumn() . "\n";

require_once "$backendDir/core/Auth.php";

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $label, ?array $debugRes = null): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "PASS [$label]\n";
    } else {
        $failed++;
        $extra = $debugRes !== null
            ? ' | status=' . ($debugRes['status'] ?? '?') . ' body=' . substr(json_encode($debugRes['body'] ?? null), 0, 260)
            : '';
        echo "FAIL [$label]$extra\n";
    }
}

function collectTreeIds(array $nodes): array {
    $ids = [];
    foreach ($nodes as $n) {
        if (isset($n['id'])) $ids[] = (int)$n['id'];
        if (!empty($n['children'])) {
            $ids = array_merge($ids, collectTreeIds($n['children']));
        }
    }
    return $ids;
}

$port = 18128;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_mgr_org_' . uniqid();
@mkdir($tmpDir, 0777, true);
$routerScript = $tmpDir . DIRECTORY_SEPARATOR . 'router.php';

$cfg = [
    'host'       => $dbHost,
    'port'       => $dbPort,
    'db'         => $testDbName,
    'user'       => $dbUser,
    'pass'       => $dbPass,
    'backendDir' => $backendDir,
    'bridgeFile' => __DIR__ . '/TestConnectionBridge.php',
];

$routerCode = '<?php
$cfg = ' . var_export($cfg, true) . ';
$subDb = new PDO(
    "mysql:host={$cfg[\'host\']};port={$cfg[\'port\']};dbname={$cfg[\'db\']};charset=utf8mb4",
    $cfg["user"],
    $cfg["pass"],
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]
);
require_once $cfg["bridgeFile"];
TestConnectionBridge::injectAndVerify($subDb, $cfg["db"]);
chdir($cfg["backendDir"]);
require_once $cfg["backendDir"] . "/index.php";
';
file_put_contents($routerScript, $routerCode);

$phpExe = defined('PHP_BINARY') && PHP_BINARY ? PHP_BINARY : 'php';
$descriptors = [
    0 => ['pipe', 'r'],
    1 => ['file', $tmpDir . DIRECTORY_SEPARATOR . 'server_out.log', 'w'],
    2 => ['file', $tmpDir . DIRECTORY_SEPARATOR . 'server_err.log', 'w'],
];
$serverProc = proc_open("\"$phpExe\" -S 127.0.0.1:$port \"$routerScript\"", $descriptors, $pipes, $backendDir);
if (!is_resource($serverProc)) {
    fwrite(STDERR, "FATAL: Failed to start test HTTP server\n");
    exit(1);
}

$ready = false;
for ($i = 0; $i < 30; $i++) {
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if ($fp) {
        fclose($fp);
        $ready = true;
        break;
    }
    usleep(100000);
}
if (!$ready) {
    proc_terminate($serverProc);
    fwrite(STDERR, "FATAL: Test HTTP server did not become ready\n");
    exit(1);
}

function apiReq(string $method, string $path, string $token, $body = null): array {
    global $port;
    $url = "http://127.0.0.1:$port$path";
    $headers = "Authorization: Bearer $token\r\nAccept: application/json\r\n";
    $content = null;
    if ($body !== null) {
        $headers .= "Content-Type: application/json\r\n";
        $content = json_encode($body);
    }
    $ctx = stream_context_create([
        'http' => [
            'method'        => $method,
            'header'        => $headers,
            'content'       => $content,
            'ignore_errors' => true,
            'timeout'       => 15,
        ],
    ]);
    $raw = @file_get_contents($url, false, $ctx);
    $status = 0;
    if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $status = (int)$m[1];
    }
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return [
        'status' => $status,
        'body'   => $decoded ?? $raw,
        'raw'    => $raw,
    ];
}

$suffix = 'MORG_' . time();
$createdUsers = [];
$createdEmps = [];
$createdDeptId = null;
$createdDesigId = null;

try {
    $roleIds = [];
    foreach (['Super Admin', 'HR Admin', 'HR Executive', 'Manager', 'Employee'] as $rName) {
        $stmt = $db->prepare("SELECT id FROM roles WHERE name = ? LIMIT 1");
        $stmt->execute([$rName]);
        $rId = $stmt->fetchColumn();
        if (!$rId) {
            throw new RuntimeException("Required role '$rName' not found in $testDbName");
        }
        $roleIds[$rName] = (int)$rId;
    }

    $deptId = (int)$db->query("SELECT id FROM departments LIMIT 1")->fetchColumn();
    if ($deptId <= 0) {
        $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'MORG', NOW(), NOW())")
            ->execute(["Dept $suffix"]);
        $createdDeptId = (int)$db->lastInsertId();
        $deptId = $createdDeptId;
    }

    $desigId = (int)$db->query("SELECT id FROM designations LIMIT 1")->fetchColumn();
    if ($desigId <= 0) {
        $db->prepare("INSERT INTO designations (title, created_at, updated_at) VALUES (?, NOW(), NOW())")
            ->execute(["Desig $suffix"]);
        $createdDesigId = (int)$db->lastInsertId();
        $desigId = $createdDesigId;
    }

    $mkUser = function (string $code, string $roleName, ?int $managerEmpId, bool $createEmp = true) use (
        $db, $roleIds, $deptId, $desigId, $suffix, &$createdUsers, &$createdEmps
    ): array {
        $email = strtolower($code . '_' . $suffix) . '@pearlotest.local';
        $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())")
            ->execute(["$code $suffix", $email, password_hash('Secret@123', PASSWORD_BCRYPT)]);
        $uid = (int)$db->lastInsertId();
        $createdUsers[] = $uid;

        $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)")
            ->execute([$roleIds[$roleName], $uid]);

        $eid = 0;
        if ($createEmp) {
            $empCode = strtoupper($code) . '-' . substr($suffix, -4);
            $db->prepare("
                INSERT INTO employees (
                    user_id, employee_code, first_name, last_name, email,
                    department_id, designation_id, manager_id,
                    employment_status, date_of_joining, created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Active', CURDATE(), NOW(), NOW())
            ")->execute([
                $uid, $empCode, $code, $suffix, $email,
                $deptId, $desigId, $managerEmpId,
            ]);
            $eid = (int)$db->lastInsertId();
            $createdEmps[] = $eid;
        }

        return ['uid' => $uid, 'eid' => $eid, 'token' => Auth::generateToken($uid), 'code' => $code, 'empCode' => $empCode ?? ''];
    };

    // Hierarchy:
    // superAdmin -> hrAdminA -> hrExecA -> mgrA1 -> directEmpA
    //                                            -> subMgrA2 -> indirectEmpA
    //            -> hrAdminB -> mgrB1 -> empB1
    //            -> zeroMgr (linked Manager, no reportees)
    //            -> unlinkedMgr (no employee row)
    $superAdmin   = $mkUser('SA', 'Super Admin', null);
    $hrAdminA     = $mkUser('HRA', 'HR Admin', $superAdmin['eid']);
    $hrExecA      = $mkUser('HREA', 'HR Executive', $hrAdminA['eid']);
    $mgrA1        = $mkUser('MGRA', 'Manager', $hrExecA['eid']);
    $directEmpA   = $mkUser('DIRA', 'Employee', $mgrA1['eid']);
    $subMgrA2     = $mkUser('SMGA', 'Manager', $mgrA1['eid']);
    $indirectEmpA = $mkUser('INDA', 'Employee', $subMgrA2['eid']);

    $hrAdminB     = $mkUser('HRB', 'HR Admin', $superAdmin['eid']);
    $mgrB1        = $mkUser('MGRB', 'Manager', $hrAdminB['eid']);
    $empB1        = $mkUser('EMPB', 'Employee', $mgrB1['eid']);

    $zeroMgr      = $mkUser('ZMGR', 'Manager', $hrAdminA['eid']);
    $noMgrRoot    = $mkUser('NMGR', 'Manager', null);
    $unlinkedMgr  = $mkUser('UMGR', 'Manager', null, false);

    $getMgrId = function (int $empId) use ($db): ?int {
        $val = $db->query("SELECT manager_id FROM employees WHERE id = $empId")->fetchColumn();
        return $val ? (int)$val : null;
    };

    // 1 & 2. Manager A tree contains Super Admin -> HR Admin A -> HR Exec A -> Manager A -> direct/indirect reportees; excludes B & sibling zeroMgr
    $resTreeA = apiReq('GET', '/api/organization/tree', $mgrA1['token']);
    $treeIdsA = collectTreeIds($resTreeA['body']['roots'] ?? []);
    sort($treeIdsA);
    $expectedTreeA = [$superAdmin['eid'], $hrAdminA['eid'], $hrExecA['eid'], $mgrA1['eid'], $directEmpA['eid'], $subMgrA2['eid'], $indirectEmpA['eid']];
    sort($expectedTreeA);
    $rootNodeA = $resTreeA['body']['roots'][0] ?? [];
    assertTrue(
        $resTreeA['status'] === 200
        && $treeIdsA === $expectedTreeA
        && (int)($resTreeA['body']['total_employees'] ?? -1) === 7
        && (int)($rootNodeA['id'] ?? 0) === $superAdmin['eid']
        && !in_array($mgrB1['eid'], $treeIdsA, true)
        && !in_array($empB1['eid'], $treeIdsA, true)
        && !in_array($zeroMgr['eid'], $treeIdsA, true),
        '1-2. Manager A tree shows Super Admin -> HR Admin A -> HR Exec A -> Mgr A -> reportees (excludes B & sibling)',
        $resTreeA
    );

    // 3 & 4. Manager A sees own upward chain, blocks B (403), and search hides B (404)
    $resChainSelf = apiReq('GET', "/api/organization/chain?employee_id={$mgrA1['eid']}", $mgrA1['token']);
    $chainSelfIds = array_map(fn($c) => (int)$c['id'], $resChainSelf['body']['chain'] ?? []);
    $resChainInd  = apiReq('GET', "/api/organization/chain?employee_id={$indirectEmpA['eid']}", $mgrA1['token']);
    $resChainOutB = apiReq('GET', "/api/organization/chain?employee_id={$empB1['eid']}", $mgrA1['token']);
    $resChainSrcB = apiReq('GET', "/api/organization/chain?search=" . urlencode($empB1['empCode']), $mgrA1['token']);
    assertTrue(
        $resChainSelf['status'] === 200
        && $chainSelfIds === [$hrExecA['eid'], $hrAdminA['eid'], $superAdmin['eid']]
        && $resChainInd['status'] === 200
        && $resChainOutB['status'] === 403
        && $resChainSrcB['status'] === 404,
        '3-4. Manager A chain shows upward superiors (HRE -> HRA -> SA), blocks B (403), and search hides B (404)'
    );

    // 5. Reporting-manager candidates contain ONLY eligible employees in Manager A's subtree
    $resCandInd = apiReq('GET', "/api/organization/reporting-manager-candidates/{$indirectEmpA['eid']}", $mgrA1['token']);
    $candIds = array_map(fn($c) => (int)$c['id'], $resCandInd['body']['data'] ?? []);
    sort($candIds);
    $expectedCand = [$mgrA1['eid'], $directEmpA['eid'], $subMgrA2['eid']];
    sort($expectedCand);
    assertTrue(
        $resCandInd['status'] === 200
        && $candIds === $expectedCand
        && !in_array($mgrB1['eid'], $candIds, true)
        && !in_array($hrAdminA['eid'], $candIds, true)
        && !in_array($indirectEmpA['eid'], $candIds, true),
        '5. Reporting-manager candidates for indirectEmpA contain only Manager A subtree (excludes B, HR Admin, self)'
    );

    // 6. Manager A CANNOT reassign reportee to Manager B or HR Admin A (outside Manager A subtree)
    $resReassignToB = apiReq('PUT', "/api/employees/{$directEmpA['eid']}/reporting-relationship", $mgrA1['token'], [
        'manager_id' => $mgrB1['eid'],
    ]);
    $resReassignToHra = apiReq('PUT', "/api/organization/reporting-relationship", $mgrA1['token'], [
        'employee_id' => $directEmpA['eid'],
        'manager_id'  => $hrAdminA['eid'],
    ]);
    assertTrue(
        $resReassignToB['status'] === 403
        && $resReassignToHra['status'] === 403
        && $getMgrId($directEmpA['eid']) === $mgrA1['eid'],
        '6. Manager A blocked (403) from reassigning reportee to Manager B or HR Admin A; DB manager_id unchanged'
    );

    // 7. Manager A CANNOT modify Manager B's employee reporting relationship
    $resModB = apiReq('PUT', "/api/employees/{$empB1['eid']}/reporting-relationship", $mgrA1['token'], [
        'manager_id' => $mgrA1['eid'],
    ]);
    assertTrue(
        $resModB['status'] === 403 && $getMgrId($empB1['eid']) === $mgrB1['eid'],
        '7. Manager A blocked (403) from taking over Manager B employee; DB manager_id unchanged'
    );

    // 8. Manager A CANNOT change their own reporting relationship
    $resModSelf = apiReq('PUT', "/api/employees/{$mgrA1['eid']}/reporting-relationship", $mgrA1['token'], [
        'manager_id' => $subMgrA2['eid'],
    ]);
    assertTrue(
        $resModSelf['status'] === 403 && $getMgrId($mgrA1['eid']) === $hrExecA['eid'],
        '8. Manager A blocked (403) from changing own reporting manager; DB manager_id unchanged'
    );

    // 9. Valid reassignment within Manager A's own subtree continues to work
    $resValidReassign = apiReq('PUT', "/api/employees/{$indirectEmpA['eid']}/reporting-relationship", $mgrA1['token'], [
        'manager_id' => $mgrA1['eid'],
    ]);
    $resRestore = apiReq('PUT', "/api/employees/{$indirectEmpA['eid']}/reporting-relationship", $mgrA1['token'], [
        'manager_id' => $subMgrA2['eid'],
    ]);
    assertTrue(
        $resValidReassign['status'] === 200
        && $resRestore['status'] === 200
        && $getMgrId($indirectEmpA['eid']) === $subMgrA2['eid'],
        '9. Valid reassignment within Manager A subtree works (200)'
    );

    // 10. Cycles and descendant assignments rejected
    $resCycle = apiReq('PUT', "/api/employees/{$subMgrA2['eid']}/reporting-relationship", $mgrA1['token'], [
        'manager_id' => $indirectEmpA['eid'],
    ]);
    $resSelfLoop = apiReq('PUT', "/api/employees/{$subMgrA2['eid']}/reporting-relationship", $mgrA1['token'], [
        'manager_id' => $subMgrA2['eid'],
    ]);
    assertTrue(
        $resCycle['status'] === 422
        && $resSelfLoop['status'] === 422
        && $getMgrId($subMgrA2['eid']) === $mgrA1['eid'],
        '10. Circular/descendant and self-loop assignments rejected (422); DB manager_id unchanged'
    );

    // 11. Zero-reportee Manager sees own upward chain, root Manager sees self only, unlinked Manager fails closed
    $resTreeZero = apiReq('GET', '/api/organization/tree', $zeroMgr['token']);
    $treeIdsZero = collectTreeIds($resTreeZero['body']['roots'] ?? []);
    sort($treeIdsZero);
    $expectedZero = [$superAdmin['eid'], $hrAdminA['eid'], $zeroMgr['eid']];
    sort($expectedZero);

    $resTreeNoMgr = apiReq('GET', '/api/organization/tree', $noMgrRoot['token']);
    $treeIdsNoMgr = collectTreeIds($resTreeNoMgr['body']['roots'] ?? []);

    $resTreeUnl  = apiReq('GET', '/api/organization/tree', $unlinkedMgr['token']);
    $resChainUnl = apiReq('GET', "/api/organization/chain?employee_id={$directEmpA['eid']}", $unlinkedMgr['token']);
    $resCandUnl  = apiReq('GET', "/api/organization/reporting-manager-candidates/{$directEmpA['eid']}", $unlinkedMgr['token']);
    $resPutUnl   = apiReq('PUT', "/api/employees/{$directEmpA['eid']}/reporting-relationship", $unlinkedMgr['token'], ['manager_id' => $mgrA1['eid']]);
    assertTrue(
        $resTreeZero['status'] === 200 && $treeIdsZero === $expectedZero && !in_array($mgrA1['eid'], $treeIdsZero, true)
        && $resTreeNoMgr['status'] === 200 && $treeIdsNoMgr === [$noMgrRoot['eid']]
        && $resTreeUnl['status'] === 200 && empty($resTreeUnl['body']['roots']) && (int)($resTreeUnl['body']['total_employees'] ?? -1) === 0
        && $resChainUnl['status'] === 403
        && $resCandUnl['status'] === 403
        && $resPutUnl['status'] === 403
        && $getMgrId($directEmpA['eid']) === $mgrA1['eid'],
        '11. Zero-reportee Manager sees upward chain, managerless Manager sees self only, unlinked Manager fails closed'
    );

    // 12. Super Admin, HR Admin, and HR Executive behavior remains unchanged
    $resTreeSA  = apiReq('GET', '/api/organization/tree', $superAdmin['token']);
    $treeIdsSA  = collectTreeIds($resTreeSA['body']['roots'] ?? []);
    $resTreeHRA = apiReq('GET', '/api/organization/tree', $hrAdminA['token']);
    $treeIdsHRA = collectTreeIds($resTreeHRA['body']['roots'] ?? []);
    $resTreeHRE = apiReq('GET', '/api/organization/tree', $hrExecA['token']);
    $treeIdsHRE = collectTreeIds($resTreeHRE['body']['roots'] ?? []);
    assertTrue(
        $resTreeSA['status'] === 200 && in_array($mgrA1['eid'], $treeIdsSA, true) && in_array($mgrB1['eid'], $treeIdsSA, true)
        && $resTreeHRA['status'] === 200 && in_array($mgrA1['eid'], $treeIdsHRA, true) && !in_array($mgrB1['eid'], $treeIdsHRA, true)
        && $resTreeHRE['status'] === 200 && in_array($hrAdminA['eid'], $treeIdsHRE, true) && in_array($mgrA1['eid'], $treeIdsHRE, true) && !in_array($mgrB1['eid'], $treeIdsHRE, true),
        '12. Super Admin, HR Admin, and HR Executive organization tree behavior remains unchanged'
    );

    // 13. GET /api/organization/candidates/{id} Manager, unlinked, zero-reportee & Employee authorization
    $resOrgCandMgr = apiReq('GET', "/api/organization/candidates/{$indirectEmpA['eid']}", $mgrA1['token']);
    $orgCandMgrIds = array_map(fn($r) => (int)$r['id'], $resOrgCandMgr['body']['data'] ?? []);
    $resOrgCandMgrSelf = apiReq('GET', "/api/organization/candidates/{$mgrA1['eid']}", $mgrA1['token']);
    $resOrgCandMgrOut  = apiReq('GET', "/api/organization/candidates/{$empB1['eid']}", $mgrA1['token']);
    $resOrgCandUnl     = apiReq('GET', "/api/organization/candidates/{$directEmpA['eid']}", $unlinkedMgr['token']);
    $resOrgCandUnlZero = apiReq('GET', '/api/organization/candidates/0', $unlinkedMgr['token']);
    $resOrgCandZeroTgt = apiReq('GET', "/api/organization/candidates/{$directEmpA['eid']}", $zeroMgr['token']);
    $resOrgCandEmp     = apiReq('GET', "/api/organization/candidates/{$directEmpA['eid']}", $directEmpA['token']);
    assertTrue(
        $resOrgCandMgr['status'] === 200
        && in_array($mgrA1['eid'], $orgCandMgrIds, true)
        && in_array($subMgrA2['eid'], $orgCandMgrIds, true)
        && !in_array($mgrB1['eid'], $orgCandMgrIds, true)
        && !in_array($hrAdminA['eid'], $orgCandMgrIds, true)
        && !in_array($indirectEmpA['eid'], $orgCandMgrIds, true)
        && $resOrgCandMgrSelf['status'] === 403
        && $resOrgCandMgrOut['status'] === 403
        && $resOrgCandUnl['status'] === 403
        && $resOrgCandUnlZero['status'] === 200 && empty($resOrgCandUnlZero['body']['data'])
        && $resOrgCandZeroTgt['status'] === 403
        && $resOrgCandEmp['status'] === 403,
        '13. GET /api/organization/candidates/{id} scoped for Manager, blocks self/cross-hierarchy/Employee, unlinked/zero fail closed',
        $resOrgCandMgr
    );
} finally {
    proc_terminate($serverProc);
    @unlink($routerScript);
    @rmdir($tmpDir);

    if (!empty($createdEmps)) {
        $in = implode(',', array_map('intval', $createdEmps));
        $db->exec("DELETE FROM employees WHERE id IN ($in)");
    }
    if (!empty($createdUsers)) {
        $in = implode(',', array_map('intval', $createdUsers));
        $db->exec("DELETE FROM model_has_roles WHERE model_id IN ($in) AND model_type = 'App\\\\Models\\\\User'");
        $db->exec("DELETE FROM users WHERE id IN ($in)");
    }
    if ($createdDesigId) $db->exec("DELETE FROM designations WHERE id = " . (int)$createdDesigId);
    if ($createdDeptId) $db->exec("DELETE FROM departments WHERE id = " . (int)$createdDeptId);
}

echo "\nSUMMARY: Passed=$passed, Failed=$failed\n";
exit($failed > 0 ? 1 : 0);
