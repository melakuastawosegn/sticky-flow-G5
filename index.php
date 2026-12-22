<?php
// StickyFlow Entry Point: routes users to invitation_review.php, dashboard.php, or login.php

require_once __DIR__ . '/config/database.php';

$inviteId = 0;
if (isset($_GET['invite'])) {
    $inviteId = (int)$_GET['invite'];
}
$joinId = 0;
if (isset($_GET['join'])) {
    $joinId = (int)$_GET['join'];
}

$query = '';
if ($inviteId > 0 && $joinId > 0) {
    $query = "?invite={$inviteId}&join={$joinId}";
} elseif ($inviteId > 0) {
    $query = "?invite={$inviteId}";
} elseif ($joinId > 0) {
    $query = "?join={$joinId}";
}

$user = getAuthUser();
if ($user) {
    if ($inviteId > 0) {
        redirect("invitation_review.php?id={$inviteId}");
    }
    if ($joinId > 0) {
        redirect("invitation_review.php?join={$joinId}");
    }
    redirect('dashboard.php');
}

redirect('login.php' . $query);
