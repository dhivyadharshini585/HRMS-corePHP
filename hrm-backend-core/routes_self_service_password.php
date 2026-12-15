<?php
require_once __DIR__ . '/core/Router.php';
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Auth.php';
require_once __DIR__ . '/core/MailService.php';

/**
 * Ensures self_service_password_resets table exists.
 */
function ensureSelfServiceResetTable(PDO $db): void {
    static $checked = false;
    if ($checked) {
        return;
    }
    $sql = @file_get_contents(__DIR__ . '/migrations/2026_12_10_create_self_service_password_resets_table.sql');
    if ($sql) {
        $db->exec($sql);
    }
    $checked = true;
}

/**
 * Masks an email address for safe UI feedback (e.g., jo***@example.com).
 */
function maskEmailAddress(string $email): string {
    $parts = explode('@', $email, 2);
    if (count($parts) !== 2) {
        return $email;
    }
    [$local, $domain] = $parts;
    $visible = substr($local, 0, min(2, strlen($local)));
    return $visible . '***@' . $domain;
}

// =====================================================================
// 1. Authenticated Self-Service Password Reset Request (All Roles)
// =====================================================================
Router::post('/api/auth/self-service-password/request-reset', function() {
    $caller = Auth::user();
    $userId = (int)($caller['user_id'] ?? $caller['id'] ?? 0);
    if ($userId <= 0) {
        http_response_code(401);
        echo json_encode(['message' => 'Authentication required.']);
        return;
    }

    $db = Database::getConnection();
    ensureSelfServiceResetTable($db);

    // Always resolve registered email from DB for the authenticated user (never trust client input)
    $userStmt = $db->prepare("SELECT id, name, email FROM users WHERE id = :id LIMIT 1");
    $userStmt->execute(['id' => $userId]);
    $userRow = $userStmt->fetch(PDO::FETCH_ASSOC);

    if (!$userRow || empty($userRow['email'])) {
        http_response_code(404);
        echo json_encode(['message' => 'No registered email address found for your account.']);
        return;
    }

    // Rate limiting: max 3 requests in the last 15 minutes for this user
    $rateStmt = $db->prepare("
        SELECT COUNT(*)
        FROM self_service_password_resets
        WHERE user_id = :user_id
          AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
    ");
    $rateStmt->execute(['user_id' => $userId]);
    $recentCount = (int)$rateStmt->fetchColumn();
    if ($recentCount >= 3) {
        http_response_code(429);
        echo json_encode(['message' => 'Too many password reset requests. Please wait 15 minutes before requesting another link.']);
        return;
    }

    $expiryMinutes = 15;
    $rawToken = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $rawToken);
    $expiresAt = date('Y-m-d H:i:s', time() + ($expiryMinutes * 60));
    $ip = $_SERVER['REMOTE_ADDR'] ?? null;
    $ua = isset($_SERVER['HTTP_USER_AGENT']) ? substr((string)$_SERVER['HTTP_USER_AGENT'], 0, 500) : null;

    try {
        $db->beginTransaction();

        // Invalidate any previously issued outstanding tokens for this user
        $invStmt = $db->prepare("
            UPDATE self_service_password_resets
            SET used_at = NOW(), updated_at = NOW()
            WHERE user_id = :user_id AND used_at IS NULL
        ");
        $invStmt->execute(['user_id' => $userId]);

        $insStmt = $db->prepare("
            INSERT INTO self_service_password_resets
                (user_id, token_hash, expires_at, ip_address, user_agent, created_at, updated_at)
            VALUES
                (:user_id, :token_hash, :expires_at, :ip_address, :user_agent, NOW(), NOW())
        ");
        $insStmt->execute([
            'user_id' => $userId,
            'token_hash' => $tokenHash,
            'expires_at' => $expiresAt,
            'ip_address' => $ip,
            'user_agent' => $ua,
        ]);

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        http_response_code(500);
        echo json_encode(['message' => 'Unable to generate password reset token.']);
        return;
    }

    // Send email OUTSIDE DB transaction
    $resetLink = MailService::getFrontendUrl() . '/reset-password?token=' . urlencode($rawToken);
    $mailRes = MailService::sendPasswordResetEmail(
        $userRow['email'],
        $userRow['name'] ?: 'User',
        $resetLink,
        $expiryMinutes
    );

    if (!$mailRes['success']) {
        // Mark token unused->used if email could not be delivered so user isn't left with an undelivered token
        $cleanupStmt = $db->prepare("UPDATE self_service_password_resets SET used_at = NOW(), updated_at = NOW() WHERE token_hash = :token_hash");
        $cleanupStmt->execute(['token_hash' => $tokenHash]);
        http_response_code(500);
        echo json_encode([
            'message' => 'Failed to send password reset email: ' . ($mailRes['error'] ?? 'Mail transport error.')
        ]);
        return;
    }

    echo json_encode([
        'message' => 'A password reset link has been sent to your registered email address (' . maskEmailAddress($userRow['email']) . '). The link expires in 15 minutes.',
        'email_hint' => maskEmailAddress($userRow['email']),
        'expires_in_minutes' => $expiryMinutes,
    ]);
});

// =====================================================================
// 2. Public Verify Reset Token
// =====================================================================
Router::post('/api/auth/self-service-password/verify-token', function() {
    global $input;
    $rawToken = trim((string)($input['token'] ?? ''));
    if ($rawToken === '') {
        http_response_code(400);
        echo json_encode(['valid' => false, 'message' => 'Password reset token is required.']);
        return;
    }

    $db = Database::getConnection();
    ensureSelfServiceResetTable($db);
    $tokenHash = hash('sha256', $rawToken);

    $stmt = $db->prepare("
        SELECT id, expires_at, used_at
        FROM self_service_password_resets
        WHERE token_hash = :token_hash
        LIMIT 1
    ");
    $stmt->execute(['token_hash' => $tokenHash]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        http_response_code(400);
        echo json_encode(['valid' => false, 'message' => 'Invalid password reset link.']);
        return;
    }
    if (!empty($row['used_at'])) {
        http_response_code(400);
        echo json_encode(['valid' => false, 'message' => 'This password reset link has already been used. Please request a new link.']);
        return;
    }
    if (strtotime($row['expires_at']) <= time()) {
        http_response_code(400);
        echo json_encode(['valid' => false, 'message' => 'This password reset link has expired. Please request a new link.']);
        return;
    }

    echo json_encode(['valid' => true]);
});

// =====================================================================
// 3. Public Submit New Password Using Token
// =====================================================================
Router::post('/api/auth/self-service-password/reset', function() {
    global $input;
    $rawToken = trim((string)($input['token'] ?? ''));
    $password = (string)($input['password'] ?? '');
    $passwordConfirm = (string)($input['password_confirmation'] ?? '');

    if ($rawToken === '') {
        http_response_code(400);
        echo json_encode(['message' => 'Password reset token is required.']);
        return;
    }
    if (strlen($password) < 8) {
        http_response_code(422);
        echo json_encode(['errors' => ['password' => ['Password must be at least 8 characters long.']]]);
        return;
    }
    if ($password !== $passwordConfirm) {
        http_response_code(422);
        echo json_encode(['errors' => ['password_confirmation' => ['Passwords do not match.']]]);
        return;
    }

    $db = Database::getConnection();
    ensureSelfServiceResetTable($db);
    $tokenHash = hash('sha256', $rawToken);

    try {
        $db->beginTransaction();

        $stmt = $db->prepare("
            SELECT id, user_id, expires_at, used_at
            FROM self_service_password_resets
            WHERE token_hash = :token_hash
            FOR UPDATE
        ");
        $stmt->execute(['token_hash' => $tokenHash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new Exception('Invalid password reset link.', 400);
        }
        if (!empty($row['used_at'])) {
            throw new Exception('This password reset link has already been used.', 400);
        }
        if (strtotime($row['expires_at']) <= time()) {
            throw new Exception('This password reset link has expired.', 400);
        }

        // Reuse existing PASSWORD_BCRYPT convention
        $hashed = password_hash($password, PASSWORD_BCRYPT);
        $updUser = $db->prepare("UPDATE users SET password = :password, updated_at = NOW() WHERE id = :user_id");
        $updUser->execute([
            'password' => $hashed,
            'user_id' => (int)$row['user_id'],
        ]);

        // Mark this token and all other outstanding reset tokens for this user as used
        $updTok = $db->prepare("
            UPDATE self_service_password_resets
            SET used_at = NOW(), updated_at = NOW()
            WHERE user_id = :user_id AND used_at IS NULL
        ");
        $updTok->execute(['user_id' => (int)$row['user_id']]);

        $db->commit();
        echo json_encode(['message' => 'Your password has been reset successfully. You can now sign in with your new password.']);
    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $code = $e->getCode();
        http_response_code(($code >= 400 && $code < 600) ? $code : 400);
        echo json_encode(['message' => $e->getMessage()]);
    }
});
