<?php
declare(strict_types=1);

/**
 * api/notifications.php
 * JSON API for the top-bar Notification Bell & Inbox.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/notifications.php';

header('Content-Type: application/json; charset=utf-8');

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit();
}

$userId = (int)($_SESSION['user_id'] ?? 0);
$role = strtolower(trim((string)($_SESSION['role'] ?? 'employer')));
$action = $_GET['action'] ?? ($_POST['action'] ?? 'list');
$driver = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
$isPg = in_array($driver, ['pgsql', 'postgres', 'postgresql'], true);
$trueVal = $isPg ? 'TRUE' : '1';

try {
    if ($action === 'mark_read') {
        $id = (int)($_POST['id'] ?? ($_GET['id'] ?? 0));
        if ($id > 0) {
            $stmt = $pdo->prepare("UPDATE notifications SET is_read = {$trueVal} WHERE id = ?");
            $stmt->execute([$id]);
        }
        echo json_encode([
            'success' => true,
            'unread_count' => getUnreadNotificationsCount($pdo, $userId, $role),
        ]);
        exit();
    }

    if ($action === 'mark_all_read') {
        if (in_array($role, ['admin', 'super_admin'], true)) {
            $stmt = $pdo->prepare("UPDATE notifications SET is_read = {$trueVal} WHERE user_id = ? OR user_id IS NULL");
            $stmt->execute([$userId]);
        } else {
            $stmt = $pdo->prepare("UPDATE notifications SET is_read = {$trueVal} WHERE user_id = ? OR LOWER(COALESCE(role_target, '')) = ?");
            $stmt->execute([$userId, $role]);
        }
        echo json_encode(['success' => true, 'unread_count' => 0]);
        exit();
    }

    // Default: sync operational alerts & return list
    $forceSync = !empty($_GET['refresh']);
    syncOperationalNotifications($pdo, $forceSync);
    $items = getUserNotifications($pdo, $userId, $role, 20);
    $unread = getUnreadNotificationsCount($pdo, $userId, $role);

    echo json_encode([
        'success' => true,
        'unread_count' => $unread,
        'notifications' => $items,
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
