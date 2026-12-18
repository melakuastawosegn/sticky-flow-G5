<?php
/**
 * StickyFlow User Logout (WP-01 / Member 1)
 * Implements FR-003 (Session Destruction & Redirect to Sign In).
 */

require_once __DIR__ . '/config/database.php';

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
}
session_destroy();

session_start();
setFlash('You have signed out cleanly.', 'success');
redirect('login.php');
