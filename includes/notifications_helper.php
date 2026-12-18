<?php
/**
 * StickyFlow Notification Center PHP Helper (WP-04 / Member 4)
 * Branch: feat/m4-team-alerts | Spec: docs/work-packages/Member_4_Team_Invitations_And_Notifications.pdf
 *
 * Called automatically by includes/header.php on every authenticated page render.
 * TODO (Member 4): Query `project_invitations` (JOIN `projects` WHERE recipient_email = $user['email']
 *                  AND status = 'pending') and unread `notifications` (WHERE user_id = $user['id'] AND is_read = 0)
 *                  to populate live unread badge counts and dropdown items.
 */

function getUserNotificationsData(PDO $pdo, array $user): array {
    return [
        'unread_count' => 0,
        'has_pending_invitation' => false,
        'invitation' => null,
        'notifications' => [],
    ];
}
