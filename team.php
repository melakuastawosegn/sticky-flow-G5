<?php
/**
 * StickyFlow Team Directory & Role Invitations (WP-04 / Member 4)
 * Branch: feat/m4-team-alerts | Spec: docs/work-packages/Member_4_Team_Invitations_And_Notifications.pdf
 *
 * TODO (Member 4):
 *   1. Enforce requireAuth() + checkProjectAccess($pdo, $projectId, $user) -> denyAccess(..., 403).
 *   2. Enforce strict PM-only RBAC on ALL POST actions ($isPm = (int)$project['manager_id'] === $userId):
 *      non-PM Contributors must receive HTTP 403 via denyAccess(..., 403) (FR-012 / TC-012).
 *   3. Handle PRG POST actions: invite_single, invite_batch, resend_invite, remove_member.
 *      Insert across `project_members`, `project_invitations`, AND `notifications` for registered recipients.
 *   4. Filter directory rows by `?status=all|active|pending` and render shareable `?join={projectId}` link.
 */
require_once __DIR__ . '/config/database.php';

$user = requireAuth();
$pdo = Database::getConnection();
$projectId = (int)($_GET['project_id'] ?? 1);
$teamRedirect = "team.php?project_id={$projectId}";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    // TODO (Member 4 / feat/m4-team-alerts): Check $isPm and enforce denyAccess(..., 403) for contributors
    setFlash("TODO (Member 4 / feat/m4-team-alerts): Implement POST '{$action}' on team.php.", 'error');
    redirect($teamRedirect);
}

$shareJoinLink = appUrl("index.php?join={$projectId}");
$pageTitle = 'StickyFlow • Team Directory';
$activePage = 'team';
$activeProjectId = $projectId;
include __DIR__ . '/includes/header.php';
?>

<main id="view-team-invite" class="team-page main-wrap">
  <section class="board-heading">
    <div>
      <div class="eyebrow"><span>Team Collaboration &bull; Project #<?= $projectId ?></span></div>
      <h2>WP-04 Team Directory Starter (Member 4)</h2>
      <p>Implement PM-only RBAC (HTTP 403), single/batch invitations, and roster filters on branch <code>feat/m4-team-alerts</code>.</p>
    </div>
  </section>

  <section class="team-layout">
    <div class="panel-card">
      <div class="mode-tabs" style="display:flex; gap:8px; margin-bottom:14px;">
        <button type="button" class="button ghost active" id="modeBtnSingle" onclick="InvitesView.setMode('single')">Single Invite</button>
        <button type="button" class="button ghost" id="modeBtnBatch" onclick="InvitesView.setMode('batch')">Batch Invite</button>
      </div>

      <form method="POST" action="team.php?project_id=<?= $projectId ?>" style="display:flex; flex-direction:column; gap:12px;">
        <input type="hidden" name="action" id="inviteFormAction" value="invite_single">

        <div id="inviteSingleFields">
          <label class="field">
            <span>Developer name</span>
            <input type="text" name="name" id="invDevName" required placeholder="Elena Rostova">
          </label>
          <label class="field" style="margin-top:10px;">
            <span>Developer email</span>
            <input type="email" name="email" id="invDevEmail" required placeholder="elena@stickyflow.dev">
          </label>
        </div>

        <div id="inviteBatchFields" style="display:none;">
          <label class="field">
            <span>Team emails (comma or newline separated)</span>
            <textarea name="batch_emails" id="invBatchEmails" rows="3" placeholder="elena@stickyflow.dev, devon@stickyflow.dev"></textarea>
          </label>
        </div>

        <label class="field">
          <span>Role</span>
          <input type="text" name="role" id="invDevRole" value="Frontend Engineer">
        </label>

        <div style="display:flex; flex-wrap:wrap; gap:6px;">
          <button type="button" class="role-chip" onclick="InvitesView.setRole('Frontend Engineer')">Frontend Engineer</button>
          <button type="button" class="role-chip" onclick="InvitesView.setRole('Backend Engineer')">Backend Engineer</button>
          <button type="button" class="role-chip" onclick="InvitesView.setRole('UI/UX Designer')">UI/UX Designer</button>
          <button type="button" class="role-chip" onclick="InvitesView.setRole('QA Engineer')">QA Engineer</button>
        </div>

        <label class="field">
          <span>Personal PM note</span>
          <textarea name="note" rows="2" placeholder="Welcome to the sprint!"></textarea>
        </label>

        <button type="submit" class="button primary">Send Project Invitation</button>
      </form>

      <div style="margin-top:18px; padding-top:14px; border-top:1px solid var(--line);">
        <label class="field">
          <span>Shareable Join Link</span>
          <div style="display:flex; gap:8px;">
            <input type="text" id="shareJoinLinkInput" readonly value="<?= e($shareJoinLink) ?>">
            <button type="button" class="button ghost" onclick="InvitesView.copyJoinLink()"><span id="copyLinkBtnText">Copy Link</span></button>
          </div>
        </label>
      </div>
    </div>

    <div class="panel-card">
      <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:14px;">
        <h3 style="margin:0;">Collaborators Roster</h3>
        <input type="text" id="teamSearchInput" class="select-dropdown" placeholder="Search roster..." oninput="InvitesView.filterRoster()">
      </div>
      <div class="roster-row" data-search="sample member">
        <div>
          <strong><?= e($user['name']) ?></strong>
          <div style="font-size:12px; color:var(--muted);"><?= e($user['email']) ?> &bull; Wire `project_members` query on feat/m4-team-alerts</div>
        </div>
      </div>
    </div>
  </section>
</main>

<script src="assets/js/invites.js"></script>
<?php include __DIR__ . '/includes/footer.php'; ?>
