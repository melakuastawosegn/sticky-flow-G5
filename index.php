<?php
/**
 * StickyFlow Entry Router (WP-01 / Member 1)
 * Branch: feat/m1-auth | Spec: docs/work-packages/Member_1_Authentication_And_Workspace_Shell.pdf
 */
require_once __DIR__ . '/config/database.php';

$joinId = isset($_GET['join']) ? (int)$_GET['join'] : 0;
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
