<?php
/**
 * StickyFlow Invitation Review & Onboarding Handler (WP-04 / Member 4)
 * Branch: feat/m4-team-alerts | Spec: docs/work-packages/Member_4_Team_Invitations_And_Notifications.pdf
 *
 * TODO (Member 4):
 *   1. Support GET ?id={invId} OR ?join={projectId} to look up the pending invitation + project timeline.
 *   2. Handle POST action="accept": PDO transaction setting project_invitations.status='accepted',
 *      activating/inserting active row in project_members, marking notifications is_read=1,
 *      and PRG redirecting directly into board.php?project_id=... (FR-016).
 *   3. Handle POST action="reject": mark rejected + notifications read, PRG redirect to dashboard.php.
 *   4. Handle POST action="trigger_demo" and action="mark_notifications_read" from navbar bell popover.
 */
require_once __DIR__ . '/config/database.php';

$user = requireAuth();
$pdo = Database::getConnection();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    // TODO (Member 4 / feat/m4-team-alerts): Implement accept, reject, trigger_demo, mark_notifications_read
    setFlash("TODO (Member 4 / feat/m4-team-alerts): Implement POST '{$action}' on invitation_review.php.", 'error');
    redirect('dashboard.php');
}

$invId = (int)($_GET['id'] ?? 0);
$joinProjectId = (int)($_GET['join'] ?? 0);

$pageTitle = 'StickyFlow • Review Invitation';
$activePage = 'review';
$activeProjectId = $joinProjectId > 0 ? $joinProjectId : null;
include __DIR__ . '/includes/header.php';
?>

<main id="view-invitation-review" class="review-main main-wrap">
  <div class="panel-card" style="max-width:680px; margin:24px auto;">
    <span class="sample-badge">WP-04 &bull; Member 4 Starter</span>
    <h2 style="margin:12px 0 8px;">Invitation Review &amp; Onboarding</h2>
    <p style="color:var(--muted); margin-top:0;">
      Implement PDO lookup for <code>?id=<?= $invId ?></code> / <code>?join=<?= $joinProjectId ?></code>,
      the 3-column offer card, and transactional Accept &amp; Join / Decline handlers on branch <code>feat/m4-team-alerts</code>.
    </p>

    <form method="POST" action="invitation_review.php" style="display:flex; gap:10px; margin-top:20px;">
      <input type="hidden" name="invitation_id" value="<?= $invId ?>">
      <input type="hidden" name="project_id" value="<?= $joinProjectId ?>">
      <button type="submit" name="action" value="reject" class="button ghost">Decline</button>
      <button type="submit" name="action" value="accept" class="button primary">Accept &amp; Join Team &rarr;</button>
    </form>
  </div>
</main>

<?php include __DIR__ . '/includes/footer.php'; ?>
