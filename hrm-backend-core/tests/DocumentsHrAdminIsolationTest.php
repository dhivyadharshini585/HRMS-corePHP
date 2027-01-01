<?php
declare(strict_types=1);

/**
 * DocumentsHrAdminIsolationTest.php
 *
 * Stage 10A: Documents - HR Admin Hierarchy Isolation & IDOR Test Suite.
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
        $extra = $debugRes !== null ? ' | status=' . ($debugRes['status'] ?? '?') . ' body=' . substr(json_encode($debugRes['body'] ?? null), 0, 260) : '';
        echo "FAIL [$label]$extra\n";
    }
}

$port = 18113;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_doc_s10a_' . uniqid();
@mkdir($tmpDir, 0777, true);
$routerScript = $tmpDir . DIRECTORY_SEPARATOR . 'router.php';
$sampleFile = $tmpDir . DIRECTORY_SEPARATOR . 'sample.pdf';
file_put_contents($sampleFile, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
$spoofPdf = $tmpDir . DIRECTORY_SEPARATOR . 'spoof.pdf';
file_put_contents($spoofPdf, "<?php echo 'pwn'; ?>\n");
$badTxt = $tmpDir . DIRECTORY_SEPARATOR . 'bad.txt';
file_put_contents($badTxt, "plain text unsupported\n");

$cfg = [
    'host' => $dbHost,
    'port' => $dbPort,
    'db' => $testDbName,
    'user' => $dbUser,
    'pass' => $dbPass,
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

function apiCall(string $method, string $path, int $userId, array $multipart = []): array {
    global $port;
    $token = Auth::generateToken($userId);
    $url = "http://localhost:$port$path";
    $ch = curl_init($url);
    $headers = [
        "Authorization: Bearer $token",
        "Accept: application/json",
    ];
    curl_setopt($ch, CURLOPT_PROXY, '');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    if (!empty($multipart)) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart);
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return [
        'status' => $status,
        'body' => is_array($decoded) ? $decoded : ['raw' => $raw],
    ];
}

$createdUserIds = [];
$createdEmpIds = [];
$createdDocIds = [];
$createdFiles = [];
$createdDeptId = null;
$createdDesigId = null;

try {
    $suffix = (string)time() . '_' . rand(100, 999);
    $roleIds = [];
    foreach (['Super Admin', 'HR Admin', 'HR Executive', 'Manager', 'Employee', 'Finance/Payroll Admin'] as $rName) {
        $stmt = $db->prepare("SELECT id FROM roles WHERE name = ? LIMIT 1");
        $stmt->execute([$rName]);
        $rid = $stmt->fetchColumn();
        if (!$rid) throw new RuntimeException("Missing role '$rName'");
        $roleIds[$rName] = (int)$rid;
    }

    $deptId = (int)$db->query("SELECT id FROM departments LIMIT 1")->fetchColumn();
    if ($deptId <= 0) {
        $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'Stage 10A', NOW(), NOW())")->execute(["S10A Dept $suffix"]);
        $deptId = (int)$db->lastInsertId();
        $createdDeptId = $deptId;
    }
    $desigId = (int)$db->query("SELECT id FROM designations LIMIT 1")->fetchColumn();
    if ($desigId <= 0) {
        $db->prepare("INSERT INTO designations (title, description, created_at, updated_at) VALUES (?, 'Stage 10A', NOW(), NOW())")->execute(["S10A Desig $suffix"]);
        $desigId = (int)$db->lastInsertId();
        $createdDesigId = $desigId;
    }

    $createUserAndEmp = function (string $tag, string $roleName, ?int $managerEmpId = null, bool $withEmployee = true) use ($db, $roleIds, $deptId, $desigId, $suffix, &$createdUserIds, &$createdEmpIds): array {
        $email = "s10d_{$tag}_{$suffix}@test.local";
        $hash = password_hash('Test@123', PASSWORD_BCRYPT);
        $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())")->execute(["S10D $tag", $email, $hash]);
        $uid = (int)$db->lastInsertId();
        $createdUserIds[] = $uid;
        $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)")->execute([$roleIds[$roleName], $uid]);

        $empId = null;
        if ($withEmployee) {
            $empCode = "S10D-{$tag}-" . substr($suffix, -4);
            $db->prepare("INSERT INTO employees (employee_code, first_name, last_name, email, department_id, designation_id, manager_id, employment_status, date_of_joining, user_id, created_at, updated_at) VALUES (?, ?, 'User', ?, ?, ?, ?, 'Active', '2025-01-01', ?, NOW(), NOW())")
                ->execute([$empCode, "S10D_$tag", $email, $deptId, $desigId, $managerEmpId, $uid]);
            $empId = (int)$db->lastInsertId();
            $createdEmpIds[] = $empId;
        }
        return ['user_id' => $uid, 'employee_id' => $empId];
    };

    $superAdmin = $createUserAndEmp('sa', 'Super Admin', null, true);
    $hrAdminA = $createUserAndEmp('hra', 'HR Admin', null, true);
    $hrExecA = $createUserAndEmp('hre', 'HR Executive', $hrAdminA['employee_id'], true);
    $mgrA1 = $createUserAndEmp('ma1', 'Manager', $hrExecA['employee_id'], true);
    $empA2 = $createUserAndEmp('ea2', 'Employee', $mgrA1['employee_id'], true);
    $empA3 = $createUserAndEmp('ea3', 'Employee', $empA2['employee_id'], true);
    $hrAdminB = $createUserAndEmp('hrb', 'HR Admin', null, true);
    $empB1 = $createUserAndEmp('eb1', 'Employee', $hrAdminB['employee_id'], true);
    $finUser = $createUserAndEmp('fin', 'Finance/Payroll Admin', null, true);
    $unlinkedHrAdmin = $createUserAndEmp('uhra', 'HR Admin', null, false);
    $unlinkedHrExec = $createUserAndEmp('uhre', 'HR Executive', null, false);

    $uploadFor = function (int $userId, ?int $empId, string $name, string $cat = 'Identity', ?string $customFile = null, string $mime = 'application/pdf', string $postName = 'sample.pdf') use ($sampleFile, $backendDir, &$createdDocIds, &$createdFiles): array {
        $useFile = $customFile ?? $sampleFile;
        $post = [
            'document_name' => $name,
            'document_category' => $cat,
            'file' => new CURLFile($useFile, $mime, $postName),
        ];
        if ($empId !== null) {
            $post['employee_id'] = (string)$empId;
        }
        $res = apiCall('POST', '/api/documents', $userId, $post);
        if (!empty($res['body']['data']['id'])) {
            $createdDocIds[] = (int)$res['body']['data']['id'];
        }
        if (!empty($res['body']['data']['file_path'])) {
            $createdFiles[] = $backendDir . DIRECTORY_SEPARATOR . $res['body']['data']['file_path'];
        }
        return $res;
    };

    // 1. HR Admin A uploads for own & reportees; blocked on HR Admin B's employee
    $upOwn = $uploadFor($hrAdminA['user_id'], null, "OwnDoc_$suffix");
    assertTrue($upOwn['status'] === 200 && (int)($upOwn['body']['data']['employee_id'] ?? 0) === $hrAdminA['employee_id'], 'HR Admin A upload without employee_id defaults to own employee_id (200)', $upOwn);
    $docOwnId = (int)($upOwn['body']['data']['id'] ?? 0);

    $upA1 = $uploadFor($hrAdminA['user_id'], $mgrA1['employee_id'], "A1Doc_$suffix");
    assertTrue($upA1['status'] === 200, 'HR Admin A uploads for direct reportee (200)', $upA1);
    $docA1Id = (int)($upA1['body']['data']['id'] ?? 0);

    $upA2 = $uploadFor($hrAdminA['user_id'], $empA2['employee_id'], "A2Cert_$suffix", 'Certificate');
    $a2FilePath = !empty($upA2['body']['data']['file_path']) ? ($backendDir . DIRECTORY_SEPARATOR . $upA2['body']['data']['file_path']) : '';
    assertTrue($upA2['status'] === 200 && $a2FilePath !== '' && file_exists($a2FilePath), 'HR Admin A uploads for indirect reportee and file persists on disk (200)', $upA2);
    $docA2Id = (int)($upA2['body']['data']['id'] ?? 0);

    $upB1Fail = $uploadFor($hrAdminA['user_id'], $empB1['employee_id'], "B1Fail_$suffix");
    assertTrue($upB1Fail['status'] === 403, 'HR Admin A blocked from uploading for Emp B1 (403)', $upB1Fail);

    $upUnlinkedFail = $uploadFor($unlinkedHrAdmin['user_id'], null, "UnlinkedFail_$suffix");
    assertTrue($upUnlinkedFail['status'] === 403, 'Unlinked HR Admin upload without employee_id fails closed (403) and does not pick arbitrary employee', $upUnlinkedFail);

    $upB1 = $uploadFor($hrAdminB['user_id'], $empB1['employee_id'], "B1Doc_$suffix");
    assertTrue($upB1['status'] === 200, 'HR Admin B uploads for Emp B1 (200)', $upB1);
    $docB1Id = (int)($upB1['body']['data']['id'] ?? 0);

    // 2. Listing & query-param bypass checks
    $extractDocIds = fn(array $res): array => array_map(fn($r) => (int)$r['id'], $res['body']['data'] ?? []);
    $listA = apiCall('GET', '/api/documents', $hrAdminA['user_id']);
    $idsA = $extractDocIds($listA);
    assertTrue($listA['status'] === 200 && in_array($docOwnId, $idsA, true) && in_array($docA1Id, $idsA, true) && in_array($docA2Id, $idsA, true) && !in_array($docB1Id, $idsA, true), 'HR Admin A lists own + reportees docs only (excludes B1)', $listA);

    // Verify uploader JOIN uses employees.user_id = documents.uploaded_by
    $a2Listed = null;
    foreach (($listA['body']['data'] ?? []) as $row) {
        if ((int)$row['id'] === $docA2Id) { $a2Listed = $row; break; }
    }
    assertTrue(
        $a2Listed !== null && ($a2Listed['uploader']['first_name'] ?? '') === 'S10D_hra',
        'Uploader metadata resolves via employees.user_id = documents.uploaded_by',
        $listA
    );
    assertTrue(apiCall('GET', '/api/documents?employee_id=' . $empB1['employee_id'], $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from ?employee_id=B1 (403)');

    $listUnlinked = apiCall('GET', '/api/documents', $unlinkedHrAdmin['user_id']);
    assertTrue($listUnlinked['status'] === 200 && empty($listUnlinked['body']['data']), 'Unlinked HR Admin gets empty document list');

    // 2b. HR Executive hierarchy scope (self + direct/indirect reportees; no delete)
    $listHre = apiCall('GET', '/api/documents', $hrExecA['user_id']);
    $idsHre = $extractDocIds($listHre);
    assertTrue(
        $listHre['status'] === 200 && in_array($docA1Id, $idsHre, true) && in_array($docA2Id, $idsHre, true) && !in_array($docOwnId, $idsHre, true) && !in_array($docB1Id, $idsHre, true),
        'HR Executive A sees direct & indirect reportees docs only (excludes HR Admin & B1)',
        $listHre
    );
    $upHreA2 = $uploadFor($hrExecA['user_id'], $empA2['employee_id'], "HreA2_$suffix");
    $docHreA2Id = (int)($upHreA2['body']['data']['id'] ?? 0);
    assertTrue($upHreA2['status'] === 200, 'HR Executive A uploads for indirect reportee (200)', $upHreA2);
    assertTrue($uploadFor($hrExecA['user_id'], $empB1['employee_id'], "HreB1Fail_$suffix")['status'] === 403, 'HR Executive A blocked from uploading for B1 (403)');
    $dlHre = apiCall('GET', "/api/documents/$docA2Id/download", $hrExecA['user_id']);
    assertTrue($dlHre['status'] === 200, 'HR Executive A downloads reportee doc (200)', $dlHre);
    assertTrue(apiCall('GET', "/api/documents/$docB1Id/download", $hrExecA['user_id'])['status'] === 403, 'HR Executive A blocked from downloading B1 doc (403)');
    assertTrue(apiCall('DELETE', "/api/documents/$docHreA2Id", $hrExecA['user_id'])['status'] === 403, 'HR Executive A denied DELETE /api/documents/{id} (403)');
    assertTrue(apiCall('GET', '/api/documents', $unlinkedHrExec['user_id'])['status'] === 200 && empty(apiCall('GET', '/api/documents', $unlinkedHrExec['user_id'])['body']['data']), 'Unlinked HR Executive gets empty document list');
    assertTrue($uploadFor($unlinkedHrExec['user_id'], null, "UnlHreFail_$suffix")['status'] === 403, 'Unlinked HR Executive upload fails closed (403)');

    // 3. Employee & Manager & Finance & Super Admin preserved
    $listEmpA2 = apiCall('GET', '/api/documents?category=Certificate', $empA2['user_id']);
    $idsEmpA2 = $extractDocIds($listEmpA2);
    assertTrue($listEmpA2['status'] === 200 && in_array($docA2Id, $idsEmpA2, true) && !in_array($docA1Id, $idsEmpA2, true), 'Employee A2 lists own certificates (200)');

    $upEmpSelf = $uploadFor($empA2['user_id'], null, "EmpSelf_$suffix");
    $docEmpSelfId = (int)($upEmpSelf['body']['data']['id'] ?? 0);
    assertTrue($upEmpSelf['status'] === 200 && (int)($upEmpSelf['body']['data']['employee_id'] ?? 0) === $empA2['employee_id'], 'Employee A2 uploads own document and sees it in list', $upEmpSelf);
    assertTrue($uploadFor($empA2['user_id'], $empB1['employee_id'], "EmpB1Fail_$suffix")['status'] === 403, 'Employee A2 blocked from uploading for another employee (403)');

    $listFin = apiCall('GET', '/api/documents', $finUser['user_id']);
    $idsFin = $extractDocIds($listFin);
    assertTrue($listFin['status'] === 200 && !in_array($docA2Id, $idsFin, true) && !in_array($docB1Id, $idsFin, true), 'Finance/Payroll Admin retains self-only restriction');
    assertTrue(apiCall('GET', "/api/documents/$docA2Id/download", $finUser['user_id'])['status'] === 403, 'Finance/Payroll Admin blocked from downloading another employee doc (403)');
    assertTrue($uploadFor($finUser['user_id'], null, "FinUploadFail_$suffix")['status'] === 403, 'Finance/Payroll Admin denied upload (403)');

    // Manager upload allowed for self, direct reportee, and indirect reportee; blocked outside hierarchy
    $upMgrSelf = $uploadFor($mgrA1['user_id'], null, "MgrSelfUpload_$suffix");
    $docMgrSelfId = (int)($upMgrSelf['body']['data']['id'] ?? 0);
    assertTrue($upMgrSelf['status'] === 200 && (int)($upMgrSelf['body']['data']['employee_id'] ?? 0) === $mgrA1['employee_id'], 'Manager allowed upload for self (200)', $upMgrSelf);

    $upMgrDirect = $uploadFor($mgrA1['user_id'], $empA2['employee_id'], "MgrDirectUpload_$suffix");
    $docMgrDirectId = (int)($upMgrDirect['body']['data']['id'] ?? 0);
    assertTrue($upMgrDirect['status'] === 200 && (int)($upMgrDirect['body']['data']['employee_id'] ?? 0) === $empA2['employee_id'], 'Manager allowed upload for direct reportee (200)', $upMgrDirect);

    $upMgrIndirect = $uploadFor($mgrA1['user_id'], $empA3['employee_id'], "MgrIndirectUpload_$suffix");
    $docMgrIndirectId = (int)($upMgrIndirect['body']['data']['id'] ?? 0);
    assertTrue($upMgrIndirect['status'] === 200 && (int)($upMgrIndirect['body']['data']['employee_id'] ?? 0) === $empA3['employee_id'], 'Manager allowed upload for indirect reportee (200)', $upMgrIndirect);

    assertTrue($uploadFor($mgrA1['user_id'], $empB1['employee_id'], "MgrOutUploadFail_$suffix")['status'] === 403, 'Manager blocked from uploading for unrelated employee (403)');
    assertTrue(apiCall('GET', "/api/documents/$docMgrIndirectId/download", $mgrA1['user_id'])['status'] === 200, 'Manager downloads authorized indirect reportee doc (200)');
    $upSaB1 = $uploadFor($superAdmin['user_id'], $empB1['employee_id'], "SaB1_$suffix");
    $docSaB1Id = (int)($upSaB1['body']['data']['id'] ?? 0);
    assertTrue($upSaB1['status'] === 200 && $docSaB1Id > 0, 'Super Admin allowed org-wide upload (200)', $upSaB1);

    // 3b. Upload validation (unsupported .txt and spoofed .pdf)
    $upBadTxt = $uploadFor($hrAdminA['user_id'], $empA2['employee_id'], "BadTxt_$suffix", 'Identity', $badTxt, 'text/plain', 'bad.txt');
    $upSpoof  = $uploadFor($hrAdminA['user_id'], $empA2['employee_id'], "SpoofPdf_$suffix", 'Identity', $spoofPdf, 'application/pdf', 'spoof.pdf');
    assertTrue($upBadTxt['status'] === 422 && $upSpoof['status'] === 422, 'Unsupported (.txt) and MIME-spoofed (.pdf) uploads rejected with 422');

    $listMgrA1 = apiCall('GET', '/api/documents', $mgrA1['user_id']);
    $idsMgrA1 = $extractDocIds($listMgrA1);
    assertTrue($listMgrA1['status'] === 200 && in_array($docA1Id, $idsMgrA1, true) && in_array($docA2Id, $idsMgrA1, true) && !in_array($docB1Id, $idsMgrA1, true), 'Manager A1 retains team document access');

    $listSA = apiCall('GET', '/api/documents', $superAdmin['user_id']);
    $idsSA = $extractDocIds($listSA);
    assertTrue($listSA['status'] === 200 && in_array($docA1Id, $idsSA, true) && in_array($docB1Id, $idsSA, true), 'Super Admin retains org-wide document access');

    // 4. Download & Delete IDOR checks
    assertTrue(apiCall('GET', "/api/documents/$docA2Id/download", $hrAdminA['user_id'])['status'] === 200, 'HR Admin A downloads reportee doc (200)');
    assertTrue(apiCall('GET', "/api/documents/$docB1Id/download", $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from downloading B1 doc (403)');
    assertTrue(apiCall('GET', "/api/documents/$docA2Id/download", $empA2['user_id'])['status'] === 200, 'Employee A2 downloads own certificate (200)');
    assertTrue(apiCall('GET', "/api/documents/$docA1Id/download", $empA2['user_id'])['status'] === 403, 'Employee A2 blocked from downloading A1 doc by ID (403)');
    assertTrue(apiCall('GET', '/api/documents/99999999/download', $hrAdminA['user_id'])['status'] === 404, 'Nonexistent doc download returns 404');

    assertTrue(apiCall('DELETE', "/api/documents/$docB1Id", $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from deleting B1 doc (403)');
    assertTrue(apiCall('DELETE', "/api/documents/$docA1Id", $empA2['user_id'])['status'] === 403, 'Employee A2 blocked from deleting A1 doc by ID (403)');
    assertTrue(apiCall('DELETE', "/api/documents/$docEmpSelfId", $empA2['user_id'])['status'] === 403, 'Employee A2 blocked from deleting own uploaded doc (403)');
    assertTrue(apiCall('DELETE', "/api/documents/$docA1Id", $mgrA1['user_id'])['status'] === 403, 'Manager A1 blocked from deleting reportee doc without documents.delete (403)');
    assertTrue(apiCall('DELETE', "/api/documents/$docMgrSelfId", $mgrA1['user_id'])['status'] === 403, 'Manager A1 blocked from deleting own uploaded doc without documents.delete (403)');
    assertTrue(apiCall('DELETE', "/api/documents/$docA2Id", $finUser['user_id'])['status'] === 403, 'Finance/Payroll Admin blocked from deleting doc (403)');
    assertTrue(apiCall('DELETE', "/api/documents/$docSaB1Id", $superAdmin['user_id'])['status'] === 204, 'Super Admin allowed org-wide delete (204)');
    assertTrue(apiCall('DELETE', "/api/documents/$docA1Id", $hrAdminA['user_id'])['status'] === 204, 'HR Admin A deletes reportee doc (204)');
    assertTrue(apiCall('GET', "/api/documents/$docA1Id/download", $hrAdminA['user_id'])['status'] === 404, 'Soft-deleted doc cannot be downloaded (404)');
    if (file_exists($a2FilePath)) @unlink($a2FilePath);
    assertTrue(apiCall('GET', "/api/documents/$docA2Id/download", $hrAdminA['user_id'])['status'] === 404, 'Missing file on disk returns 404');
    assertTrue(apiCall('DELETE', "/api/documents/$docOwnId", $hrAdminA['user_id'])['status'] === 204, 'HR Admin A deletes own doc (204)');
} finally {
    proc_terminate($serverProc);
    @proc_close($serverProc);

    foreach ($createdFiles as $f) {
        if (file_exists($f)) @unlink($f);
    }
    if (!empty($createdDocIds)) {
        $in = implode(',', array_map('intval', $createdDocIds));
        $db->exec("DELETE FROM documents WHERE id IN ($in)");
    }
    if (!empty($createdEmpIds)) {
        $in = implode(',', array_map('intval', $createdEmpIds));
        $db->exec("DELETE FROM employees WHERE id IN ($in)");
    }
    if (!empty($createdUserIds)) {
        $in = implode(',', array_map('intval', $createdUserIds));
        $db->exec("DELETE FROM model_has_roles WHERE model_id IN ($in)");
        $db->exec("DELETE FROM users WHERE id IN ($in)");
    }
    if ($createdDesigId !== null) $db->prepare("DELETE FROM designations WHERE id = ?")->execute([$createdDesigId]);
    if ($createdDeptId !== null) $db->prepare("DELETE FROM departments WHERE id = ?")->execute([$createdDeptId]);
    @array_map('unlink', glob($tmpDir . DIRECTORY_SEPARATOR . '*'));
    @rmdir($tmpDir);
}

echo "\nSUMMARY: Passed=$passed, Failed=$failed\n";
exit($failed > 0 ? 1 : 0);
