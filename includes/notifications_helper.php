<?php
/**
 * StickyFlow Notification Center PHP Helper (WP-04 / Member 4)
 * Reads unread notifications and pending project invitations directly via PDO for header.php.
 */

function getUserNotificationsData(PDO $pdo, array $user): array {
    $userId = (int)$user['id'];
    $userEmail = $user['email'];

    $stmtInv = $pdo->prepare("
        SELECT pi.*, p.title AS project_title, p.description AS project_description, p.manager_name
        FROM `project_invitations` pi
        JOIN `projects` p ON p.id = pi.project_id
        WHERE pi.recipient_email = ? AND pi.status = 'pending'
        ORDER BY pi.created_at DESC
        LIMIT 1
    ");
    $stmtInv->execute([$userEmail]);
    $invitation = $stmtInv->fetch();

    $stmtNotif = $pdo->prepare("
        SELECT * FROM `notifications`
        WHERE user_id = ? AND is_read = 0
        ORDER BY created_at DESC
        LIMIT 8
    ");
    $stmtNotif->execute([$userId]);
    $notifications = $stmtNotif->fetchAll();

    $unreadCount = ($invitation ? 1 : 0) + count($notifications);

    return [
        'unread_count' => $unreadCount,
        'has_pending_invitation' => (bool)$invitation,
        'invitation' => $invitation ?: null,
        'notifications' => $notifications,
    ];
}
