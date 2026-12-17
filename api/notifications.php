<?php
/**
 * StickyFlow REST API — Notification Center & Bell Popover Alerts (WP-04 / Member 4)
 * Branch: feat/m4-team-alerts
 * SRS Scope: FR-015 (In-App Notification Center & Demo Alert Trigger) + WIP Timeout Feeds
 * Test Cases: TC-015
 */

require_once __DIR__ . '/../config/database.php';

$user = requireAuth();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// TODO (Member 4 / feat/m4-team-alerts): Implement GET unread alerts + pending invitation payload,
// and POST ?action=demo / ?action=mark_read.
// Reference: docs/work-packages/Member_4_Team_Invitations_And_Notifications.pdf
jsonResponse([
    'success' => false,
    'error' => "TODO (Member 4): Implement {$method} api/notifications.php on branch feat/m4-team-alerts.",
], 501);
