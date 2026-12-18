<?php
/**
 * StickyFlow Notification Center PHP Helper (WP-04 / Member 4)
 * Reads unread notifications and pending project invitations directly via PDO for header.php.
 */

function getUserNotificationsData(PDO $pdo, array $user): array {
    $userId = (int)$user['id'];
    $userEmail = $user['email'];

    $stmtInv = $pdo->prepare("
        SELECT pi.*, p.title AS project_title, p.description AS project_description, p.manager_name,
               st.name AS sub_team_name, st.color AS sub_team_color
        FROM `project_invitations` pi
        JOIN `projects` p ON p.id = pi.project_id
        LEFT JOIN `sub_teams` st ON st.id = pi.sub_team_id
        WHERE LOWER(pi.recipient_email) = LOWER(?) AND pi.status = 'pending'
        ORDER BY pi.created_at DESC
        LIMIT 5
    ");
    $stmtInv->execute([$userEmail]);
    $invitations = $stmtInv->fetchAll();

    $stmtNotif = $pdo->prepare("
        SELECT * FROM `notifications`
        WHERE user_id = ? AND is_read = 0
        ORDER BY created_at DESC
        LIMIT 8
    ");
    $stmtNotif->execute([$userId]);
    $notifications = $stmtNotif->fetchAll();

    $unreadCount = count($invitations) + count($notifications);

    return [
        'unread_count' => $unreadCount,
        'has_pending_invitation' => !empty($invitations),
        'invitation' => $invitations[0] ?? null,
        'invitations' => $invitations,
        'notifications' => $notifications,
    ];
}
