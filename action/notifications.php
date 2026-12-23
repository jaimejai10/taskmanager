<?php
declare(strict_types=1);
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
require_once dirname(__DIR__) . '/DB_connection.php';

function notification_response(bool $ok, array $data = [], int $status = 200): void {
    http_response_code($status);
    echo json_encode(['ok' => $ok] + $data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$userId = (int)($_SESSION['user_id'] ?? 0);
if ($userId <= 0) notification_response(false, ['message' => 'Please sign in again.'], 401);
if (!isset($conn) || !($conn instanceof PDO)) notification_response(false, ['message' => 'Database connection unavailable.'], 500);
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$conn->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $countStmt = $conn->prepare('SELECT COUNT(*) FROM notifications WHERE recipient_user_id = ? AND is_read = 0');
        $countStmt->execute([$userId]);
        $unreadCount = (int)$countStmt->fetchColumn();
        $listStmt = $conn->prepare('SELECT notification_id, task_id, notification_type, title, message, link, is_read, created_at FROM notifications WHERE recipient_user_id = ? ORDER BY created_at DESC, notification_id DESC LIMIT 30');
        $listStmt->execute([$userId]);
        notification_response(true, ['unread_count' => $unreadCount, 'notifications' => $listStmt->fetchAll(PDO::FETCH_ASSOC)]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') notification_response(false, ['message' => 'Method not allowed.'], 405);
    $submittedToken = (string)($_POST['csrf_token'] ?? '');
    $sessionToken = (string)($_SESSION['csrf_token'] ?? '');
    if ($sessionToken === '' || !hash_equals($sessionToken, $submittedToken)) {
        notification_response(false, ['message' => 'Security token expired. Refresh the page.'], 403);
    }

    $action = (string)($_POST['action'] ?? '');
    if ($action === 'mark_read') {
        $notificationId = filter_var($_POST['notification_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$notificationId || $notificationId <= 0) notification_response(false, ['message' => 'Invalid notification.'], 422);
        $stmt = $conn->prepare('UPDATE notifications SET is_read = 1, read_at = COALESCE(read_at, NOW()) WHERE notification_id = ? AND recipient_user_id = ?');
        $stmt->execute([$notificationId, $userId]);
        notification_response(true, ['message' => 'Notification marked as read.']);
    }
    if ($action === 'mark_all_read') {
        $stmt = $conn->prepare('UPDATE notifications SET is_read = 1, read_at = NOW() WHERE recipient_user_id = ? AND is_read = 0');
        $stmt->execute([$userId]);
        notification_response(true, ['message' => 'All notifications marked as read.']);
    }
    notification_response(false, ['message' => 'Unknown action.'], 400);
} catch (Throwable $e) {
    error_log('MIS notifications endpoint: ' . $e->getMessage());
    notification_response(false, ['message' => 'Unable to process notifications right now.'], 500);
}
