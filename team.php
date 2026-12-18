<?php
/**
 * StickyFlow Team Directory & Role-Based Developer Invitations (WP-04 / Member 4)
 * Pure Multi-Page XAMPP PHP (Zero JSON REST API).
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

/**
 * Helper to create a real invitation & notification whenever a PM invites a developer.
 */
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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $teamRedirect = "team.php?project_id={$projectId}";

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
        setFlash("Invitation sent to {$email} as {$role}!", 'success');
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
        setFlash("Successfully sent batch invitations to {$count} developer(s)!", 'success');
        redirect($teamRedirect);
    }

    if ($action === 'resend_invite') {
        $email = strtolower(trim($_POST['email'] ?? ''));
        if ($email) {
            $pdo->prepare("UPDATE `project_invitations` SET `created_at` = NOW(), `status` = 'pending' WHERE `project_id` = ? AND `recipient_email` = ?")
                ->execute([$projectId, $email]);
            setFlash("Invitation reminder re-sent to {$email}.", 'success');
        }
        redirect($teamRedirect);
    }

    if ($action === 'remove_member') {
        $memberId = (int)($_POST['member_id'] ?? 0);
        if ($memberId > 0) {
            $pdo->prepare("DELETE FROM `project_members` WHERE `id` = ? AND `project_id` = ? AND (`user_id` IS NULL OR `user_id` != ?)")
                ->execute([$memberId, $projectId, $userId]);
            setFlash('Team member removed.', 'success');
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

$pageTitle = 'StickyFlow • Team & Invitations';
$activePage = 'team';
$activeProjectId = $projectId;
include __DIR__ . '/includes/header.php';
?>

<main id="view-team-invite" class="main-wrap">
  <div id="teamInviteContent">
    <section class="board-heading team-heading">
      <div>
        <div class="eyebrow">
          <svg width="14" height="14" fill="none" viewBox="0 0 24 24" stroke="currentColor"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>
          <span>Team &amp; Access Management</span>
        </div>
        <h2>Team Roster &amp; Invites &bull; <?= e($project['title']) ?></h2>
        <p>Assemble your squad, assign project roles, and track invitation responses.</p>
      </div>

      <div style="display:flex; align-items:center; gap:10px;">
        <a href="board.php?project_id=<?= $projectId ?>" class="button ghost">&larr; Board View</a>
      </div>
    </section>

    <section class="kpi-grid team-summary-grid">
      <div class="kpi-card">
        <div class="kpi-top"><span>Total Team Members</span><span class="kpi-dot" style="background:#5795d6;"></span></div>
        <div class="kpi-val"><?= (int)($counts['total'] ?? 0) ?></div>
        <div class="kpi-sub">Assigned to this project</div>
      </div>

      <div class="kpi-card">
        <div class="kpi-top"><span>Active Developers</span><span class="kpi-dot" style="background:#5ca980;"></span></div>
        <div class="kpi-val"><?= (int)($counts['active_count'] ?? 0) ?></div>
        <div class="kpi-sub">Collaborating on board</div>
      </div>

      <div class="kpi-card">
        <div class="kpi-top"><span>Pending Invites</span><span class="kpi-dot" style="background:#eeaf48;"></span></div>
        <div class="kpi-val"><?= (int)($counts['pending_count'] ?? 0) ?></div>
        <div class="kpi-sub">Awaiting response</div>
      </div>

      <div class="kpi-card">
        <div class="kpi-top"><span>Target Delivery Date</span><span class="kpi-dot" style="background:#a575ca;"></span></div>
        <div class="kpi-val" style="font-size:22px; padding-top:6px;"><?= e($project['due_date'] ?: '2027-02-28') ?></div>
        <div class="kpi-sub">Sprint release deadline</div>
      </div>
    </section>

    <div class="content-grid" style="grid-template-columns: 1.15fr 1fr; margin-top:20px;">
      <!-- Left: Dispatch Developer Invitations (PM Only per FR-012) -->
      <div class="panel-card">
        <div class="panel-header">
          <div>
            <h3>
              <svg width="18" height="18" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18 9v3m0 0v3m0-3h3m-3 0h-3m-2-5a4 4 0 11-8 0 4 4 0 018 0zM3 20a6 6 0 0112 0v1H3v-1z"/></svg>
              <span>Dispatch Developer Invitations</span>
            </h3>
            <p><?= $isPm ? 'Invite engineers and designers to join your Kanban workspace' : 'Project Manager permissions required to invite or remove members (FR-012).' ?></p>
          </div>

          <?php if ($isPm): ?>
            <div class="time-group">
              <button type="button" id="modeBtnSingle" class="time-btn active" onclick="InvitesView.setMode('single')">Single Developer</button>
              <button type="button" id="modeBtnBatch" class="time-btn" onclick="InvitesView.setMode('batch')">Batch / Multiple</button>
            </div>
          <?php endif; ?>
        </div>

        <div class="share-link-box" style="background:var(--surface-soft); padding:12px 16px; border-radius:14px; border:1px solid var(--line); margin-bottom:20px;">
          <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:6px;">
            <span style="font-size:11px; font-weight:800; text-transform:uppercase; color:var(--muted); letter-spacing:0.06em;">Quick Shareable Join Link</span>
            <button type="button" class="button ghost" style="height:28px; padding:0 10px; font-size:11px;" onclick="InvitesView.copyJoinLink()">
              <span id="copyLinkBtnText">Copy Link</span>
            </button>
          </div>
          <input type="text" id="shareJoinLinkInput" readonly value="<?= e($joinLink) ?>" style="width:100%; font-size:12px; background:var(--surface); border:1px solid var(--line); border-radius:8px; padding:6px 10px; color:var(--muted); outline:none;" onclick="this.select()">
        </div>

        <?php if ($isPm): ?>
          <form method="POST" action="team.php?project_id=<?= $projectId ?>" id="inviteDispatchForm">
            <input type="hidden" name="action" id="inviteFormAction" value="invite_single">
            <input type="hidden" name="project_id" value="<?= $projectId ?>">

            <div id="inviteSingleFields">
              <div class="form-group" style="margin-bottom:14px;">
                <label for="invDevName" style="display:block; font-size:12px; font-weight:700; margin-bottom:4px;">Developer Name *</label>
                <input type="text" name="name" id="invDevName" placeholder="e.g. Sarah Chen" required style="width:100%; padding:10px 14px; border-radius:10px; border:1px solid var(--line); background:var(--surface); color:var(--text); font-size:13px;">
              </div>

              <div class="form-group" style="margin-bottom:14px;">
                <label for="invDevEmail" style="display:block; font-size:12px; font-weight:700; margin-bottom:4px;">Developer Email Address *</label>
                <input type="email" name="email" id="invDevEmail" placeholder="sarah@stickyflow.dev" required style="width:100%; padding:10px 14px; border-radius:10px; border:1px solid var(--line); background:var(--surface); color:var(--text); font-size:13px;">
              </div>
            </div>

            <div id="inviteBatchFields" style="display:none;">
              <div class="form-group" style="margin-bottom:14px;">
                <label for="invBatchEmails" style="display:block; font-size:12px; font-weight:700; margin-bottom:4px;">Developer Email Addresses (comma or line separated) *</label>
                <textarea name="batch_emails" id="invBatchEmails" rows="4" placeholder="sarah@stickyflow.dev&#10;david@stickyflow.dev&#10;elena@stickyflow.dev" style="width:100%; padding:10px 14px; border-radius:10px; border:1px solid var(--line); background:var(--surface); color:var(--text); font-size:13px; font-family:monospace;"></textarea>
              </div>
            </div>

            <div class="form-group" style="margin-bottom:14px;">
              <label for="invDevRole" style="display:block; font-size:12px; font-weight:700; margin-bottom:4px;">Assigned Role</label>
              <input type="text" name="role" id="invDevRole" value="Frontend Engineer" required style="width:100%; padding:10px 14px; border-radius:10px; border:1px solid var(--line); background:var(--surface); color:var(--text); font-size:13px;">

              <div class="role-suggestion-chips" style="display:flex; flex-wrap:wrap; gap:6px; margin-top:8px;">
                <span class="role-chip" onclick="InvitesView.setRole('Frontend Engineer')">+ Frontend Engineer</span>
                <span class="role-chip" onclick="InvitesView.setRole('Backend Engineer')">+ Backend Engineer</span>
                <span class="role-chip" onclick="InvitesView.setRole('UI/UX Designer')">+ UI/UX Designer</span>
                <span class="role-chip" onclick="InvitesView.setRole('Fullstack Engineer')">+ Fullstack Engineer</span>
                <span class="role-chip" onclick="InvitesView.setRole('QA Engineer')">+ QA Engineer</span>
              </div>
            </div>

            <div class="form-group" style="margin-bottom:18px;">
              <label for="invDevNote" style="display:block; font-size:12px; font-weight:700; margin-bottom:4px;">Personal Note from PM (Optional)</label>
              <textarea name="note" id="invDevNote" rows="2" placeholder="Hey! We'd love your skills to help drive the sprint release forward..." style="width:100%; padding:10px 14px; border-radius:10px; border:1px solid var(--line); background:var(--surface); color:var(--text); font-size:13px;"></textarea>
            </div>

            <button type="submit" class="button primary" style="width:100%; justify-content:center; height:42px;">
              <span>Send Developer Invitation</span>
            </button>
          </form>
        <?php else: ?>
          <div style="background:rgba(178,126,30,0.12);border:1px solid rgba(178,126,30,0.35);padding:16px;border-radius:12px;font-size:13px;color:var(--text);line-height:1.5;">
            <strong>Contributor Access View (FR-012):</strong> You are signed in as a Team Contributor on this board. Only the Project Manager (<b><?= e($project['manager_name']) ?></b>) may send invitations or remove collaborators.
          </div>
        <?php endif; ?>
      </div>

      <!-- Right: Team Directory & Invites Panel -->
      <div class="panel-card">
        <div class="panel-header">
          <div>
            <h3><span>Team Directory &amp; Invites</span></h3>
            <p>Roster of active developers and outstanding invites</p>
          </div>

          <div class="time-group">
            <a href="team.php?project_id=<?= $projectId ?>&status=all" class="time-btn <?= $statusFilter === 'all' ? 'active' : '' ?>" style="text-decoration:none;">All</a>
            <a href="team.php?project_id=<?= $projectId ?>&status=active" class="time-btn <?= $statusFilter === 'active' ? 'active' : '' ?>" style="text-decoration:none;">Active</a>
            <a href="team.php?project_id=<?= $projectId ?>&status=pending" class="time-btn <?= $statusFilter === 'pending' ? 'active' : '' ?>" style="text-decoration:none;">Pending</a>
          </div>
        </div>

        <div style="margin-bottom:14px;">
          <input type="text" id="teamSearchInput" placeholder="Search team by name, email or role..." oninput="InvitesView.filterRoster()" style="width:100%; padding:8px 12px; border-radius:10px; border:1px solid var(--line); background:var(--surface); color:var(--text); font-size:12px;">
        </div>

        <div class="team-roster-list" style="display:flex; flex-direction:column; gap:8px; max-height:440px; overflow-y:auto; padding-right:4px;">
          <?php if (!empty($members)): ?>
            <?php foreach ($members as $m): $isActive = $m['status'] === 'active'; ?>
              <div class="roster-row" data-search="<?= e(strtolower($m['name'] . ' ' . $m['email'] . ' ' . $m['role'])) ?>" style="display:flex; align-items:center; justify-content:space-between; padding:10px 14px; border-radius:12px; border:1px solid var(--line); background:var(--surface-soft);">
                <div class="roster-info" style="display:flex; align-items:center; gap:10px;">
                  <div class="roster-avatar" style="width:30px; height:30px; border-radius:50%; background:<?= e($m['avatar_color'] ?: '#5795d6') ?>; color:#fff; display:grid; place-items:center; font-size:11px; font-weight:800;">
                    <?= e(strtoupper(substr($m['name'] ?: 'D', 0, 1))) ?>
                  </div>
                  <div>
                    <strong style="font-size:13px; color:var(--text);"><?= e($m['name']) ?></strong>
                    <div style="font-size:11px; color:var(--muted);"><?= e($m['role']) ?> &bull; <small><?= e($m['email']) ?></small></div>
                  </div>
                </div>

                <div style="display:flex; align-items:center; gap:8px;">
                  <span style="font-size:10px; font-weight:800; padding:2px 8px; border-radius:99px; text-transform:uppercase; <?= $isActive ? 'background:#c3edd0; color:#153e24;' : 'background:#f9e89a; color:#5c4a04;' ?>">
                    <?= e($m['status']) ?>
                  </span>

                  <?php if ($isPm && !$isActive): ?>
                    <form method="POST" action="team.php?project_id=<?= $projectId ?>" style="display:inline;">
                      <input type="hidden" name="action" value="resend_invite">
                      <input type="hidden" name="email" value="<?= e($m['email']) ?>">
                      <button type="submit" class="button ghost" style="height:26px; padding:0 8px; font-size:10px;" title="Resend invitation">Resend</button>
                    </form>
                  <?php endif; ?>

                  <?php if ($isPm && (int)$m['user_id'] !== $userId): ?>
                    <form method="POST" action="team.php?project_id=<?= $projectId ?>" onsubmit="return confirm('Remove <?= e(addslashes($m['name'])) ?> from project?');" style="display:inline;">
                      <input type="hidden" name="action" value="remove_member">
                      <input type="hidden" name="member_id" value="<?= (int)$m['id'] ?>">
                      <button type="submit" class="button ghost" style="height:26px; width:26px; padding:0; justify-content:center; color:#d9534f;" title="Remove member">&times;</button>
                    </form>
                  <?php endif; ?>
                </div>
              </div>
            <?php endforeach; ?>
          <?php else: ?>
            <div style="text-align:center; padding:30px; color:var(--muted); font-size:13px;">No team members found matching your filter.</div>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>
</main>

<script src="assets/js/invites.js"></script>
<?php include __DIR__ . '/includes/footer.php'; ?>
