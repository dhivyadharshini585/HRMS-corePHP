<?php
require_once __DIR__ . '/core/Router.php';
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Auth.php';
require_once __DIR__ . '/core/SimpleXlsx.php';
require_once __DIR__ . '/core/MailService.php';

/**
 * Enforces that the authenticated caller is Super Admin, HR Admin, or HR Executive.
 */
function requireBulkEmployeeAccess(): array {
    $caller = Auth::user();
    $roles = $caller['roles'] ?? [];
    if (
        !in_array('Super Admin', $roles, true) &&
        !in_array('HR Admin', $roles, true) &&
        !in_array('HR Executive', $roles, true)
    ) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: Only Super Admin, HR Admin, and HR Executive can access Bulk Employee Import.']);
        exit();
    }
    return $caller;
}

/**
 * Enforces that the authenticated caller is Super Admin or HR Admin (for login/credential operations).
 */
function requireBulkEmployeeAdmin(): array {
    $caller = Auth::user();
    $roles = $caller['roles'] ?? [];
    if (!in_array('Super Admin', $roles, true) && !in_array('HR Admin', $roles, true)) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: Only Super Admin and HR Admin can manage or retry login credential emails.']);
        exit();
    }
    return $caller;
}

/**
 * Generates a secure random initial password (>= 8 chars) for bulk-imported login accounts.
 */
function generateBulkInitialPassword(int $length = 12): string {
    $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    $lower = 'abcdefghijkmnopqrstuvwxyz';
    $digits = '23456789';
    $symbols = '@#$%!';
    $all = $upper . $lower . $digits . $symbols;

    $chars = [
        $upper[random_int(0, strlen($upper) - 1)],
        $lower[random_int(0, strlen($lower) - 1)],
        $digits[random_int(0, strlen($digits) - 1)],
        $symbols[random_int(0, strlen($symbols) - 1)],
    ];
    for ($i = 4; $i < $length; $i++) {
        $chars[] = $all[random_int(0, strlen($all) - 1)];
    }
    shuffle($chars);
    return implode('', $chars);
}

/**
 * Canonical 39-column template definition (26 preserved Employee_Master columns + 13 manual form columns).
 */
function getBulkEmployeeTemplateColumns(): array {
    if ($hrScope !== null && (int)($hrScope['caller_emp_id'] ?? 0) > 0) {
        $batchMgrIndex = [];
        foreach ($results as $resRow) {
            $eCode = strtolower((string)($resRow['normalized']['employee_code'] ?? ''));
            if ($eCode !== '' && !isset($batchMgrIndex[$eCode])) {
                $batchMgrIndex[$eCode] = [
                    'manager_id' => $resRow['normalized']['manager_id'],
                    'manager_code' => strtolower((string)($resRow['normalized']['manager_code'] ?? '')),
                    'valid' => $resRow['valid'],
                ];
            }
        }

        foreach ($results as &$resRow) {
            if ($resRow['normalized']['manager_id'] === null && $resRow['normalized']['manager_code'] !== '') {
                $currCode = strtolower((string)$resRow['normalized']['manager_code']);
                $visited = [strtolower((string)$resRow['normalized']['employee_code']) => true];
                $chainError = null;
                $steps = 0;

                while ($currCode !== '' && $steps < 50) {
                    if (isset($visited[$currCode])) {
                        $chainError = 'Circular reporting relationship detected in bulk import rows.';
                        break;
                    }
                    $visited[$currCode] = true;
                    $steps++;

                    if (!isset($batchMgrIndex[$currCode])) {
                        $chainError = "Manager ID '{$currCode}' does not resolve to an authorized hierarchy manager.";
                        break;
                    }

                    $node = $batchMgrIndex[$currCode];
                    if (!$node['valid']) {
                        $chainError = "Same-batch Reporting Manager '{$currCode}' failed validation or is outside your reporting hierarchy.";
                        break;
                    }

                    if ($node['manager_id'] !== null) {
                        if (!in_array((int)$node['manager_id'], $hrAllowedMgrIds, true)) {
                            $chainError = "Same-batch Reporting Manager chain terminates outside your reporting hierarchy.";
                        }
                        break;
                    }

                    $currCode = $node['manager_code'];
                    if ($currCode === '') {
                        $chainError = 'Same-batch Reporting Manager chain does not terminate within your reporting hierarchy.';
                        break;
                    }
                }

                if ($chainError !== null) {
                    $resRow['errors'][] = $chainError;
                    if ($resRow['valid']) {
                        $resRow['valid'] = false;
                        $validCount--;
                        $invalidCount++;
                    }
                }
            }
        }
        unset($resRow);
    }

    return [
        // Preserved 26 Employee_Master columns (do not rename or delete)
        'Employee ID',
        'First Name',
        'Last Name',
        'Full Name',
        'Gender',
        'Date of Birth',
        'Mobile Test ID',
        'Work Email',
        'Date of Joining',
        'Employment Status',
        'Business Unit',
        'Location',
        'Department',
        'Designation',
        'Grade',
        'Reporting Manager (Manager ID)',
        'Employment Type',
        'UAN',
        'PF Member',
        'PF Contribution Basis',
        'ESI Member',
        'Gratuity Eligible',
        'PAN',
        'Masked Aadhaar',
        'Masked Bank Account',
        'IFSC Code',
        // Missing fields required by manual Create Employee form / backend
        'Phone Number',
        'Job Level',
        'Work Shift',
        'Street Address',
        'City',
        'State / Province',
        'Country',
        'Postal Code',
        'Emergency Contact Name',
        'Emergency Contact Relationship',
        'Emergency Contact Phone',
        'System Role',
        'Create User Login Account',
    ];
}

/**
 * Fetches live reference data from DB for template dropdowns and row validation.
 */
function getBulkImportReferenceData(PDO $db, bool $isSuperAdmin): array {
    $departments = $db->query("SELECT id, name FROM departments ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
    $designations = $db->query("SELECT id, title FROM designations ORDER BY title ASC")->fetchAll(PDO::FETCH_ASSOC);
    $shifts = $db->query("SELECT id, name FROM shifts WHERE is_active = 1 ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
    $roles = $db->query("SELECT id, name FROM roles ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

    $deptMap = [];
    foreach ($departments as $d) {
        $deptMap[strtolower(trim($d['name']))] = $d;
    }
    $desigMap = [];
    foreach ($designations as $d) {
        $desigMap[strtolower(trim($d['title']))] = $d;
    }
    $shiftMap = [];
    foreach ($shifts as $s) {
        $shiftMap[strtolower(trim($s['name']))] = $s;
    }
    $roleMap = [];
    $allowedRoleNames = [];
    foreach ($roles as $r) {
        $roleMap[strtolower(trim($r['name']))] = $r;
        if ($r['name'] !== 'Super Admin' || $isSuperAdmin) {
            $allowedRoleNames[] = $r['name'];
        }
    }

    $existingEmployees = $db->query("SELECT id, employee_code, email FROM employees WHERE deleted_at IS NULL")->fetchAll(PDO::FETCH_ASSOC);
    $empByCode = [];
    $empByEmail = [];
    foreach ($existingEmployees as $e) {
        if (!empty($e['employee_code'])) {
            $empByCode[strtolower(trim($e['employee_code']))] = $e;
        }
        if (!empty($e['email'])) {
            $empByEmail[strtolower(trim($e['email']))] = $e;
        }
    }

    $userEmails = $db->query("SELECT id, email FROM users")->fetchAll(PDO::FETCH_ASSOC);
    $userEmailMap = [];
    foreach ($userEmails as $u) {
        if (!empty($u['email'])) {
            $userEmailMap[strtolower(trim($u['email']))] = (int)$u['id'];
        }
    }

    return [
        'departments' => $departments,
        'designations' => $designations,
        'shifts' => $shifts,
        'roles' => $roles,
        'allowed_role_names' => $allowedRoleNames,
        'dept_map' => $deptMap,
        'desig_map' => $desigMap,
        'shift_map' => $shiftMap,
        'role_map' => $roleMap,
        'emp_by_code' => $empByCode,
        'emp_by_email' => $empByEmail,
        'user_email_map' => $userEmailMap,
        'genders' => ['Male', 'Female', 'Other'],
        'job_levels' => ['Junior', 'Mid-Level', 'Senior', 'Lead', 'Executive'],
        'employment_types' => ['Full-time', 'Part-time', 'Contract', 'Intern'],
        'employment_statuses' => ['Active', 'Inactive', 'On Leave', 'Terminated', 'Probation'],
        'yes_no' => ['Yes', 'No'],
    ];
}

/**
 * Parses common date formats (YYYY-MM-DD, DD-MMM-YYYY, DD/MM/YYYY, Excel serial) to Y-m-d.
 */
function parseBulkImportDate(?string $raw): ?string {
    $raw = trim((string)$raw);
    if ($raw === '') {
        return null;
    }
    if (is_numeric($raw)) {
        return SimpleXlsx::excelSerialToDate((float)$raw);
    }
    $formats = ['Y-m-d', 'd-M-Y', 'd-m-Y', 'd/m/Y', 'm/d/Y', 'Y/m/d', 'd M Y'];
    foreach ($formats as $fmt) {
        $dt = DateTimeImmutable::createFromFormat('!' . $fmt, $raw);
        if ($dt !== false) {
            $errors = DateTimeImmutable::getLastErrors();
            if (($errors['warning_count'] ?? 0) === 0 && ($errors['error_count'] ?? 0) === 0) {
                return $dt->format('Y-m-d');
            }
        }
    }
    return null;
}

/**
 * Normalizes boolean-like Yes/No cells. Returns true, false, or null if invalid.
 */
function parseBulkYesNo(?string $raw, bool $default = false): ?bool {
    $val = strtolower(trim((string)$raw));
    if ($val === '') {
        return $default;
    }
    if (in_array($val, ['yes', 'y', 'true', '1'], true)) {
        return true;
    }
    if (in_array($val, ['no', 'n', 'false', '0'], true)) {
        return false;
    }
    return null;
}

/**
 * Case-insensitive exact match helper against a list of allowed values.
 */
function matchAllowedValue(string $input, array $allowed): ?string {
    $needle = strtolower(trim($input));
    foreach ($allowed as $opt) {
        if (strtolower($opt) === $needle) {
            return $opt;
        }
    }
    return null;
}

/**
 * Validates and normalizes all parsed rows against DB reference data and in-file duplicates.
 */
function validateBulkEmployeeRows(array $rawRowsWithNumbers, array $refData, bool $isSuperAdmin, bool $canCreateLogins = true, ?array $hrScope = null): array {
    $seenCodes = [];
    $seenEmails = [];
    $batchCodes = [];
    $hrAllowedMgrIds = null;
    if ($hrScope !== null) {
        $callerEmpId = (int)($hrScope['caller_emp_id'] ?? 0);
        $hrAllowedMgrIds = $callerEmpId > 0
            ? array_values(array_unique(array_merge([$callerEmpId], array_map('intval', $hrScope['team_ids'] ?? []))))
            : [];
    }

    // First pass: collect all non-empty Employee IDs in the uploaded sheet for Manager ID cross-row validation
    foreach ($rawRowsWithNumbers as $entry) {
        $code = trim((string)($entry['assoc']['Employee ID'] ?? ''));
        if ($code !== '') {
            $lower = strtolower($code);
            $batchCodes[$lower] = ($batchCodes[$lower] ?? 0) + 1;
        }
    }

    $results = [];
    $validCount = 0;
    $invalidCount = 0;

    foreach ($rawRowsWithNumbers as $entry) {
        $excelRow = (int)$entry['excel_row'];
        $r = $entry['assoc'];
        $errors = [];

        $employeeCode = trim((string)($r['Employee ID'] ?? ''));
        $firstName = trim((string)($r['First Name'] ?? ''));
        $lastName = trim((string)($r['Last Name'] ?? ''));
        $fullName = trim((string)($r['Full Name'] ?? ''));
        $genderRaw = trim((string)($r['Gender'] ?? ''));
        $dobRaw = trim((string)($r['Date of Birth'] ?? ''));
        $email = trim((string)($r['Work Email'] ?? ''));
        $dojRaw = trim((string)($r['Date of Joining'] ?? ''));
        $empStatusRaw = trim((string)($r['Employment Status'] ?? ''));
        $location = trim((string)($r['Location'] ?? ''));
        $deptRaw = trim((string)($r['Department'] ?? ''));
        $desigRaw = trim((string)($r['Designation'] ?? ''));
        $managerCodeRaw = trim((string)($r['Reporting Manager (Manager ID)'] ?? $r['Manager ID'] ?? ''));
        $empTypeRaw = trim((string)($r['Employment Type'] ?? ''));

        $phone = trim((string)($r['Phone Number'] ?? ''));
        $mobileTestId = trim((string)($r['Mobile Test ID'] ?? ''));
        $businessUnit = trim((string)($r['Business Unit'] ?? ''));
        $grade = trim((string)($r['Grade'] ?? ''));
        $demoUan = trim((string)($r['UAN'] ?? $r['Demo UAN'] ?? ''));
        $pfMemberRaw = trim((string)($r['PF Member'] ?? ''));
        $pfContributionBasisRaw = trim((string)($r['PF Contribution Basis'] ?? ''));
        $esiMemberRaw = trim((string)($r['ESI Member'] ?? ''));
        $gratuityEligibleRaw = trim((string)($r['Gratuity Eligible'] ?? ''));
        $demoPan = trim((string)($r['PAN'] ?? $r['Demo PAN'] ?? ''));
        $maskedAadhaar = trim((string)($r['Masked Aadhaar'] ?? ''));
        $maskedBankAccount = trim((string)($r['Masked Bank Account'] ?? ''));
        $demoIfsc = trim((string)($r['IFSC Code'] ?? $r['Demo IFSC'] ?? ''));
        $jobLevelRaw = trim((string)($r['Job Level'] ?? ''));
        $workShiftRaw = trim((string)($r['Work Shift'] ?? ''));
        $address = trim((string)($r['Street Address'] ?? ''));
        $city = trim((string)($r['City'] ?? ''));
        $state = trim((string)($r['State / Province'] ?? ''));
        $country = trim((string)($r['Country'] ?? ''));
        $postalCode = trim((string)($r['Postal Code'] ?? ''));
        $ecName = trim((string)($r['Emergency Contact Name'] ?? ''));
        $ecRel = trim((string)($r['Emergency Contact Relationship'] ?? ''));
        $ecPhone = trim((string)($r['Emergency Contact Phone'] ?? ''));
        $systemRoleRaw = trim((string)($r['System Role'] ?? ''));
        $createLoginRaw = trim((string)($r['Create User Login Account'] ?? ''));

        // Required fields
        if ($employeeCode === '') {
            $errors[] = 'Employee ID is required.';
        } elseif (strlen($employeeCode) > 255) {
            $errors[] = 'Employee ID exceeds 255 characters.';
        } else {
            $codeKey = strtolower($employeeCode);
            if (isset($seenCodes[$codeKey])) {
                $errors[] = "Duplicate Employee ID '{$employeeCode}' in Excel sheet (first seen at row {$seenCodes[$codeKey]}).";
            } else {
                $seenCodes[$codeKey] = $excelRow;
            }
            if (isset($refData['emp_by_code'][$codeKey])) {
                $errors[] = "Employee ID '{$employeeCode}' already exists in HRMS.";
            }
        }

        if ($firstName === '') {
            $errors[] = 'First Name is required.';
        }
        if ($lastName === '') {
            $errors[] = 'Last Name is required.';
        }
        if ($fullName !== '' && $firstName !== '' && $lastName !== '') {
            $expectedFull = preg_replace('/\s+/', ' ', strtolower($firstName . ' ' . $lastName));
            $actualFull = preg_replace('/\s+/', ' ', strtolower($fullName));
            if ($expectedFull !== $actualFull) {
                $errors[] = "Full Name '{$fullName}' does not match First Name + Last Name ('{$firstName} {$lastName}').";
            }
        }

        if ($email === '') {
            $errors[] = 'Work Email is required.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = "Invalid Work Email format: '{$email}'.";
        } else {
            $emailKey = strtolower($email);
            if (isset($seenEmails[$emailKey])) {
                $errors[] = "Duplicate Work Email '{$email}' in Excel sheet (first seen at row {$seenEmails[$emailKey]}).";
            } else {
                $seenEmails[$emailKey] = $excelRow;
            }
            if (isset($refData['emp_by_email'][$emailKey])) {
                $errors[] = "Work Email '{$email}' already exists in employee records.";
            }
        }

        // Date of Joining (required in DB)
        $doj = null;
        if ($dojRaw === '') {
            $errors[] = 'Date of Joining is required.';
        } else {
            $doj = parseBulkImportDate($dojRaw);
            if ($doj === null) {
                $errors[] = "Invalid Date of Joining '{$dojRaw}'. Expected YYYY-MM-DD or DD-MMM-YYYY.";
            }
        }

        // Date of Birth (optional)
        $dob = null;
        if ($dobRaw !== '') {
            $dob = parseBulkImportDate($dobRaw);
            if ($dob === null) {
                $errors[] = "Invalid Date of Birth '{$dobRaw}'. Expected YYYY-MM-DD or DD-MMM-YYYY.";
            } elseif ($dob >= date('Y-m-d')) {
                $errors[] = 'Date of Birth must be in the past.';
            }
        }

        // Gender (optional, DB enum Male/Female/Other)
        $gender = null;
        if ($genderRaw !== '') {
            $gender = matchAllowedValue($genderRaw, $refData['genders']);
            if ($gender === null) {
                $errors[] = "Invalid Gender '{$genderRaw}'. Allowed values: " . implode(', ', $refData['genders']) . '.';
            }
        }

        // Department (optional, DB FK)
        $departmentId = null;
        $departmentName = null;
        if ($deptRaw !== '') {
            $deptRow = $refData['dept_map'][strtolower($deptRaw)] ?? null;
            if (!$deptRow) {
                $errors[] = "Department '{$deptRaw}' does not exist in HRMS.";
            } else {
                $departmentId = (int)$deptRow['id'];
                $departmentName = $deptRow['name'];
            }
        }

        // Designation (optional, DB FK)
        $designationId = null;
        $designationTitle = null;
        if ($desigRaw !== '') {
            $desigRow = $refData['desig_map'][strtolower($desigRaw)] ?? null;
            if (!$desigRow) {
                $errors[] = "Designation '{$desigRaw}' does not exist in HRMS.";
            } else {
                $designationId = (int)$desigRow['id'];
                $designationTitle = $desigRow['title'];
            }
        }

        // Job Level
        $jobLevel = 'Mid-Level';
        if ($jobLevelRaw !== '') {
            $matchedJL = matchAllowedValue($jobLevelRaw, $refData['job_levels']);
            if ($matchedJL === null) {
                $errors[] = "Invalid Job Level '{$jobLevelRaw}'. Allowed values: " . implode(', ', $refData['job_levels']) . '.';
            } else {
                $jobLevel = $matchedJL;
            }
        }

        // Employment Type
        $employmentType = 'Full-time';
        if ($empTypeRaw !== '') {
            $matchedET = matchAllowedValue($empTypeRaw, $refData['employment_types']);
            if ($matchedET === null) {
                $errors[] = "Invalid Employment Type '{$empTypeRaw}'. Allowed values: " . implode(', ', $refData['employment_types']) . '.';
            } else {
                $employmentType = $matchedET;
            }
        }

        // Employment Status
        $employmentStatus = 'Active';
        if ($empStatusRaw !== '') {
            $matchedES = matchAllowedValue($empStatusRaw, $refData['employment_statuses']);
            if ($matchedES === null) {
                $errors[] = "Invalid Employment Status '{$empStatusRaw}'. Allowed values: " . implode(', ', $refData['employment_statuses']) . '.';
            } else {
                $employmentStatus = $matchedES;
            }
        }

        // Work Shift
        $shiftId = null;
        $workShift = 'Day Shift (9 AM - 5 PM)';
        if ($workShiftRaw !== '') {
            $shiftRow = $refData['shift_map'][strtolower($workShiftRaw)] ?? null;
            if ($shiftRow) {
                $shiftId = (int)$shiftRow['id'];
                $workShift = $shiftRow['name'];
            } elseif (strcasecmp($workShiftRaw, 'Day Shift (9 AM - 5 PM)') === 0) {
                $workShift = 'Day Shift (9 AM - 5 PM)';
            } else {
                $availableShifts = array_map(fn($s) => $s['name'], $refData['shifts']);
                $errors[] = "Invalid Work Shift '{$workShiftRaw}'. Allowed active shifts: " . implode(', ', $availableShifts) . '.';
            }
        }

        // Manager ID (must exist in DB or in this sheet, and not self)
        $managerId = null;
        if ($hrScope !== null && (int)($hrScope['caller_emp_id'] ?? 0) <= 0) {
            $errors[] = "Unauthorized: Your account is not linked to an active employee profile.";
        } elseif ($hrScope !== null && $managerCodeRaw === '') {
            $errors[] = "Reporting Manager (Manager ID) is required for hierarchy-scoped bulk import.";
        } elseif ($managerCodeRaw !== '') {
            if ($employeeCode !== '' && strcasecmp($managerCodeRaw, $employeeCode) === 0) {
                $errors[] = "Manager ID cannot reference the employee's own Employee ID ('{$employeeCode}').";
            } else {
                $mgrKey = strtolower($managerCodeRaw);
                if (isset($refData['emp_by_code'][$mgrKey])) {
                    $managerId = (int)$refData['emp_by_code'][$mgrKey]['id'];
                    if ($hrAllowedMgrIds !== null && !in_array($managerId, $hrAllowedMgrIds, true)) {
                        $errors[] = "Manager ID '{$managerCodeRaw}' is outside your reporting hierarchy.";
                    }
                } elseif (!isset($batchCodes[$mgrKey])) {
                    $errors[] = "Manager ID '{$managerCodeRaw}' does not match any existing employee or row in this file.";
                }
            }
        }

        if ($phone !== '' && strlen($phone) > 20) {
            $errors[] = 'Phone Number exceeds 20 characters.';
        }
        if ($postalCode !== '' && strlen($postalCode) > 20) {
            $errors[] = 'Postal Code exceeds 20 characters.';
        }
        if ($ecPhone !== '' && strlen($ecPhone) > 20) {
            $errors[] = 'Emergency Contact Phone exceeds 20 characters.';
        }

        // Statutory Yes/No fields (optional)
        $pfMember = null;
        if ($pfMemberRaw !== '') {
            $pfBool = parseBulkYesNo($pfMemberRaw, false);
            if ($pfBool === null) {
                $errors[] = "Invalid PF Member value '{$pfMemberRaw}'. Use Yes or No.";
            } else {
                $pfMember = $pfBool ? 'Yes' : 'No';
            }
        }
        $esiMember = null;
        if ($esiMemberRaw !== '') {
            $esiBool = parseBulkYesNo($esiMemberRaw, false);
            if ($esiBool === null) {
                $errors[] = "Invalid ESI Member value '{$esiMemberRaw}'. Use Yes or No.";
            } else {
                $esiMember = $esiBool ? 'Yes' : 'No';
            }
        }
        $gratuityEligible = null;
        if ($gratuityEligibleRaw !== '') {
            $gratBool = parseBulkYesNo($gratuityEligibleRaw, false);
            if ($gratBool === null) {
                $errors[] = "Invalid Gratuity Eligible value '{$gratuityEligibleRaw}'. Use Yes or No.";
            } else {
                $gratuityEligible = $gratBool ? 'Yes' : 'No';
            }
        }
        $pfContributionBasis = null;
        if ($pfContributionBasisRaw !== '') {
            $matchedBasis = matchAllowedValue($pfContributionBasisRaw, ['Capped', 'Actual Basic']);
            if ($matchedBasis === null) {
                $errors[] = "Invalid PF Contribution Basis '{$pfContributionBasisRaw}'. Allowed values: Capped, Actual Basic.";
            } else {
                $pfContributionBasis = $matchedBasis;
            }
        }

        // Login Account & System Role
        $createLogin = parseBulkYesNo($createLoginRaw, false);
        if ($createLogin === null) {
            $errors[] = "Invalid Create User Login Account value '{$createLoginRaw}'. Use Yes or No.";
            $createLogin = false;
        }

        $systemRole = 'Employee';
        if ($createLogin) {
            if (!$canCreateLogins) {
                $errors[] = "Unauthorized: Only Super Admin or HR Admin can create user login accounts. Set 'Create User Login Account' to 'No'.";
            }
            if ($email !== '' && isset($refData['user_email_map'][strtolower($email)])) {
                $errors[] = "A user login account with email '{$email}' already exists.";
            }
            if ($systemRoleRaw !== '') {
                $roleRow = $refData['role_map'][strtolower($systemRoleRaw)] ?? null;
                if (!$roleRow) {
                    $errors[] = "Invalid System Role '{$systemRoleRaw}'.";
                } elseif ($roleRow['name'] === 'Super Admin' && !$isSuperAdmin) {
                    $errors[] = "Unauthorized: Only Super Admin can assign the 'Super Admin' system role.";
                } elseif (!$canCreateLogins && in_array($roleRow['name'], ['Super Admin', 'HR Admin'], true)) {
                    $errors[] = "Unauthorized: HR Executive cannot assign the '{$roleRow['name']}' system role.";
                } else {
                    $systemRole = $roleRow['name'];
                }
            }
        } elseif ($systemRoleRaw !== '') {
            // Still validate role if entered, so typos or unauthorized roles are surfaced cleanly
            $roleRow = $refData['role_map'][strtolower($systemRoleRaw)] ?? null;
            if (!$roleRow) {
                $errors[] = "Invalid System Role '{$systemRoleRaw}'.";
            } elseif ($roleRow['name'] === 'Super Admin' && !$isSuperAdmin) {
                $errors[] = "Unauthorized: Only Super Admin can assign the 'Super Admin' system role.";
            } elseif (!$canCreateLogins && in_array($roleRow['name'], ['Super Admin', 'HR Admin'], true)) {
                $errors[] = "Unauthorized: HR Executive cannot assign the '{$roleRow['name']}' system role.";
            } else {
                $systemRole = $roleRow['name'];
            }
        }

        $isValid = empty($errors);
        if ($isValid) {
            $validCount++;
        } else {
            $invalidCount++;
        }

        $results[] = [
            'excel_row' => $excelRow,
            'valid' => $isValid,
            'errors' => $errors,
            'normalized' => [
                'employee_code' => $employeeCode,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'full_name' => $fullName !== '' ? $fullName : trim($firstName . ' ' . $lastName),
                'email' => $email,
                'phone' => $phone !== '' ? $phone : null,
                'mobile_test_id' => $mobileTestId !== '' ? $mobileTestId : null,
                'gender' => $gender,
                'date_of_birth' => $dob,
                'date_of_joining' => $doj,
                'department_id' => $departmentId,
                'department_name' => $departmentName ?? $deptRaw,
                'designation_id' => $designationId,
                'designation_title' => $designationTitle ?? $desigRaw,
                'shift_id' => $shiftId,
                'job_level' => $jobLevel,
                'grade' => $grade !== '' ? $grade : null,
                'manager_id' => $managerId,
                'manager_code' => $managerCodeRaw,
                'employment_type' => $employmentType,
                'employment_status' => $employmentStatus,
                'work_location' => $location !== '' ? $location : 'Headquarters',
                'business_unit' => $businessUnit !== '' ? $businessUnit : null,
                'work_shift' => $workShift,
                'address' => $address !== '' ? $address : null,
                'city' => $city !== '' ? $city : null,
                'state' => $state !== '' ? $state : null,
                'country' => $country !== '' ? $country : null,
                'postal_code' => $postalCode !== '' ? $postalCode : null,
                'emergency_contact_name' => $ecName !== '' ? $ecName : null,
                'emergency_contact_relationship' => $ecRel !== '' ? $ecRel : null,
                'emergency_contact_phone' => $ecPhone !== '' ? $ecPhone : null,
                'demo_uan' => $demoUan !== '' ? $demoUan : null,
                'pf_member' => $pfMember,
                'pf_contribution_basis' => $pfContributionBasis,
                'esi_member' => $esiMember,
                'gratuity_eligible' => $gratuityEligible,
                'demo_pan' => $demoPan !== '' ? $demoPan : null,
                'masked_aadhaar' => $maskedAadhaar !== '' ? $maskedAadhaar : null,
                'masked_bank_account' => $maskedBankAccount !== '' ? $maskedBankAccount : null,
                'demo_ifsc' => $demoIfsc !== '' ? $demoIfsc : null,
                'create_user_login_account' => $createLogin,
                'system_role' => $systemRole,
            ],
            'raw' => $r,
        ];
    }

    if ($hrScope !== null && (int)($hrScope['caller_emp_id'] ?? 0) > 0) {
        $batchMgrIndex = [];
        foreach ($results as $resRow) {
            $eCode = strtolower((string)($resRow['normalized']['employee_code'] ?? ''));
            if ($eCode !== '' && !isset($batchMgrIndex[$eCode])) {
                $batchMgrIndex[$eCode] = [
                    'manager_id' => $resRow['normalized']['manager_id'],
                    'manager_code' => strtolower((string)($resRow['normalized']['manager_code'] ?? '')),
                    'valid' => $resRow['valid'],
                ];
            }
        }

        foreach ($results as &$resRow) {
            if ($resRow['normalized']['manager_id'] === null && $resRow['normalized']['manager_code'] !== '') {
                $currCode = strtolower((string)$resRow['normalized']['manager_code']);
                $visited = [strtolower((string)$resRow['normalized']['employee_code']) => true];
                $chainError = null;
                $steps = 0;

                while ($currCode !== '' && $steps < 50) {
                    if (isset($visited[$currCode])) {
                        $chainError = 'Circular reporting relationship detected in bulk import rows.';
                        break;
                    }
                    $visited[$currCode] = true;
                    $steps++;

                    if (!isset($batchMgrIndex[$currCode])) {
                        $chainError = "Manager ID '{$currCode}' does not resolve to an authorized hierarchy manager.";
                        break;
                    }

                    $node = $batchMgrIndex[$currCode];
                    if (!$node['valid']) {
                        $chainError = "Same-batch Reporting Manager '{$currCode}' failed validation or is outside your reporting hierarchy.";
                        break;
                    }

                    if ($node['manager_id'] !== null) {
                        if (!in_array((int)$node['manager_id'], $hrAllowedMgrIds, true)) {
                            $chainError = "Same-batch Reporting Manager chain terminates outside your reporting hierarchy.";
                        }
                        break;
                    }

                    $currCode = $node['manager_code'];
                    if ($currCode === '') {
                        $chainError = 'Same-batch Reporting Manager chain does not terminate within your reporting hierarchy.';
                        break;
                    }
                }

                if ($chainError !== null) {
                    $resRow['errors'][] = $chainError;
                    if ($resRow['valid']) {
                        $resRow['valid'] = false;
                        $validCount--;
                        $invalidCount++;
                    }
                }
            }
        }
        unset($resRow);
    }

    return [
        'total_rows' => count($results),
        'valid_count' => $validCount,
        'invalid_count' => $invalidCount,
        'rows' => $results,
    ];
}

/**
 * Parses uploaded .xlsx file, finds header row, and maps rows to canonical column names.
 */
function parseUploadedBulkExcel(array $file): array {
    if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
        $errCode = $file['error'] ?? -1;
        throw new Exception("File upload failed (error code {$errCode}).", 400);
    }

    $maxBytes = 10 * 1024 * 1024; // 10 MB
    if (($file['size'] ?? 0) <= 0) {
        throw new Exception('Uploaded file is empty.', 400);
    }
    if ($file['size'] > $maxBytes) {
        throw new Exception('Uploaded file exceeds maximum allowed size of 10 MB.', 400);
    }

    $origName = (string)($file['name'] ?? '');
    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    if ($ext !== 'xlsx') {
        throw new Exception('Invalid file extension. Please upload an .xlsx Excel file.', 400);
    }

    $tmpPath = (string)($file['tmp_name'] ?? '');
    if ($tmpPath === '' || !is_file($tmpPath)) {
        throw new Exception('Uploaded temporary file is missing.', 400);
    }

    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string)$finfo->file($tmpPath);
        $allowedMimes = [
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/zip',
            'application/x-zip-compressed',
            'application/octet-stream',
        ];
        if (!in_array($mime, $allowedMimes, true)) {
            throw new Exception("Invalid file MIME type ({$mime}). Please upload a valid .xlsx file.", 400);
        }
    }

    $parsed = SimpleXlsx::readFile($tmpPath, ['Employee_Master', 'Employee Master']);
    $rows = $parsed['rows'];
    if (empty($rows)) {
        throw new Exception('The uploaded Excel worksheet is empty.', 400);
    }

    // Locate header row (supports row 1 template or Employee_Master row 4)
    $headerRowNum = null;
    $headerCols = [];
    foreach ($rows as $rNum => $cells) {
        if ($rNum > 10) {
            break;
        }
        $normalizedCells = array_map(fn($v) => strtolower(trim((string)$v)), $cells);
        if (in_array('employee id', $normalizedCells, true) && in_array('work email', $normalizedCells, true)) {
            $headerRowNum = $rNum;
            $headerCols = $cells;
            break;
        }
    }

    if ($headerRowNum === null) {
        throw new Exception("Invalid template headers. Could not find required 'Employee ID' and 'Work Email' columns in the first 10 rows.", 400);
    }

    $canonicalCols = getBulkEmployeeTemplateColumns();
    $canonicalLookup = [];
    foreach ($canonicalCols as $c) {
        $canonicalLookup[strtolower($c)] = $c;
    }
    // Backward compatibility aliases for legacy Excel workbooks
    $canonicalLookup['demo uan'] = 'UAN';
    $canonicalLookup['demo pan'] = 'PAN';
    $canonicalLookup['demo ifsc'] = 'IFSC Code';
    $canonicalLookup['manager id'] = 'Reporting Manager (Manager ID)';

    // Map column index -> canonical header name
    $colIndexToName = [];
    foreach ($headerCols as $idx => $rawHeader) {
        $key = strtolower(trim((string)$rawHeader));
        if ($key !== '' && isset($canonicalLookup[$key])) {
            $colIndexToName[$idx] = $canonicalLookup[$key];
        }
    }

    $requiredHeaders = ['Employee ID', 'First Name', 'Last Name', 'Work Email', 'Date of Joining'];
    $presentHeaders = array_values($colIndexToName);
    $missingHeaders = array_diff($requiredHeaders, $presentHeaders);
    if (!empty($missingHeaders)) {
        throw new Exception('Missing required template columns: ' . implode(', ', $missingHeaders), 400);
    }

    $dataRows = [];
    foreach ($rows as $rNum => $cells) {
        if ($rNum <= $headerRowNum) {
            continue;
        }
        $assoc = [];
        $hasAnyValue = false;
        foreach ($canonicalCols as $cName) {
            $assoc[$cName] = '';
        }
        foreach ($colIndexToName as $idx => $cName) {
            $val = trim((string)($cells[$idx] ?? ''));
            $assoc[$cName] = $val;
            if ($val !== '') {
                $hasAnyValue = true;
            }
        }
        if ($hasAnyValue) {
            $dataRows[] = [
                'excel_row' => $rNum,
                'assoc' => $assoc,
            ];
        }
    }

    if (empty($dataRows)) {
        throw new Exception('The uploaded Excel file contains headers but no employee data rows.', 400);
    }

    if ($hrScope !== null && (int)($hrScope['caller_emp_id'] ?? 0) > 0) {
        $batchMgrIndex = [];
        foreach ($results as $resRow) {
            $eCode = strtolower((string)($resRow['normalized']['employee_code'] ?? ''));
            if ($eCode !== '' && !isset($batchMgrIndex[$eCode])) {
                $batchMgrIndex[$eCode] = [
                    'manager_id' => $resRow['normalized']['manager_id'],
                    'manager_code' => strtolower((string)($resRow['normalized']['manager_code'] ?? '')),
                    'valid' => $resRow['valid'],
                ];
            }
        }

        foreach ($results as &$resRow) {
            if ($resRow['normalized']['manager_id'] === null && $resRow['normalized']['manager_code'] !== '') {
                $currCode = strtolower((string)$resRow['normalized']['manager_code']);
                $visited = [strtolower((string)$resRow['normalized']['employee_code']) => true];
                $chainError = null;
                $steps = 0;

                while ($currCode !== '' && $steps < 50) {
                    if (isset($visited[$currCode])) {
                        $chainError = 'Circular reporting relationship detected in bulk import rows.';
                        break;
                    }
                    $visited[$currCode] = true;
                    $steps++;

                    if (!isset($batchMgrIndex[$currCode])) {
                        $chainError = "Manager ID '{$currCode}' does not resolve to an authorized hierarchy manager.";
                        break;
                    }

                    $node = $batchMgrIndex[$currCode];
                    if (!$node['valid']) {
                        $chainError = "Same-batch Reporting Manager '{$currCode}' failed validation or is outside your reporting hierarchy.";
                        break;
                    }

                    if ($node['manager_id'] !== null) {
                        if (!in_array((int)$node['manager_id'], $hrAllowedMgrIds, true)) {
                            $chainError = "Same-batch Reporting Manager chain terminates outside your reporting hierarchy.";
                        }
                        break;
                    }

                    $currCode = $node['manager_code'];
                    if ($currCode === '') {
                        $chainError = 'Same-batch Reporting Manager chain does not terminate within your reporting hierarchy.';
                        break;
                    }
                }

                if ($chainError !== null) {
                    $resRow['errors'][] = $chainError;
                    if ($resRow['valid']) {
                        $resRow['valid'] = false;
                        $validCount--;
                        $invalidCount++;
                    }
                }
            }
        }
        unset($resRow);
    }

    return [
        'sheet_name' => $parsed['sheetName'],
        'header_row' => $headerRowNum,
        'rows' => $dataRows,
    ];
}

// =====================================================================
// ROUTE 1: Download Bulk Employee Excel Template (.xlsx)
// =====================================================================
Router::get('/api/employees/bulk-template', function() {
    $caller = requireBulkEmployeeAccess();
    $isSuperAdmin = in_array('Super Admin', $caller['roles'] ?? [], true);
    $db = Database::getConnection();
    $ref = getBulkImportReferenceData($db, $isSuperAdmin);

    $columns = getBulkEmployeeTemplateColumns();
    $colWidths = [];
    foreach ($columns as $c) {
        $colWidths[] = max(18, min(32, strlen($c) + 5));
    }

    $sampleDept = $ref['departments'][0]['name'] ?? 'Engineering';
    $sampleDesig = $ref['designations'][0]['title'] ?? 'Software Engineer';
    $sampleShift = $ref['shifts'][0]['name'] ?? 'Day Shift (9 AM - 5 PM)';

    $sampleRow1 = [
        'BSH-NEW-001', 'Aarav', 'Sharma', 'Aarav Sharma', 'Male', '1994-05-14', 'TST-MOB-001',
        'aarav.sharma@bsmarthr.example.com', date('Y-m-d'), 'Active', 'Residential Sales', 'Headquarters',
        $sampleDept, $sampleDesig, 'G3', '', 'Full-time', 'TSTUAN1000001', 'Yes', 'Capped', 'No', 'Yes',
        'TSTPAN0001A', 'XXXX-XXXX-1234', 'XXXX-XXXX-5678', 'DEMO0000001',
        '9876543210', 'Mid-Level', $sampleShift, '12 MG Road', 'Bengaluru', 'Karnataka', 'India', '560001',
        'Priya Sharma', 'Spouse', '9876543211', 'Employee', 'Yes',
    ];
    $sampleRow2 = [
        'BSH-NEW-002', 'Meera', 'Nair', 'Meera Nair', 'Female', '1996-11-22', 'TST-MOB-002',
        'meera.nair@bsmarthr.example.com', date('Y-m-d'), 'Probation', 'Corporate HR', 'Chennai',
        $sampleDept, $sampleDesig, 'G2', 'BSH-NEW-001', 'Full-time', 'TSTUAN1000002', 'Yes', 'Actual Basic', 'Yes', 'Yes',
        'TSTPAN0002B', 'XXXX-XXXX-2234', 'XXXX-XXXX-6678', 'DEMO0000001',
        '9876500001', 'Junior', $sampleShift, '45 Anna Salai', 'Chennai', 'Tamil Nadu', 'India', '600002',
        'Rajan Nair', 'Parent', '9876500002', 'Employee', 'No',
    ];

    // Hidden Lists sheet for Excel dropdowns (avoids 255-char inline list truncation)
    $deptList = array_map(fn($d) => $d['name'], $ref['departments']);
    $desigList = array_map(fn($d) => $d['title'], $ref['designations']);
    $shiftList = array_map(fn($s) => $s['name'], $ref['shifts']);
    if (!in_array('Day Shift (9 AM - 5 PM)', $shiftList, true)) {
        $shiftList[] = 'Day Shift (9 AM - 5 PM)';
    }
    $roleList = $ref['allowed_role_names'];

    $listColumns = [
        'Gender' => $ref['genders'],
        'Employment Status' => $ref['employment_statuses'],
        'Department' => $deptList,
        'Designation' => $desigList,
        'Employment Type' => $ref['employment_types'],
        'Job Level' => $ref['job_levels'],
        'Work Shift' => $shiftList,
        'System Role' => $roleList,
        'YesNo' => $ref['yes_no'],
    ];

    $maxListLen = max(array_map('count', $listColumns));
    $listRows = [];
    $listRows[] = array_keys($listColumns);
    for ($i = 0; $i < $maxListLen; $i++) {
        $row = [];
        foreach ($listColumns as $vals) {
            $row[] = $vals[$i] ?? '';
        }
        $listRows[] = $row;
    }

    $validations = [];
    $colIndexByName = array_flip($columns);
    $validationTargets = [
        'Gender' => ['listCol' => 0, 'count' => count($listColumns['Gender'])],
        'Employment Status' => ['listCol' => 1, 'count' => count($listColumns['Employment Status'])],
        'Department' => ['listCol' => 2, 'count' => count($listColumns['Department'])],
        'Designation' => ['listCol' => 3, 'count' => count($listColumns['Designation'])],
        'Employment Type' => ['listCol' => 4, 'count' => count($listColumns['Employment Type'])],
        'Job Level' => ['listCol' => 5, 'count' => count($listColumns['Job Level'])],
        'Work Shift' => ['listCol' => 6, 'count' => count($listColumns['Work Shift'])],
        'System Role' => ['listCol' => 7, 'count' => count($listColumns['System Role'])],
        'Create User Login Account' => ['listCol' => 8, 'count' => count($listColumns['YesNo'])],
        'PF Member' => ['listCol' => 8, 'count' => count($listColumns['YesNo'])],
        'ESI Member' => ['listCol' => 8, 'count' => count($listColumns['YesNo'])],
        'Gratuity Eligible' => ['listCol' => 8, 'count' => count($listColumns['YesNo'])],
    ];

    foreach ($validationTargets as $headerName => $cfg) {
        if ($cfg['count'] > 0 && isset($colIndexByName[$headerName])) {
            $targetLetter = SimpleXlsx::colLetter($colIndexByName[$headerName]);
            $listLetter = SimpleXlsx::colLetter($cfg['listCol']);
            $endRow = $cfg['count'] + 1;
            $validations[] = [
                'sqref' => "{$targetLetter}2:{$targetLetter}500",
                'formula1' => "Lists!\${$listLetter}\$2:\${$listLetter}\${$endRow}",
            ];
        }
    }

    // Instructions sheet
    $instructionsRows = [
        [['v' => 'BSmartHR Bulk Employee Import - Instructions', 's' => 1], ['v' => '', 's' => 1], ['v' => '', 's' => 1], ['v' => '', 's' => 1]],
        ['Column Name', 'Required?', 'Allowed Values / Format', 'Notes'],
        ['Employee ID', 'Required', 'Unique text (max 255 chars)', 'Maps to Employee Code. Must be unique across HRMS and this sheet.'],
        ['First Name', 'Required', 'Text', 'Employee first name.'],
        ['Last Name', 'Required', 'Text', 'Employee last name.'],
        ['Full Name', 'Optional', 'Text (First Name + Last Name)', 'If provided, must match First Name + Last Name.'],
        ['Gender', 'Optional', implode(', ', $ref['genders']), 'Must match dropdown values if provided.'],
        ['Date of Birth', 'Optional', 'YYYY-MM-DD or DD-MMM-YYYY', 'Example: 1994-05-14 or 14-May-1994. Must be in the past.'],
        ['Mobile Test ID', 'Optional', 'Text', 'Preserved Employee Master column (not treated as genuine phone number).'],
        ['Work Email', 'Required', 'Valid unique email address', 'Must be unique across employees and user login accounts.'],
        ['Date of Joining', 'Required', 'YYYY-MM-DD or DD-MMM-YYYY', 'Example: 2026-01-15 or 15-Jan-2026.'],
        ['Employment Status', 'Optional (Default: Active)', implode(', ', $ref['employment_statuses']), 'Must match active HRMS statuses.'],
        ['Business Unit', 'Optional', 'Text', 'Preserved Employee Master column.'],
        ['Location', 'Optional (Default: Headquarters)', 'Text', 'Maps to Work Location.'],
        ['Department', 'Optional', implode(', ', $deptList), 'Must match an existing Department in HRMS.'],
        ['Designation', 'Optional', implode(', ', $desigList), 'Must match an existing Designation in HRMS.'],
        ['Grade', 'Optional', 'Text (e.g. G1, G2, G3)', 'Preserved Employee Master column (separate from Job Level).'],
        ['Reporting Manager (Manager ID)', 'Optional', 'Existing Employee ID', 'Must match an existing employee code in HRMS or a row in this sheet.'],
        ['Employment Type', 'Optional (Default: Full-time)', implode(', ', $ref['employment_types']), 'Must match HRMS employment types.'],
        ['UAN .. IFSC Code', 'Optional', 'Text / Yes / No', 'Statutory and bank details (UAN, PF, ESI, Gratuity, PAN, Masked Aadhaar, Masked Bank Account, IFSC Code).'],
        ['Phone Number', 'Optional', 'Text (max 20 chars)', 'Maps to Employee Phone Number.'],
        ['Job Level', 'Optional (Default: Mid-Level)', implode(', ', $ref['job_levels']), 'Separate from Grade and System Role.'],
        ['Work Shift', 'Optional (Default: Day Shift (9 AM - 5 PM))', implode(', ', $shiftList), 'Must match an active Shift in HRMS.'],
        ['Street Address / City / State / Country / Postal Code', 'Optional', 'Text', 'Address information from manual employee form.'],
        ['Emergency Contact Name / Relationship / Phone', 'Optional', 'Text', 'Emergency contact details.'],
        ['System Role', 'Optional (Default: Employee)', implode(', ', $roleList), 'Controls RBAC permissions. HR Admin cannot assign Super Admin.'],
        ['Create User Login Account', 'Optional (Default: No)', 'Yes, No', 'If Yes, creates a login account using existing HRMS credentials logic and emails the employee their login email and password (never include passwords in Excel).'],
    ];

    $tmpXlsx = tempnam(sys_get_temp_dir(), 'bshr_tpl_') . '.xlsx';
    SimpleXlsx::writeFile($tmpXlsx, [
        [
            'name' => 'Employee_Master',
            'rows' => [$columns, $sampleRow1, $sampleRow2],
            'headerRowIndex' => 0,
            'freezeRow' => 1,
            'freezeCol' => 4,
            'colWidths' => $colWidths,
            'validations' => $validations,
        ],
        [
            'name' => 'Instructions',
            'rows' => $instructionsRows,
            'headerRowIndex' => 1,
            'freezeRow' => 2,
            'freezeCol' => 0,
            'colWidths' => [34, 24, 38, 60],
            'rowStyles' => [0 => 1, 1 => 2],
        ],
        [
            'name' => 'Lists',
            'rows' => $listRows,
            'headerRowIndex' => 0,
            'hidden' => true,
            'colWidths' => array_fill(0, count($listColumns), 24),
        ],
    ]);

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="BSmartHR_Bulk_Employee_Import_Template.xlsx"');
    header('Content-Length: ' . filesize($tmpXlsx));
    header('Cache-Control: no-cache, must-revalidate');
    readfile($tmpXlsx);
    @unlink($tmpXlsx);
    exit();
});

// =====================================================================
// ROUTE 2: Upload & Preview Bulk Employee Excel (.xlsx)
// =====================================================================
Router::post('/api/employees/bulk-preview', function() {
    $caller = requireBulkEmployeeAccess();
    $roles = $caller['roles'] ?? [];
    $isSuperAdmin = in_array('Super Admin', $roles, true);
    $canCreateLogins = $isSuperAdmin || in_array('HR Admin', $roles, true);
    $db = Database::getConnection();

    try {
        if (!isset($_FILES['file'])) {
            throw new Exception('No Excel file uploaded. Please select an .xlsx file.', 400);
        }
        $parsed = parseUploadedBulkExcel($_FILES['file']);
        $ref = getBulkImportReferenceData($db, $isSuperAdmin);
        $hrScope = (function_exists('resolveHrAdminHierarchyScope') ? resolveHrAdminHierarchyScope($db, $caller) : null)
            ?? (function_exists('resolveHrExecutiveHierarchyScope') ? resolveHrExecutiveHierarchyScope($db, $caller) : null);
        $validation = validateBulkEmployeeRows($parsed['rows'], $ref, $isSuperAdmin, $canCreateLogins, $hrScope);

        echo json_encode([
            'sheet_name' => $parsed['sheet_name'],
            'header_row' => $parsed['header_row'],
            'total_rows' => $validation['total_rows'],
            'valid_count' => $validation['valid_count'],
            'invalid_count' => $validation['invalid_count'],
            'rows' => array_map(function($r) {
                if ($hrScope !== null && (int)($hrScope['caller_emp_id'] ?? 0) > 0) {
        $batchMgrIndex = [];
        foreach ($results as $resRow) {
            $eCode = strtolower((string)($resRow['normalized']['employee_code'] ?? ''));
            if ($eCode !== '' && !isset($batchMgrIndex[$eCode])) {
                $batchMgrIndex[$eCode] = [
                    'manager_id' => $resRow['normalized']['manager_id'],
                    'manager_code' => strtolower((string)($resRow['normalized']['manager_code'] ?? '')),
                    'valid' => $resRow['valid'],
                ];
            }
        }

        foreach ($results as &$resRow) {
            if ($resRow['normalized']['manager_id'] === null && $resRow['normalized']['manager_code'] !== '') {
                $currCode = strtolower((string)$resRow['normalized']['manager_code']);
                $visited = [strtolower((string)$resRow['normalized']['employee_code']) => true];
                $chainError = null;
                $steps = 0;

                while ($currCode !== '' && $steps < 50) {
                    if (isset($visited[$currCode])) {
                        $chainError = 'Circular reporting relationship detected in bulk import rows.';
                        break;
                    }
                    $visited[$currCode] = true;
                    $steps++;

                    if (!isset($batchMgrIndex[$currCode])) {
                        $chainError = "Manager ID '{$currCode}' does not resolve to an authorized hierarchy manager.";
                        break;
                    }

                    $node = $batchMgrIndex[$currCode];
                    if (!$node['valid']) {
                        $chainError = "Same-batch Reporting Manager '{$currCode}' failed validation or is outside your reporting hierarchy.";
                        break;
                    }

                    if ($node['manager_id'] !== null) {
                        if (!in_array((int)$node['manager_id'], $hrAllowedMgrIds, true)) {
                            $chainError = "Same-batch Reporting Manager chain terminates outside your reporting hierarchy.";
                        }
                        break;
                    }

                    $currCode = $node['manager_code'];
                    if ($currCode === '') {
                        $chainError = 'Same-batch Reporting Manager chain does not terminate within your reporting hierarchy.';
                        break;
                    }
                }

                if ($chainError !== null) {
                    $resRow['errors'][] = $chainError;
                    if ($resRow['valid']) {
                        $resRow['valid'] = false;
                        $validCount--;
                        $invalidCount++;
                    }
                }
            }
        }
        unset($resRow);
    }

    return [
                    'excel_row' => $r['excel_row'],
                    'valid' => $r['valid'],
                    'errors' => $r['errors'],
                    'data' => $r['normalized'],
                    'raw' => $r['raw'],
                ];
            }, $validation['rows']),
        ]);
    } catch (Exception $e) {
        $code = $e->getCode();
        http_response_code(($code >= 400 && $code < 600) ? $code : 400);
        echo json_encode(['message' => $e->getMessage()]);
    }
});

// =====================================================================
// ROUTE 3: Confirm Bulk Employee Import
// =====================================================================
Router::post('/api/employees/bulk-import', function() {
    @set_time_limit(300);
    $caller = requireBulkEmployeeAccess();
    $roles = $caller['roles'] ?? [];
    $isSuperAdmin = in_array('Super Admin', $roles, true);
    $canCreateLogins = $isSuperAdmin || in_array('HR Admin', $roles, true);
    $db = Database::getConnection();

    global $input;
    $submittedRows = $input['rows'] ?? null;
    if (!is_array($submittedRows) || empty($submittedRows)) {
        http_response_code(400);
        echo json_encode(['message' => 'No employee rows provided for import.']);
        return;
    }

    // Reconstruct raw assoc structure and re-validate server-side (never trust client validation flags)
    $rawEntries = [];
    foreach ($submittedRows as $idx => $item) {
        $excelRow = (int)($item['excel_row'] ?? ($idx + 2));
        $raw = $item['raw'] ?? null;
        if (!is_array($raw)) {
            $d = $item['data'] ?? [];
            $raw = [
                'Employee ID' => $d['employee_code'] ?? '',
                'First Name' => $d['first_name'] ?? '',
                'Last Name' => $d['last_name'] ?? '',
                'Full Name' => $d['full_name'] ?? '',
                'Gender' => $d['gender'] ?? '',
                'Date of Birth' => $d['date_of_birth'] ?? '',
                'Work Email' => $d['email'] ?? '',
                'Date of Joining' => $d['date_of_joining'] ?? '',
                'Employment Status' => $d['employment_status'] ?? '',
                'Location' => $d['work_location'] ?? '',
                'Department' => $d['department_name'] ?? '',
                'Designation' => $d['designation_title'] ?? '',
                'Reporting Manager (Manager ID)' => $d['manager_code'] ?? '',
                'Employment Type' => $d['employment_type'] ?? '',
                'Phone Number' => $d['phone'] ?? '',
                'Job Level' => $d['job_level'] ?? '',
                'Work Shift' => $d['work_shift'] ?? '',
                'Street Address' => $d['address'] ?? '',
                'City' => $d['city'] ?? '',
                'State / Province' => $d['state'] ?? '',
                'Country' => $d['country'] ?? '',
                'Postal Code' => $d['postal_code'] ?? '',
                'Emergency Contact Name' => $d['emergency_contact_name'] ?? '',
                'Emergency Contact Relationship' => $d['emergency_contact_relationship'] ?? '',
                'Emergency Contact Phone' => $d['emergency_contact_phone'] ?? '',
                'System Role' => $d['system_role'] ?? '',
                'Create User Login Account' => !empty($d['create_user_login_account']) ? 'Yes' : 'No',
            ];
        }
        $rawEntries[] = ['excel_row' => $excelRow, 'assoc' => $raw];
    }

    $ref = getBulkImportReferenceData($db, $isSuperAdmin);
    $hrScope = (function_exists('resolveHrAdminHierarchyScope') ? resolveHrAdminHierarchyScope($db, $caller) : null)
        ?? (function_exists('resolveHrExecutiveHierarchyScope') ? resolveHrExecutiveHierarchyScope($db, $caller) : null);
    $validation = validateBulkEmployeeRows($rawEntries, $ref, $isSuperAdmin, $canCreateLogins, $hrScope);

    $failedRows = [];
    $validRows = [];
    foreach ($validation['rows'] as $row) {
        if (!$row['valid']) {
            $failedRows[] = [
                'excel_row' => $row['excel_row'],
                'employee_code' => $row['normalized']['employee_code'],
                'email' => $row['normalized']['email'],
                'errors' => $row['errors'],
                'raw' => $row['raw'],
            ];
        } else {
            $validRows[] = $row;
        }
    }

    // Order valid rows so managers in the same batch are inserted before their subordinates where possible
    $codeToId = [];
    foreach ($ref['emp_by_code'] as $k => $v) {
        $codeToId[$k] = (int)$v['id'];
    }
    usort($validRows, function($a, $b) {
        $aHasMgr = $a['normalized']['manager_code'] !== '' ? 1 : 0;
        $bHasMgr = $b['normalized']['manager_code'] !== '' ? 1 : 0;
        if ($aHasMgr !== $bHasMgr) {
            return $aHasMgr <=> $bHasMgr;
        }
        return $a['excel_row'] <=> $b['excel_row'];
    });

    $insertEmpStmt = $db->prepare("
        INSERT INTO employees (
            employee_code, first_name, last_name, email, phone, mobile_test_id, gender,
            date_of_birth, date_of_joining, department_id, designation_id, shift_id,
            job_level, grade, manager_id, employment_type, employment_status,
            work_location, business_unit, work_shift, address, city, state, country,
            postal_code, emergency_contact_name, emergency_contact_relationship, emergency_contact_phone,
            demo_uan, pf_member, pf_contribution_basis, esi_member, gratuity_eligible,
            demo_pan, masked_aadhaar, masked_bank_account, demo_ifsc,
            created_at, updated_at
        ) VALUES (
            :employee_code, :first_name, :last_name, :email, :phone, :mobile_test_id, :gender,
            :date_of_birth, :date_of_joining, :department_id, :designation_id, :shift_id,
            :job_level, :grade, :manager_id, :employment_type, :employment_status,
            :work_location, :business_unit, :work_shift, :address, :city, :state, :country,
            :postal_code, :emergency_contact_name, :emergency_contact_relationship, :emergency_contact_phone,
            :demo_uan, :pf_member, :pf_contribution_basis, :esi_member, :gratuity_eligible,
            :demo_pan, :masked_aadhaar, :masked_bank_account, :demo_ifsc,
            NOW(), NOW()
        )
    ");
    $importedEmployees = [];
    $pendingCredentialEmails = [];
    $loginAccountsCreated = 0;

    foreach ($validRows as $row) {
        $d = $row['normalized'];
        $mgrId = $d['manager_id'];
        if ($mgrId === null && $d['manager_code'] !== '') {
            $mgrKey = strtolower($d['manager_code']);
            if (isset($codeToId[$mgrKey])) {
                $mgrId = $codeToId[$mgrKey];
            } else {
                $failedRows[] = [
                    'excel_row' => $row['excel_row'],
                    'employee_code' => $d['employee_code'],
                    'email' => $d['email'],
                    'errors' => ["Manager ID '{$d['manager_code']}' could not be resolved because that manager row was not imported."],
                    'raw' => $row['raw'],
                ];
                continue;
            }
        }

        try {
            $db->beginTransaction();

            $insertEmpStmt->execute([
                'employee_code' => $d['employee_code'],
                'first_name' => $d['first_name'],
                'last_name' => $d['last_name'],
                'email' => $d['email'],
                'phone' => $d['phone'],
                'mobile_test_id' => $d['mobile_test_id'],
                'gender' => $d['gender'],
                'date_of_birth' => $d['date_of_birth'],
                'date_of_joining' => $d['date_of_joining'],
                'department_id' => $d['department_id'],
                'designation_id' => $d['designation_id'],
                'shift_id' => $d['shift_id'],
                'job_level' => $d['job_level'],
                'grade' => $d['grade'],
                'manager_id' => $mgrId,
                'employment_type' => $d['employment_type'],
                'employment_status' => $d['employment_status'],
                'work_location' => $d['work_location'],
                'business_unit' => $d['business_unit'],
                'work_shift' => $d['work_shift'],
                'address' => $d['address'],
                'city' => $d['city'],
                'state' => $d['state'],
                'country' => $d['country'],
                'postal_code' => $d['postal_code'],
                'emergency_contact_name' => $d['emergency_contact_name'],
                'emergency_contact_relationship' => $d['emergency_contact_relationship'],
                'emergency_contact_phone' => $d['emergency_contact_phone'],
                'demo_uan' => $d['demo_uan'],
                'pf_member' => $d['pf_member'],
                'pf_contribution_basis' => $d['pf_contribution_basis'],
                'esi_member' => $d['esi_member'],
                'gratuity_eligible' => $d['gratuity_eligible'],
                'demo_pan' => $d['demo_pan'],
                'masked_aadhaar' => $d['masked_aadhaar'],
                'masked_bank_account' => $d['masked_bank_account'],
                'demo_ifsc' => $d['demo_ifsc'],
            ]);
            $employeeId = (int)$db->lastInsertId();

            $userId = null;
            $generatedPassword = null;
            if ($d['create_user_login_account']) {
                $generatedPassword = generateBulkInitialPassword(12);
                // Reuse the exact existing manual employee credential creation logic
                $credResult = createEmployeeUserCredentials($db, $employeeId, $generatedPassword, $d['system_role'], $caller);
                $userId = (int)$credResult['user_id'];
                $loginAccountsCreated++;
            }

            $db->commit();

            $codeToId[strtolower($d['employee_code'])] = $employeeId;
            $importedEmployees[] = [
                'excel_row' => $row['excel_row'],
                'employee_id' => $employeeId,
                'employee_code' => $d['employee_code'],
                'name' => trim($d['first_name'] . ' ' . $d['last_name']),
                'email' => $d['email'],
                'user_id' => $userId,
            ];

            if ($generatedPassword !== null) {
                $pendingCredentialEmails[] = [
                    'employee_id' => $employeeId,
                    'employee_code' => $d['employee_code'],
                    'name' => trim($d['first_name'] . ' ' . $d['last_name']),
                    'email' => $d['email'],
                    'password' => $generatedPassword,
                ];
            }
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $failedRows[] = [
                'excel_row' => $row['excel_row'],
                'employee_code' => $d['employee_code'],
                'email' => $d['email'],
                'errors' => [$e->getMessage()],
                'raw' => $row['raw'],
            ];
        }
    }

    // Send login credentials emails OUTSIDE database transactions
    $emailsSent = 0;
    $emailsFailed = 0;
    $emailFailures = [];

    foreach ($pendingCredentialEmails as $item) {
        $mailRes = MailService::sendCredentialsEmail(
            $item['email'],
            $item['name'],
            $item['employee_code'],
            $item['password']
        );
        // Clear plaintext password from memory immediately after sending
        $item['password'] = '';

        if ($mailRes['success']) {
            $emailsSent++;
        } else {
            $emailsFailed++;
            $emailFailures[] = [
                'employee_id' => $item['employee_id'],
                'employee_code' => $item['employee_code'],
                'name' => $item['name'],
                'email' => $item['email'],
                'error' => $mailRes['error'],
            ];
        }
    }

    echo json_encode([
        'message' => 'Bulk employee import completed.',
        'total_rows' => $validation['total_rows'],
        'imported_count' => count($importedEmployees),
        'failed_count' => count($failedRows),
        'login_accounts_created' => $loginAccountsCreated,
        'emails_sent' => $emailsSent,
        'emails_failed' => $emailsFailed,
        'imported_employees' => $importedEmployees,
        'failed_rows' => $failedRows,
        'email_failures' => $emailFailures,
    ]);
});

// =====================================================================
// ROUTE 4: Retry Failed Credential Emails (without duplicating records)
// =====================================================================
Router::post('/api/employees/bulk-retry-emails', function() {
    requireBulkEmployeeAdmin();
    $db = Database::getConnection();

    global $input;
    $employeeIds = $input['employee_ids'] ?? [];
    if (!is_array($employeeIds) || empty($employeeIds)) {
        http_response_code(400);
        echo json_encode(['message' => 'No employee IDs provided for email retry.']);
        return;
    }

    $sentCount = 0;
    $failedCount = 0;
    $emailFailures = [];

    $empStmt = $db->prepare("
        SELECT e.id, e.employee_code, e.first_name, e.last_name, e.email, e.user_id
        FROM employees e
        JOIN users u ON u.id = e.user_id
        WHERE e.id = :id AND e.deleted_at IS NULL
        LIMIT 1
    ");
    $updatePwdStmt = $db->prepare("UPDATE users SET password = :password, updated_at = NOW() WHERE id = :user_id");

    foreach ($employeeIds as $empId) {
        $empId = (int)$empId;
        if ($empId <= 0) {
            continue;
        }
        $empStmt->execute(['id' => $empId]);
        $emp = $empStmt->fetch(PDO::FETCH_ASSOC);
        if (!$emp || empty($emp['user_id'])) {
            $failedCount++;
            $emailFailures[] = ['employee_id' => $empId, 'error' => 'Employee login account not found.'];
            continue;
        }

        // Generate a fresh password, hash with PASSWORD_BCRYPT on existing user_id (no duplicate user, no plaintext stored)
        $freshPassword = generateBulkInitialPassword(12);
        $hashedPassword = password_hash($freshPassword, PASSWORD_BCRYPT);
        $updatePwdStmt->execute([
            'password' => $hashedPassword,
            'user_id' => (int)$emp['user_id'],
        ]);

        $name = trim($emp['first_name'] . ' ' . $emp['last_name']);
        $mailRes = MailService::sendCredentialsEmail($emp['email'], $name, $emp['employee_code'], $freshPassword);
        $freshPassword = '';

        if ($mailRes['success']) {
            $sentCount++;
        } else {
            $failedCount++;
            $emailFailures[] = [
                'employee_id' => (int)$emp['id'],
                'employee_code' => $emp['employee_code'],
                'name' => $name,
                'email' => $emp['email'],
                'error' => $mailRes['error'],
            ];
        }
    }

    echo json_encode([
        'message' => 'Credentials email retry processed.',
        'emails_sent' => $sentCount,
        'emails_failed' => $failedCount,
        'email_failures' => $emailFailures,
    ]);
});
