<?php
/**
 * StickyFlow Project Portfolio & Workspace Dashboard (WP-02 / Member 2)
 * Branch: feat/m2-projects | Spec: docs/work-packages/Member_2_Project_Portfolio_And_Dashboard.pdf
 *
 * TODO (Member 2):
 *   1. Handle POST action="create_project": validate non-empty `title` (HTTP 400 on blank),
 *      run a PDO transaction inserting `projects`, 4 starter `board_columns` ("To do", "In progress",
 *      "In review", "Completed"), and 1 active PM row in `project_members`, then PRG redirect -> board.php?project_id={id}.
 *   2. Handle POST action="delete_project": verify $userId === projects.manager_id AND is_sample == 0
 *      (call denyAccess(..., 403) otherwise), cascade-delete, setFlash(), and PRG redirect -> dashboard.php.
 *   3. Query visible projects with FR-007 isolation:
 *      WHERE p.manager_id = ? OR p.is_sample = 1 OR p.id IN (SELECT project_id FROM project_members WHERE email = ? AND status = 'active')
 *      along with task_count, member_count, and KPI aggregates (#dashProjCount, #dashTaskCount).
 */
require_once __DIR__ . '/config/database.php';

$user = requireAuth();
$pdo = Database::getConnection();
$userId = (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    // TODO (Member 2 / feat/m2-projects): Implement create_project and delete_project handlers
    setFlash("TODO (Member 2 / feat/m2-projects): Implement POST '{$action}' on dashboard.php.", 'error');
    redirect('dashboard.php');
}

// Starter KPI placeholders (Member 2 replaces with live PDO aggregates)
$projects = [];
$totalProjects = 0;
$totalTasks = 0;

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
        <strong id="dashProjCount"><?= $totalProjects ?></strong>
        <span>Projects</span>
      </div>
      <div>
        <strong id="dashTaskCount"><?= $totalTasks ?></strong>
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

    <div class="project-card">
      <div class="project-card-header">
        <div>
          <span class="sample-badge">WP-02 &bull; Member 2 Starter</span>
          <h3 class="project-card-title">Implement FR-004..FR-007 Portfolio Grid</h3>
        </div>
      </div>
      <p class="project-card-desc">
        Edit <code>dashboard.php</code> on branch <code>feat/m2-projects</code> to query visible boards, render the Guided Welcome Sample Card, and commit atomic project creation.
      </p>
      <div class="project-card-footer">
        <span style="color:var(--muted); font-size:12px;">Spec: Member_2 PDF</span>
      </div>
    </div>
  </section>
</main>

<!-- New Project Modal (#newProjectModal) -->
<div class="modal-backdrop" id="newProjectModal" style="display: none;">
  <div class="modal-dialog" style="max-width:480px;">
    <div class="modal-header">
      <div>
        <h3 style="margin:0;">Create New Project Board</h3>
        <p style="margin:4px 0 0; color:var(--muted); font-size:13px;">Initializes a Kanban board with 4 starter columns and PM membership.</p>
      </div>
      <button type="button" class="modal-close" onclick="document.getElementById('newProjectModal').style.display='none'">&times;</button>
    </div>
    <form method="POST" action="dashboard.php" style="display:flex; flex-direction:column; gap:14px;">
      <input type="hidden" name="action" value="create_project">
      <label class="field">
        <span>Project title *</span>
        <input type="text" name="title" required placeholder="e.g., StickyFlow Release 2">
      </label>
      <label class="field">
        <span>Description</span>
        <textarea name="description" rows="3" placeholder="Brief workspace goals and milestone summary..."></textarea>
      </label>
      <label class="field">
        <span>Target due date</span>
        <input type="date" name="due_date">
      </label>
      <div class="modal-actions">
        <button type="button" class="button ghost" onclick="document.getElementById('newProjectModal').style.display='none'">Cancel</button>
        <button type="submit" class="button primary">Create Board &rarr;</button>
      </div>
    </form>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
