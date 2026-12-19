<?php
/**
 * StickyFlow Workspace Projects Dashboard (WP-02 / Member 2)
 * Styled after stickyflow-plain-js editorial layout (.project-grid, .welcome-project-card, .create-project-card, .saved-project-card)
 * Implements FR-004 (Summary Counts), FR-005 (Guided Welcome Board), FR-006 (Create Project), and FR-007 (Isolation).
 */

require_once __DIR__ . '/config/database.php';

$pdo = getDbConnection();
$user = requireAuth();
$userId = (int)$user['id'];
$userEmail = $user['email'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfOrFail('dashboard.php', 'Back to Projects');
    $action = $_POST['action'] ?? '';

    if ($action === 'create_project') {
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $dueDate = null;
        if (!empty($_POST['due_date'])) {
            $dueDate = $_POST['due_date'];
        }

        if (empty($title)) {
            http_response_code(400);
            setFlash('Project title is required.', 'error');
            redirect('dashboard.php');
        }

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("
                INSERT INTO `projects` (`title`, `description`, `manager_id`, `manager_name`, `due_date`)
                VALUES (?, ?, ?, ?, ?)
            ");
            $stmt->execute([$title, $description, $userId, $user['name'], $dueDate]);
            $newProjectId = (int)$pdo->lastInsertId();

            $defaultColumns = ['To do', 'In progress', 'In review', 'Completed'];
            $stmtCol = $pdo->prepare("INSERT INTO `board_columns` (`project_id`, `title`, `sort_order`) VALUES (?, ?, ?)");
            foreach ($defaultColumns as $order => $colTitle) {
                $stmtCol->execute([$newProjectId, $colTitle, $order + 1]);
            }

            $stmtMem = $pdo->prepare("
                INSERT INTO `project_members` (`project_id`, `user_id`, `name`, `email`, `role`, `access_role`, `status`, `avatar_color`)
                VALUES (?, ?, ?, ?, 'Project Manager', 'pm', 'active', ?)
            ");
            $stmtMem->execute([$newProjectId, $userId, $user['name'], $userEmail, $user['avatar_color'] ?? '#235c47']);

            $pdo->commit();
            setFlash('Project created with 4 Kanban columns!', 'success');
            redirect("board.php?project_id={$newProjectId}");
        } catch (Throwable $ex) {
            $pdo->rollBack();
            setFlash('Failed to create project: ' . $ex->getMessage(), 'error');
            redirect('dashboard.php');
        }
    } elseif ($action === 'delete_project') {
        $projectId = (int)($_POST['project_id'] ?? 0);
        if ($projectId > 0) {
            $stmt = $pdo->prepare("DELETE FROM `projects` WHERE `id` = ? AND `manager_id` = ? AND `is_sample` = 0");
            $stmt->execute([$projectId, $userId]);
            if ($stmt->rowCount() > 0) {
                setFlash('Project deleted.', 'success');
            } else {
                denyAccess('403 Forbidden • Cannot Delete Project', 'Cannot delete sample boards or projects owned by another manager.', 403, 'dashboard.php', 'Back to Projects');
            }
        }
        redirect('dashboard.php');
    }
}

// Fetch accessible projects (FR-007 Isolation)
$stmt = $pdo->prepare("
    SELECT p.*,
           COUNT(DISTINCT tc.id) AS task_count,
           COUNT(DISTINCT pm.id) AS member_count
    FROM `projects` p
    LEFT JOIN `task_cards` tc ON tc.project_id = p.id
    LEFT JOIN `project_members` pm ON pm.project_id = p.id
    WHERE p.manager_id = ? OR p.is_sample = 1 OR p.id IN (
        SELECT project_id FROM `project_members` WHERE LOWER(email) = LOWER(?) AND status = 'active'
    )
    GROUP BY p.id
    ORDER BY p.is_sample DESC, p.created_at ASC, p.id ASC
");
$stmt->execute([$userId, $userEmail]);
$projects = $stmt->fetchAll();

$welcomeBoard = null;
$savedProjects = [];
foreach ($projects as $p) {
    if ((int)$p['is_sample'] === 1 && $welcomeBoard === null) {
        $welcomeBoard = $p;
    } else {
        $savedProjects[] = $p;
    }
}

$totalProjects = count($projects);
$stmtTasks = $pdo->prepare("
    SELECT COUNT(*) FROM `task_cards` WHERE `project_id` IN (
        SELECT id FROM `projects` WHERE manager_id = ? OR is_sample = 1 OR id IN (
            SELECT project_id FROM `project_members` WHERE LOWER(email) = LOWER(?) AND status = 'active'
        )
    )
");
$stmtTasks->execute([$userId, $userEmail]);
$totalTasks = (int)$stmtTasks->fetchColumn();

// Compute concise role badge per project (PM vs Sub-Team Leader vs Sub-Team Member)
$userRoleBadges = [];
foreach ($projects as $p) {
    $ctx = getProjectRoleContext($pdo, $p, $user);
    $userRoleBadges[(int)$p['id']] = $ctx;
}

$pageTitle = 'StickyFlow — Workspace';
$activePage = 'dashboard';
include __DIR__ . '/includes/header.php';
?>

<main id="view-dashboard" class="dashboard-main">
  <section class="board-heading dashboard-heading">
    <div>
      <div class="eyebrow">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 3 1.6 4.4L18 9l-4.4 1.6L12 15l-1.6-4.4L6 9l4.4-1.6Z"/></svg>
        Your workspace
      </div>
      <h2>Welcome, <?= e($user['name']) ?></h2>
      <p>Choose a project or start something new.</p>
    </div>

    <div class="board-summary">
      <div>
        <strong id="dashProjCount"><?= (int)$totalProjects ?></strong>
        <span>Projects</span>
      </div>
      <div>
        <strong id="dashTaskCount"><?= (int)$totalTasks ?></strong>
        <span>Total tasks</span>
      </div>
    </div>
  </section>

  <section class="project-grid" id="dashboardProjectsGrid" aria-label="Projects">
    <?php if ($welcomeBoard): ?>
      <?php
        $wbMembers = (int)($welcomeBoard['member_count'] ?? 1);
        $wbMembersLabel = 'members';
        if ($wbMembers === 1) {
            $wbMembersLabel = 'member';
        }
        $wbTasks = (int)($welcomeBoard['task_count'] ?? 0);
        $wbTasksLabel = 'tasks';
        if ($wbTasks === 1) {
            $wbTasksLabel = 'task';
        }
      ?>
      <a href="board.php?project_id=<?= (int)$welcomeBoard['id'] ?>" class="project-card welcome-project-card" id="open-welcome-board">
        <div class="project-card-visual">
          <span class="mini-note mini-note-yellow"></span>
          <span class="mini-note mini-note-blue"></span>
          <span class="mini-note mini-note-green"></span>
        </div>
        <div class="project-card-content">
          <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
            <span class="project-card-kicker">Get started</span>
            <span class="project-team-chip" title="Team members"><?= $wbMembers ?> <?= $wbMembersLabel ?></span>
            <span class="project-task-count"><?= $wbTasks ?> <?= $wbTasksLabel ?></span>
          </div>
          <h3><?= e($welcomeBoard['title']) ?></h3>
          <p><?= e($welcomeBoard['description'] ?: 'Open a pre-populated board and see how StickyFlow works.') ?></p>
          <span class="project-card-link">
            Explore sample board
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M14 7l5 5-5 5"/></svg>
          </span>
        </div>
      </a>
    <?php endif; ?>

    <?php foreach ($savedProjects as $idx => $p):
      $pid = (int)$p['id'];
      $isPmOwner = (int)$p['manager_id'] === $userId;
      $projCtx = $userRoleBadges[$pid] ?? ['tier' => 'member', 'badge' => 'Member'];
      $pMembers = (int)($p['member_count'] ?? 1);
      $pMembersLabel = 'members';
      if ($pMembers === 1) {
          $pMembersLabel = 'member';
      }
      $pTasks = (int)($p['task_count'] ?? 0);
      $pTasksLabel = 'tasks';
      if ($pTasks === 1) {
          $pTasksLabel = 'task';
      }
      $pDueText = 'Flexible';
      if (!empty($p['due_date'])) {
          $pDueText = date('M j, Y', strtotime($p['due_date']));
      }
    ?>
      <div class="saved-project-card-wrap">
        <a href="board.php?project_id=<?= $pid ?>" class="project-card saved-project-card">
          <div class="saved-project-top">
            <span class="project-accent project-accent-<?= $idx % 4 ?>"></span>
            <div class="saved-project-badges">
              <span class="role-tier-pill tier-<?= e($projCtx['tier']) ?>"><?= e($projCtx['badge']) ?></span>
              <span class="project-team-chip" title="Team members"><?= $pMembers ?> <?= $pMembersLabel ?></span>
              <span class="project-task-count"><?= $pTasks ?> <?= $pTasksLabel ?></span>
            </div>
          </div>
          <h3><?= e($p['title']) ?></h3>
          <p><?= e($p['description'] ?: 'No description provided.') ?></p>

          <div class="project-meta">
            <span>
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>
              <span>
                <small>Project manager</small>
                <?= e($p['manager_name']) ?>
              </span>
            </span>
            <span>
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/></svg>
              <span>
                <small>Due date</small>
                <?= e($pDueText) ?>
              </span>
            </span>
          </div>

          <span class="project-card-link">
            Open project
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M14 7l5 5-5 5"/></svg>
          </span>
        </a>

        <div class="saved-project-card-actions">
          <a href="team.php?project_id=<?= (int)$p['id'] ?>" class="project-card-team-btn" title="Manage team &amp; invitations">Team</a>
          <?php if ($isPmOwner): ?>
            <form method="POST" action="dashboard.php" class="project-card-delete-form" onsubmit="return confirm('Delete this project board and all tasks?');">
              <?= csrfField() ?>
              <input type="hidden" name="action" value="delete_project">
              <input type="hidden" name="project_id" value="<?= (int)$p['id'] ?>">
              <button type="submit" class="project-card-delete-btn" title="Delete project">Delete</button>
            </form>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>

    <button type="button" class="project-card create-project-card" id="open-project-modal" onclick="document.getElementById('newProjectModal').style.display='grid'; document.getElementById('newProjTitle').focus();">
      <span class="create-project-icon">
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
      </span>
      <div>
        <h3>Create new project</h3>
        <p>Set up a fresh board for your next initiative.</p>
      </div>
    </button>
  </section>
</main>

<!-- MODAL: CREATE NEW PROJECT (FR-006) -->
<div class="modal-backdrop" id="newProjectModal" style="display: none;">
  <div class="modal project-modal" role="dialog" aria-modal="true" aria-labelledby="projectModalTitle">
    <header>
      <div>
        <span class="modal-kicker">New workspace</span>
        <h2 id="projectModalTitle">Create a new project</h2>
      </div>
      <button type="button" class="icon-button" onclick="document.getElementById('newProjectModal').style.display='none'" aria-label="Close">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m6 6 12 12M18 6 6 18"/></svg>
      </button>
    </header>
    <form method="POST" action="dashboard.php">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="create_project">
      <div class="modal-body">
        <label class="field full">
          <span>Title</span>
          <input type="text" name="title" id="newProjTitle" placeholder="e.g. Website redesign" required>
        </label>
        <label class="field full">
          <span>Description</span>
          <textarea name="description" id="newProjDesc" rows="3" placeholder="What is this project about?"></textarea>
        </label>
        <label class="field">
          <span>Project manager</span>
          <input type="text" value="<?= e($user['name']) ?>" readonly>
        </label>
        <label class="field">
          <span>Due date</span>
          <input type="date" name="due_date" id="newProjDueDate">
        </label>
      </div>
      <footer class="modal-footer">
        <span></span>
        <div>
          <button type="button" class="button ghost" onclick="document.getElementById('newProjectModal').style.display='none'">Cancel</button>
          <button type="submit" class="button primary">
            Create project
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14M14 7l5 5-5 5"/></svg>
          </button>
        </div>
      </footer>
    </form>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
