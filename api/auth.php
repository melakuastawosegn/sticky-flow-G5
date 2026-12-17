<?php
/**
 * StickyFlow REST API — Authentication & Session Security (WP-01 / Member 1)
 * Branch: feat/m1-auth
 * SRS Scope: FR-001 (Register), FR-002 (Login), FR-003 (Forgot Password & Logout), NFR-009, NFR-012
 * Test Cases: TC-001, TC-002, TC-003
 */

require_once __DIR__ . '/../config/database.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? '';

if ($method === 'GET' && $action === 'check') {
    $user = getAuthUser();
    jsonResponse([
        'success' => true,
        'authenticated' => $user !== null,
        'user' => $user,
        'starter_stub' => true,
    ]);
}

// TODO (Member 1 / feat/m1-auth): Implement register, login, forgot_password, and logout actions
// according to docs/work-packages/Member_1_Authentication_And_Workspace_Shell.pdf.
jsonResponse([
    'success' => false,
    'error' => "TODO (Member 1): Implement POST api/auth.php?action={$action} on branch feat/m1-auth.",
], 501);
