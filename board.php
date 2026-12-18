<?php
/**
 * StickyFlow Kanban Board & 50% WIP Card Lock Engine (WP-03 / Member 3)
 * Pure Multi-Page XAMPP PHP (Zero JSON REST API).
 * Implements FR-008 (Columns), FR-009 (Sticky Tasks & Subtasks), FR-010 (Drag-and-Drop & WIP Lock),
 * FR-011 (Live Search & Priority Filter), and 50% Estimated-Time Ceiling + Warning + Force-Return.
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
    setFlash('No project board selected. Create or select a project first.', 'error');
    redirect('dashboard.php');
}

$project = checkProjectAccess($pdo, $projectId, $user);
if (!$project) {
    denyAccess('403 Forbidden • Project Access Denied', 'You do not have permission to view or modify this private Kanban board.', 403);
}
$isPm = (bool)$project['is_pm'];

/**
 * Find the target "To do" lane for forceful returns.
 */
function resolveTodoColumnId(PDO $pdo, int $projectId): ?int {
    $stmt = $pdo->prepare("SELECT `id`, `title` FROM `board_columns` WHERE `project_id` = ? ORDER BY `sort_order` ASC, `id` ASC");
    $stmt->execute([$projectId]);
    $cols = $stmt->fetchAll();
    if (empty($cols)) {
        return null;
    }
    foreach ($cols as $col) {
        if (classifyColumnStage($col['title']) === 'todo') {
            return (int)$col['id'];
        }
    }
    return (int)$cols[0]['id'];
}

/**
 * Forcefully return any "In progress" cards that exceeded 50% of estimated_hours back to "To do".
 */
function enforceWipLocks(PDO $pdo, int $projectId): array {
    $stmt = $pdo->prepare("
        SELECT t.*, c.title AS column_title,
               TIMESTAMPDIFF(SECOND, t.in_progress_started_at, NOW()) AS elapsed_seconds
        FROM `task_cards` t
        JOIN `board_columns` c ON c.id = t.column_id
        WHERE t.project_id = ?
          AND t.estimated_hours IS NOT NULL
          AND t.estimated_hours > 0
          AND t.in_progress_started_at IS NOT NULL
          AND TIMESTAMPDIFF(SECOND, t.in_progress_started_at, NOW()) > ROUND(t.estimated_hours * 1800)
    ");
    $stmt->execute([$projectId]);
    $candidates = $stmt->fetchAll();

    $expired = array_values(array_filter($candidates, function ($row) {
        return classifyColumnStage($row['column_title'] ?? '') === 'in_progress';
    }));

    if (empty($expired)) {
        return [];
    }

    $todoColId = resolveTodoColumnId($pdo, $projectId);
    if (!$todoColId) {
        return [];
    }

    $returned = [];
    $pdo->beginTransaction();
    try {
        $stmtUp = $pdo->prepare("
            UPDATE `task_cards`
            SET `column_id` = ?,
                `locked_by_user_id` = NULL,
                `locked_by_name` = NULL,
                `in_progress_started_at` = NULL,
                `force_terminated_count` = COALESCE(`force_terminated_count`, 0) + 1,
                `last_force_returned_at` = NOW(),
                `updated_at` = NOW()
            WHERE `id` = ?
        ");
        $stmtNotif = $pdo->prepare("
            INSERT INTO `notifications` (`user_id`, `sender_name`, `project_id`, `title`, `message`, `offered_role`, `is_read`)
            VALUES (?, 'StickyFlow WIP Monitor', ?, ?, ?, NULL, 0)
        ");

        foreach ($expired as $card) {
            $cardId = (int)$card['id'];
            $est = (float)$card['estimated_hours'];
            $prevOwnerId = $card['locked_by_user_id'] ? (int)$card['locked_by_user_id'] : null;

            $stmtUp->execute([$todoColId, $cardId]);
            $msg = "Card \"{$card['title']}\" exceeded 50% of its {$est}h estimate in In Progress and was forcefully returned to To Do.";
            logActivity($pdo, $projectId, 'StickyFlow WIP Monitor', 'card_force_terminated', $msg);

            if ($prevOwnerId) {
                $stmtNotif->execute([$prevOwnerId, $projectId, 'WIP Lock Expired — Returned to To Do', $msg]);
            }

            $returned[] = $card['title'];
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
    }
    return $returned;
}

/**
 * Determine whether current user may alter or move a card in its current stage.
 */
function canActOnLockedCard(array $task, string $currentStage, int $userId, bool $isPm): bool {
    if ($currentStage !== 'in_progress' || $isPm) {
        return true;
    }
    $lockedById = $task['locked_by_user_id'] !== null ? (int)$task['locked_by_user_id'] : null;
    return $lockedById === null || $lockedById === $userId;
}

/**
 * Format duration nicely (e.g. 4.8h or 30m).
 */
function formatHoursLabel(?float $hours): string {
    if ($hours === null) {
        return '';
    }
    if ($hours > 0 && $hours < 1) {
        return max(1, (int)round($hours * 60)) . 'm';
    }
    return (fmod($hours, 1.0) === 0.0 ? number_format($hours, 0) : rtrim(rtrim(number_format($hours, 1), '0'), '.')) . 'h';
}

// Run 50% lock sweeper on every board request
$forceReturnedTitles = enforceWipLocks($pdo, $projectId);
if (!empty($forceReturnedTitles) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    setFlash('Forceful Termination: "' . implode('", "', $forceReturnedTitles) . '" exceeded 50% of estimated time in In Progress and returned to To Do.', 'error');
}

// Handle POST Actions (PRG Pattern)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $boardRedirect = "board.php?project_id={$projectId}";

    if ($action === 'add_column') {
        $title = trim($_POST['title'] ?? '');
        if (empty($title)) {
            setFlash('Column title is required.', 'error');
        } else {
            $stmtMax = $pdo->prepare("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM `board_columns` WHERE project_id = ?");
            $stmtMax->execute([$projectId]);
            $nextOrder = (int)$stmtMax->fetchColumn();
            $pdo->prepare("INSERT INTO `board_columns` (`project_id`, `title`, `sort_order`) VALUES (?, ?, ?)")
                ->execute([$projectId, $title, $nextOrder]);
            setFlash("Column \"{$title}\" added.", 'success');
        }
        redirect($boardRedirect);
    }

    if ($action === 'delete_column') {
        $colId = (int)($_POST['column_id'] ?? 0);
        $stmtCol = $pdo->prepare("SELECT `id`, `title` FROM `board_columns` WHERE `id` = ? AND `project_id` = ?");
        $stmtCol->execute([$colId, $projectId]);
        $col = $stmtCol->fetch();
        if (!$col) {
            setFlash('Column not found.', 'error');
            redirect($boardRedirect);
        }
        if (classifyColumnStage($col['title']) === 'in_progress' && !$isPm) {
            $stmtLocks = $pdo->prepare("SELECT COUNT(*) FROM `task_cards` WHERE `column_id` = ? AND `locked_by_user_id` IS NOT NULL AND `locked_by_user_id` != ?");
            $stmtLocks->execute([$colId, $userId]);
            if ((int)$stmtLocks->fetchColumn() > 0) {
                denyAccess('403 Forbidden • WIP Lock Conflict', 'Cannot delete a column containing locked In Progress tasks owned by another developer.', 403, $boardRedirect, 'Back to Board');
            }
        }
        $pdo->prepare("DELETE FROM `board_columns` WHERE `id` = ? AND `project_id` = ?")->execute([$colId, $projectId]);
        setFlash('Column removed.', 'success');
        redirect($boardRedirect);
    }

    if ($action === 'move_task') {
        $taskId = (int)($_POST['task_id'] ?? 0);
        $targetColumnId = (int)($_POST['target_column_id'] ?? 0);

        $stmtFetch = $pdo->prepare("SELECT t.*, c.title AS column_title FROM `task_cards` t JOIN `board_columns` c ON c.id = t.column_id WHERE t.id = ? AND t.project_id = ?");
        $stmtFetch->execute([$taskId, $projectId]);
        $task = $stmtFetch->fetch();

        $stmtTarget = $pdo->prepare("SELECT `id`, `title` FROM `board_columns` WHERE `id` = ? AND `project_id` = ?");
        $stmtTarget->execute([$targetColumnId, $projectId]);
        $targetCol = $stmtTarget->fetch();

        if (!$task || !$targetCol) {
            setFlash('Task or target column not found.', 'error');
            redirect($boardRedirect);
        }

        $currentStage = classifyColumnStage($task['column_title']);
        $targetStage = classifyColumnStage($targetCol['title']);
        $columnChanged = ((int)$task['column_id'] !== $targetColumnId);

        if ($columnChanged && !canActOnLockedCard($task, $currentStage, $userId, $isPm)) {
            $owner = $task['locked_by_name'] ?: 'the assignee';
            denyAccess('403 Forbidden • Card WIP Locked', "Locked in In Progress by {$owner}. Only {$owner} or the Project Manager can move it before 50% of its estimated time elapses.", 403, $boardRedirect, 'Back to Board');
        }

        if ($columnChanged) {
            $lockSql = '';
            $params = [];
            if ($targetStage === 'in_progress') {
                $lockSql = ", `locked_by_user_id` = ?, `locked_by_name` = ?, `in_progress_started_at` = NOW()";
                $params = [$userId, $user['name']];
                $logAct = 'card_locked';
                $msg = "Moved \"{$task['title']}\" to {$targetCol['title']} (locked by {$user['name']})";
                $flashMsg = "Moved to {$targetCol['title']} — locked to you for WIP tracking.";
            } else {
                $lockSql = ", `locked_by_user_id` = NULL, `locked_by_name` = NULL, `in_progress_started_at` = NULL";
                $logAct = ($currentStage === 'in_progress' && $targetStage === 'todo') ? 'card_returned_reset' : 'card_moved';
                $msg = ($logAct === 'card_returned_reset')
                    ? "Returned \"{$task['title']}\" to {$targetCol['title']} (timer reset & unlocked)"
                    : "Moved \"{$task['title']}\" to {$targetCol['title']}";
                $flashMsg = ($logAct === 'card_returned_reset')
                    ? 'Returned to To Do — timer reset and unlocked for the team.'
                    : "Card moved to {$targetCol['title']}.";
            }

            $stmtMove = $pdo->prepare("UPDATE `task_cards` SET `column_id` = ?{$lockSql}, `updated_at` = NOW() WHERE `id` = ?");
            $stmtMove->execute(array_merge([$targetColumnId], $params, [$taskId]));
            logActivity($pdo, $projectId, $user['name'], $logAct, $msg);
            setFlash($flashMsg, 'success');
        }
        redirect($boardRedirect);
    }

    if ($action === 'save_task') {
        $taskId = (int)($_POST['task_id'] ?? 0);
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $columnId = (int)($_POST['column_id'] ?? ($_POST['column_id_fallback'] ?? 0));
        $priority = in_array($_POST['priority'] ?? '', ['low', 'medium', 'high'], true) ? $_POST['priority'] : 'medium';
        $color = in_array($_POST['color'] ?? '', ['yellow', 'pink', 'green', 'blue', 'purple', 'orange'], true) ? $_POST['color'] : 'yellow';
        $dueDate = !empty($_POST['due_date']) ? $_POST['due_date'] : null;
        $tags = trim($_POST['tags'] ?? '');
        $estRaw = trim($_POST['estimated_hours'] ?? '');
        $estHours = ($estRaw !== '' && is_numeric($estRaw) && (float)$estRaw > 0) ? round((float)$estRaw, 2) : null;
        $subtaskLines = array_filter(array_map('trim', preg_split('/\r?\n/', $_POST['subtasks_text'] ?? '')), fn($l) => $l !== '');

        if (empty($title) || !$columnId) {
            setFlash('Task title and column are required.', 'error');
            redirect($boardRedirect);
        }

        $stmtCol = $pdo->prepare("SELECT `title` FROM `board_columns` WHERE `id` = ? AND `project_id` = ?");
        $stmtCol->execute([$columnId, $projectId]);
        $targetColTitle = $stmtCol->fetchColumn();
        if ($targetColTitle === false) {
            setFlash('Invalid target column.', 'error');
            redirect($boardRedirect);
        }
        $targetStage = classifyColumnStage((string)$targetColTitle);

        if ($taskId > 0) {
            $stmtFetch = $pdo->prepare("SELECT t.*, c.title AS column_title FROM `task_cards` t JOIN `board_columns` c ON c.id = t.column_id WHERE t.id = ? AND t.project_id = ?");
            $stmtFetch->execute([$taskId, $projectId]);
            $existing = $stmtFetch->fetch();
            if (!$existing) {
                setFlash('Task card not found.', 'error');
                redirect($boardRedirect);
            }
            $currentStage = classifyColumnStage($existing['column_title']);
            $colChanged = ((int)$existing['column_id'] !== $columnId);
            $estChanged = ((string)$estHours !== (string)($existing['estimated_hours'] !== null ? round((float)$existing['estimated_hours'], 2) : null));

            if (($colChanged || $estChanged) && !canActOnLockedCard($existing, $currentStage, $userId, $isPm)) {
                denyAccess('403 Forbidden • Card WIP Locked', 'Only the lock holder or Project Manager can move or change estimated time on a locked In Progress card.', 403, $boardRedirect, 'Back to Board');
            }

            $lockSql = '';
            $lockParams = [];
            if ($colChanged) {
                if ($targetStage === 'in_progress') {
                    $lockSql = ", `locked_by_user_id` = ?, `locked_by_name` = ?, `in_progress_started_at` = NOW()";
                    $lockParams = [$userId, $user['name']];
                } else {
                    $lockSql = ", `locked_by_user_id` = NULL, `locked_by_name` = NULL, `in_progress_started_at` = NULL";
                }
            }

            $sqlUp = "UPDATE `task_cards` SET `title` = ?, `description` = ?, `priority` = ?, `color` = ?, `due_date` = ?, `tags` = ?, `estimated_hours` = ?, `column_id` = ?{$lockSql}, `updated_at` = NOW() WHERE `id` = ?";
            $pdo->prepare($sqlUp)->execute(array_merge([$title, $description, $priority, $color, $dueDate, $tags, $estHours, $columnId], $lockParams, [$taskId]));

            if (isset($_POST['subtasks_text'])) {
                $existingSubs = $pdo->prepare("SELECT `text`, `is_done` FROM `subtasks` WHERE `task_id` = ?");
                $existingSubs->execute([$taskId]);
                $doneMap = [];
                foreach ($existingSubs->fetchAll() as $row) {
                    $doneMap[$row['text']] = (int)$row['is_done'];
                }
                $pdo->prepare("DELETE FROM `subtasks` WHERE `task_id` = ?")->execute([$taskId]);
                $stmtSub = $pdo->prepare("INSERT INTO `subtasks` (`task_id`, `text`, `is_done`, `sort_order`) VALUES (?, ?, ?, ?)");
                $order = 1;
                foreach ($subtaskLines as $line) {
                    $stmtSub->execute([$taskId, $line, $doneMap[$line] ?? 0, $order++]);
                }
            }

            if ($colChanged) {
                $act = ($targetStage === 'in_progress') ? 'card_locked' : (($currentStage === 'in_progress' && $targetStage === 'todo') ? 'card_returned_reset' : 'card_moved');
                logActivity($pdo, $projectId, $user['name'], $act, "Updated/moved \"{$title}\" to {$targetColTitle}");
            }
            setFlash('Sticky note updated!', 'success');
        } else {
            $stmtMax = $pdo->prepare("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM `task_cards` WHERE `column_id` = ?");
            $stmtMax->execute([$columnId]);
            $nextOrder = (int)$stmtMax->fetchColumn();

            $lockedId = $targetStage === 'in_progress' ? $userId : null;
            $lockedName = $targetStage === 'in_progress' ? $user['name'] : null;

            $sqlIns = "INSERT INTO `task_cards` (`project_id`, `column_id`, `title`, `description`, `priority`, `color`, `due_date`, `tags`, `estimated_hours`, `locked_by_user_id`, `locked_by_name`, `in_progress_started_at`, `sort_order`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, " . ($targetStage === 'in_progress' ? 'NOW()' : 'NULL') . ", ?)";
            $pdo->prepare($sqlIns)->execute([$projectId, $columnId, $title, $description, $priority, $color, $dueDate, $tags, $estHours, $lockedId, $lockedName, $nextOrder]);
            $newTaskId = (int)$pdo->lastInsertId();

            $stmtSub = $pdo->prepare("INSERT INTO `subtasks` (`task_id`, `text`, `is_done`, `sort_order`) VALUES (?, ?, 0, ?)");
            $order = 1;
            foreach ($subtaskLines as $line) {
                $stmtSub->execute([$newTaskId, $line, $order++]);
            }
            logActivity($pdo, $projectId, $user['name'], 'card_created', "Created card \"{$title}\" in {$targetColTitle}");
            setFlash('Sticky note created!', 'success');
        }
        redirect($boardRedirect);
    }

    if ($action === 'delete_task') {
        $taskId = (int)($_POST['task_id'] ?? 0);
        $stmtFetch = $pdo->prepare("SELECT t.*, c.title AS column_title FROM `task_cards` t JOIN `board_columns` c ON c.id = t.column_id WHERE t.id = ? AND t.project_id = ?");
        $stmtFetch->execute([$taskId, $projectId]);
        $task = $stmtFetch->fetch();

        if ($task) {
            $currentStage = classifyColumnStage($task['column_title']);
            if (!canActOnLockedCard($task, $currentStage, $userId, $isPm)) {
                denyAccess('403 Forbidden • Card WIP Locked', 'Only the lock holder or Project Manager can delete a locked In Progress card.', 403, $boardRedirect, 'Back to Board');
            }
            $pdo->prepare("DELETE FROM `task_cards` WHERE `id` = ? AND `project_id` = ?")->execute([$taskId, $projectId]);
            logActivity($pdo, $projectId, $user['name'], 'card_deleted', "Deleted card \"{$task['title']}\"");
            setFlash('Task card deleted.', 'success');
        }
        redirect($boardRedirect);
    }

    if ($action === 'toggle_subtask') {
        $subId = (int)($_POST['subtask_id'] ?? 0);
        $done = !empty($_POST['done']) ? 1 : 0;
        $pdo->prepare("UPDATE `subtasks` s JOIN `task_cards` t ON t.id = s.task_id SET s.is_done = ? WHERE s.id = ? AND t.project_id = ?")
            ->execute([$done, $subId, $projectId]);
        redirect($boardRedirect);
    }
}

// Fetch columns & filtered tasks for GET display
$searchQuery = trim($_GET['search'] ?? '');
$priorityFilter = $_GET['priority'] ?? 'all';

$stmtCols = $pdo->prepare("SELECT * FROM `board_columns` WHERE `project_id` = ? ORDER BY `sort_order` ASC, `id` ASC");
$stmtCols->execute([$projectId]);
$columns = $stmtCols->fetchAll();

$sqlTasks = "
    SELECT t.*, c.title AS column_title,
           TIMESTAMPDIFF(SECOND, t.in_progress_started_at, NOW()) AS elapsed_seconds
    FROM `task_cards` t
    JOIN `board_columns` c ON c.id = t.column_id
    WHERE t.project_id = ?
";
$params = [$projectId];
if ($priorityFilter !== 'all' && in_array($priorityFilter, ['low', 'medium', 'high'], true)) {
    $sqlTasks .= " AND t.priority = ?";
    $params[] = $priorityFilter;
}
if ($searchQuery !== '') {
    $sqlTasks .= " AND (t.title LIKE ? OR t.description LIKE ? OR t.tags LIKE ?)";
    $wild = "%{$searchQuery}%";
    array_push($params, $wild, $wild, $wild);
}
$sqlTasks .= " ORDER BY t.sort_order ASC, t.id ASC";
$stmtTasks = $pdo->prepare($sqlTasks);
$stmtTasks->execute($params);
$rawTasks = $stmtTasks->fetchAll();

$subtasksByTask = [];
if (!empty($rawTasks)) {
    $ids = array_column($rawTasks, 'id');
    $in = implode(',', array_fill(0, count($ids), '?'));
    $stmtSub = $pdo->prepare("SELECT * FROM `subtasks` WHERE `task_id` IN ({$in}) ORDER BY `sort_order` ASC, `id` ASC");
    $stmtSub->execute($ids);
    foreach ($stmtSub->fetchAll() as $sub) {
        $subtasksByTask[(int)$sub['task_id']][] = [
            'id' => (int)$sub['id'],
            'text' => $sub['text'],
            'done' => (bool)$sub['is_done'],
        ];
    }
}

$tasksByCol = [];
$minRemainingSec = null;
foreach ($rawTasks as $t) {
    $stage = classifyColumnStage($t['column_title'] ?? '');
    $est = $t['estimated_hours'] !== null ? (float)$t['estimated_hours'] : null;
    $lockedById = $t['locked_by_user_id'] !== null ? (int)$t['locked_by_user_id'] : null;
    $elapsedSec = $t['elapsed_seconds'] !== null ? max(0, (int)$t['elapsed_seconds']) : null;
    $limitSec = ($est !== null && $est > 0) ? ($est * 1800) : null;

    $lockState = 'unlocked';
    $remainingSec = null;
    if ($stage === 'in_progress' && $limitSec !== null && $elapsedSec !== null) {
        $remainingSec = max(0, (int)round($limitSec - $elapsedSec));
        $lockState = ($elapsedSec >= ($limitSec * 0.75)) ? 'warning' : 'locked';
        if ($minRemainingSec === null || $remainingSec < $minRemainingSec) {
            $minRemainingSec = $remainingSec;
        }
    }

    $isLockedForUser = ($stage === 'in_progress' && $lockedById !== null && $lockedById !== $userId && !$isPm);
    $t['column_stage'] = $stage;
    $t['estimated_hours'] = $est;
    $t['lock_limit_hours'] = ($est !== null && $est > 0) ? round($est * 0.5, 2) : null;
    $t['elapsed_hours'] = ($stage === 'in_progress' && $elapsedSec !== null) ? round($elapsedSec / 3600, 2) : null;
    $t['remaining_lock_hours'] = $remainingSec !== null ? round($remainingSec / 3600, 2) : null;
    $t['lock_state'] = $lockState;
    $t['is_locked_for_user'] = $isLockedForUser;
    $t['tags_list'] = !empty($t['tags']) ? array_filter(array_map('trim', explode(',', $t['tags']))) : [];
    $t['subtasks'] = $subtasksByTask[(int)$t['id']] ?? [];

    $tasksByCol[(int)$t['column_id']][] = $t;
}

ob_start();
?>
<div id="boardToolbarActions" style="display:flex; align-items:center; gap:8px;">
  <label class="search-field">
    <svg width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg>
    <input type="text" id="boardSearchInput" value="<?= e($searchQuery) ?>" placeholder="Search tasks or tags" oninput="BoardView.filterDom()">
  </label>

  <select id="boardPrioritySelect" class="select-dropdown" style="height:38px; font-size:12px;" onchange="BoardView.filterDom()">
    <option value="all" <?= $priorityFilter === 'all' ? 'selected' : '' ?>>All priorities</option>
    <option value="high" <?= $priorityFilter === 'high' ? 'selected' : '' ?>>High priority</option>
    <option value="medium" <?= $priorityFilter === 'medium' ? 'selected' : '' ?>>Medium priority</option>
    <option value="low" <?= $priorityFilter === 'low' ? 'selected' : '' ?>>Low priority</option>
  </select>

  <button type="button" class="button ghost" onclick="BoardView.openAddColumnModal()" title="Add column">
    <svg width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor"><rect x="3" y="4" width="7" height="16" rx="2"/><rect x="14" y="4" width="7" height="16" rx="2"/></svg>
    <span>Add column</span>
  </button>

  <a href="team.php?project_id=<?= $projectId ?>" class="button ghost team-nav-button" title="Invite &amp; manage project team">
    <svg width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18 9v3m0 0v3m0-3h3m-3 0h-3m-2-5a4 4 0 11-8 0 4 4 0 018 0zM3 20a6 6 0 0112 0v1H3v-1z"/></svg>
    <span>Team</span>
    <span class="team-badge" id="boardMemberCountBadge"><?= (int)($project['member_count'] ?? 1) ?></span>
  </a>

  <a href="analytics.php?project_id=<?= $projectId ?>" class="button ghost analytics-nav-button" title="Agile &amp; Lean Analytics">
    <svg width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
    <span>Analytics</span>
  </a>

  <button type="button" class="button primary" onclick="BoardView.openNewTaskModal()">
    <svg width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4"/></svg>
    <span>New task</span>
  </button>
</div>
<?php
$boardToolbarHtml = ob_get_clean();

$pageTitle = 'StickyFlow • ' . $project['title'];
$activePage = 'board';
$activeProjectId = $projectId;
include __DIR__ . '/includes/header.php';
?>

<main id="view-board" class="board-main">
  <section class="workspace-header">
    <div class="workspace-header-inner">
      <div>
        <div class="eyebrow">
          <svg width="14" height="14" fill="none" viewBox="0 0 24 24" stroke="currentColor"><rect x="3" y="4" width="7" height="16" rx="2"/><rect x="14" y="4" width="7" height="16" rx="2"/></svg>
          <span>Active Kanban Board</span>
        </div>
        <h2 id="boardProjectTitle"><?= e($project['title']) ?></h2>
        <p id="boardProjectDesc"><?= e($project['description'] ?: 'Tactile Kanban Board & Execution Workspace') ?></p>
      </div>

      <div class="workspace-meta">
        <span>Project Manager: <b id="boardProjectManager"><?= e($project['manager_name']) ?></b><?= $isPm ? ' <small style="color:var(--primary);">(You &bull; PM Override)</small>' : '' ?></span>
        <a href="team.php?project_id=<?= $projectId ?>" class="button ghost">Invite Developers</a>
      </div>
    </div>
  </section>

  <!-- Hidden form submitted cleanly by HTML5 Drag-and-Drop (Zero REST API) -->
  <form method="POST" action="board.php?project_id=<?= $projectId ?>" id="moveTaskForm" style="display:none;">
    <input type="hidden" name="action" value="move_task">
    <input type="hidden" name="project_id" value="<?= $projectId ?>">
    <input type="hidden" name="task_id" id="moveTaskId">
    <input type="hidden" name="target_column_id" id="moveTargetColId">
  </form>

  <div class="kanban-board-container">
    <div class="board" id="kanbanColumnsContainer">
      <?php foreach ($columns as $colIdx => $col): $colId = (int)$col['id']; $colTasks = $tasksByCol[$colId] ?? []; $dotClass = $colIdx > 0 ? 'dot-' . min($colIdx, 3) : ''; ?>
        <div class="column kanban-column" data-column-id="<?= $colId ?>">
          <div class="column-header">
            <div class="column-name column-title-group">
              <span class="column-dot <?= e($dotClass) ?>"></span>
              <h3 class="column-title"><?= e($col['title']) ?></h3>
              <span class="count column-count"><?= count($colTasks) ?></span>
            </div>
            <div class="column-actions">
              <button type="button" class="column-action-btn" title="Add task to <?= e($col['title']) ?>" onclick="BoardView.openNewTaskModal(<?= $colId ?>)">
                <svg width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4"/></svg>
              </button>
              <?php if (count($columns) > 1): ?>
                <form method="POST" action="board.php?project_id=<?= $projectId ?>" onsubmit="return confirm('Delete column <?= e(addslashes($col['title'])) ?> and its cards?');" style="display:inline;">
                  <input type="hidden" name="action" value="delete_column">
                  <input type="hidden" name="column_id" value="<?= $colId ?>">
                  <button type="submit" class="column-action-btn delete-col-btn" title="Delete column">
                    <svg width="14" height="14" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                  </button>
                </form>
              <?php endif; ?>
            </div>
          </div>

          <div class="card-list column-cards-list"
               ondragover="BoardView.handleDragOver(event)"
               ondragleave="BoardView.handleDragLeave(event)"
               ondrop="BoardView.handleDrop(event, <?= $colId ?>)">
            <?php if (!empty($colTasks)): ?>
              <?php foreach ($colTasks as $task):
                $subtasks = $task['subtasks'];
                $doneCount = count(array_filter($subtasks, fn($s) => $s['done']));
                $subPct = count($subtasks) > 0 ? (int)round(($doneCount / count($subtasks)) * 100) : 0;
                $colorClass = 'note-' . ($task['color'] ?: 'yellow');
                $lockedOtherClass = $task['is_locked_for_user'] ? 'note-locked-other' : '';
                $warningClass = $task['lock_state'] === 'warning' ? 'note-warning-pulse' : '';
                $taskJson = e(json_encode([
                    'id' => (int)$task['id'],
                    'title' => $task['title'],
                    'description' => $task['description'] ?? '',
                    'column_id' => (int)$task['column_id'],
                    'column_stage' => $task['column_stage'],
                    'priority' => $task['priority'],
                    'color' => $task['color'] ?? 'yellow',
                    'due_date' => $task['due_date'] ?? '',
                    'estimated_hours' => $task['estimated_hours'],
                    'tags' => $task['tags'] ?? '',
                    'subtasks' => $subtasks,
                    'locked_by_name' => $task['locked_by_name'] ?? null,
                    'is_locked_for_user' => $task['is_locked_for_user'],
                    'lock_state' => $task['lock_state'],
                    'elapsed_hours' => $task['elapsed_hours'],
                    'lock_limit_hours' => $task['lock_limit_hours'],
                    'remaining_lock_hours' => $task['remaining_lock_hours'],
                ]));
              ?>
                <div class="note sticky-card <?= e($colorClass) ?> <?= e($lockedOtherClass) ?> <?= e($warningClass) ?>"
                     draggable="<?= $task['is_locked_for_user'] ? 'false' : 'true' ?>"
                     data-task-id="<?= (int)$task['id'] ?>"
                     data-priority="<?= e($task['priority']) ?>"
                     data-search="<?= e(strtolower($task['title'] . ' ' . ($task['description'] ?? '') . ' ' . ($task['tags'] ?? ''))) ?>"
                     data-locked-for-user="<?= $task['is_locked_for_user'] ? '1' : '0' ?>"
                     data-locked-owner="<?= e($task['locked_by_name'] ?? '') ?>"
                     data-task="<?= $taskJson ?>"
                     ondragstart="BoardView.handleDragStart(event, this)"
                     ondragend="BoardView.handleDragEnd(event)"
                     ondblclick="BoardView.openEditTaskModal(this)">

                  <div class="note-top card-header">
                    <span class="priority card-priority-badge priority-<?= e($task['priority']) ?>"><i></i><?= e(strtoupper($task['priority'])) ?></span>
                    <div style="display:flex; align-items:center; gap:4px;">
                      <?php if ($task['estimated_hours'] !== null): ?>
                        <span class="card-est-pill" title="Estimated finish time (<?= e(formatHoursLabel($task['lock_limit_hours'])) ?> WIP lock cap)">Est <?= e(formatHoursLabel($task['estimated_hours'])) ?></span>
                      <?php endif; ?>
                      <button type="button" class="note-edit card-edit-btn" onclick="BoardView.openEditTaskModal(this.closest('.sticky-card'))" title="Edit sticky note">
                        <svg width="13" height="13" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"/></svg>
                      </button>
                    </div>
                  </div>

                  <h4 class="card-title"><?= e($task['title']) ?></h4>
                  <?php if (!empty($task['description'])): ?>
                    <p class="card-desc"><?= e($task['description']) ?></p>
                  <?php endif; ?>

                  <?php if ($task['column_stage'] === 'in_progress' && !empty($task['locked_by_name'])): ?>
                    <?php
                      $ownerLabel = $task['locked_by_name'];
                      if ($task['is_locked_for_user']) {
                          $chipLabel = "🔒 Locked by {$ownerLabel}";
                      } elseif ($isPm && (int)$task['locked_by_user_id'] !== $userId) {
                          $chipLabel = "🔒 Owner: {$ownerLabel} (PM Override)";
                      } else {
                          $chipLabel = "🔒 Locked to You ({$ownerLabel})";
                      }
                    ?>
                    <div class="card-lock-chip <?= $task['is_locked_for_user'] ? 'locked-other' : 'locked-self' ?>"><?= e($chipLabel) ?></div>

                    <?php if ($task['lock_state'] === 'warning' && $task['lock_limit_hours'] !== null): ?>
                      <div class="card-lock-warning" role="alert">
                        <strong>⚠️ Force-Termination Warning</strong>
                        <span><?= e(formatHoursLabel($task['elapsed_hours'] ?? 0)) ?> / <?= e(formatHoursLabel($task['lock_limit_hours'])) ?> (50% of <?= e(formatHoursLabel($task['estimated_hours'])) ?> est). Move to <b>To do</b> to reset &amp; unlock, or auto-returns in ~<?= e(formatHoursLabel($task['remaining_lock_hours'] ?? 0)) ?>.</span>
                      </div>
                    <?php elseif ($task['lock_state'] === 'locked' && $task['lock_limit_hours'] !== null): ?>
                      <?php $pct = min(100, (int)round((($task['elapsed_hours'] ?? 0) / $task['lock_limit_hours']) * 100)); ?>
                      <div class="card-lock-timer">
                        <div class="lock-timer-meta">
                          <span>⏱️ 50% Lock Window</span>
                          <strong><?= e(formatHoursLabel($task['elapsed_hours'] ?? 0)) ?> / <?= e(formatHoursLabel($task['lock_limit_hours'])) ?></strong>
                        </div>
                        <div class="lock-timer-track"><i style="width:<?= $pct ?>%"></i></div>
                      </div>
                    <?php endif; ?>
                  <?php elseif ($task['column_stage'] === 'todo' && (int)($task['force_terminated_count'] ?? 0) > 0): ?>
                    <div class="card-force-returned-chip">
                      ↩ Force-returned to To Do (<?= (int)$task['force_terminated_count'] ?>&times; exceeded 50% limit) &bull; Ready to claim
                    </div>
                  <?php endif; ?>

                  <?php if (!empty($task['tags_list'])): ?>
                    <div class="tags card-tags">
                      <?php foreach ($task['tags_list'] as $tag): ?>
                        <span class="card-tag">#<?= e($tag) ?></span>
                      <?php endforeach; ?>
                    </div>
                  <?php endif; ?>

                  <footer class="card-footer">
                    <?php if (!empty($task['due_date'])): ?>
                      <span class="card-due-date">
                        <svg width="12" height="12" fill="none" viewBox="0 0 24 24" stroke="currentColor"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
                        <span><?= e($task['due_date']) ?></span>
                      </span>
                    <?php else: ?>
                      <span></span>
                    <?php endif; ?>

                    <?php if (!empty($subtasks)): ?>
                      <span class="progress-label card-subtask-progress" title="<?= $doneCount ?> of <?= count($subtasks) ?> subtasks done">
                        <span class="mini-progress"><i style="width:<?= $subPct ?>%"></i></span>
                        <span><?= $doneCount ?>/<?= count($subtasks) ?></span>
                      </span>
                    <?php endif; ?>
                  </footer>
                </div>
              <?php endforeach; ?>
            <?php else: ?>
              <div class="empty-column" onclick="BoardView.openNewTaskModal(<?= $colId ?>)"><span>+</span>Drop card or click to add</div>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>

      <div class="add-column-card add-column-placeholder" onclick="BoardView.openAddColumnModal()">
        <span>+</span>
        <div>Add another column</div>
      </div>
    </div>
  </div>
</main>

<!-- MODAL: ADD COLUMN (FR-008) -->
<div class="modal-backdrop" id="addColumnModal" style="display: none;">
  <div class="modal-card" style="max-width:420px;">
    <div class="modal-header">
      <h3>Add Workflow Column</h3>
      <button type="button" class="modal-close-btn" onclick="document.getElementById('addColumnModal').style.display='none'">&times;</button>
    </div>
    <form method="POST" action="board.php?project_id=<?= $projectId ?>">
      <input type="hidden" name="action" value="add_column">
      <div class="form-group" style="margin-bottom:16px;">
        <label for="newColumnTitle" style="display:block;font-size:12px;font-weight:700;margin-bottom:4px;">Column Name *</label>
        <input type="text" name="title" id="newColumnTitle" placeholder="e.g. Testing, Blocked, QA" required style="width:100%;padding:10px 14px;border-radius:10px;border:1px solid var(--line);background:var(--surface);color:var(--text);">
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;">
        <button type="button" class="button ghost" onclick="document.getElementById('addColumnModal').style.display='none'">Cancel</button>
        <button type="submit" class="button primary">Add Column</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL: CREATE / EDIT STICKY NOTE TASK (FR-009) -->
<div class="modal-backdrop" id="taskModal" style="display: none;">
  <div class="modal-card">
    <div class="modal-header">
      <h3 id="taskModalTitle">Sticky Note Task</h3>
      <button type="button" class="modal-close-btn" onclick="document.getElementById('taskModal').style.display='none'">&times;</button>
    </div>
    <form method="POST" action="board.php?project_id=<?= $projectId ?>" id="taskSaveForm">
      <input type="hidden" name="action" value="save_task">
      <input type="hidden" name="task_id" id="taskFormId">
      <input type="hidden" name="column_id_fallback" id="taskFormColumnFallback">

      <div class="form-group" style="margin-bottom: 12px;">
        <label for="taskFormTitle" style="display:block; font-size:12px; font-weight:700; margin-bottom:4px;">Task Title *</label>
        <input type="text" name="title" id="taskFormTitle" placeholder="e.g. Implement Little's Law" required style="width:100%; padding:10px 14px; border-radius:10px; border:1px solid var(--line); font-size:13px; background:var(--surface); color:var(--text);">
      </div>

      <div class="form-group" style="margin-bottom: 12px;">
        <label for="taskFormDesc" style="display:block; font-size:12px; font-weight:700; margin-bottom:4px;">Description</label>
        <textarea name="description" id="taskFormDesc" rows="2" placeholder="Context, requirements, and acceptance criteria..." style="width:100%; padding:10px 14px; border-radius:10px; border:1px solid var(--line); font-size:13px; background:var(--surface); color:var(--text);"></textarea>
      </div>

      <div style="display:grid; grid-template-columns: 1fr 1fr; gap:12px; margin-bottom: 12px;">
        <div class="form-group">
          <label for="taskFormColumn" style="display:block; font-size:12px; font-weight:700; margin-bottom:4px;">Column</label>
          <select name="column_id" id="taskFormColumn" class="select-dropdown" style="width:100%; height:40px;">
            <?php foreach ($columns as $c): ?>
              <option value="<?= (int)$c['id'] ?>"><?= e($c['title']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label for="taskFormPriority" style="display:block; font-size:12px; font-weight:700; margin-bottom:4px;">Priority</label>
          <select name="priority" id="taskFormPriority" class="select-dropdown" style="width:100%; height:40px;">
            <option value="low">Low Priority</option>
            <option value="medium" selected>Medium Priority</option>
            <option value="high">High Priority</option>
          </select>
        </div>
      </div>

      <div style="display:grid; grid-template-columns: 1fr 1fr; gap:12px; margin-bottom: 12px;">
        <div class="form-group">
          <label for="taskFormColor" style="display:block; font-size:12px; font-weight:700; margin-bottom:4px;">Sticky Color (NFR-005)</label>
          <select name="color" id="taskFormColor" class="select-dropdown" style="width:100%; height:40px;">
            <option value="yellow">Yellow Note</option>
            <option value="blue">Blue Note</option>
            <option value="green">Green Note</option>
            <option value="purple">Purple Note</option>
            <option value="pink">Pink Note</option>
            <option value="orange">Orange Note</option>
          </select>
        </div>
        <div class="form-group">
          <label for="taskFormDueDate" style="display:block; font-size:12px; font-weight:700; margin-bottom:4px;">Due Date</label>
          <input type="date" name="due_date" id="taskFormDueDate" style="width:100%; height:40px; box-sizing:border-box; padding:8px 12px; border-radius:10px; border:1px solid var(--line); font-size:13px; background:var(--surface); color:var(--text);">
        </div>
      </div>

      <div id="taskModalLockInfo" class="task-modal-lock-info" style="display: none;"></div>

      <div style="display:grid; grid-template-columns: 1fr 1fr; gap:12px; margin-bottom: 12px;">
        <div class="form-group">
          <label for="taskFormEstimatedHours" style="display:block; font-size:12px; font-weight:700; margin-bottom:4px;">Estimated Time (Hours)</label>
          <input type="number" step="0.05" min="0.05" name="estimated_hours" id="taskFormEstimatedHours" placeholder="e.g. 10 (50% lock = 5h)" style="width:100%; height:40px; box-sizing:border-box; padding:8px 12px; border-radius:10px; border:1px solid var(--line); font-size:13px; background:var(--surface); color:var(--text);">
        </div>
        <div class="form-group">
          <label for="taskFormTags" style="display:block; font-size:12px; font-weight:700; margin-bottom:4px;">Tags (comma-separated)</label>
          <input type="text" name="tags" id="taskFormTags" placeholder="Frontend, API, Sprint 1" style="width:100%; height:40px; box-sizing:border-box; padding:8px 12px; border-radius:10px; border:1px solid var(--line); font-size:13px; background:var(--surface); color:var(--text);">
        </div>
      </div>

      <div class="form-group" style="margin-bottom: 14px;">
        <label for="taskFormSubtasksText" style="display:block; font-size:12px; font-weight:700; margin-bottom:4px;">Checklist Subtasks (one per line)</label>
        <textarea name="subtasks_text" id="taskFormSubtasksText" rows="2" placeholder="Read card description&#10;Write acceptance tests" style="width:100%; padding:8px 12px; border-radius:10px; border:1px solid var(--line); font-size:12px; background:var(--surface); color:var(--text);"></textarea>
      </div>

      <div id="taskSubtaskToggleList" style="margin-bottom:14px;"></div>

      <div style="display:flex; justify-content:flex-end; gap:10px;">
        <button type="button" class="button ghost" onclick="document.getElementById('taskModal').style.display='none'">Cancel</button>
        <button type="submit" class="button primary">Save Note</button>
      </div>
    </form>

    <form method="POST" action="board.php?project_id=<?= $projectId ?>" id="taskDeleteForm" onsubmit="return confirm('Delete this sticky note permanently?');" style="margin-top:-36px; display:none; width:fit-content;">
      <input type="hidden" name="action" value="delete_task">
      <input type="hidden" name="task_id" id="taskDeleteId">
      <button type="submit" class="button ghost" id="taskDeleteBtn" style="color:#d9534f;">Delete Card</button>
    </form>

    <!-- Hidden subtask toggle form (submitted when user checks a subtask item in modal) -->
    <form method="POST" action="board.php?project_id=<?= $projectId ?>" id="toggleSubtaskForm" style="display:none;">
      <input type="hidden" name="action" value="toggle_subtask">
      <input type="hidden" name="subtask_id" id="toggleSubId">
      <input type="hidden" name="done" id="toggleSubDone">
    </form>
  </div>
</div>

<?php if ($minRemainingSec !== null && $minRemainingSec <= 3600): ?>
<script>
  // Auto-refresh cleanly after countdown expires so PHP enforceWipLocks() executes without polling APIs
  setTimeout(function() { window.location.reload(); }, <?= max(5, (int)$minRemainingSec + 2) * 1000 ?>);
</script>
<?php endif; ?>

<script src="assets/js/board.js"></script>
<?php include __DIR__ . '/includes/footer.php'; ?>
