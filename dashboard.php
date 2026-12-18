<?php
/**
 * StickyFlow Workspace Projects Dashboard (WP-02 / Member 2)
 * Implements FR-004 (Summary Counts), FR-005 (Guided Welcome Board),
 * FR-006 (Create Project), and FR-007 (Team-Level Project Isolation).
 */

require_once __DIR__ . '/config/database.php';

$pdo = Database::getConnection();
$user = requireAuth();
$userId = (int)$user['id'];
$userEmail = $user['email'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'create_project') {
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $dueDate = !empty($_POST['due_date']) ? $_POST['due_date'] : null;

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
                INSERT INTO `project_members` (`project_id`, `user_id`, `name`, `email`, `role`, `status`, `avatar_color`)
                VALUES (?, ?, ?, ?, 'Project Manager', 'active', ?)
            ");
            $stmtMem->execute([$newProjectId, $userId, $user['name'], $userEmail, $user['avatar_color'] ?? '#235c47']);

            $pdo->commit();
            setFlash('Project created successfully with 4 default Kanban columns!', 'success');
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
                setFlash('Project deleted successfully.', 'success');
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
        SELECT project_id FROM `project_members` WHERE email = ? AND status = 'active'
    )
    GROUP BY p.id
    ORDER BY p.is_sample DESC, p.created_at DESC
");
$stmt->execute([$userId, $userEmail]);
$projects = $stmt->fetchAll();

$totalProjects = count($projects);
$stmtTasks = $pdo->prepare("
    SELECT COUNT(*) FROM `task_cards` WHERE `project_id` IN (
        SELECT id FROM `projects` WHERE manager_id = ? OR is_sample = 1 OR id IN (
            SELECT project_id FROM `project_members` WHERE email = ? AND status = 'active'
        )
    )
");
$stmtTasks->execute([$userId, $userEmail]);
$totalTasks = (int)$stmtTasks->fetchColumn();

$pageTitle = 'StickyFlow • Workspace Dashboard';
$activePage = 'dashboard';
include __DIR__ . '/includes/header.php';
?>

<main id="view-dashboard" class="dashboard-main main-wrap">
  <section class="board-heading dashboard-heading">
    <div>
      <div class="eyebrow">
        <svg width="14" height="14" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path d="M12 3l1.6 4.4L18 9l-4.4 1.6L12 15l-1.6-4.4L6 9l4.4-1.6Z"/></svg>
        <span>Your Workspace</span>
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
        <span>Total Tasks</span>
      </div>
    </div>
  </section>

  <section class="projects-grid" id="dashboardProjectsGrid">
    <button type="button" class="project-card new-project-card" onclick="document.getElementById('newProjectModal').style.display='flex'">
      <div class="new-project-card-inner">
        <div class="plus-icon-circle">
          <svg width="22" height="22" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4"/></svg>
        </div>
        <div>
          <h3>Create new project</h3>
          <p>Set up a fresh Kanban board for your squad</p>
        </div>
      </div>
    </button>

    <?php foreach ($projects as $p): $isSample = (int)$p['is_sample'] === 1; $isPmOwner = (int)$p['manager_id'] === $userId; ?>
      <div class="project-card <?= $isSample ? 'welcome-project-card' : '' ?>" style="position:relative;">
        <a href="board.php?project_id=<?= (int)$p['id'] ?>" style="text-decoration:none;color:inherit;display:block;height:100%;">
          <div class="project-card-header">
            <div>
              <?php if ($isSample): ?><span class="sample-badge">Guided Sample Board</span><?php endif; ?>
              <h3 class="project-card-title"><?= e($p['title']) ?></h3>
            </div>
            <span class="project-task-pill"><?= (int)($p['task_count'] ?? 0) ?> tasks</span>
          </div>
          <p class="project-card-desc"><?= e($p['description'] ?: 'No description provided.') ?></p>

          <div class="project-card-footer">
            <div class="project-card-meta">
              <span>PM: <b><?= e($p['manager_name']) ?></b></span>
              <?php if (!empty($p['due_date'])): ?><span>&bull; Due <?= e($p['due_date']) ?></span><?php endif; ?>
            </div>
            <div class="project-members-preview">
              <span class="member-count-tag">&bull; <?= (int)($p['member_count'] ?? 1) ?> team members</span>
            </div>
          </div>
        </a>

        <?php if (!$isSample && $isPmOwner): ?>
          <form method="POST" action="dashboard.php" onsubmit="return confirm('Delete this project board and all tasks?');" style="position:absolute;bottom:14px;right:14px;z-index:2;">
            <input type="hidden" name="action" value="delete_project">
            <input type="hidden" name="project_id" value="<?= (int)$p['id'] ?>">
            <button type="submit" class="button ghost" style="height:26px;padding:0 9px;font-size:11px;color:#d9534f;" title="Delete project">Delete</button>
          </form>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </section>
</main>

<!-- MODAL: CREATE NEW PROJECT (FR-006) -->
<div class="modal-backdrop" id="newProjectModal" style="display: none;">
  <div class="modal-card">
    <div class="modal-header">
      <h3>Create New Project</h3>
      <button type="button" class="modal-close-btn" onclick="document.getElementById('newProjectModal').style.display='none'">&times;</button>
    </div>
    <form method="POST" action="dashboard.php">
      <input type="hidden" name="action" value="create_project">
      <div class="form-group" style="margin-bottom: 14px;">
        <label for="newProjTitle" style="display:block; font-size:12px; font-weight:700; margin-bottom:4px;">Project Title *</label>
        <input type="text" name="title" id="newProjTitle" placeholder="e.g. Mobile App Redesign" required style="width:100%; padding:10px 14px; border-radius:10px; border:1px solid var(--line); font-size:13px; background:var(--surface); color:var(--text);">
      </div>
      <div class="form-group" style="margin-bottom: 14px;">
        <label for="newProjDesc" style="display:block; font-size:12px; font-weight:700; margin-bottom:4px;">Description</label>
        <textarea name="description" id="newProjDesc" rows="3" placeholder="Goals, scope and deliverables..." style="width:100%; padding:10px 14px; border-radius:10px; border:1px solid var(--line); font-size:13px; background:var(--surface); color:var(--text);"></textarea>
      </div>
      <div class="form-group" style="margin-bottom: 20px;">
        <label for="newProjDueDate" style="display:block; font-size:12px; font-weight:700; margin-bottom:4px;">Target Delivery Date</label>
        <input type="date" name="due_date" id="newProjDueDate" style="width:100%; padding:10px 14px; border-radius:10px; border:1px solid var(--line); font-size:13px; background:var(--surface); color:var(--text);">
      </div>
      <div style="display:flex; justify-content:flex-end; gap:10px;">
        <button type="button" class="button ghost" onclick="document.getElementById('newProjectModal').style.display='none'">Cancel</button>
        <button type="submit" class="button primary">Create Board</button>
      </div>
    </form>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
