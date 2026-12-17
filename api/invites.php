<?php
/**
 * StickyFlow REST API — Team Directory & Role-Based Invitations (WP-04 / Member 4)
 * Branch: feat/m4-team-alerts
 * SRS Scope: FR-012 (PM RBAC 403), FR-013 (Single & Batch Invites), FR-014 (Join Link & Directory), FR-016 (Accept/Reject)
 * Test Cases: TC-012, TC-013, TC-014, TC-016
 */

require_once __DIR__ . '/../config/database.php';

$user = requireAuth();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// TODO (Member 4 / feat/m4-team-alerts): Implement GET directory/join_link, POST single/batch PM invites,
// POST ?action=accept / ?action=reject transactions, and DELETE ?id= PM-only member removal.
// Reference: docs/work-packages/Member_4_Team_Invitations_And_Notifications.pdf
jsonResponse([
    'success' => false,
    'error' => "TODO (Member 4): Implement {$method} api/invites.php on branch feat/m4-team-alerts.",
], 501);
