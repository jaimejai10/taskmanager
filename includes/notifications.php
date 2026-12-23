<?php
/**
 * MIS Helpdesk in-app notification helpers.
 * Requires a PDO connection and the notifications table schema currently in use.
 */
function notify_user(
    PDO $db,
    int $recipientUserId,
    ?int $taskId,
    string $type,
    string $title,
    string $message,
    ?string $link = null,
    ?string $eventKey = null
): void {
    if ($recipientUserId <= 0) return;

    $sql = "INSERT IGNORE INTO notifications
        (recipient_user_id, task_id, notification_type, title, message, link, event_key)
        VALUES (:recipient, :task, :type, :title, :message, :link, :event_key)";
    $stmt = $db->prepare($sql);
    $stmt->execute([
        ':recipient' => $recipientUserId,
        ':task' => $taskId,
        ':type' => $type,
        ':title' => $title,
        ':message' => $message,
        ':link' => $link,
        ':event_key' => $eventKey,
    ]);
}

/** Notify every active account matching one of the supplied roles. */
function notify_users_by_role(
    PDO $db,
    array $roles,
    ?int $taskId,
    string $type,
    string $title,
    string $message,
    ?string $link = null,
    ?string $eventKeyPrefix = null
): void {
    $roles = array_values(array_unique(array_filter(array_map(
        static fn($role) => strtolower(trim((string)$role)), $roles
    ))));
    if (!$roles) return;

    $placeholders = implode(',', array_fill(0, count($roles), '?'));
    $stmt = $db->prepare("SELECT user_id FROM users WHERE LOWER(role) IN ($placeholders)");
    $stmt->execute($roles);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $recipientId) {
        $recipientId = (int)$recipientId;
        $eventKey = $eventKeyPrefix !== null
            ? $eventKeyPrefix . ':user:' . $recipientId
            : null;
        notify_user($db, $recipientId, $taskId, $type, $title, $message, $link, $eventKey);
    }
}
