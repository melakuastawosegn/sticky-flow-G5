<?php
// StickyFlow Team Directory, Custom Sub-Teams & Role-Based Leadership

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/mail_helper.php';

$pdo = getDbConnection();
$user = requireAuth();
$userId = (int)$user['id'];

$projectId = (int)($_GET['project_id'] ?? ($_POST['project_id'] ?? 0));
if ($projectId <= 0) {
    $projectId = findDefaultProjectId($pdo, $user);
}
if ($projectId <= 0) {
    setFlash('Select or create a project first to manage its team.', 'error');
    redirect('dashboard.php');
}

$project = checkProjectAccess($pdo, $projectId, $user);
if (!$project) {
    denyAccess('403 Forbidden • Project Access Denied', 'You do not have permission to view this project team.', 403);
}

$roleCtx = $project['role_ctx'];
$isPm = (bool)$roleCtx['is_pm'];
$isLeader = (bool)$roleCtx['is_leader'];
$ledSubTeamIds = $roleCtx['led_sub_team_ids'];
$subTeams = $roleCtx['sub_teams'];
$subTeamsById = $roleCtx['sub_teams_by_id'];

// Sync access_role between 'leader' and 'member' based on remaining led sub-teams
function syncMemberAccessRoleFromLeadership(PDO $pdo, int $projectId, int $managerId, int $targetUserId): void {
    if ($targetUserId <= 0 || $targetUserId === $managerId) {
        return;
    }
    $stmtCnt = $pdo->prepare("SELECT COUNT(*) FROM `sub_teams` WHERE `project_id` = ? AND `leader_user_id` = ?");
    $stmtCnt->execute([$projectId, $targetUserId]);
    $leadsCount = (int)$stmtCnt->fetchColumn();
    $newRole = 'member';
    if ($leadsCount > 0) {
        $newRole = 'leader';
    }
    $pdo->prepare("UPDATE `project_members` SET `access_role` = ? WHERE `project_id` = ? AND `user_id` = ? AND `access_role` != 'pm'")
        ->execute([$newRole, $projectId, $targetUserId]);
}

function sendLeaderNotification(PDO $pdo, int $targetUserId, int $projectId, string $senderName, string $message, string $badgeTitle): void {
    $pdo->prepare("
        INSERT INTO `notifications` (`user_id`, `sender_name`, `project_id`, `title`, `message`, `offered_role`, `is_read`)
        VALUES (?, ?, ?, 'Assigned Sub-Team Leader', ?, ?, 0)
    ")->execute([$targetUserId, $senderName, $projectId, $message, $badgeTitle]);
}

function dispatchInvitationRecord(
    PDO $pdo,
    array $project,
    array $inviterUser,
    string $email,
    string $name,
    string $role,
    string $note,
    ?int $subTeamId = null,
    string $subTeamName = 'General',
    string $invitedAccessRole = 'member'
): array {
    $avatarColors = ['#5795d6', '#5ca980', '#eeaf48', '#a575ca', '#d9534f', '#235c47'];
    $color = $avatarColors[array_rand($avatarColors)];

    $stmtUser = $pdo->prepare("SELECT `id` FROM `users` WHERE LOWER(`email`) = LOWER(?) LIMIT 1");
    $stmtUser->execute([$email]);
    $targetUserId = $stmtUser->fetchColumn();

    $accessRole = 'member';
    if ($invitedAccessRole === 'leader' && $subTeamId !== null) {
        $accessRole = 'leader';
    }

    $memberUserId = null;
    if ($targetUserId) {
        $memberUserId = (int)$targetUserId;
    }

    $projectDueDate = null;
    if (!empty($project['due_date'])) {
        $projectDueDate = $project['due_date'];
    }
    $projectDuration = '3 Months';
    if (!empty($project['duration'])) {
        $projectDuration = $project['duration'];
    }
    $projectSprints = '6 Bi-weekly Sprints';
    if (!empty($project['sprints'])) {
        $projectSprints = $project['sprints'];
    }

    $pdo->prepare("
        INSERT INTO `project_members` (`project_id`, `user_id`, `sub_team_id`, `name`, `email`, `role`, `access_role`, `status`, `avatar_color`)
        VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', ?)
    ")->execute([(int)$project['id'], $memberUserId, $subTeamId, $name, $email, $role, $accessRole, $color]);

    $fallbackNote = 'You have been invited to join ' . $subTeamName . ' on ' . $project['title'] . '.';
    $finalNote = $fallbackNote;
    if ($note !== '') {
        $finalNote = $note;
    }
    $pdo->prepare("
        INSERT INTO `project_invitations` (`project_id`, `sub_team_id`, `sender_id`, `sender_name`, `recipient_email`, `role`, `invited_access_role`, `duration`, `sprints`, `start_date`, `due_date`, `note`, `status`)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), ?, ?, 'pending')
    ")->execute([
        (int)$project['id'],
        $subTeamId,
        (int)$inviterUser['id'],
        $inviterUser['name'],
        $email,
        $role,
        $accessRole,
        $projectDuration,
        $projectSprints,
        $projectDueDate,
        $finalNote,
    ]);
    $invitationId = (int)$pdo->lastInsertId();

    if ($targetUserId) {
        if ($accessRole === 'leader') {
            $roleSummary = "{$role} • {$subTeamName} Leader";
            $leaderTag = ' [Sub-Team Leader]';
        } else {
            $roleSummary = "{$role} • {$subTeamName}";
            $leaderTag = '';
        }
        $pdo->prepare("
            INSERT INTO `notifications` (`user_id`, `sender_name`, `project_id`, `title`, `message`, `offered_role`, `is_read`)
            VALUES (?, ?, ?, 'Project Invitation', ?, ?, 0)
        ")->execute([
            (int)$targetUserId,
            $inviterUser['name'],
            (int)$project['id'],
            "{$inviterUser['name']} invited you to join {$project['title']} ({$subTeamName}) as {$role}{$leaderTag}.",
            $roleSummary,
        ]);
    }

    $actionUrl = appUrl("index.php?invite={$invitationId}&join=" . (int)$project['id']);
    $mailResult = sendProjectInvitationEmail(
        $email,
        $name,
        $inviterUser['name'],
        $project['title'],
        $role,
        $subTeamName,
        $accessRole,
        $finalNote,
        $actionUrl
    );

    $mailError = '';
    if (!empty($mailResult['error'])) {
        $mailError = (string)$mailResult['error'];
    }

    return [
        'invitation_id' => $invitationId,
        'action_url' => $actionUrl,
        'email_sent' => !empty($mailResult['ok']),
        'configured' => !empty($mailResult['configured']),
        'error' => $mailError,
    ];
}

// Handle POST actions for custom sub-teams, leadership, and invitations
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $teamRedirect = "team.php?project_id={$projectId}";
    verifyCsrfOrFail($teamRedirect, 'Back to Team');

    $pmOnlyActions = ['create_subteam', 'assign_subteam_leader', 'delete_subteam', 'assign_member_subteam', 'remove_member'];
    if (in_array($action, $pmOnlyActions, true) && !$isPm) {
        denyAccess('403 Forbidden • PM Permission Required', 'Only the Project Manager can manage custom sub-teams, assign leaders, or remove collaborators.', 403, $teamRedirect, 'Back to Team');
    }

    if ($action === 'create_subteam') {
        $name = trim($_POST['subteam_name'] ?? '');
        $description = trim($_POST['subteam_desc'] ?? '');
        $allowedColors = ['#235c47', '#5795d6', '#5ca980', '#a575ca', '#eeaf48', '#d9534f'];
        $color = '#235c47';
        if (in_array($_POST['subteam_color'] ?? '', $allowedColors, true)) {
            $color = $_POST['subteam_color'];
        }
        $leaderMemberId = (int)($_POST['leader_member_id'] ?? 0);

        if ($name === '') {
            setFlash('Sub-team name is required (e.g., Frontend, Backend, Authentication, or custom track).', 'error');
            redirect($teamRedirect);
        }

        $leaderUserId = null;
        $leaderName = null;
        $leaderMemRow = null;
        if ($leaderMemberId > 0) {
            $stmtL = $pdo->prepare("SELECT * FROM `project_members` WHERE `id` = ? AND `project_id` = ? AND `status` = 'active' AND `user_id` IS NOT NULL LIMIT 1");
            $stmtL->execute([$leaderMemberId, $projectId]);
            $leaderMemRow = $stmtL->fetch();
            if (!$leaderMemRow) {
                setFlash('Selected Sub-Team Leader must be an active registered member of this project.', 'error');
                redirect($teamRedirect);
            }
            $leaderUserId = (int)$leaderMemRow['user_id'];
            $leaderName = $leaderMemRow['name'];
        }

        try {
            $descValue = null;
            if ($description !== '') {
                $descValue = $description;
            }
            $stmtIns = $pdo->prepare("INSERT INTO `sub_teams` (`project_id`, `name`, `description`, `color`, `leader_user_id`, `leader_name`) VALUES (?, ?, ?, ?, ?, ?)");
            $stmtIns->execute([$projectId, $name, $descValue, $color, $leaderUserId, $leaderName]);
            $newSubTeamId = (int)$pdo->lastInsertId();

            if ($leaderMemRow) {
                $newRole = 'leader';
                if ((int)$leaderMemRow['user_id'] === (int)$project['manager_id']) {
                    $newRole = 'pm';
                }
                $pdo->prepare("UPDATE `project_members` SET `sub_team_id` = ?, `access_role` = ? WHERE `id` = ?")
                    ->execute([$newSubTeamId, $newRole, (int)$leaderMemRow['id']]);
                if ($leaderUserId !== $userId) {
                    sendLeaderNotification($pdo, $leaderUserId, $projectId, $user['name'], "{$user['name']} assigned you as Leader of the {$name} sub-team on {$project['title']}.", "{$name} Leader");
                }
            }

            if ($leaderName) {
                $detail = "Created custom sub-team \"{$name}\" led by {$leaderName}";
                $flashMsg = "Custom sub-team \"{$name}\" created with {$leaderName} as Leader.";
            } else {
                $detail = "Created custom sub-team \"{$name}\"";
                $flashMsg = "Custom sub-team \"{$name}\" created.";
            }
            logActivity($pdo, $projectId, $user['name'], 'subteam_created', $detail);
            setFlash($flashMsg, 'success');
        } catch (PDOException $ex) {
            if ((string)$ex->getCode() === '23000') {
                setFlash("A sub-team named \"{$name}\" already exists on this board.", 'error');
            } else {
                setFlash('Could not create sub-team: ' . $ex->getMessage(), 'error');
            }
        }
        redirect($teamRedirect);
    }

    if ($action === 'assign_subteam_leader') {
        $subTeamId = (int)($_POST['sub_team_id'] ?? 0);
        $leaderMemberId = (int)($_POST['leader_member_id'] ?? 0);
        $stmtSt = $pdo->prepare("SELECT * FROM `sub_teams` WHERE `id` = ? AND `project_id` = ? LIMIT 1");
        $stmtSt->execute([$subTeamId, $projectId]);
        $targetSt = $stmtSt->fetch();
        if (!$targetSt) {
            setFlash('Sub-team not found.', 'error');
            redirect($teamRedirect);
        }

        $oldLeaderUserId = 0;
        if ($targetSt['leader_user_id'] !== null) {
            $oldLeaderUserId = (int)$targetSt['leader_user_id'];
        }

        if ($leaderMemberId <= 0) {
            $pdo->prepare("UPDATE `sub_teams` SET `leader_user_id` = NULL, `leader_name` = NULL WHERE `id` = ?")->execute([$subTeamId]);
            if ($oldLeaderUserId > 0) {
                syncMemberAccessRoleFromLeadership($pdo, $projectId, (int)$project['manager_id'], $oldLeaderUserId);
            }
            logActivity($pdo, $projectId, $user['name'], 'subteam_leader_cleared', "Cleared leader assignment on {$targetSt['name']}");
            setFlash("Cleared leader assignment for {$targetSt['name']}.", 'success');
            redirect($teamRedirect);
        }

        $stmtMemRow = $pdo->prepare("SELECT * FROM `project_members` WHERE `id` = ? AND `project_id` = ? AND `status` = 'active' AND `user_id` IS NOT NULL LIMIT 1");
        $stmtMemRow->execute([$leaderMemberId, $projectId]);
        $memRow = $stmtMemRow->fetch();
        if (!$memRow) {
            setFlash('Sub-Team Leader must be an active team member.', 'error');
            redirect($teamRedirect);
        }

        $newLeaderUserId = (int)$memRow['user_id'];
        $pdo->prepare("UPDATE `sub_teams` SET `leader_user_id` = ?, `leader_name` = ? WHERE `id` = ?")
            ->execute([$newLeaderUserId, $memRow['name'], $subTeamId]);

        $newRole = 'leader';
        if ($newLeaderUserId === (int)$project['manager_id']) {
            $newRole = 'pm';
        }
        $pdo->prepare("UPDATE `project_members` SET `sub_team_id` = COALESCE(`sub_team_id`, ?), `access_role` = ? WHERE `id` = ?")
            ->execute([$subTeamId, $newRole, (int)$memRow['id']]);
        if (empty($memRow['sub_team_id'])) {
            $pdo->prepare("UPDATE `project_members` SET `sub_team_id` = ? WHERE `id` = ?")->execute([$subTeamId, (int)$memRow['id']]);
        }

        if ($oldLeaderUserId > 0 && $oldLeaderUserId !== $newLeaderUserId) {
            syncMemberAccessRoleFromLeadership($pdo, $projectId, (int)$project['manager_id'], $oldLeaderUserId);
        }

        if ($newLeaderUserId !== $userId) {
            sendLeaderNotification($pdo, $newLeaderUserId, $projectId, $user['name'], "{$user['name']} promoted you to Sub-Team Leader for {$targetSt['name']} on {$project['title']}.", "{$targetSt['name']} Leader");
        }

        logActivity($pdo, $projectId, $user['name'], 'subteam_leader_assigned', "Assigned {$memRow['name']} as Leader of {$targetSt['name']}");
        setFlash("{$memRow['name']} is now Leader of {$targetSt['name']}.", 'success');
        redirect($teamRedirect);
    }

    if ($action === 'delete_subteam') {
        $subTeamId = (int)($_POST['sub_team_id'] ?? 0);
        $stmtSt = $pdo->prepare("SELECT * FROM `sub_teams` WHERE `id` = ? AND `project_id` = ? LIMIT 1");
        $stmtSt->execute([$subTeamId, $projectId]);
        $targetSt = $stmtSt->fetch();
        if ($targetSt) {
            $oldLeaderId = 0;
            if ($targetSt['leader_user_id'] !== null) {
                $oldLeaderId = (int)$targetSt['leader_user_id'];
            }
            $pdo->prepare("DELETE FROM `sub_teams` WHERE `id` = ? AND `project_id` = ?")->execute([$subTeamId, $projectId]);
            if ($oldLeaderId > 0) {
                syncMemberAccessRoleFromLeadership($pdo, $projectId, (int)$project['manager_id'], $oldLeaderId);
            }
            logActivity($pdo, $projectId, $user['name'], 'subteam_deleted', "Removed custom sub-team \"{$targetSt['name']}\" (tasks/members kept in General)");
            setFlash("Sub-team \"{$targetSt['name']}\" removed. Tasks & members moved to General.", 'success');
        }
        redirect($teamRedirect);
    }

    if ($action === 'assign_member_subteam') {
        $memberId = (int)($_POST['member_id'] ?? 0);
        $targetSubTeamId = (int)($_POST['sub_team_id'] ?? 0);
        $targetTier = 'member';
        if (($_POST['access_role'] ?? 'member') === 'leader') {
            $targetTier = 'leader';
        }

        $stmtMemRow = $pdo->prepare("SELECT * FROM `project_members` WHERE `id` = ? AND `project_id` = ? LIMIT 1");
        $stmtMemRow->execute([$memberId, $projectId]);
        $memRow = $stmtMemRow->fetch();
        if (!$memRow) {
            setFlash('Member record not found.', 'error');
            redirect($teamRedirect);
        }

        if ($targetSubTeamId > 0 && !isset($subTeamsById[$targetSubTeamId])) {
            setFlash('Invalid sub-team selected.', 'error');
            redirect($teamRedirect);
        }
        $subTeamVal = null;
        if ($targetSubTeamId > 0) {
            $subTeamVal = $targetSubTeamId;
        }
        $memUserId = 0;
        if ($memRow['user_id'] !== null) {
            $memUserId = (int)$memRow['user_id'];
        }

        if ($targetTier === 'leader' && ($subTeamVal === null || $memUserId <= 0 || $memRow['status'] !== 'active')) {
            setFlash('To assign a Sub-Team Leader, select a sub-team for an active registered member.', 'error');
            redirect($teamRedirect);
        }

        if ($memUserId === (int)$project['manager_id']) {
            $pdo->prepare("UPDATE `project_members` SET `sub_team_id` = ?, `access_role` = 'pm' WHERE `id` = ?")->execute([$subTeamVal, $memberId]);
            setFlash('Updated Project Manager track affiliation.', 'success');
            redirect($teamRedirect);
        }

        if ($targetTier === 'leader') {
            $oldLeaderId = $subTeamsById[$subTeamVal]['leader_user_id'] ?? null;
            $pdo->prepare("UPDATE `sub_teams` SET `leader_user_id` = ?, `leader_name` = ? WHERE `id` = ? AND `project_id` = ?")
                ->execute([$memUserId, $memRow['name'], $subTeamVal, $projectId]);
            $pdo->prepare("UPDATE `project_members` SET `sub_team_id` = ?, `access_role` = 'leader' WHERE `id` = ?")
                ->execute([$subTeamVal, $memberId]);
            if ($oldLeaderId && (int)$oldLeaderId !== $memUserId) {
                syncMemberAccessRoleFromLeadership($pdo, $projectId, (int)$project['manager_id'], (int)$oldLeaderId);
            }
            $stName = $subTeamsById[$subTeamVal]['name'];
            setFlash("{$memRow['name']} assigned to {$stName} as Sub-Team Leader.", 'success');
        } else {
            if ($memUserId > 0) {
                $pdo->prepare("UPDATE `sub_teams` SET `leader_user_id` = NULL, `leader_name` = NULL WHERE `project_id` = ? AND `leader_user_id` = ?")
                    ->execute([$projectId, $memUserId]);
            }
            $pdo->prepare("UPDATE `project_members` SET `sub_team_id` = ?, `access_role` = 'member' WHERE `id` = ?")
                ->execute([$subTeamVal, $memberId]);
            $stName = 'General / Shared';
            if ($subTeamVal) {
                $stName = $subTeamsById[$subTeamVal]['name'];
            }
            setFlash("{$memRow['name']} assigned to {$stName} (Member).", 'success');
        }
        redirect($teamRedirect);
    }

    if ($action === 'remove_member') {
        $memberId = (int)($_POST['member_id'] ?? 0);
        if ($memberId > 0) {
            $stmtM = $pdo->prepare("SELECT * FROM `project_members` WHERE `id` = ? AND `project_id` = ? LIMIT 1");
            $stmtM->execute([$memberId, $projectId]);
            $mRow = $stmtM->fetch();
            if ($mRow && ((int)($mRow['user_id'] ?? 0) !== $userId)) {
                if (!empty($mRow['user_id'])) {
                    $pdo->prepare("UPDATE `sub_teams` SET `leader_user_id` = NULL, `leader_name` = NULL WHERE `project_id` = ? AND `leader_user_id` = ?")
                        ->execute([$projectId, (int)$mRow['user_id']]);
                }
                $pdo->prepare("DELETE FROM `project_members` WHERE `id` = ? AND `project_id` = ?")->execute([$memberId, $projectId]);
                setFlash('Team member removed', 'success');
            }
        }
        redirect($teamRedirect);
    }

    if (in_array($action, ['invite_single', 'invite_batch', 'resend_invite'], true)) {
        if (!$isPm && !$isLeader) {
            denyAccess('403 Forbidden • Invitation Permission Required', 'Only the Project Manager or a Sub-Team Leader can send invitations.', 403, $teamRedirect, 'Back to Team');
        }

        if ($action === 'resend_invite') {
            $email = strtolower(trim($_POST['email'] ?? ''));
            if ($email !== '') {
                $stmtMemCheck = $pdo->prepare("
                    SELECT pm.sub_team_id, pm.name, pm.role, pm.access_role, st.name AS sub_team_name
                    FROM `project_members` pm
                    LEFT JOIN `sub_teams` st ON st.id = pm.sub_team_id
                    WHERE pm.project_id = ? AND LOWER(pm.email) = LOWER(?)
                    LIMIT 1
                ");
                $stmtMemCheck->execute([$projectId, $email]);
                $memRow = $stmtMemCheck->fetch();
                $invSubId = null;
                if ($memRow && !empty($memRow['sub_team_id'])) {
                    $invSubId = (int)$memRow['sub_team_id'];
                }
                if (!$isPm && ($invSubId === null || !in_array($invSubId, $ledSubTeamIds, true))) {
                    denyAccess('403 Forbidden • Sub-Team Invite Scope Denied', 'Sub-Team Leaders may only resend invites belonging to their own sub-team.', 403, $teamRedirect, 'Back to Team');
                }
                $pdo->prepare("UPDATE `project_invitations` SET `created_at` = NOW(), `status` = 'pending' WHERE `project_id` = ? AND LOWER(`recipient_email`) = LOWER(?)")
                    ->execute([$projectId, $email]);

                $stmtInvInfo = $pdo->prepare("
                    SELECT pi.id, pi.role, pi.sub_team_id, pi.invited_access_role, pi.note, st.name AS sub_team_name
                    FROM `project_invitations` pi
                    LEFT JOIN `sub_teams` st ON st.id = pi.sub_team_id
                    WHERE pi.project_id = ? AND LOWER(pi.recipient_email) = LOWER(?)
                    ORDER BY pi.id DESC
                    LIMIT 1
                ");
                $stmtInvInfo->execute([$projectId, $email]);
                $invInfo = $stmtInvInfo->fetch();

                $resendName = 'Developer';
                if ($memRow && !empty($memRow['name'])) {
                    $resendName = $memRow['name'];
                }
                $resendRole = 'Developer';
                if ($invInfo && !empty($invInfo['role'])) {
                    $resendRole = $invInfo['role'];
                } elseif ($memRow && !empty($memRow['role'])) {
                    $resendRole = $memRow['role'];
                }
                $resendTier = 'member';
                if ($invInfo && !empty($invInfo['invited_access_role'])) {
                    $resendTier = $invInfo['invited_access_role'];
                } elseif ($memRow && !empty($memRow['access_role'])) {
                    $resendTier = $memRow['access_role'];
                }
                $resendSubName = 'General';
                if ($invInfo && !empty($invInfo['sub_team_name'])) {
                    $resendSubName = $invInfo['sub_team_name'];
                } elseif ($memRow && !empty($memRow['sub_team_name'])) {
                    $resendSubName = $memRow['sub_team_name'];
                }
                $resendNote = 'You have been invited to join ' . $resendSubName . ' on ' . $project['title'] . '.';
                if ($invInfo && !empty($invInfo['note'])) {
                    $resendNote = $invInfo['note'];
                }

                $stmtTargetUser = $pdo->prepare("SELECT `id` FROM `users` WHERE LOWER(`email`) = LOWER(?) LIMIT 1");
                $stmtTargetUser->execute([$email]);
                $targetUserId = $stmtTargetUser->fetchColumn();
                if ($targetUserId) {
                    $stmtNotifFind = $pdo->prepare("SELECT `id` FROM `notifications` WHERE `user_id` = ? AND `project_id` = ? AND `title` = 'Project Invitation' ORDER BY `id` DESC LIMIT 1");
                    $stmtNotifFind->execute([(int)$targetUserId, $projectId]);
                    $existingNotifId = $stmtNotifFind->fetchColumn();
                    if ($existingNotifId) {
                        $pdo->prepare("UPDATE `notifications` SET `is_read` = 0, `created_at` = NOW() WHERE `id` = ?")
                            ->execute([(int)$existingNotifId]);
                    } else {
                        $leaderTag = '';
                        $roleSummary = "{$resendRole} • {$resendSubName}";
                        if ($resendTier === 'leader') {
                            $roleSummary = "{$resendRole} • {$resendSubName} Leader";
                            $leaderTag = ' [Sub-Team Leader]';
                        }
                        $pdo->prepare("
                            INSERT INTO `notifications` (`user_id`, `sender_name`, `project_id`, `title`, `message`, `offered_role`, `is_read`)
                            VALUES (?, ?, ?, 'Project Invitation', ?, ?, 0)
                        ")->execute([
                            (int)$targetUserId,
                            $user['name'],
                            $projectId,
                            "{$user['name']} invited you to join {$project['title']} ({$resendSubName}) as {$resendRole}{$leaderTag}.",
                            $roleSummary,
                        ]);
                    }
                }

                $actionUrl = appUrl("index.php?join={$projectId}");
                if ($invInfo && !empty($invInfo['id'])) {
                    $actionUrl = appUrl("index.php?invite=" . (int)$invInfo['id'] . "&join={$projectId}");
                }

                $mailRes = sendProjectInvitationEmail(
                    $email,
                    $resendName,
                    $user['name'],
                    $project['title'],
                    $resendRole,
                    $resendSubName,
                    $resendTier,
                    $resendNote,
                    $actionUrl
                );

                if (!empty($mailRes['ok'])) {
                    setFlash("Invitation reminder email re-sent to {$email}", 'success');
                } elseif (empty($mailRes['configured'])) {
                    setFlash("Invitation reminder refreshed for {$email}. (Email delivery is not configured on this server.)", 'success');
                } else {
                    $errDetail = 'Unknown Brevo error';
                    if (!empty($mailRes['error'])) {
                        $errDetail = $mailRes['error'];
                    }
                    setFlash("In-app reminder refreshed for {$email}, but Brevo email failed: {$errDetail}", 'error');
                }
            }
            redirect($teamRedirect);
        }

        $targetSubIdRaw = (int)($_POST['sub_team_id'] ?? 0);
        $targetSubId = null;
        if ($targetSubIdRaw > 0) {
            $targetSubId = $targetSubIdRaw;
        }
        $requestedTier = 'member';
        if (($_POST['invited_access_role'] ?? 'member') === 'leader') {
            $requestedTier = 'leader';
        }

        if (!$isPm) {
            if ($targetSubId === null || !in_array($targetSubId, $ledSubTeamIds, true)) {
                denyAccess('403 Forbidden • Sub-Team Invite Scope Denied', 'Sub-Team Leaders may only invite developers into a sub-team they lead.', 403, $teamRedirect, 'Back to Team');
            }
            if ($requestedTier === 'leader') {
                denyAccess('403 Forbidden • PM Permission Required', 'Only the Project Manager can appoint another Sub-Team Leader.', 403, $teamRedirect, 'Back to Team');
            }
        } elseif ($targetSubId !== null && !isset($subTeamsById[$targetSubId])) {
            setFlash('Invalid sub-team selected for invitation.', 'error');
            redirect($teamRedirect);
        }

        $targetSubName = 'General';
        if ($targetSubId !== null && isset($subTeamsById[$targetSubId])) {
            $targetSubName = $subTeamsById[$targetSubId]['name'];
        }
        if ($requestedTier === 'leader' && $targetSubId === null) {
            $requestedTier = 'member';
        }

        if ($action === 'invite_single') {
            $name = trim($_POST['name'] ?? '');
            $email = strtolower(trim($_POST['email'] ?? ''));
            $role = trim($_POST['role'] ?? 'Frontend Engineer');
            $note = trim($_POST['note'] ?? '');

            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                setFlash('Please provide a valid developer name and email address.', 'error');
                redirect($teamRedirect);
            }

            $stmtCheck = $pdo->prepare("SELECT `id` FROM `project_members` WHERE `project_id` = ? AND LOWER(`email`) = LOWER(?)");
            $stmtCheck->execute([$projectId, $email]);
            if ($stmtCheck->fetch()) {
                setFlash('This developer has already been invited or is already on the team.', 'error');
                redirect($teamRedirect);
            }

            $dispatchRes = dispatchInvitationRecord($pdo, $project, $user, $email, $name, $role, $note, $targetSubId, $targetSubName, $requestedTier);
            if (!empty($dispatchRes['email_sent'])) {
                setFlash("Invitation email sent to {$email} for {$targetSubName} ({$role})", 'success');
            } elseif (empty($dispatchRes['configured'])) {
                setFlash("Invitation saved for {$email} ({$targetSubName}). (Email delivery is not configured on this server.)", 'success');
            } else {
                $errDetail = 'Unknown Brevo error';
                if (!empty($dispatchRes['error'])) {
                    $errDetail = $dispatchRes['error'];
                }
                setFlash("Invitation saved in StickyFlow for {$email}, but Brevo email delivery failed: {$errDetail}", 'error');
            }
            redirect($teamRedirect);
        }

        if ($action === 'invite_batch') {
            $rawEmails = $_POST['batch_emails'] ?? '';
            $role = trim($_POST['role'] ?? 'Frontend Engineer');
            $note = trim($_POST['note'] ?? '');

            $emails = [];
            foreach (preg_split('/[\n,]+/', $rawEmails) as $piece) {
                $cleanEmail = strtolower(trim($piece));
                if (filter_var($cleanEmail, FILTER_VALIDATE_EMAIL) && !in_array($cleanEmail, $emails, true)) {
                    $emails[] = $cleanEmail;
                }
            }

            if (empty($emails)) {
                setFlash('Please provide at least one valid email address.', 'error');
                redirect($teamRedirect);
            }

            $count = 0;
            $sentCount = 0;
            $failCount = 0;
            $lastError = '';
            $stmtCheck = $pdo->prepare("SELECT `id` FROM `project_members` WHERE `project_id` = ? AND LOWER(`email`) = LOWER(?)");
            foreach ($emails as $email) {
                $stmtCheck->execute([$projectId, $email]);
                if (!$stmtCheck->fetch()) {
                    $prefix = explode('@', $email)[0];
                    $cleanName = ucwords(preg_replace('/[._-]+/', ' ', $prefix));
                    $dispatchRes = dispatchInvitationRecord($pdo, $project, $user, $email, $cleanName, $role, $note, $targetSubId, $targetSubName, 'member');
                    $count++;
                    if (!empty($dispatchRes['email_sent'])) {
                        $sentCount++;
                    } elseif (!empty($dispatchRes['configured'])) {
                        $failCount++;
                        if ($lastError === '' && !empty($dispatchRes['error'])) {
                            $lastError = $dispatchRes['error'];
                        }
                    }
                }
            }
            if ($count === 0) {
                setFlash('No new invitations sent — all entered addresses are already on this team.', 'error');
            } elseif ($sentCount > 0 && $failCount === 0) {
                setFlash("Sent {$sentCount} invitation email(s) for {$targetSubName}", 'success');
            } elseif (!isBrevoConfigured()) {
                setFlash("Saved {$count} invitation(s) for {$targetSubName}. (Email delivery is not configured on this server.)", 'success');
            } elseif ($sentCount > 0 && $failCount > 0) {
                setFlash("Sent {$sentCount} email(s), but {$failCount} failed ({$lastError})", 'error');
            } else {
                setFlash("Saved {$count} invitation(s) in StickyFlow, but email delivery failed: {$lastError}", 'error');
            }
            redirect($teamRedirect);
        }
    }
}

$statusFilter = $_GET['status'] ?? 'all';
$sqlMembers = "
    SELECT pm.*, st.name AS sub_team_name, st.color AS sub_team_color, st.leader_user_id AS sub_team_leader_user_id
    FROM `project_members` pm
    LEFT JOIN `sub_teams` st ON st.id = pm.sub_team_id
    WHERE pm.project_id = ?
";
$params = [$projectId];
if (in_array($statusFilter, ['active', 'pending'], true)) {
    $sqlMembers .= " AND pm.status = ?";
    $params[] = $statusFilter;
}
$sqlMembers .= " ORDER BY CASE WHEN pm.access_role = 'pm' THEN 0 WHEN pm.access_role = 'leader' THEN 1 ELSE 2 END, pm.status ASC, pm.id ASC";
$stmtMem = $pdo->prepare($sqlMembers);
$stmtMem->execute($params);
$members = $stmtMem->fetchAll();

$eligibleLeaders = [];
foreach ($members as $m) {
    if ($m['status'] === 'active' && !empty($m['user_id'])) {
        $eligibleLeaders[] = $m;
    }
}

$subTeamStats = [];
foreach ($subTeams as $st) {
    $subTeamStats[(int)$st['id']] = ['members' => 0, 'tasks' => 0];
}
foreach ($members as $m) {
    if (!empty($m['sub_team_id']) && isset($subTeamStats[(int)$m['sub_team_id']])) {
        $subTeamStats[(int)$m['sub_team_id']]['members']++;
    }
}
$stmtStTasks = $pdo->prepare("SELECT `sub_team_id`, COUNT(*) AS cnt FROM `task_cards` WHERE `project_id` = ? AND `sub_team_id` IS NOT NULL GROUP BY `sub_team_id`");
$stmtStTasks->execute([$projectId]);
foreach ($stmtStTasks->fetchAll() as $row) {
    $stId = (int)$row['sub_team_id'];
    if (isset($subTeamStats[$stId])) {
        $subTeamStats[$stId]['tasks'] = (int)$row['cnt'];
    }
}

$stmtCounts = $pdo->prepare("
    SELECT COUNT(*) AS total,
           SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active_count,
           SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_count
    FROM `project_members` WHERE `project_id` = ?
");
$stmtCounts->execute([$projectId]);
$counts = $stmtCounts->fetch();

$joinLink = appUrl("index.php?join={$projectId}");

// Build readable text for banner and invite card headers
$ledTrackNames = [];
foreach ($roleCtx['led_sub_teams'] as $ledSt) {
    $ledTrackNames[] = $ledSt['name'];
}
$ledTrackCsv = implode(', ', $ledTrackNames);

if ($isPm) {
    $bannerTitle = 'Project Manager (Full Control)';
    $bannerDesc = 'Create custom sub-teams, assign Sub-Team Leaders, and manage all tracks & invites.';
    $subTeamsSubtitle = 'Define any custom sub-team structure (Frontend, Backend, Authentication, QA, etc.) and appoint a Sub-Team Leader per track.';
    $inviteSubtitle = 'Invite engineers into any sub-team (or General) as Members or Sub-Team Leaders.';
} elseif ($isLeader) {
    $bannerTitle = $roleCtx['badge'] . ' (Delegated Track Lead)';
    $bannerDesc = 'Manage cards & override WIP locks in your sub-team, and invite developers to your track.';
    $subTeamsSubtitle = 'Your board access follows this hierarchy: Leaders manage their sub-team; Members view only their assigned track + General.';
    $inviteSubtitle = 'Invite developers directly into your led sub-team (' . $ledTrackCsv . ').';
} else {
    $bannerTitle = $roleCtx['badge'] . ' (Scoped Access)';
    $bannerDesc = 'Board & analytics access is scoped to your assigned sub-team. Only ' . $project['manager_name'] . ' or a track Leader can invite members.';
    $subTeamsSubtitle = 'Your board access follows this hierarchy: Leaders manage their sub-team; Members view only their assigned track + General.';
    $inviteSubtitle = 'Project Manager or Sub-Team Leader permissions required to invite developers.';
}

$pageTitle = 'StickyFlow — Team & Sub-Teams';
$activePage = 'team';
$activeProjectId = $projectId;
include __DIR__ . '/includes/header.php';
?>

<main id="view-team-invite" class="team-page-content">
  <section class="team-banner-card">
    <div class="team-banner-header">
      <div class="team-banner-title">
        <div class="eyebrow">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>
          Role-Based Team Hierarchy &amp; Access Control
        </div>
        <h2>Team Structure &amp; Invites &bull; <?= $project['title'] ?></h2>
        <p>Create custom sub-teams, appoint Sub-Team Leaders, and manage track-scoped board access.</p>
      </div>

      <?php
        $bannerClass = 'pm-status-banner';
        if ($isPm || $isLeader) {
            $bannerClass = 'pm-status-banner is-pm';
        }
      ?>
      <div class="<?= $bannerClass ?>">
        <div class="pm-icon-wrap">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
        </div>
        <div>
          <strong><?= $bannerTitle ?></strong>
          <span><?= $bannerDesc ?></span>
        </div>
      </div>
    </div>
  </section>

  <section class="team-metrics-row">
    <div class="team-metric-card">
      <span>Total Team Members</span>
      <strong><?= (int)($counts['total'] ?? 0) ?></strong>
    </div>
    <div class="team-metric-card">
      <span>Active Developers</span>
      <strong><?= (int)($counts['active_count'] ?? 0) ?></strong>
    </div>
    <div class="team-metric-card">
      <span>Custom Sub-Teams</span>
      <strong id="subTeamCountMetric"><?= count($subTeams) ?></strong>
    </div>
    <div class="team-metric-card">
      <span>Pending Invites</span>
      <strong><?= (int)($counts['pending_count'] ?? 0) ?></strong>
    </div>
  </section>

  <!-- Custom Sub-Team Structure & Leadership -->
  <section class="team-card subteams-section" id="subTeamsStructureSection">
    <div class="team-card-header" style="display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap;">
      <div>
        <h3>Custom Sub-Teams &amp; Track Leaders</h3>
        <p><?= $subTeamsSubtitle ?></p>
      </div>
      <span class="role-tier-pill tier-<?= $roleCtx['tier'] ?>">Your Role: <?= $roleCtx['badge'] ?></span>
    </div>

    <?php if ($isPm): ?>
      <form method="POST" action="team.php?project_id=<?= $projectId ?>" id="createSubTeamForm" class="subteam-creator-box">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="create_subteam">
        <div class="subteam-creator-top">
          <div class="role-chips-box" style="margin:0;">
            <span class="role-chips-label">Starter Presets (or type any custom name):</span>
            <div class="role-chips-list">
              <?php
                $presets = [
                    ['Frontend', 'UI components, styling, and browser interactions.', '#5795d6'],
                    ['Backend', 'Server logic, database queries, and workflow rules.', '#5ca980'],
                    ['Authentication', 'Sign in, registration, tokens, and session guards.', '#a575ca'],
                    ['QA & Testing', 'Automated verification, bug triage, and checks.', '#eeaf48'],
                    ['DevOps & Infra', 'Deployment pipelines, servers, and backups.', '#235c47'],
                ];
                foreach ($presets as [$pName, $pDesc, $pCol]):
              ?>
                <button type="button" class="role-chip-btn subteam-template-chip" data-template="<?= $pName ?>" onclick="InvitesView.fillSubTeamTemplate('<?= addslashes($pName) ?>', '<?= addslashes($pDesc) ?>', '<?= $pCol ?>')">+ <?= $pName ?></button>
              <?php endforeach; ?>
            </div>
          </div>
        </div>

        <div class="subteam-creator-fields">
          <label class="field">
            <span>Sub-Team Name *</span>
            <input type="text" name="subteam_name" id="newSubTeamName" placeholder="e.g. Frontend, Authentication, Payments..." required>
          </label>
          <label class="field">
            <span>Assign Track Leader (Optional)</span>
            <select name="leader_member_id" id="newSubTeamLeader">
              <option value="0">&mdash; Assign later &mdash;</option>
              <?php foreach ($eligibleLeaders as $el): ?>
                <option value="<?= (int)$el['id'] ?>"><?= $el['name'] ?> (<?= $el['role'] ?>)</option>
              <?php endforeach; ?>
            </select>
          </label>
          <label class="field">
            <span>Track Color</span>
            <select name="subteam_color" id="newSubTeamColor">
              <option value="#5795d6">Sky Blue</option>
              <option value="#5ca980">Mint Green</option>
              <option value="#a575ca">Lilac Purple</option>
              <option value="#eeaf48">Amber Gold</option>
              <option value="#d9534f">Coral Red</option>
              <option value="#235c47" selected>Forest Green</option>
            </select>
          </label>
          <label class="field subteam-desc-field">
            <span>Scope Description (Optional)</span>
            <input type="text" name="subteam_desc" id="newSubTeamDesc" placeholder="What does this sub-team own?">
          </label>
          <div style="display:flex;align-items:flex-end;">
            <button type="submit" class="button primary" id="createSubTeamBtn" style="white-space:nowrap;">+ Create Sub-Team</button>
          </div>
        </div>
      </form>
    <?php endif; ?>

    <?php if (!empty($subTeams)): ?>
      <div class="subteams-grid">
        <?php foreach ($subTeams as $st):
          $stId = (int)$st['id'];
          $stats = $subTeamStats[$stId] ?? ['members' => 0, 'tasks' => 0];
          $isMyLed = in_array($stId, $ledSubTeamIds, true);
          $isMyAssigned = ($roleCtx['assigned_sub_team_id'] === $stId);
          $trackCls = getTrackColorClass($st['color'] ?? '');
          $cardHighlight = '';
          if ($isMyLed) {
              $cardHighlight = 'subteam-mine-lead';
          } elseif ($isMyAssigned) {
              $cardHighlight = 'subteam-mine';
          }
        ?>
          <div class="subteam-card <?= $trackCls ?> <?= $cardHighlight ?>">
            <div class="subteam-card-head">
              <div style="display:flex;align-items:center;gap:8px;min-width:0;">
                <span class="subteam-dot" style="background:<?= $st['color'] ?: '#235c47' ?>;"></span>
                <h4 style="margin:0;"><?= $st['name'] ?></h4>
              </div>
              <span class="subteam-counts-pill"><?= (int)$stats['members'] ?> members &bull; <?= (int)$stats['tasks'] ?> tasks</span>
            </div>

            <?php if (!empty($st['description'])): ?>
              <p class="subteam-card-desc"><?= $st['description'] ?></p>
            <?php endif; ?>

            <div class="subteam-leader-row">
              <span class="subteam-leader-label">Leader:</span>
              <?php if (!empty($st['leader_name'])): ?>
                <strong class="subteam-leader-chip">&#9733; <?= $st['leader_name'] ?></strong>
              <?php else: ?>
                <span class="text-muted" style="font-size:12px;">Unassigned</span>
              <?php endif; ?>
            </div>

            <?php if ($isPm): ?>
              <div class="subteam-pm-controls">
                <form method="POST" action="team.php?project_id=<?= $projectId ?>" class="subteam-assign-leader-form">
                  <?= csrfField() ?>
                  <input type="hidden" name="action" value="assign_subteam_leader">
                  <input type="hidden" name="sub_team_id" value="<?= $stId ?>">
                  <select name="leader_member_id" aria-label="Select Leader for <?= $st['name'] ?>">
                    <option value="0">&mdash; No Leader &mdash;</option>
                    <?php foreach ($eligibleLeaders as $el):
                      $selectedAttr = '';
                      if ((int)$el['user_id'] === (int)($st['leader_user_id'] ?? 0)) {
                          $selectedAttr = 'selected';
                      }
                    ?>
                      <option value="<?= (int)$el['id'] ?>" <?= $selectedAttr ?>>
                        <?= $el['name'] ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                  <button type="submit" class="roster-btn">Set Leader</button>
                </form>

                <form method="POST" action="team.php?project_id=<?= $projectId ?>" onsubmit="return confirm('Delete sub-team &ldquo;<?= addslashes($st['name']) ?>&rdquo;? Its cards &amp; members will move to General.');">
                  <?= csrfField() ?>
                  <input type="hidden" name="action" value="delete_subteam">
                  <input type="hidden" name="sub_team_id" value="<?= $stId ?>">
                  <button type="submit" class="roster-btn danger-text" title="Delete sub-team">&times;</button>
                </form>
              </div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <div class="roster-empty" style="margin-top:12px;">
        No custom sub-teams configured yet.
        <?php if ($isPm): ?>
          Use the creator above to define tracks like Frontend, Backend, or Authentication.
        <?php else: ?>
          The PM can create custom sub-teams here.
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </section>

  <div class="team-content-grid">
    <!-- Left: Dispatch Developer Invitations -->
    <div class="team-card">
      <div class="team-card-header">
        <div>
          <h3>Dispatch Developer Invitations</h3>
          <p><?= $inviteSubtitle ?></p>
        </div>
      </div>

      <?php if ($isPm || $isLeader): ?>
        <div class="team-mode-tabs">
          <button type="button" id="modeBtnSingle" class="active" onclick="InvitesView.setMode('single')">Single Developer</button>
          <button type="button" id="modeBtnBatch" onclick="InvitesView.setMode('batch')">Batch / Multiple</button>
        </div>

        <form method="POST" action="team.php?project_id=<?= $projectId ?>" id="inviteDispatchForm" class="invite-form">
          <?= csrfField() ?>
          <input type="hidden" name="action" id="inviteFormAction" value="invite_single">
          <input type="hidden" name="project_id" value="<?= $projectId ?>">

          <div id="inviteSingleFields" style="display:flex; flex-direction:column; gap:14px;">
            <label class="field">
              <span>Developer Name *</span>
              <input type="text" name="name" id="invDevName" placeholder="e.g. Full Name" required>
            </label>

            <label class="field">
              <span>Developer Email Address *</span>
              <input type="email" name="email" id="invDevEmail" placeholder="colleague@example.com" required>
            </label>
          </div>

          <div id="inviteBatchFields" style="display:none;">
            <label class="field">
              <span>Developer Email Addresses (comma or line separated) *</span>
              <textarea name="batch_emails" id="invBatchEmails" rows="4" placeholder="teammate1@example.com&#10;teammate2@example.com" style="font-family:monospace;"></textarea>
            </label>
          </div>

          <?php
            $inviteGridCols = '1fr';
            if ($isPm) {
                $inviteGridCols = '1fr 1fr';
            }
          ?>
          <div style="display:grid; grid-template-columns:<?= $inviteGridCols ?>; gap:10px;">
            <label class="field">
              <span>Target Sub-Team</span>
              <select name="sub_team_id" id="invSubTeamSelect">
                <?php if ($isPm): ?>
                  <option value="0">General / Shared Board</option>
                  <?php foreach ($subTeams as $st): ?>
                    <option value="<?= (int)$st['id'] ?>"><?= $st['name'] ?></option>
                  <?php endforeach; ?>
                <?php else: ?>
                  <?php foreach ($roleCtx['led_sub_teams'] as $st): ?>
                    <option value="<?= (int)$st['id'] ?>"><?= $st['name'] ?> (Your Track)</option>
                  <?php endforeach; ?>
                <?php endif; ?>
              </select>
            </label>

            <?php if ($isPm): ?>
              <label class="field">
                <span>Access Level</span>
                <select name="invited_access_role" id="invAccessRoleSelect">
                  <option value="member" selected>Sub-Team Member</option>
                  <option value="leader">Sub-Team Leader</option>
                </select>
              </label>
            <?php else: ?>
              <input type="hidden" name="invited_access_role" value="member">
            <?php endif; ?>
          </div>

          <div class="field">
            <span>Assigned Role Title</span>
            <input type="text" name="role" id="invDevRole" value="Frontend Engineer" required>
            <div class="role-chips-box">
              <span class="role-chips-label">Quick Roles:</span>
              <div class="role-chips-list">
                <?php foreach (['Frontend Engineer', 'Backend Engineer', 'Auth Engineer', 'UI/UX Designer', 'QA Engineer'] as $rChip):
                  $chipClass = 'role-chip-btn';
                  if ($rChip === 'Frontend Engineer') {
                      $chipClass = 'role-chip-btn selected';
                  }
                ?>
                  <button type="button" class="<?= $chipClass ?>" onclick="InvitesView.setRole('<?= $rChip ?>', this)">+ <?= $rChip ?></button>
                <?php endforeach; ?>
              </div>
            </div>
          </div>

          <label class="field">
            <span>Personal Note (Optional)</span>
            <textarea name="note" id="invDevNote" rows="2" placeholder="Hey! We'd love your skills in this sub-team..."></textarea>
          </label>

          <button type="submit" class="button primary" style="width:100%;">
            Send Developer Invitation
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14M14 7l5 5-5 5"/></svg>
          </button>
        </form>
      <?php else: ?>
        <div class="auth-alert info" style="margin-bottom:0;">
          <strong>Contributor Access View (FR-012):</strong> Only the Project Manager (<b><?= $project['manager_name'] ?></b>) or an assigned Sub-Team Leader may send invitations.
        </div>
      <?php endif; ?>

      <div class="invite-link-box">
        <div class="invite-link-label">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>
          Quick Shareable Join Link
        </div>
        <div class="invite-link-input-group">
          <input type="text" id="shareJoinLinkInput" readonly value="<?= $joinLink ?>" onclick="this.select()">
          <button type="button" class="copy-link-btn" id="copyJoinLinkBtn" onclick="InvitesView.copyJoinLink()">
            <span id="copyLinkBtnText">Copy Link</span>
          </button>
        </div>
      </div>
    </div>

    <!-- Right: Team Directory & Role Assignments -->
    <div class="team-card">
      <div class="team-card-header">
        <div>
          <h3>Team Directory &amp; Role Assignments</h3>
          <p>Roster of active collaborators, sub-team membership, and leadership tiers</p>
        </div>
      </div>

      <div class="roster-toolbar">
        <div class="roster-search">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg>
          <input type="text" id="teamSearchInput" placeholder="Search by name, email, role or sub-team..." oninput="InvitesView.filterRoster()">
        </div>

        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <select id="teamSubTeamFilter" class="select-dropdown" style="min-height:32px;font-size:12px;" onchange="InvitesView.filterRoster()">
            <option value="all">All Sub-Teams</option>
            <option value="general">General</option>
            <?php foreach ($subTeams as $st): ?>
              <option value="<?= (int)$st['id'] ?>"><?= $st['name'] ?></option>
            <?php endforeach; ?>
          </select>

          <div class="roster-filters">
            <?php
              $allFilterClass = 'roster-filter-btn';
              $activeFilterClass = 'roster-filter-btn';
              $pendingFilterClass = 'roster-filter-btn';
              if ($statusFilter === 'all') {
                  $allFilterClass = 'roster-filter-btn active';
              } elseif ($statusFilter === 'active') {
                  $activeFilterClass = 'roster-filter-btn active';
              } elseif ($statusFilter === 'pending') {
                  $pendingFilterClass = 'roster-filter-btn active';
              }
            ?>
            <a href="team.php?project_id=<?= $projectId ?>&status=all" class="<?= $allFilterClass ?>">All</a>
            <a href="team.php?project_id=<?= $projectId ?>&status=active" class="<?= $activeFilterClass ?>">Active</a>
            <a href="team.php?project_id=<?= $projectId ?>&status=pending" class="<?= $pendingFilterClass ?>">Pending</a>
          </div>
        </div>
      </div>

      <div class="roster-list">
        <?php if (!empty($members)): ?>
          <?php foreach ($members as $m):
            $isActive = ($m['status'] === 'active');
            $roleCls = resolveRoleBadgeClass($m['role']);
            $mSubId = null;
            if (!empty($m['sub_team_id'])) {
                $mSubId = (int)$m['sub_team_id'];
            }
            $mSubName = $m['sub_team_name'] ?? 'General';
            $mTrackCls = '';
            if (!empty($m['sub_team_color'])) {
                $mTrackCls = getTrackColorClass($m['sub_team_color']);
            }
            $mTier = $m['access_role'] ?? 'member';
            if ((int)($m['user_id'] ?? 0) === (int)$project['manager_id']) {
                $mTier = 'pm';
            } elseif (!empty($m['user_id']) && !empty($m['sub_team_leader_user_id']) && (int)$m['user_id'] === (int)$m['sub_team_leader_user_id']) {
                $mTier = 'leader';
            }
            $canResend = $isPm || ($isLeader && $mSubId !== null && in_array($mSubId, $ledSubTeamIds, true));
            $searchKey = strtolower($m['name'] . ' ' . $m['email'] . ' ' . $m['role'] . ' ' . $mSubName . ' ' . $mTier);
            $dataSubTeamAttr = 'general';
            if ($mSubId) {
                $dataSubTeamAttr = (string)(int)$mSubId;
            }
            $statusBadgeClass = 'status-badge status-pending';
            if ($isActive) {
                $statusBadgeClass = 'status-badge status-active';
            }
          ?>
            <div class="roster-item"
                 data-subteam="<?= $dataSubTeamAttr ?>"
                 data-search="<?= $searchKey ?>">
              <div class="roster-user-info">
                <div class="dev-avatar" style="background:<?= $m['avatar_color'] ?: '#5795d6' ?>;">
                  <?= strtoupper(substr($m['name'] ?: 'D', 0, 1)) ?>
                </div>
                <div class="roster-user-text">
                  <h4><?= $m['name'] ?></h4>
                  <p><?= $m['email'] ?></p>
                </div>
              </div>

              <div class="roster-badges">
                <?php if ($mSubId): ?>
                  <span class="subteam-pill <?= $mTrackCls ?>"><?= $mSubName ?></span>
                <?php else: ?>
                  <span class="card-subteam-pill is-general">General</span>
                <?php endif; ?>

                <?php if ($mTier === 'pm'): ?>
                  <span class="role-tier-pill tier-pm">PM</span>
                <?php elseif ($mTier === 'leader'): ?>
                  <span class="role-tier-pill tier-leader">&#9733; Leader</span>
                <?php else: ?>
                  <span class="role-tier-pill tier-member">Member</span>
                <?php endif; ?>

                <span class="role-badge <?= $roleCls ?>"><?= $m['role'] ?></span>
                <span class="<?= $statusBadgeClass ?>"><?= $m['status'] ?></span>

                <div class="roster-actions">
                  <?php if ($isPm && $isActive && (int)($m['user_id'] ?? 0) !== (int)$project['manager_id'] && !empty($subTeams)): ?>
                    <form method="POST" action="team.php?project_id=<?= $projectId ?>" class="roster-assign-form">
                      <?= csrfField() ?>
                      <input type="hidden" name="action" value="assign_member_subteam">
                      <input type="hidden" name="member_id" value="<?= (int)$m['id'] ?>">
                      <?php
                        $genSel = '';
                        if (!$mSubId) {
                            $genSel = 'selected';
                        }
                        $memRoleSel = '';
                        $leadRoleSel = '';
                        if ($mTier === 'leader') {
                            $leadRoleSel = 'selected';
                        } else {
                            $memRoleSel = 'selected';
                        }
                      ?>
                      <select name="sub_team_id" title="Sub-Team">
                        <option value="0" <?= $genSel ?>>General</option>
                        <?php foreach ($subTeams as $st):
                          $stSel = '';
                          if ($mSubId === (int)$st['id']) {
                              $stSel = 'selected';
                          }
                        ?>
                          <option value="<?= (int)$st['id'] ?>" <?= $stSel ?>><?= $st['name'] ?></option>
                        <?php endforeach; ?>
                      </select>
                      <select name="access_role" title="Access Role">
                        <option value="member" <?= $memRoleSel ?>>Member</option>
                        <option value="leader" <?= $leadRoleSel ?>>Leader</option>
                      </select>
                      <button type="submit" class="roster-btn">Save</button>
                    </form>
                  <?php endif; ?>

                  <?php if ($canResend && !$isActive): ?>
                    <form method="POST" action="team.php?project_id=<?= $projectId ?>" style="display:inline;">
                      <?= csrfField() ?>
                      <input type="hidden" name="action" value="resend_invite">
                      <input type="hidden" name="email" value="<?= $m['email'] ?>">
                      <button type="submit" class="roster-btn" title="Resend invitation">Resend</button>
                    </form>
                  <?php endif; ?>

                  <?php if ($isPm && (int)($m['user_id'] ?? 0) !== $userId): ?>
                    <form method="POST" action="team.php?project_id=<?= $projectId ?>" onsubmit="return confirm('Remove <?= addslashes($m['name']) ?> from project?');" style="display:inline;">
                      <?= csrfField() ?>
                      <input type="hidden" name="action" value="remove_member">
                      <input type="hidden" name="member_id" value="<?= (int)$m['id'] ?>">
                      <button type="submit" class="roster-btn danger-text" title="Remove member">&times;</button>
                    </form>
                  <?php endif; ?>
                </div>
              </div>
            </div>
          <?php endforeach; ?>
        <?php else: ?>
          <div class="roster-empty">No team members found matching your filter.</div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</main>

<script src="assets/js/invites.js"></script>
<?php include __DIR__ . '/includes/footer.php'; ?>
