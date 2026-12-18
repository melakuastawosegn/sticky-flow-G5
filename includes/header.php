<?php
/**
 * StickyFlow Shared Header & Topbar Shell (Owned by Member 1 + Contextual Slots)
 * Styled after stickyflow-plain-js editorial system (favicon, exact 42px topbar controls, theme chrome).
 */

require_once __DIR__ . '/notifications_helper.php';

$pageTitle = $pageTitle ?? 'StickyFlow — Ideas into action';
$activePage = $activePage ?? '';
$activeProjectId = $activeProjectId ?? ($_GET['project_id'] ?? null);
$boardToolbarHtml = $boardToolbarHtml ?? '';
$hideTopbar = $hideTopbar ?? false;
$currentUser = getAuthUser();

$notifData = ['unread_count' => 0, 'has_pending_invitation' => false, 'invitation' => null, 'invitations' => [], 'notifications' => []];
if ($currentUser && !$hideTopbar) {
    try {
        $notifData = getUserNotificationsData(Database::getConnection(), $currentUser);
    } catch (Throwable $ex) {
        // Ignore gracefully before DB setup
    }
}
?>
<!doctype html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta name="csrf-token" content="<?= e(csrfToken()) ?>" />
  <title><?= e($pageTitle) ?></title>
  <link rel="icon" type="image/png" href="favicon.png" />
  <script>
    (function() {
      var saved = localStorage.getItem('stickyflow-theme') || 'light';
      document.documentElement.setAttribute('data-theme', saved);
    })();
  </script>
  <script src="assets/js/vendor/chart.umd.min.js"></script>
  <link rel="stylesheet" href="assets/css/style.css" />
</head>
<body>
<?php if (!$hideTopbar): ?>
  <div class="app-shell">
    <?php if ($currentUser): ?>
      <header class="topbar" id="appHeader">
        <a href="dashboard.php" class="brand">
          <div class="brand-mark"><span></span><span></span><span></span></div>
          <div>
            <h1>StickyFlow</h1>
            <p>Ideas into action</p>
          </div>
        </a>

        <div class="top-actions <?= $activePage === 'dashboard' ? 'dashboard-actions' : '' ?>" id="topActionsContainer">
          <?php if (in_array($activePage, ['board', 'team', 'review', 'analytics'], true)): ?>
            <a href="dashboard.php" class="button ghost back-projects-button" id="backToDashBtn">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
              Projects
            </a>
          <?php endif; ?>

          <?php if (in_array($activePage, ['team', 'review', 'analytics'], true) && !empty($activeProjectId)): ?>
            <a href="board.php?project_id=<?= (int)$activeProjectId ?>" class="button ghost back-projects-button" id="backToBoardBtn">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
              Board View
            </a>
          <?php endif; ?>

          <?php if (!empty($boardToolbarHtml)): ?>
            <?= $boardToolbarHtml ?>
          <?php endif; ?>

          <!-- Notification Bell & Popover (Member 4) -->
          <div style="position: relative;">
            <button type="button" class="bell-button <?= $notifData['unread_count'] > 0 ? 'bell-ringing' : '' ?>" id="bellBtn" title="Notifications" aria-label="Notifications">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9M13.73 21a2 2 0 0 1-3.46 0" />
              </svg>
              <?php if ($notifData['unread_count'] > 0): ?>
                <span class="bell-badge" id="bellBadge"><?= (int)$notifData['unread_count'] ?></span>
              <?php endif; ?>
            </button>

            <div class="notif-dropdown-menu" id="bellDropdown" style="display: none;">
              <div class="notif-dropdown-header">
                <span>Notifications</span>
                <button type="button" onclick="StickyTheme.closeNotifDropdown()">&times; Close</button>
              </div>
              <div id="notifDropdownBody">
                <?php
                  $invList = $notifData['invitations'] ?? (!empty($notifData['invitation']) ? [$notifData['invitation']] : []);
                  foreach ($invList as $inv):
                    $invTs = !empty($inv['created_at']) ? date('M j, g:i a', strtotime($inv['created_at'])) : 'Just now';
                ?>
                  <a href="invitation_review.php?id=<?= (int)$inv['id'] ?>" class="notif-card-item" style="display:block;">
                    <div class="notif-card-top">
                      <div class="pm-icon-wrap" style="width:28px;height:28px;font-size:11px;"><?= e(strtoupper(substr($inv['manager_name'], 0, 1))) ?></div>
                      <strong>Project Invitation</strong>
                      <span style="margin-left:auto;font-size:10px;color:var(--muted);"><?= e($invTs) ?></span>
                    </div>
                    <p class="notif-card-desc">
                      <b><?= e($inv['sender_name'] ?: $inv['manager_name']) ?></b> invited you to join <b><?= e($inv['project_title']) ?></b>
                      <?php if (!empty($inv['sub_team_name'])): ?>
                        <span class="subteam-pill" style="--st-col:<?= e($inv['sub_team_color'] ?: '#235c47') ?>;font-size:10px;padding:1px 7px;"><?= e($inv['sub_team_name']) ?></span>
                      <?php endif; ?>
                      <?php if (($inv['invited_access_role'] ?? 'member') === 'leader'): ?>
                        <span class="role-tier-pill tier-leader" style="font-size:10px;padding:1px 7px;">Leader</span>
                      <?php endif; ?>
                      <span class="status-badge status-pending" style="display:inline-flex;margin-left:4px;font-size:10px;padding:1px 7px;"><?= e($inv['role']) ?></span>
                    </p>
                    <span class="notif-action-chip">Review Invitation &rarr;</span>
                  </a>
                <?php endforeach; ?>

                <?php foreach ($notifData['notifications'] as $n):
                  $notifTs = !empty($n['created_at']) ? date('M j, g:i a', strtotime($n['created_at'])) : 'Just now';
                  $isInvNotif = stripos($n['title'] ?? '', 'Invitation') !== false;
                ?>
                  <div class="notif-card-item">
                    <div class="notif-card-top">
                      <div class="pm-icon-wrap" style="width:28px;height:28px;font-size:11px;"><?= e(strtoupper(substr($n['sender_name'] ?: 'S', 0, 1))) ?></div>
                      <strong><?= e($n['title']) ?></strong>
                      <span style="margin-left:auto;font-size:10px;color:var(--muted);"><?= e($notifTs) ?></span>
                    </div>
                    <p class="notif-card-desc">
                      <?= e($n['message']) ?>
                      <?php if (!empty($n['offered_role'])): ?>
                        <span class="status-badge status-pending" style="display:inline-flex;margin-left:4px;font-size:10px;padding:1px 7px;"><?= e($n['offered_role']) ?></span>
                      <?php endif; ?>
                    </p>
                    <?php if ($isInvNotif): ?>
                      <a href="invitation_review.php" class="notif-action-chip">Review Invitation &rarr;</a>
                    <?php elseif (!empty($n['project_id'])): ?>
                      <a href="board.php?project_id=<?= (int)$n['project_id'] ?>" class="notif-action-chip">Open Board &rarr;</a>
                    <?php endif; ?>
                  </div>
                <?php endforeach; ?>

                <?php if ($notifData['unread_count'] === 0): ?>
                  <div class="notif-empty">
                    <p style="margin:0 0 10px;color:var(--muted);font-size:12px;">No unread notifications</p>
                    <form method="POST" action="invitation_review.php">
                      <?= csrfField() ?>
                      <input type="hidden" name="action" value="trigger_demo">
                      <button type="submit" class="button primary" style="width:100%;font-size:12px;min-height:36px;">
                        Send Demo Invitation
                      </button>
                    </form>
                  </div>
                <?php else: ?>
                  <div style="padding:8px 12px;border-top:1px solid var(--line);text-align:right;">
                    <form method="POST" action="invitation_review.php" style="display:inline;">
                      <?= csrfField() ?>
                      <input type="hidden" name="action" value="mark_notifications_read">
                      <button type="submit" class="button ghost" style="min-height:28px;font-size:11px;padding:0 10px;">Mark alerts read</button>
                    </form>
                  </div>
                <?php endif; ?>
              </div>
            </div>
          </div>

          <!-- Theme Toggle (NFR-006) -->
          <button type="button" class="icon-button" id="themeToggleBtn" data-action="toggle-theme" title="Toggle color theme" aria-label="Toggle color theme">
            <svg id="sunIcon" style="display: none;" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>
            </svg>
            <svg id="moonIcon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M20.5 14.2A8 8 0 0 1 9.8 3.5 8.5 8.5 0 1 0 20.5 14.2Z"/>
            </svg>
          </button>

          <!-- Compact Avatar + Sign Out Button (matching stickyflow-plain-js) -->
          <a href="logout.php" class="signout-button" id="signOutBtn" title="Signed in as <?= e($currentUser['name'] ?? 'User') ?> — Sign out">
            <span id="userAvatarInitial"><?= e(strtoupper(substr($currentUser['name'] ?? 'U', 0, 1))) ?></span>
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M10 5H5a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h5M14 8l4 4-4 4M18 12H8"/>
            </svg>
          </a>
        </div>
      </header>
    <?php endif; ?>
<?php endif; ?>
