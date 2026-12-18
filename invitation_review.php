<?php
/**
 * StickyFlow Invitation Review & Response Page (WP-04 / Member 4)
 * Pure Multi-Page XAMPP PHP (Zero JSON REST API).
 * Implements FR-014 (?join= deep-link onboarding), FR-015 (Bell Alert & Demo Trigger), & FR-016 (Accept / Reject).
 */

require_once __DIR__ . '/config/database.php';

$pdo = Database::getConnection();
$user = requireAuth();
$userId = (int)$user['id'];
$userEmail = $user['email'];
$userName = $user['name'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $referer = $_SERVER['HTTP_REFERER'] ?? 'dashboard.php';

    if ($action === 'trigger_demo') {
        $stmt = $pdo->query("SELECT `id` FROM `projects` ORDER BY `is_sample` ASC, `id` DESC LIMIT 1");
        $projId = (int)$stmt->fetchColumn();
        if ($projId) {
            $stmtUp = $pdo->prepare("UPDATE `project_invitations` SET `status` = 'pending', `created_at` = NOW() WHERE `project_id` = ? AND `recipient_email` = ?");
            $stmtUp->execute([$projId, $userEmail]);
            if ($stmtUp->rowCount() === 0) {
                $pdo->prepare("
                    INSERT INTO `project_invitations`
                    (`project_id`, `sender_id`, `sender_name`, `recipient_email`, `role`, `duration`, `sprints`, `start_date`, `due_date`, `note`, `status`)
                    VALUES (?, 1, 'Alex Morgan', ?, 'Frontend Engineer', '3 Months', '6 Bi-weekly Sprints', '2026-11-20', '2027-02-28', 'Hey! We really need your skills to polish the sticky-note drag-and-drop feel!', 'pending')
                ")->execute([$projId, $userEmail]);
            }
            setFlash('Demo invitation triggered! Check the notification bell or review below.', 'success');
        }
        redirect('invitation_review.php');
    }

    if ($action === 'mark_notifications_read') {
        $pdo->prepare("UPDATE `notifications` SET `is_read` = 1 WHERE `user_id` = ?")->execute([$userId]);
        setFlash('Alerts marked as read.', 'success');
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
            $role = 'Frontend Engineer';
            if ($invitationId > 0) {
                $pdo->prepare("UPDATE `project_invitations` SET `status` = 'accepted' WHERE `id` = ?")->execute([$invitationId]);
                $stmtGet = $pdo->prepare("SELECT * FROM `project_invitations` WHERE `id` = ?");
                $stmtGet->execute([$invitationId]);
                if ($row = $stmtGet->fetch()) {
                    $projectId = (int)$row['project_id'];
                    $role = $row['role'];
                }
            }

            $stmtCheck = $pdo->prepare("SELECT `id` FROM `project_members` WHERE `project_id` = ? AND `email` = ?");
            $stmtCheck->execute([$projectId, $userEmail]);
            $existingId = $stmtCheck->fetchColumn();

            if ($existingId) {
                $pdo->prepare("UPDATE `project_members` SET `status` = 'active', `user_id` = ?, `role` = ? WHERE `id` = ?")
                    ->execute([$userId, $role, $existingId]);
            } else {
                $pdo->prepare("
                    INSERT INTO `project_members` (`project_id`, `user_id`, `name`, `email`, `role`, `status`, `avatar_color`)
                    VALUES (?, ?, ?, ?, ?, 'active', ?)
                ")->execute([$projectId, $userId, $userName, $userEmail, $role, $user['avatar_color'] ?? '#235c47']);
            }

            $pdo->prepare("UPDATE `notifications` SET `is_read` = 1 WHERE `user_id` = ? AND `project_id` = ?")
                ->execute([$userId, $projectId]);

            $pdo->commit();
            setFlash('Welcome aboard! You accepted the invitation and joined the project board.', 'success');
            redirect("board.php?project_id={$projectId}");
        } catch (Throwable $ex) {
            $pdo->rollBack();
            setFlash('Could not accept invitation: ' . $ex->getMessage(), 'error');
            redirect('dashboard.php');
        }
    }

    if ($action === 'reject') {
        $invitationId = (int)($_POST['invitation_id'] ?? 0);
        if ($invitationId > 0) {
            $pdo->prepare("UPDATE `project_invitations` SET `status` = 'rejected' WHERE `id` = ?")->execute([$invitationId]);
        }
        $pdo->prepare("UPDATE `notifications` SET `is_read` = 1 WHERE `user_id` = ?")->execute([$userId]);
        setFlash('You declined the project invitation.', 'success');
        redirect('dashboard.php');
    }
}

$invId = (int)($_GET['id'] ?? 0);
$joinProjId = (int)($_GET['join'] ?? 0);
$invitation = null;

if ($invId > 0) {
    $stmt = $pdo->prepare("
        SELECT pi.*, p.title AS project_title, p.description AS project_description, p.manager_name
        FROM `project_invitations` pi
        JOIN `projects` p ON p.id = pi.project_id
        WHERE pi.id = ?
        LIMIT 1
    ");
    $stmt->execute([$invId]);
    $invitation = $stmt->fetch();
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
            'duration' => $proj['duration'] ?? '3 Months',
            'sprints' => $proj['sprints'] ?? '6 Bi-weekly Sprints',
            'start_date' => date('Y-m-d'),
            'due_date' => $proj['due_date'] ?? '2027-02-28',
            'note' => "You opened a shareable join link for {$proj['title']}. Accept below to join the workspace immediately.",
        ];
    }
} else {
    $stmt = $pdo->prepare("
        SELECT pi.*, p.title AS project_title, p.description AS project_description, p.manager_name
        FROM `project_invitations` pi
        JOIN `projects` p ON p.id = pi.project_id
        WHERE pi.recipient_email = ? AND pi.status = 'pending'
        ORDER BY pi.created_at DESC
        LIMIT 1
    ");
    $stmt->execute([$userEmail]);
    $invitation = $stmt->fetch();
}

$pageTitle = 'StickyFlow • Review Invitation';
$activePage = 'review';
$activeProjectId = $invitation ? (int)$invitation['project_id'] : null;
include __DIR__ . '/includes/header.php';
?>

<main id="view-invitation-review" class="main-wrap">
  <div class="invitation-review-wrap" id="invitationReviewContainer">
    <?php if ($invitation): ?>
      <div class="invitation-review-card">
        <div class="invitation-review-header">
          <div class="invitation-badge">
            <span style="display:inline-block;width:6px;height:6px;border-radius:50%;background:var(--primary);"></span>
            <span>Pending Invitation</span>
          </div>
          <h2><?= e($invitation['project_title']) ?></h2>
          <div class="invitation-meta-bar">
            <span>Invited by: <b><?= e($invitation['manager_name']) ?></b> (Project Manager)</span>
            <span>&bull;</span>
            <span>Role: <b><?= e($invitation['role']) ?></b></span>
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
              <div style="font:800 22px 'Manrope', sans-serif; color:var(--text);"><?= e($invitation['duration'] ?: '3 Months') ?></div>
              <p style="margin:4px 0 0; color:var(--muted); font-size:12px;"><?= e($invitation['sprints'] ?: '6 Bi-weekly Sprints') ?></p>
            </div>
            <div style="margin-top:14px; padding-top:10px; border-top:1px solid var(--line); font-size:12px; display:flex; flex-direction:column; gap:4px;">
              <div style="display:flex; justify-content:space-between; color:var(--muted);">
                <span>Kickoff:</span> <strong style="color:var(--text);"><?= e($invitation['start_date'] ?: date('Y-m-d')) ?></strong>
              </div>
              <div style="display:flex; justify-content:space-between; color:var(--muted);">
                <span>Target Release:</span> <strong style="color:var(--text);"><?= e($invitation['due_date'] ?: '2027-02-28') ?></strong>
              </div>
            </div>
          </div>

          <div class="invitation-info-card">
            <div>
              <div class="eyebrow" style="margin-bottom:6px; color:#5795d6;">Assigned Role</div>
              <div style="font:800 22px 'Manrope', sans-serif; color:var(--text);"><?= e($invitation['role']) ?></div>
              <p style="margin:4px 0 0; color:var(--muted); font-size:12px;">Core Team Contributor</p>
            </div>
            <div style="margin-top:14px; padding-top:10px; border-top:1px solid var(--line); font-size:12px; display:flex; flex-direction:column; gap:3px; color:var(--muted);">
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
          <span style="font-size:12px; color:var(--muted);">Responding updates your workspace and unlocks the Kanban board.</span>
          <div style="display:flex; align-items:center; gap:10px;">
            <form method="POST" action="invitation_review.php" style="display:inline;">
              <input type="hidden" name="action" value="reject">
              <input type="hidden" name="invitation_id" value="<?= (int)$invitation['id'] ?>">
              <button type="submit" class="button ghost" style="color:#d9534f;">&times; Reject Invitation</button>
            </form>

            <form method="POST" action="invitation_review.php" style="display:inline;">
              <input type="hidden" name="action" value="accept">
              <input type="hidden" name="invitation_id" value="<?= (int)$invitation['id'] ?>">
              <input type="hidden" name="project_id" value="<?= (int)$invitation['project_id'] ?>">
              <button type="submit" class="button primary">&check; Accept Invitation &amp; Join Team</button>
            </form>
          </div>
        </footer>
      </div>
    <?php else: ?>
      <div class="panel-card" style="max-width:520px;margin:20px auto;text-align:center;padding:34px;">
        <h3 style="margin-top:0;">No Pending Invitations</h3>
        <p style="color:var(--muted);font-size:13px;">You do not have an open invitation right now. Trigger a demo invitation or return to your workspace.</p>
        <div style="display:flex;gap:10px;justify-content:center;margin-top:16px;">
          <a href="dashboard.php" class="button ghost">&larr; Back to Projects</a>
          <form method="POST" action="invitation_review.php">
            <input type="hidden" name="action" value="trigger_demo">
            <button type="submit" class="button primary">Send Demo Invitation</button>
          </form>
        </div>
      </div>
    <?php endif; ?>
  </div>
</main>

<?php include __DIR__ . '/includes/footer.php'; ?>
