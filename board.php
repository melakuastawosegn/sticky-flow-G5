<?php
/**
 * StickyFlow Kanban Board & 50% WIP Lock Engine (WP-03 / Member 3)
 * Branch: feat/m3-kanban | Spec: docs/work-packages/Member_3_Kanban_Board_And_Sticky_Note_Engine.pdf
 *
 * TODO (Member 3):
 *   1. Enforce checkProjectAccess($pdo, $projectId, $user) -> denyAccess(..., 403) when restricted.
 *   2. Implement enforceWipLocks($pdo, $projectId): query active `In progress` cards with estimated_hours > 0;
 *      at elapsed >= 50% of estimated_hours, move card back to `To do`, increment force_terminated_count,
 *      clear lock fields, log `card_force_terminated` in activity_logs, and notify owner in `notifications`.
 *   3. Handle POST actions via PRG: add_column, delete_column, move_task, save_task (subtasks + lock check),
 *      toggle_subtask, delete_task — enforcing HTTP 403 via denyAccess() when a peer tries to move/edit/delete
 *      a locked In Progress card before 50% expiry (unless PM override).
 *   4. Compute server-side WIP lock warning state (>= 75% of 50% cap, e.g. 4.8h / 5h limit) -> `.card-lock-warning`.
 */
require_once __DIR__ . '/config/database.php';

$user = requireAuth();
$pdo = Database::getConnection();
$projectId = (int)($_GET['project_id'] ?? 1);
$boardRedirect = "board.php?project_id={$projectId}";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    // TODO (Member 3 / feat/m3-kanban): Implement add_column, delete_column, move_task, save_task, delete_task, toggle_subtask
    setFlash("TODO (Member 3 / feat/m3-kanban): Implement POST '{$action}' on board.php.", 'error');
    redirect($boardRedirect);
}

ob_start();
?>
<div id="boardToolbarActions" style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
  <input type="text" id="boardSearchInput" class="select-dropdown" placeholder="Search tasks or tags" oninput="BoardView.filterDom()">
  <select id="boardPrioritySelect" class="select-dropdown" onchange="BoardView.filterDom()">
    <option value="all">All priorities</option>
    <option value="high">High priority</option>
    <option value="medium">Medium priority</option>
    <option value="low">Low priority</option>
  </select>
  <button type="button" class="button ghost" onclick="BoardView.openAddColumnModal()">Add column</button>
  <a href="team.php?project_id=<?= $projectId ?>" class="button ghost team-nav-button">
    <span>Team</span>
    <span class="team-badge" id="boardMemberCountBadge">1</span>
  </a>
  <a href="analytics.php?project_id=<?= $projectId ?>" class="button ghost analytics-nav-button">Analytics</a>
  <button type="button" class="button primary" onclick="BoardView.openNewTaskModal()">+ New task</button>
</div>
<?php
$boardToolbarHtml = ob_get_clean();

$pageTitle = 'StickyFlow • Kanban Board';
$activePage = 'board';
$activeProjectId = $projectId;
include __DIR__ . '/includes/header.php';
?>

<main id="view-board" class="main-wrap">
  <section class="board-heading">
    <div>
      <div class="eyebrow"><span>Kanban Workspace &bull; Project #<?= $projectId ?></span></div>
      <h2>WP-03 Board Starter (Member 3)</h2>
      <p>Implement PDO column loading, sticky-note card rendering, subtask toggles, and 50% WIP locking on branch <code>feat/m3-kanban</code>.</p>
    </div>
  </section>

  <section class="kanban-board" id="boardColumnsWrap">
    <div class="kanban-column">
      <div class="column-head">
        <h3>To do <span class="column-count">1</span></h3>
      </div>
      <div class="card-list" ondragover="BoardView.handleDragOver(event)" ondragleave="BoardView.handleDragLeave(event)" ondrop="BoardView.handleDrop(event, 1)">
        <article class="sticky-card note-yellow" draggable="true" data-task-id="0" data-priority="medium" data-search="member 3 starter" ondragstart="BoardView.handleDragStart(event, this)" ondragend="BoardView.handleDragEnd(event)">
          <div class="card-top">
            <span class="priority-pill priority-medium">Medium</span>
            <span class="est-badge">Est 10h</span>
          </div>
          <h4 class="card-title">TODO (Member 3): Render MySQL Columns &amp; Cards</h4>
          <p class="card-desc">Consult Member_3 PDF for FR-008..FR-011 and the 50% WIP lock state machine.</p>
        </article>
      </div>
    </div>
  </section>
</main>

<!-- Hidden Drag-and-Drop POST Form -->
<form id="moveTaskForm" method="POST" action="board.php?project_id=<?= $projectId ?>" style="display:none;">
  <input type="hidden" name="action" value="move_task">
  <input type="hidden" name="task_id" id="moveTaskIdInput">
  <input type="hidden" name="target_column_id" id="moveTargetColInput">
</form>

<!-- Add Column Modal -->
<div class="modal-backdrop" id="addColumnModal" style="display:none;">
  <div class="modal-dialog" style="max-width:420px;">
    <div class="modal-header">
      <h3 style="margin:0;">Add Kanban Column</h3>
      <button type="button" class="modal-close" onclick="document.getElementById('addColumnModal').style.display='none'">&times;</button>
    </div>
    <form method="POST" action="board.php?project_id=<?= $projectId ?>" style="display:flex; flex-direction:column; gap:14px;">
      <input type="hidden" name="action" value="add_column">
      <label class="field">
        <span>Column title *</span>
        <input type="text" name="title" required placeholder="e.g., QA Testing">
      </label>
      <div class="modal-actions">
        <button type="button" class="button ghost" onclick="document.getElementById('addColumnModal').style.display='none'">Cancel</button>
        <button type="submit" class="button primary">Add Column</button>
      </div>
    </form>
  </div>
</div>

<!-- Task Modal Skeleton (#taskModal) -->
<div class="modal-backdrop" id="taskModal" style="display:none;">
  <div class="modal-dialog" style="max-width:560px;">
    <div class="modal-header">
      <h3 id="taskModalTitle" style="margin:0;">New Sticky Card</h3>
      <button type="button" class="modal-close" onclick="BoardView.closeTaskModal()">&times;</button>
    </div>
    <form method="POST" action="board.php?project_id=<?= $projectId ?>" style="display:flex; flex-direction:column; gap:12px;">
      <input type="hidden" name="action" value="save_task">
      <input type="hidden" name="task_id" id="taskFormId">
      <input type="hidden" name="column_id_fallback" id="taskFormColumnFallback">
      <label class="field">
        <span>Title *</span>
        <input type="text" name="title" id="taskFormTitle" required placeholder="Task headline">
      </label>
      <label class="field">
        <span>Description</span>
        <textarea name="description" id="taskFormDesc" rows="2"></textarea>
      </label>
      <div class="modal-actions">
        <button type="button" class="button ghost" onclick="BoardView.closeTaskModal()">Cancel</button>
        <button type="submit" class="button primary">Save Card</button>
      </div>
    </form>
  </div>
</div>

<script src="assets/js/board.js"></script>
<?php include __DIR__ . '/includes/footer.php'; ?>
