<?php
require_once __DIR__ . '/core/Router.php';
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Auth.php';

// ==========================================
// NOTIFICATIONS MODULE
// ==========================================

if (!function_exists('generateNotificationUuidV4')) {
    function generateNotificationUuidV4(): string {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}

if (!function_exists('getNotificationEmployeeUserInfo')) {
    function getNotificationEmployeeUserInfo(PDO $db, int $employeeId): ?array {
        if ($employeeId <= 0) {
            return null;
        }
        $stmt = $db->prepare("
            SELECT e.id, e.user_id, e.first_name, e.last_name, e.manager_id
            FROM employees e
            WHERE e.id = :id AND e.deleted_at IS NULL
            LIMIT 1
        ");
        $stmt->execute(['id' => $employeeId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }
}

if (!function_exists('getNotificationUserIdsByRoles')) {
    function getNotificationUserIdsByRoles(PDO $db, array $roleNames): array {
        if (empty($roleNames)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($roleNames), '?'));
        $stmt = $db->prepare("
            SELECT DISTINCT u.id
            FROM users u
            JOIN model_has_roles mhr
              ON mhr.model_id = u.id
             AND mhr.model_type = 'App\\\\Models\\\\User'
            JOIN roles r ON r.id = mhr.role_id
            WHERE r.name IN ($placeholders)
        ");
        $stmt->execute(array_values($roleNames));
        return array_values(array_unique(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
    }
}

if (!function_exists('createUserNotification')) {
    function createUserNotification(
        PDO $db,
        int $userId,
        string $type,
        string $title,
        string $message,
        string $actionUrl = '/',
        array $extraData = []
    ): bool {
        if ($userId <= 0) {
            return false;
        }

        try {
            $userCheck = $db->prepare("SELECT id FROM users WHERE id = :id LIMIT 1");
            $userCheck->execute(['id' => $userId]);
            if (!$userCheck->fetchColumn()) {
                return false;
            }

            $payload = array_merge([
                'title'      => $title,
                'message'    => $message,
                'action_url' => $actionUrl ?: '/',
            ], $extraData);
            $dataJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($dataJson === false) {
                return false;
            }

            // Avoid duplicate unread notifications for the exact same event & recipient
            $dupStmt = $db->prepare("
                SELECT id
                FROM notifications
                WHERE notifiable_type = 'App\\\\Models\\\\User'
                  AND notifiable_id = :user_id
                  AND type = :type
                  AND data = :data
                  AND read_at IS NULL
                LIMIT 1
            ");
            $dupStmt->execute([
                'user_id' => $userId,
                'type'    => $type,
                'data'    => $dataJson,
            ]);
            if ($dupStmt->fetchColumn()) {
                return true;
            }

            $ins = $db->prepare("
                INSERT INTO notifications (
                    id, type, notifiable_type, notifiable_id, data, read_at, created_at, updated_at
                ) VALUES (
                    :id, :type, 'App\\\\Models\\\\User', :user_id, :data, NULL, NOW(), NOW()
                )
            ");
            $ins->execute([
                'id'      => generateNotificationUuidV4(),
                'type'    => $type,
                'user_id' => $userId,
                'data'    => $dataJson,
            ]);

            return true;
        } catch (\Throwable $e) {
            error_log('[Notification] Failed to create notification for user ' . $userId . ' (' . $type . '): ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('notifyUsersByRoles')) {
    function notifyUsersByRoles(
        PDO $db,
        array $roleNames,
        string $type,
        string $title,
        string $message,
        string $actionUrl = '/',
        array $excludeUserIds = [],
        array $extraData = []
    ): int {
        try {
            $userIds = getNotificationUserIdsByRoles($db, $roleNames);
            $excludeMap = array_flip(array_map('intval', $excludeUserIds));
            $sent = 0;
            foreach ($userIds as $uid) {
                if (isset($excludeMap[$uid])) {
                    continue;
                }
                if (createUserNotification($db, $uid, $type, $title, $message, $actionUrl, $extraData)) {
                    $sent++;
                }
            }
            return $sent;
        } catch (\Throwable $e) {
            error_log('[Notification] Failed role-based notification (' . $type . '): ' . $e->getMessage());
            return 0;
        }
    }
}

/**
 * Helper to fetch unread notification count for a specific user
 */
function getUnreadNotificationCount(PDO $db, int $userId): int {
    $stmt = $db->prepare("
        SELECT COUNT(*) 
        FROM notifications 
        WHERE notifiable_type = 'App\\\\Models\\\\User' 
          AND notifiable_id = :user_id 
          AND read_at IS NULL
    ");
    $stmt->execute(['user_id' => $userId]);
    return (int)$stmt->fetchColumn();
}

/**
 * GET /api/notifications
 * Supports pagination: ?page=1&per_page=15
 */
Router::get('/api/notifications', function() {
    $user = Auth::user();
    $userId = $user['user_id'];
    $db = Database::getConnection();

    $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
    $limit = isset($_GET['per_page']) ? max(1, min(100, (int)$_GET['per_page'])) : 15;
    $offset = ($page - 1) * $limit;

    // Total count for current user
    $countStmt = $db->prepare("
        SELECT COUNT(*) 
        FROM notifications 
        WHERE notifiable_type = 'App\\\\Models\\\\User' 
          AND notifiable_id = :user_id
    ");
    $countStmt->execute(['user_id' => $userId]);
    $total = (int)$countStmt->fetchColumn();
    $lastPage = $total > 0 ? (int)ceil($total / $limit) : 1;

    // Unread count
    $unreadCount = getUnreadNotificationCount($db, $userId);

    // Fetch notifications
    $stmt = $db->prepare("
        SELECT id, type, notifiable_type, notifiable_id, data, read_at, created_at, updated_at
        FROM notifications 
        WHERE notifiable_type = 'App\\\\Models\\\\User' 
          AND notifiable_id = :user_id
        ORDER BY created_at DESC 
        LIMIT :limit OFFSET :offset
    ");
    $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Decode JSON in `data` column
    $notifications = array_map(function($row) {
        $decodedData = json_decode($row['data'], true);
        $row['data'] = $decodedData !== null ? $decodedData : $row['data'];
        return $row;
    }, $rows);

    echo json_encode([
        'data' => $notifications,
        'unread_count' => $unreadCount,
        'total' => $total,
        'current_page' => $page,
        'last_page' => $lastPage,
        'per_page' => $limit
    ]);
});

/**
 * GET /api/notifications/unread-count
 */
Router::get('/api/notifications/unread-count', function() {
    $user = Auth::user();
    $userId = $user['user_id'];
    $db = Database::getConnection();

    $unreadCount = getUnreadNotificationCount($db, $userId);

    echo json_encode([
        'unread_count' => $unreadCount
    ]);
});

/**
 * PATCH /api/notifications/{id}/read
 */
Router::patch('/api/notifications/{id}/read', function($id) {
    $user = Auth::user();
    $userId = $user['user_id'];
    $db = Database::getConnection();

    // Verify ownership and check current state
    $checkStmt = $db->prepare("
        SELECT id, read_at 
        FROM notifications 
        WHERE id = :id 
          AND notifiable_type = 'App\\\\Models\\\\User' 
          AND notifiable_id = :user_id
        LIMIT 1
    ");
    $checkStmt->execute([
        'id' => $id,
        'user_id' => $userId
    ]);
    $notification = $checkStmt->fetch(PDO::FETCH_ASSOC);

    if (!$notification) {
        http_response_code(404);
        echo json_encode(['message' => 'Notification not found']);
        return;
    }

    if ($notification['read_at'] === null) {
        $updateStmt = $db->prepare("
            UPDATE notifications 
            SET read_at = NOW(), updated_at = NOW() 
            WHERE id = :id 
              AND notifiable_type = 'App\\\\Models\\\\User' 
              AND notifiable_id = :user_id
        ");
        $updateStmt->execute([
            'id' => $id,
            'user_id' => $userId
        ]);
    }

    $unreadCount = getUnreadNotificationCount($db, $userId);

    echo json_encode([
        'message' => 'Notification marked as read',
        'id' => $id,
        'unread_count' => $unreadCount
    ]);
});

/**
 * POST /api/notifications/mark-all-read
 */
Router::post('/api/notifications/mark-all-read', function() {
    $user = Auth::user();
    $userId = $user['user_id'];
    $db = Database::getConnection();

    $stmt = $db->prepare("
        UPDATE notifications 
        SET read_at = NOW(), updated_at = NOW() 
        WHERE notifiable_type = 'App\\\\Models\\\\User' 
          AND notifiable_id = :user_id 
          AND read_at IS NULL
    ");
    $stmt->execute(['user_id' => $userId]);

    echo json_encode([
        'message' => 'All notifications marked as read',
        'unread_count' => 0
    ]);
});
