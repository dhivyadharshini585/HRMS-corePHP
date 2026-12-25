<?php
declare(strict_types=1);

require_once __DIR__ . '/TestConnectionBridge.php';
require_once __DIR__ . '/../core/Router.php';
require_once __DIR__ . '/../routes_attendance_schedule.php';

$envPath = __DIR__ . '/../.env';
$env = file_exists($envPath) ? (@parse_ini_file($envPath) ?: []) : [];
$host = $env['DB_HOST'] ?? '127.0.0.1';
$port = $env['DB_PORT'] ?? '3306';
$user = $env['DB_USERNAME'] ?? 'root';
$pass = $env['DB_PASSWORD'] ?? '';
$testDb = TestConnectionBridge::validateDbName('hrms_backend_test');
$pdo = new PDO("mysql:host={$host};port={$port};dbname={$testDb};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

// Create temporary isolated test database schema in hrms_backend_test if needed
$migrationSql = file_get_contents(__DIR__ . '/../migrations/2026_12_22_create_attendance_schedule_config.sql');

// Ensure base tables exist in hrms_backend_test
$pdo->exec("
    CREATE TABLE IF NOT EXISTS shifts (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(255) NOT NULL,
        start_time TIME NOT NULL,
        end_time TIME NOT NULL,
        grace_period_minutes INT NOT NULL DEFAULT 15,
        overtime_enabled TINYINT(1) NOT NULL DEFAULT 0,
        overtime_threshold_minutes INT NOT NULL DEFAULT 60,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        description TEXT NULL,
        created_at TIMESTAMP NULL DEFAULT NULL,
        updated_at TIMESTAMP NULL DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");
$pdo->exec("
    CREATE TABLE IF NOT EXISTS employees (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NULL,
        employee_code VARCHAR(255) NOT NULL,
        first_name VARCHAR(255) NOT NULL,
        last_name VARCHAR(255) NOT NULL,
        email VARCHAR(255) NOT NULL,
        date_of_joining DATE NOT NULL,
        shift_id BIGINT UNSIGNED NULL,
        work_location VARCHAR(100) NULL,
        work_shift VARCHAR(50) NULL,
        employment_status ENUM('Active','Inactive','On Leave','Terminated','Probation') NOT NULL DEFAULT 'Active',
        deleted_at TIMESTAMP NULL DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");
$pdo->exec("
    CREATE TABLE IF NOT EXISTS attendances (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        employee_id BIGINT UNSIGNED NOT NULL,
        attendance_date DATE NOT NULL,
        check_in TIMESTAMP NULL DEFAULT NULL,
        check_out TIMESTAMP NULL DEFAULT NULL,
        status VARCHAR(255) NOT NULL DEFAULT 'Present'
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");
$pdo->exec("
    CREATE TABLE IF NOT EXISTS leave_requests (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        employee_id BIGINT UNSIGNED NOT NULL,
        leave_type_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
        from_date DATE NOT NULL,
        to_date DATE NOT NULL,
        number_of_days DECIMAL(5,2) NOT NULL DEFAULT 1.00,
        reason TEXT NOT NULL,
        status ENUM('Pending','Manager Approved','Approved','Rejected','Cancelled') NOT NULL DEFAULT 'Pending'
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");
$pdo->exec("
    CREATE TABLE IF NOT EXISTS holidays (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(255) NOT NULL,
        holiday_date DATE NOT NULL,
        holiday_type VARCHAR(255) NOT NULL DEFAULT 'Company',
        is_active TINYINT(1) NOT NULL DEFAULT 1
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");
$pdo->exec("
    CREATE TABLE IF NOT EXISTS employee_shift_rotations (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        employee_id BIGINT UNSIGNED NOT NULL,
        shift_id BIGINT UNSIGNED NOT NULL,
        start_date DATE NOT NULL,
        end_date DATE NOT NULL,
        status ENUM('Scheduled','Active','Completed','Cancelled') NOT NULL DEFAULT 'Scheduled'
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

// Apply migration idempotently on hrms_backend_test
$pdo->exec("CREATE TABLE IF NOT EXISTS company_attendance_settings (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_key VARCHAR(64) NOT NULL UNIQUE DEFAULT 'default',
    weekly_off_days JSON NULL,
    absent_cutoff_time TIME NULL,
    updated_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$colCheck = $pdo->query("SHOW COLUMNS FROM shifts LIKE 'weekly_off_days'")->fetch();
if (!$colCheck) {
    $pdo->exec("ALTER TABLE shifts ADD COLUMN weekly_off_days JSON NULL AFTER grace_period_minutes, ADD COLUMN absent_cutoff_time TIME NULL AFTER weekly_off_days");
}
$pdo->exec("CREATE TABLE IF NOT EXISTS employee_weekly_off_exceptions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id BIGINT UNSIGNED NOT NULL UNIQUE,
    weekly_off_days JSON NOT NULL,
    reason VARCHAR(255) NULL,
    updated_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_emp_weekly_off_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// Clean synthetic test data inside transaction or cleanup block
$pdo->exec("DELETE FROM employee_weekly_off_exceptions");
$pdo->exec("DELETE FROM employee_shift_rotations");
$pdo->exec("DELETE FROM attendances");
$pdo->exec("DELETE FROM leave_requests");
$pdo->exec("DELETE FROM holidays");
$pdo->exec("DELETE FROM company_attendance_settings");
$pdo->exec("DELETE FROM employees WHERE employee_code LIKE 'SCHED-%'");
$pdo->exec("DELETE FROM shifts WHERE name LIKE 'SchedTest %'");

// Seed 2 shifts (initially with NULL overrides for Test 1: missing config)
$pdo->exec("INSERT INTO shifts (name, start_time, end_time, grace_period_minutes, weekly_off_days, absent_cutoff_time, is_active) VALUES
    ('SchedTest Day', '09:00:00', '18:00:00', 15, NULL, NULL, 1),
    ('SchedTest Support', '10:00:00', '19:00:00', 15, NULL, NULL, 1)
");
$shiftIds = $pdo->query("SELECT name, id FROM shifts WHERE name LIKE 'SchedTest %'")->fetchAll(PDO::FETCH_KEY_PAIR);
$dayShiftId = (int)$shiftIds['SchedTest Day'];
$supportShiftId = (int)$shiftIds['SchedTest Support'];

$baseEmployees = (int)$pdo->query("SELECT COUNT(*) FROM employees WHERE deleted_at IS NULL AND date_of_joining <= '2026-12-21' AND employment_status IN ('Active','Probation','On Leave')")->fetchColumn();

// Seed 4 employees
$pdo->prepare("INSERT INTO employees (employee_code, first_name, last_name, email, date_of_joining, shift_id, work_location, employment_status) VALUES
    ('SCHED-001', 'Alice', 'Regular', 'alice@test.local', '2026-01-01', ?, 'HQ', 'Active'),
    ('SCHED-002', 'Bob', 'Support', 'bob@test.local', '2026-01-01', ?, 'HQ', 'Active'),
    ('SCHED-003', 'Carol', 'Remote', 'carol@test.local', '2026-01-01', ?, 'Remote', 'Active'),
    ('SCHED-004', 'Dave', 'Future', 'dave@test.local', '2026-12-30', ?, 'HQ', 'Active')
")->execute([$dayShiftId, $supportShiftId, $dayShiftId, $dayShiftId]);
$empIds = $pdo->query("SELECT employee_code, id FROM employees WHERE employee_code LIKE 'SCHED-%'")->fetchAll(PDO::FETCH_KEY_PAIR);
$alice = (int)$empIds['SCHED-001'];
$bob = (int)$empIds['SCHED-002'];
$carol = (int)$empIds['SCHED-003'];

function assertEq($actual, $expected, string $label): void {
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL [$label]: expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n");
        exit(1);
    }
    echo "PASS [$label]\n";
}

// Test 1: Missing weekly-off config -> does NOT silently assume Sunday or mark absent
$res1 = calculateOrganizationAttendanceSummary($pdo, '2026-12-21', '2026-12-21 15:00:00');
assertEq($res1['schedule_meta']['configured'], false, 'Missing config -> configured=false');
assertEq($res1['stats']['absent'], 0, 'Missing config -> absent=0 (no silent Sunday assumption)');

// Now configure Support shift override ([3] Wednesday off, cutoff 13:00:00) and Company Default: Sunday [0], Cutoff 12:00:00
$pdo->prepare("UPDATE shifts SET weekly_off_days = '[3]', absent_cutoff_time = '13:00:00' WHERE id = ?")->execute([$supportShiftId]);
$pdo->exec("INSERT INTO company_attendance_settings (company_key, weekly_off_days, absent_cutoff_time) VALUES ('default', '[0]', '12:00:00')");

// Test 2: Company Sunday off (2026-12-20 is Sunday) -> Day shift & base employees off, Support shift (Bob, Wed off) expected, after 13:00 Bob absent
$res2 = calculateOrganizationAttendanceSummary($pdo, '2026-12-20', '2026-12-20 14:00:00');
assertEq($res2['stats']['absent'], 1, 'Sunday: Day shift off, Support shift (Wed off) absent after 13:00');

// Test 3: Company Saturday & Sunday off ([0, 6]) on Saturday 2026-12-19 at 12:30 -> Day shift off, Bob expected (cutoff 13:00 not reached yet) -> absent=0
$pdo->exec("UPDATE company_attendance_settings SET weekly_off_days = '[0,6]' WHERE company_key = 'default'");
$res3 = calculateOrganizationAttendanceSummary($pdo, '2026-12-19', '2026-12-19 12:30:00');
assertEq($res3['stats']['absent'], 0, 'Saturday off for Day shift + before Support 13:00 cutoff -> absent=0');

// Test 4: Before cutoff vs After cutoff on Monday 2026-12-21
$res4a = calculateOrganizationAttendanceSummary($pdo, '2026-12-21', '2026-12-21 11:30:00');
assertEq($res4a['stats']['absent'], 0, 'Monday 11:30 before 12:00 cutoff -> absent=0');
$res4b = calculateOrganizationAttendanceSummary($pdo, '2026-12-21', '2026-12-21 12:30:00');
assertEq($res4b['stats']['absent'], $baseEmployees + 2, 'Monday 12:30 after 12:00 cutoff (Alice+Carol+base absent, Bob cutoff 13:00 not reached, Dave future join) -> absent=base+2');

// Test 5: Individual employee weekly-off exception for Alice on Monday [1]
$pdo->prepare("INSERT INTO employee_weekly_off_exceptions (employee_id, weekly_off_days, reason) VALUES (?, '[1]', 'Monday off')")->execute([$alice]);
$res5 = calculateOrganizationAttendanceSummary($pdo, '2026-12-21', '2026-12-21 12:30:00');
assertEq($res5['stats']['absent'], $baseEmployees + 1, 'Alice individual Monday exception -> only Carol+base absent');

// Test 6: Approved leave for Carol on 2026-12-21
$pdo->prepare("INSERT INTO leave_requests (employee_id, leave_type_id, from_date, to_date, number_of_days, reason, status) VALUES (?, 1, '2026-12-21', '2026-12-21', 1, 'AL', 'Approved')")->execute([$carol]);
$res6 = calculateOrganizationAttendanceSummary($pdo, '2026-12-21', '2026-12-21 14:00:00');
assertEq($res6['stats']['leave'], 1, 'Carol approved leave -> leave=1');
assertEq($res6['stats']['absent'], $baseEmployees + 1, 'At 14:00 (after Bob 13:00 cutoff), Alice=exception, Carol=leave, Bob+base=absent');

// Test 7: Bob punches in (even after cutoff) + Carol remote / overnight attendance
$pdo->prepare("INSERT INTO attendances (employee_id, attendance_date, check_in, check_out, status) VALUES (?, '2026-12-21', '2026-12-21 13:15:00', NULL, 'Present')")->execute([$bob]);
$res7 = calculateOrganizationAttendanceSummary($pdo, '2026-12-21', '2026-12-21 14:00:00');
assertEq($res7['stats']['present'], 1, 'Bob punched in after cutoff -> present=1');
assertEq($res7['stats']['absent'], $baseEmployees, 'Bob punched in -> absent=base');

// Test 8: Remote + Overnight attendance (Carol checks in 2026-12-20 22:00, checks out 2026-12-21 06:00)
$pdo->prepare("INSERT INTO attendances (employee_id, attendance_date, check_in, check_out, status) VALUES (?, '2026-12-20', '2026-12-20 22:00:00', '2026-12-21 06:00:00', 'Present')")->execute([$carol]);
$res8 = calculateOrganizationAttendanceSummary($pdo, '2026-12-21', '2026-12-21 14:00:00');
assertEq($res8['stats']['present'], 2, 'Overnight checkout today counts Carol as present=2');
assertEq($res8['stats']['remote'], 1, 'Carol Remote location counts remote=1');

// Test 9: Rotating shift overrides assigned shift (Alice rotated to Support shift [3] Wed, so Monday exception removed -> Alice now works Monday!)
$pdo->exec("DELETE FROM employee_weekly_off_exceptions");
$pdo->prepare("INSERT INTO employee_shift_rotations (employee_id, shift_id, start_date, end_date, status) VALUES (?, ?, '2026-12-21', '2026-12-27', 'Active')")->execute([$alice, $supportShiftId]);
$res9a = calculateOrganizationAttendanceSummary($pdo, '2026-12-21', '2026-12-21 12:30:00');
assertEq($res9a['stats']['absent'], $baseEmployees, 'Alice rotated to Support shift (cutoff 13:00) at 12:30 -> Alice not absent yet');
$res9b = calculateOrganizationAttendanceSummary($pdo, '2026-12-21', '2026-12-21 13:30:00');
assertEq($res9b['stats']['absent'], $baseEmployees + 1, 'Alice rotated to Support shift at 13:30 -> Alice+base absent');

// Test 10: Company Holiday exclusion (2026-12-25)
$pdo->exec("INSERT INTO holidays (name, holiday_date, holiday_type, is_active) VALUES ('Christmas', '2026-12-25', 'Public', 1)");
$res10 = calculateOrganizationAttendanceSummary($pdo, '2026-12-25', '2026-12-25 15:00:00');
assertEq($res10['schedule_meta']['is_holiday'], true, 'Holiday detected');
assertEq($res10['stats']['absent'], 0, 'Company holiday -> absent=0');

// Test 11: Employee with employment_status='On Leave' (without leave_requests row) excluded from absent eligibility; 'Probation' included
$pdo->exec("DELETE FROM holidays");
$pdo->exec("DELETE FROM employee_shift_rotations");
$pdo->exec("DELETE FROM attendances");
$pdo->exec("DELETE FROM leave_requests");
$pdo->prepare("UPDATE employees SET employment_status = 'On Leave' WHERE id = ?")->execute([$alice]);
$pdo->prepare("UPDATE employees SET employment_status = 'Probation', shift_id = ? WHERE id = ?")->execute([$dayShiftId, $bob]);
$res11 = calculateOrganizationAttendanceSummary($pdo, '2026-12-21', '2026-12-21 12:30:00');
assertEq($res11['stats']['absent'], $baseEmployees + 2, 'On Leave status excluded from absent; Probation (Bob) + Active (Carol) + base counted');

// Cleanup synthetic test records
$pdo->exec("DELETE FROM employee_weekly_off_exceptions");
$pdo->exec("DELETE FROM employee_shift_rotations");
$pdo->exec("DELETE FROM attendances");
$pdo->exec("DELETE FROM leave_requests");
$pdo->exec("DELETE FROM holidays");
$pdo->exec("DELETE FROM company_attendance_settings");
$pdo->exec("DELETE FROM employees WHERE employee_code LIKE 'SCHED-%'");
$pdo->exec("DELETE FROM shifts WHERE name LIKE 'SchedTest %'");

echo "ALL_SCHEDULE_TESTS_PASSED\n";
