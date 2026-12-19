<?php
/**
 * StickyFlow Invitation Review & Response Page (WP-04 / Member 4)
 * Pure Multi-Page XAMPP PHP (Zero JSON REST API) using full invitation-* editorial CSS tokens.
 * Implements FR-014 (?join= deep-link onboarding), FR-015 (Bell Alert & Demo Trigger), & FR-016 (Accept / Reject).
 */

require_once __DIR__ . '/config/database.php';

$pdo = getDbConnection();
$user = requireAuth();
$userId = (int)$user['id'];
$userEmail = $user['email'];
$userName = $user['name'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfOrFail('invitation_review.php', 'Back to Invitations');
    $action = $_POST['action'] ?? '';
    $referer = $_SERVER['HTTP_REFERER'] ?? 'dashboard.php';

    if ($action === 'trigger_demo') {
        $stmt = $pdo->prepare("
            SELECT `id` FROM `projects`
            WHERE `manager_id` = ? OR `is_sample` = 1 OR `id` IN (
                SELECT `project_id` FROM `project_members` WHERE LOWER(`email`) = LOWER(?) AND `status` = 'active'
            )
            ORDER BY `is_sample` ASC, `id` DESC
            LIMIT 1
        ");
        $stmt->execute([$userId, $userEmail]);
        $projId = (int)$stmt->fetchColumn();
        if ($projId) {
            $stmtUp = $pdo->prepare("UPDATE `project_invitations` SET `status` = 'pending', `created_at` = NOW() WHERE `project_id` = ? AND LOWER(`recipient_email`) = LOWER(?)");
            $stmtUp->execute([$projId, $userEmail]);
            if ($stmtUp->rowCount() === 0) {
                $pdo->prepare("
                    INSERT INTO `project_invitations`
                    (`project_id`, `sender_id`, `sender_name`, `recipient_email`, `role`, `duration`, `sprints`, `start_date`, `due_date`, `note`, `status`)
                    VALUES (?, 1, 'Alex Morgan', ?, 'Frontend Engineer', '3 Months', '6 Bi-weekly Sprints', '2026-11-20', '2027-02-28', 'Hey! We really need your skills to polish the sticky-note drag-and-drop feel!', 'pending')
                ")->execute([$projId, $userEmail]);
            }
            setFlash('Demo invitation triggered! Review below or via the bell.', 'success');
        }
        redirect('invitation_review.php');
    }

    if ($action === 'mark_notifications_read') {
        $pdo->prepare("UPDATE `notifications` SET `is_read` = 1 WHERE `user_id` = ?")->execute([$userId]);
        setFlash('Alerts marked as read', 'success');
        redirect($referer ?: 'dashboard.php');
    }

    if ($action === 'accept') {
        $invitationId = (int)($_POST['invitation_id'] ?? 0);
        $projectId = (int)($_POST['project_id'] ?? 0);
        if (!$invitationId && !$projectId) {
            setFlash('Invitation reference missing.', 'error');
            redirect('dashboard.php');
        }

        $pdo->beginTransaction();
        try {
            $role = 'Team Contributor';
            $invSubTeamId = null;
            $invAccessRole = 'member';
            if ($invitationId > 0) {
                $stmtGet = $pdo->prepare("SELECT * FROM `project_invitations` WHERE `id` = ? AND LOWER(`recipient_email`) = LOWER(?) LIMIT 1");
                $stmtGet->execute([$invitationId, $userEmail]);
                $row = $stmtGet->fetch();
                if (!$row) {
                    $pdo->rollBack();
                    denyAccess('403 Forbidden • Invitation Access Denied', 'This invitation does not belong to your account or no longer exists.', 403, 'dashboard.php', 'Back to Projects');
                }
                $pdo->prepare("UPDATE `project_invitations` SET `status` = 'accepted' WHERE `id` = ? AND LOWER(`recipient_email`) = LOWER(?)")
                    ->execute([$invitationId, $userEmail]);
                $projectId = (int)$row['project_id'];
                $role = $row['role'] ?: 'Frontend Engineer';
                $invSubTeamId = null;
                if (!empty($row['sub_team_id'])) {
                    $invSubTeamId = (int)$row['sub_team_id'];
                }
                if (($row['invited_access_role'] ?? 'member') === 'leader' && $invSubTeamId !== null) {
                    $invAccessRole = 'leader';
                } else {
                    $invAccessRole = 'member';
                }
            } else {
                $stmtProj = $pdo->prepare("SELECT `id` FROM `projects` WHERE `id` = ? LIMIT 1");
                $stmtProj->execute([$projectId]);
                if (!$stmtProj->fetchColumn()) {
                    $pdo->rollBack();
                    denyAccess('404 Not Found • Project Unavailable', 'The invited project workspace could not be found.', 404, 'dashboard.php', 'Back to Projects');
                }
            }

            $stmtCheck = $pdo->prepare("SELECT `id` FROM `project_members` WHERE `project_id` = ? AND LOWER(`email`) = LOWER(?)");
            $stmtCheck->execute([$projectId, $userEmail]);
            $existingId = $stmtCheck->fetchColumn();

            if ($existingId) {
                $pdo->prepare("UPDATE `project_members` SET `status` = 'active', `user_id` = ?, `role` = ?, `sub_team_id` = COALESCE(?, `sub_team_id`), `access_role` = ? WHERE `id` = ?")
                    ->execute([$userId, $role, $invSubTeamId, $invAccessRole, $existingId]);
            } else {
                $pdo->prepare("
                    INSERT INTO `project_members` (`project_id`, `user_id`, `sub_team_id`, `name`, `email`, `role`, `access_role`, `status`, `avatar_color`)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 'active', ?)
                ")->execute([$projectId, $userId, $invSubTeamId, $userName, $userEmail, $role, $invAccessRole, $user['avatar_color'] ?? '#235c47']);
            }

            if ($invAccessRole === 'leader' && $invSubTeamId !== null) {
                $pdo->prepare("UPDATE `sub_teams` SET `leader_user_id` = ?, `leader_name` = ? WHERE `id` = ? AND `project_id` = ?")
                    ->execute([$userId, $userName, $invSubTeamId, $projectId]);
            }

            $pdo->prepare("UPDATE `notifications` SET `is_read` = 1 WHERE `user_id` = ? AND `project_id` = ?")
                ->execute([$userId, $projectId]);

            $pdo->commit();
            setFlash('Welcome aboard! Joined the project team', 'success');
            redirect("board.php?project_id={$projectId}");
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            setFlash('Could not accept invitation: ' . $ex->getMessage(), 'error');
            redirect('dashboard.php');
        }
    }

    if ($action === 'reject') {
        $invitationId = (int)($_POST['invitation_id'] ?? 0);
        if ($invitationId > 0) {
            $stmtRej = $pdo->prepare("UPDATE `project_invitations` SET `status` = 'rejected' WHERE `id` = ? AND LOWER(`recipient_email`) = LOWER(?)");
            $stmtRej->execute([$invitationId, $userEmail]);
            if ($stmtRej->rowCount() === 0) {
                denyAccess('403 Forbidden • Invitation Access Denied', 'You do not have permission to decline another user\'s invitation.', 403, 'dashboard.php', 'Back to Projects');
            }
        }
        $pdo->prepare("UPDATE `notifications` SET `is_read` = 1 WHERE `user_id` = ?")->execute([$userId]);
        setFlash('Invitation declined', 'success');
        redirect('dashboard.php');
    }
}

$invId = (int)($_GET['id'] ?? 0);
$joinProjId = (int)($_GET['join'] ?? 0);
$invitation = null;

if ($invId > 0) {
    $stmt = $pdo->prepare("
        SELECT pi.*, p.title AS project_title, p.description AS project_description, p.manager_name, p.manager_id,
               st.name AS sub_team_name, st.color AS sub_team_color
        FROM `project_invitations` pi
        JOIN `projects` p ON p.id = pi.project_id
        LEFT JOIN `sub_teams` st ON st.id = pi.sub_team_id
        WHERE pi.id = ? AND (LOWER(pi.recipient_email) = LOWER(?) OR p.manager_id = ?)
        LIMIT 1
    ");
    $stmt->execute([$invId, $userEmail, $userId]);
    $invitation = $stmt->fetch();
    if (!$invitation) {
        denyAccess('403 Forbidden • Invitation Access Denied', 'This invitation belongs to another user or could not be found.', 403, 'dashboard.php', 'Back to Projects');
    }
} elseif ($joinProjId > 0) {
    $stmtP = $pdo->prepare("SELECT * FROM `projects` WHERE `id` = ? LIMIT 1");
    $stmtP->execute([$joinProjId]);
    if ($proj = $stmtP->fetch()) {
        $invitation = [
            'id' => 0,
            'project_id' => (int)$proj['id'],
            'project_title' => $proj['title'],
            'project_description' => $proj['description'],
            'manager_name' => $proj['manager_name'],
            'role' => 'Team Contributor',
            'sub_team_name' => null,
            'invited_access_role' => 'member',
            'duration' => $proj['duration'] ?? '3 Months',
            'sprints' => $proj['sprints'] ?? '6 Bi-weekly Sprints',
            'start_date' => date('Y-m-d'),
            'due_date' => $proj['due_date'] ?? '2027-02-28',
            'note' => "You opened a shareable join link for {$proj['title']}. Accept below to join the workspace immediately.",
        ];
    }
} else {
    $stmt = $pdo->prepare("
        SELECT pi.*, p.title AS project_title, p.description AS project_description, p.manager_name,
               st.name AS sub_team_name, st.color AS sub_team_color
        FROM `project_invitations` pi
        JOIN `projects` p ON p.id = pi.project_id
        LEFT JOIN `sub_teams` st ON st.id = pi.sub_team_id
        WHERE LOWER(pi.recipient_email) = LOWER(?) AND pi.status = 'pending'
        ORDER BY pi.created_at DESC
        LIMIT 1
    ");
    $stmt->execute([$userEmail]);
    $invitation = $stmt->fetch();
}

$pageTitle = 'StickyFlow — Review Invitation';
$activePage = 'review';
$activeProjectId = null;
if ($invitation) {
    $activeProjectId = (int)$invitation['project_id'];
}
include __DIR__ . '/includes/header.php';
?>

<main id="view-invitation-review">
  <div class="invitation-page-container" id="invitationReviewContainer">
    <?php if ($invitation): ?>
      <div class="invitation-hero-card">
        <div class="invitation-hero-top">
          <div class="invitation-hero-title">
            <div class="eyebrow">Workspace Invitation</div>
            <h2><?= e($invitation['project_title']) ?></h2>
            <p>Invited by <?= e($invitation['manager_name']) ?> (Project Manager) &bull; Role: <?= e($invitation['role']) ?></p>
          </div>
          <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;justify-content:flex-end;">
            <?php if (!empty($invitation['sub_team_name'])): ?>
              <span class="subteam-pill <?= e(getTrackColorClass($invitation['sub_team_color'] ?? '')) ?>"><?= e($invitation['sub_team_name']) ?></span>
            <?php endif; ?>
            <?php if (($invitation['invited_access_role'] ?? 'member') === 'leader'): ?>
              <span class="role-tier-pill tier-leader">&#9733; Sub-Team Leader</span>
            <?php endif; ?>
            <span class="role-badge role-frontend"><?= e($invitation['role']) ?></span>
            <span class="status-badge status-pending">Invitation Awaiting Response</span>
          </div>
        </div>

        <div class="invitation-desc-box">
          <span>Project Overview &amp; Description</span>
          <p><?= e($invitation['project_description'] ?: 'No project description provided.') ?></p>
        </div>
      </div>

      <div class="invitation-grid">
        <div class="invitation-info-card">
          <div>
            <div class="eyebrow" style="margin-bottom:6px;">Project Duration</div>
            <div class="text-main" style="font:800 22px 'Manrope', sans-serif;"><?= e($invitation['duration'] ?: '3 Months') ?></div>
            <p class="text-muted" style="margin:4px 0 0; font-size:12px;"><?= e($invitation['sprints'] ?: '6 Bi-weekly Sprints') ?></p>
          </div>
          <div class="border-top-line" style="margin-top:14px; padding-top:10px; font-size:12px; display:flex; flex-direction:column; gap:4px;">
            <div class="text-muted" style="display:flex; justify-content:space-between;">
              <span>Kickoff:</span> <strong class="text-main"><?= e($invitation['start_date'] ?: date('Y-m-d')) ?></strong>
            </div>
            <div class="text-muted" style="display:flex; justify-content:space-between;">
              <span>Target Release:</span> <strong class="text-main"><?= e($invitation['due_date'] ?: '2027-02-28') ?></strong>
            </div>
          </div>
        </div>

        <?php
          $trackSummaryText = 'General / Shared Board';
          if (!empty($invitation['sub_team_name'])) {
              $trackSummaryText = $invitation['sub_team_name'] . ' Sub-Team';
          }
          $roleTypeLabel = 'Sub-Team Contributor';
          if (($invitation['invited_access_role'] ?? 'member') === 'leader') {
              $roleTypeLabel = 'Delegated Track Leader';
          }
        ?>
        <div class="invitation-info-card">
          <div>
            <div class="eyebrow" style="margin-bottom:6px; color:#5795d6;">Assigned Role &amp; Track</div>
            <div class="text-main" style="font:800 22px 'Manrope', sans-serif;"><?= e($invitation['role']) ?></div>
            <p class="text-muted" style="margin:4px 0 0; font-size:12px;">
              <?= e($trackSummaryText) ?>
              &bull;
              <?= e($roleTypeLabel) ?>
            </p>
          </div>
          <div class="border-top-line text-muted" style="margin-top:14px; padding-top:10px; font-size:12px; display:flex; flex-direction:column; gap:3px;">
            <div>&check; Build interactive Kanban components</div>
            <div>&check; Implement sticky-note task flows</div>
            <div>&check; Collaborate on sprint deliverables</div>
          </div>
        </div>

        <div class="invitation-info-card note-tilt">
          <div>
            <div style="font-size:11px; font-weight:800; text-transform:uppercase; letter-spacing:0.06em; color:#7a5a07;">&bull; Note from PM</div>
            <p>&ldquo;<?= e($invitation['note'] ?: 'Would love to collaborate on this release!') ?>&rdquo;</p>
          </div>
          <div style="text-align:right; font-size:11px; font-weight:700; color:#7a5a07;">&mdash; <?= e($invitation['manager_name']) ?> (PM)</div>
        </div>
      </div>

      <footer class="invitation-actions-footer">
        <span class="text-muted" style="font-size:12px;">Responding updates your workspace and unlocks the Kanban board.</span>
        <div style="display:flex; align-items:center; gap:10px;">
          <form method="POST" action="invitation_review.php" style="display:inline;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="reject">
            <input type="hidden" name="invitation_id" value="<?= (int)$invitation['id'] ?>">
            <button type="submit" class="button danger">&times; Reject Invitation</button>
          </form>

          <form method="POST" action="invitation_review.php" style="display:inline;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="accept">
            <input type="hidden" name="invitation_id" value="<?= (int)$invitation['id'] ?>">
            <input type="hidden" name="project_id" value="<?= (int)$invitation['project_id'] ?>">
            <button type="submit" class="button primary">&check; Accept Invitation &amp; Join Team</button>
          </form>
        </div>
      </footer>
    <?php else: ?>
      <div class="panel-card" style="max-width:520px;margin:20px auto;text-align:center;padding:34px;">
        <h3 style="margin-top:0;">No Pending Invitations</h3>
        <p class="text-muted" style="font-size:13px;">You do not have an open invitation right now. Trigger a demo invitation or return to your workspace.</p>
        <div style="display:flex;gap:10px;justify-content:center;margin-top:16px;">
          <a href="dashboard.php" class="button ghost">&larr; Back to Projects</a>
          <form method="POST" action="invitation_review.php">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="trigger_demo">
            <button type="submit" class="button primary">Send Demo Invitation</button>
          </form>
        </div>
      </div>
    <?php endif; ?>
  </div>
</main>

<?php include __DIR__ . '/includes/footer.php'; ?>
