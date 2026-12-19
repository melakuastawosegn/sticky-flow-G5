<?php
/**
 * StickyFlow Entry Point (WP-01 / Member 1)
 * Routes visitors cleanly to invitation_review.php, dashboard.php, or login.php.
 */

require_once __DIR__ . '/config/database.php';

$joinId = 0;
if (isset($_GET['join'])) {
    $joinId = (int)$_GET['join'];
}
$user = getAuthUser();

if ($user) {
    if ($joinId > 0) {
        redirect("invitation_review.php?join={$joinId}");
    }
    redirect('dashboard.php');
}

if ($joinId > 0) {
    redirect("login.php?join={$joinId}");
}
redirect('login.php');
