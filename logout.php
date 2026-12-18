<?php
/**
 * StickyFlow Sign Out Handler (WP-01 / Member 1)
 * Branch: feat/m1-auth | Spec: docs/work-packages/Member_1_Authentication_And_Workspace_Shell.pdf
 */
require_once __DIR__ . '/config/database.php';

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
}
session_destroy();

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
setFlash('Signed out safely. See you next sprint!', 'success');
redirect('login.php');
