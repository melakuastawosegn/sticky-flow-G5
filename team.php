<?php
/**
 * StickyFlow Team Directory & Role-Based Developer Invitations (WP-04 / Member 4)
 * Pure Multi-Page XAMPP PHP (Zero JSON REST API) using full team-* design tokens in style.css.
 * Implements FR-012 (PM RBAC 403), FR-013 (Single & Batch Invites + Role Chips),
 * FR-014 (Shareable Join Link & Searchable Filtered Directory), and NFR-010.
 */

require_once __DIR__ . '/config/database.php';

$pdo = Database::getConnection();
$user = requireAuth();
$userId = (int)$user['id'];
$projectId = (int)($_GET['project_id'] ?? ($_POST['project_id'] ?? 0));

if (!$projectId) {
    $stmtFirst = $pdo->prepare("
        SELECT id FROM `projects`
        WHERE manager_id = ? OR is_sample = 1 OR id IN (
            SELECT project_id FROM `project_members` WHERE email = ? AND status = 'active'
        )
        ORDER BY is_sample DESC, id ASC LIMIT 1
    ");
    $stmtFirst->execute([$userId, $user['email']]);
    $projectId = (int)$stmtFirst->fetchColumn();
}

if (!$projectId) {
    setFlash('Select or create a project first to manage its team.', 'error');
    redirect('dashboard.php');
}

$project = checkProjectAccess($pdo, $projectId, $user);
if (!$project) {
    denyAccess('403 Forbidden • Project Access Denied', 'You do not have permission to view this project team.', 403);
}
$isPm = (bool)$project['is_pm'];

function dispatchInvitationRecord(PDO $pdo, array $project, array $pmUser, string $email, string $name, string $role, string $note): void {
    $avatarColors = ['#5795d6', '#5ca980', '#eeaf48', '#a575ca', '#d9534f', '#235c47'];
    $color = $avatarColors[array_rand($avatarColors)];

    $stmtUser = $pdo->prepare("SELECT `id` FROM `users` WHERE `email` = ? LIMIT 1");
    $stmtUser->execute([$email]);
    $targetUserId = $stmtUser->fetchColumn();

    $pdo->prepare("
        INSERT INTO `project_members` (`project_id`, `user_id`, `name`, `email`, `role`, `status`, `avatar_color`)
        VALUES (?, ?, ?, ?, ?, 'pending', ?)
    ")->execute([(int)$project['id'], $targetUserId ?: null, $name, $email, $role, $color]);

    $pdo->prepare("
        INSERT INTO `project_invitations` (`project_id`, `sender_id`, `sender_name`, `recipient_email`, `role`, `duration`, `sprints`, `start_date`, `due_date`, `note`, `status`)
        VALUES (?, ?, ?, ?, ?, ?, ?, CURDATE(), ?, ?, 'pending')
    ")->execute([
        (int)$project['id'],
        (int)$pmUser['id'],
        $pmUser['name'],
        $email,
        $role,
        $project['duration'] ?? '3 Months',
        $project['sprints'] ?? '6 Bi-weekly Sprints',
        $project['due_date'] ?? null,
        $note ?: 'You have been invited to collaborate on ' . $project['title'] . '.',
    ]);

    if ($targetUserId) {
        $pdo->prepare("
            INSERT INTO `notifications` (`user_id`, `sender_name`, `project_id`, `title`, `message`, `offered_role`, `is_read`)
            VALUES (?, ?, ?, 'Project Invitation', ?, ?, 0)
        ")->execute([
            (int)$targetUserId,
            $pmUser['name'],
            (int)$project['id'],
            "{$pmUser['name']} invited you to join {$project['title']} as {$role}.",
            $role,
        ]);
    }
}

function resolveRoleBadgeClass(string $role): string {
    $r = strtolower($role);
    if (str_contains($r, 'manager') || str_contains($r, 'pm')) return 'role-pm';
    if (str_contains($r, 'front')) return 'role-frontend';
    if (str_contains($r, 'back')) return 'role-backend';
    if (str_contains($r, 'ui') || str_contains($r, 'ux') || str_contains($r, 'design')) return 'role-uiux';
    if (str_contains($r, 'qa') || str_contains($r, 'test')) return 'role-qa';
    if (str_contains($r, 'dev')) return 'role-devops';
    return 'role-fullstack';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $teamRedirect = "team.php?project_id={$projectId}";
    verifyCsrfOrFail($teamRedirect, 'Back to Team');

    if (!$isPm) {
        denyAccess('403 Forbidden • PM Permission Required', 'Only the Project Manager can dispatch invitations or remove team members.', 403, $teamRedirect, 'Back to Team');
    }

    if ($action === 'invite_single') {
        $name = trim($_POST['name'] ?? '');
        $email = strtolower(trim($_POST['email'] ?? ''));
        $role = trim($_POST['role'] ?? 'Frontend Engineer');
        $note = trim($_POST['note'] ?? '');

        if (empty($name) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            setFlash('Please provide a valid developer name and email address.', 'error');
            redirect($teamRedirect);
        }

        $stmtCheck = $pdo->prepare("SELECT `id` FROM `project_members` WHERE `project_id` = ? AND `email` = ?");
        $stmtCheck->execute([$projectId, $email]);
        if ($stmtCheck->fetch()) {
            setFlash('This developer has already been invited or is already on the team.', 'error');
            redirect($teamRedirect);
        }

        dispatchInvitationRecord($pdo, $project, $user, $email, $name, $role, $note);
        setFlash("Invitation sent to {$email} as {$role}", 'success');
        redirect($teamRedirect);
    }

    if ($action === 'invite_batch') {
        $rawEmails = $_POST['batch_emails'] ?? '';
        $role = trim($_POST['role'] ?? 'Frontend Engineer');
        $note = trim($_POST['note'] ?? '');

        $emails = array_values(array_unique(array_filter(
            array_map(fn($em) => strtolower(trim($em)), preg_split('/[\n,]+/', $rawEmails)),
            fn($em) => (bool)filter_var($em, FILTER_VALIDATE_EMAIL)
        )));

        if (empty($emails)) {
            setFlash('Please provide at least one valid email address.', 'error');
            redirect($teamRedirect);
        }

        $count = 0;
        $stmtCheck = $pdo->prepare("SELECT `id` FROM `project_members` WHERE `project_id` = ? AND `email` = ?");
        foreach ($emails as $email) {
            $stmtCheck->execute([$projectId, $email]);
            if (!$stmtCheck->fetch()) {
                $prefix = explode('@', $email)[0];
                $cleanName = ucwords(preg_replace('/[._-]+/', ' ', $prefix));
                dispatchInvitationRecord($pdo, $project, $user, $email, $cleanName, $role, $note);
                $count++;
            }
        }
        setFlash("Sent batch invitations to {$count} developer(s)", 'success');
        redirect($teamRedirect);
    }

    if ($action === 'resend_invite') {
        $email = strtolower(trim($_POST['email'] ?? ''));
        if ($email) {
            $pdo->prepare("UPDATE `project_invitations` SET `created_at` = NOW(), `status` = 'pending' WHERE `project_id` = ? AND `recipient_email` = ?")
                ->execute([$projectId, $email]);
            setFlash("Invitation reminder re-sent to {$email}", 'success');
        }
        redirect($teamRedirect);
    }

    if ($action === 'remove_member') {
        $memberId = (int)($_POST['member_id'] ?? 0);
        if ($memberId > 0) {
            $pdo->prepare("DELETE FROM `project_members` WHERE `id` = ? AND `project_id` = ? AND (`user_id` IS NULL OR `user_id` != ?)")
                ->execute([$memberId, $projectId, $userId]);
            setFlash('Team member removed', 'success');
        }
        redirect($teamRedirect);
    }
}

$statusFilter = $_GET['status'] ?? 'all';
$sqlMembers = "SELECT * FROM `project_members` WHERE `project_id` = ?";
$params = [$projectId];
if (in_array($statusFilter, ['active', 'pending'], true)) {
    $sqlMembers .= " AND `status` = ?";
    $params[] = $statusFilter;
}
$sqlMembers .= " ORDER BY `status` ASC, `id` ASC";
$stmtMem = $pdo->prepare($sqlMembers);
$stmtMem->execute($params);
$members = $stmtMem->fetchAll();

$stmtCounts = $pdo->prepare("
    SELECT COUNT(*) AS total,
           SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active_count,
           SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_count
    FROM `project_members` WHERE `project_id` = ?
");
$stmtCounts->execute([$projectId]);
$counts = $stmtCounts->fetch();

$joinLink = appUrl("index.php?join={$projectId}");

$pageTitle = 'StickyFlow — Team & Invitations';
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
          Team &amp; Access Management
        </div>
        <h2>Team Roster &amp; Invites &bull; <?= e($project['title']) ?></h2>
        <p>Assemble your squad, assign project roles, and track invitation responses.</p>
      </div>

      <div class="pm-status-banner <?= $isPm ? 'is-pm' : '' ?>">
        <div class="pm-icon-wrap">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
        </div>
        <div>
          <strong><?= $isPm ? 'Project Manager (Full Control)' : 'Team Contributor (Read-Only)' ?></strong>
          <span><?= $isPm ? 'You can invite new collaborators, resend offers, and manage the squad.' : 'Only ' . e($project['manager_name']) . ' can add or remove board collaborators (FR-012).' ?></span>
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
      <span>Pending Invites</span>
      <strong><?= (int)($counts['pending_count'] ?? 0) ?></strong>
    </div>
    <div class="team-metric-card">
      <span>Target Delivery</span>
      <strong style="font-size:20px;"><?= e(!empty($project['due_date']) ? date('M j, Y', strtotime($project['due_date'])) : 'Feb 28, 2027') ?></strong>
    </div>
  </section>

  <div class="team-content-grid">
    <!-- Left: Dispatch Developer Invitations (PM Only per FR-012) -->
    <div class="team-card">
      <div class="team-card-header">
        <div>
          <h3>Dispatch Developer Invitations</h3>
          <p><?= $isPm ? 'Invite engineers and designers to join your Kanban workspace.' : 'Project Manager permissions required to invite or remove members.' ?></p>
        </div>
      </div>

      <?php if ($isPm): ?>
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
              <input type="text" name="name" id="invDevName" placeholder="e.g. Sarah Chen" required>
            </label>

            <label class="field">
              <span>Developer Email Address *</span>
              <input type="email" name="email" id="invDevEmail" placeholder="sarah@stickyflow.dev" required>
            </label>
          </div>

          <div id="inviteBatchFields" style="display:none;">
            <label class="field">
              <span>Developer Email Addresses (comma or line separated) *</span>
              <textarea name="batch_emails" id="invBatchEmails" rows="4" placeholder="sarah@stickyflow.dev&#10;david@stickyflow.dev&#10;elena@stickyflow.dev" style="font-family:monospace;"></textarea>
            </label>
          </div>

          <div class="field">
            <span>Assigned Role</span>
            <input type="text" name="role" id="invDevRole" value="Frontend Engineer" required>
            <div class="role-chips-box">
              <span class="role-chips-label">Quick Roles:</span>
              <div class="role-chips-list">
                <?php foreach (['Frontend Engineer', 'Backend Engineer', 'UI/UX Designer', 'Fullstack Engineer', 'QA Engineer'] as $rChip): ?>
                  <button type="button" class="role-chip-btn <?= $rChip === 'Frontend Engineer' ? 'selected' : '' ?>" onclick="InvitesView.setRole('<?= e($rChip) ?>', this)">+ <?= e($rChip) ?></button>
                <?php endforeach; ?>
              </div>
            </div>
          </div>

          <label class="field">
            <span>Personal Note from PM (Optional)</span>
            <textarea name="note" id="invDevNote" rows="2" placeholder="Hey! We'd love your skills to help drive the sprint release forward..."></textarea>
          </label>

          <button type="submit" class="button primary" style="width:100%;">
            Send Developer Invitation
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14M14 7l5 5-5 5"/></svg>
          </button>
        </form>
      <?php else: ?>
        <div class="auth-alert info" style="margin-bottom:0;">
          <strong>Contributor Access View (FR-012):</strong> Only the Project Manager (<b><?= e($project['manager_name']) ?></b>) may send invitations or remove collaborators.
        </div>
      <?php endif; ?>

      <div class="invite-link-box">
        <div class="invite-link-label">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>
          Quick Shareable Join Link
        </div>
        <div class="invite-link-input-group">
          <input type="text" id="shareJoinLinkInput" readonly value="<?= e($joinLink) ?>" onclick="this.select()">
          <button type="button" class="copy-link-btn" id="copyJoinLinkBtn" onclick="InvitesView.copyJoinLink()">
            <span id="copyLinkBtnText">Copy Link</span>
          </button>
        </div>
      </div>
    </div>

    <!-- Right: Team Directory & Invites Panel -->
    <div class="team-card">
      <div class="team-card-header">
        <div>
          <h3>Team Directory &amp; Invites</h3>
          <p>Roster of active developers and outstanding invites</p>
        </div>
      </div>

      <div class="roster-toolbar">
        <div class="roster-search">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg>
          <input type="text" id="teamSearchInput" placeholder="Search team by name, email or role..." oninput="InvitesView.filterRoster()">
        </div>

        <div class="roster-filters">
          <a href="team.php?project_id=<?= $projectId ?>&status=all" class="roster-filter-btn <?= $statusFilter === 'all' ? 'active' : '' ?>">All</a>
          <a href="team.php?project_id=<?= $projectId ?>&status=active" class="roster-filter-btn <?= $statusFilter === 'active' ? 'active' : '' ?>">Active</a>
          <a href="team.php?project_id=<?= $projectId ?>&status=pending" class="roster-filter-btn <?= $statusFilter === 'pending' ? 'active' : '' ?>">Pending</a>
        </div>
      </div>

      <div class="roster-list">
        <?php if (!empty($members)): ?>
          <?php foreach ($members as $m): $isActive = $m['status'] === 'active'; $roleCls = resolveRoleBadgeClass($m['role']); ?>
            <div class="roster-item" data-search="<?= e(strtolower($m['name'] . ' ' . $m['email'] . ' ' . $m['role'])) ?>">
              <div class="roster-user-info">
                <div class="dev-avatar" style="background:<?= e($m['avatar_color'] ?: '#5795d6') ?>;">
                  <?= e(strtoupper(substr($m['name'] ?: 'D', 0, 1))) ?>
                </div>
                <div class="roster-user-text">
                  <h4><?= e($m['name']) ?></h4>
                  <p><?= e($m['email']) ?></p>
                </div>
              </div>

              <div class="roster-badges">
                <span class="role-badge <?= e($roleCls) ?>"><?= e($m['role']) ?></span>
                <span class="status-badge <?= $isActive ? 'status-active' : 'status-pending' ?>"><?= e($m['status']) ?></span>

                <div class="roster-actions">
                  <?php if ($isPm && !$isActive): ?>
                    <form method="POST" action="team.php?project_id=<?= $projectId ?>" style="display:inline;">
                      <?= csrfField() ?>
                      <input type="hidden" name="action" value="resend_invite">
                      <input type="hidden" name="email" value="<?= e($m['email']) ?>">
                      <button type="submit" class="roster-btn" title="Resend invitation">Resend</button>
                    </form>
                  <?php endif; ?>

                  <?php if ($isPm && (int)$m['user_id'] !== $userId): ?>
                    <form method="POST" action="team.php?project_id=<?= $projectId ?>" onsubmit="return confirm('Remove <?= e(addslashes($m['name'])) ?> from project?');" style="display:inline;">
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
