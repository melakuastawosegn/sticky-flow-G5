<?php
// StickyFlow Kanban Board, 50% WIP Card Lock & Sub-Team Scoped Access

require_once __DIR__ . '/config/database.php';

$pdo = getDbConnection();
$user = requireAuth();
$userId = (int)$user['id'];

$projectId = (int)($_GET['project_id'] ?? ($_POST['project_id'] ?? 0));
if ($projectId <= 0) {
    $projectId = findDefaultProjectId($pdo, $user);
}
if ($projectId <= 0) {
    setFlash('No project board selected. Create or select a project first.', 'error');
    redirect('dashboard.php');
}

$project = checkProjectAccess($pdo, $projectId, $user);
if (!$project) {
    denyAccess('403 Forbidden • Project Access Denied', 'You do not have permission to view or modify this private Kanban board.', 403);
}

$roleCtx = $project['role_ctx'];
$isPm = (bool)$roleCtx['is_pm'];
$isLeader = (bool)$roleCtx['is_leader'];
$subTeams = $roleCtx['sub_teams'];
$subTeamsById = $roleCtx['sub_teams_by_id'];

// Return the project's "To do" column ID for 50% WIP force-returns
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

// Auto-return In Progress cards that exceeded 50% of estimated finish hours back to To Do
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

    $expired = [];
    foreach ($candidates as $row) {
        if (classifyColumnStage($row['column_title'] ?? '') === 'in_progress') {
            $expired[] = $row;
        }
    }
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
            SET `column_id` = ?, `locked_by_user_id` = NULL, `locked_by_name` = NULL,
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
            $prevOwnerId = null;
            if (!empty($card['locked_by_user_id'])) {
                $prevOwnerId = (int)$card['locked_by_user_id'];
            }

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
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
    return $returned;
}

// Check if current user can move/modify a locked In Progress card (Owner, Sub-Team Leader, or PM)
function canActOnLockedCard(array $task, string $currentStage, int $userId, array $roleCtx): bool {
    if ($currentStage !== 'in_progress' || !empty($roleCtx['is_pm'])) {
        return true;
    }
    $taskSubId = null;
    if (!empty($task['sub_team_id'])) {
        $taskSubId = (int)$task['sub_team_id'];
    }
    if (canUserOverrideSubTeamLock($roleCtx, $taskSubId)) {
        return true;
    }
    $lockedById = null;
    if ($task['locked_by_user_id'] !== null) {
        $lockedById = (int)$task['locked_by_user_id'];
    }
    return $lockedById === null || $lockedById === $userId;
}

// Shared helper to insert or replace checklist subtasks for a task card
function saveTaskSubtasks(PDO $pdo, int $taskId, ?array $parsedSubtasks, array $subtaskLines): void {
    $doneMap = [];
    if ($parsedSubtasks === null) {
        $existingSubs = $pdo->prepare("SELECT `text`, `is_done` FROM `subtasks` WHERE `task_id` = ?");
        $existingSubs->execute([$taskId]);
        foreach ($existingSubs->fetchAll() as $row) {
            $doneMap[$row['text']] = (int)$row['is_done'];
        }
    }

    $pdo->prepare("DELETE FROM `subtasks` WHERE `task_id` = ?")->execute([$taskId]);
    $stmtSub = $pdo->prepare("INSERT INTO `subtasks` (`task_id`, `text`, `is_done`, `sort_order`) VALUES (?, ?, ?, ?)");
    $order = 1;

    if ($parsedSubtasks !== null) {
        foreach ($parsedSubtasks as $st) {
            $stmtSub->execute([$taskId, $st['text'], $st['done'], $order++]);
        }
    } else {
        foreach ($subtaskLines as $line) {
            $stmtSub->execute([$taskId, $line, $doneMap[$line] ?? 0, $order++]);
        }
    }
}

function formatHoursLabel(?float $hours): string {
    if ($hours === null) {
        return '';
    }
    if ($hours > 0 && $hours < 1) {
        return max(1, (int)round($hours * 60)) . 'm';
    }
    if (fmod($hours, 1.0) === 0.0) {
        return number_format($hours, 0) . 'h';
    }
    return rtrim(rtrim(number_format($hours, 1), '0'), '.') . 'h';
}

function formatCardDate(?string $dateStr): string {
    if (empty($dateStr)) {
        return '';
    }
    $ts = strtotime($dateStr);
    if ($ts) {
        return date('M j', $ts);
    }
    return $dateStr;
}

// Enforce expired WIP timers before handling page requests
$forceReturnedTitles = enforceWipLocks($pdo, $projectId);
if (!empty($forceReturnedTitles) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    setFlash('Forceful Termination: "' . implode('", "', $forceReturnedTitles) . '" exceeded 50% of estimated time in In Progress and returned to To Do.', 'error');
}

// Handle all board POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $boardRedirect = "board.php?project_id={$projectId}";
    verifyCsrfOrFail($boardRedirect, 'Back to Board');

    if ($action === 'add_column') {
        if (!$isPm) {
            denyAccess('403 Forbidden • PM Permission Required', 'Only the Project Manager can add new columns to the shared board.', 403, $boardRedirect, 'Back to Board');
        }
        $title = trim($_POST['title'] ?? '');
        if ($title === '') {
            setFlash('Column title is required.', 'error');
        } else {
            $stmtMax = $pdo->prepare("SELECT COALESCE(MAX(`sort_order`), 0) + 1 FROM `board_columns` WHERE `project_id` = ?");
            $stmtMax->execute([$projectId]);
            $nextOrder = (int)$stmtMax->fetchColumn();
            $pdo->prepare("INSERT INTO `board_columns` (`project_id`, `title`, `sort_order`) VALUES (?, ?, ?)")
                ->execute([$projectId, $title, $nextOrder]);
            setFlash("Column \"{$title}\" added.", 'success');
        }
        redirect($boardRedirect);
    }

    if ($action === 'delete_column') {
        if (!$isPm) {
            denyAccess('403 Forbidden • PM Permission Required', 'Only the Project Manager can delete shared board columns.', 403, $boardRedirect, 'Back to Board');
        }
        $colId = (int)($_POST['column_id'] ?? 0);
        $stmtCol = $pdo->prepare("SELECT `id` FROM `board_columns` WHERE `id` = ? AND `project_id` = ?");
        $stmtCol->execute([$colId, $projectId]);
        if (!$stmtCol->fetch()) {
            setFlash('Column not found.', 'error');
            redirect($boardRedirect);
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

        $taskSubId = null;
        if (!empty($task['sub_team_id'])) {
            $taskSubId = (int)$task['sub_team_id'];
        }
        if (!canUserAccessSubTeam($roleCtx, $taskSubId)) {
            denyAccess('403 Forbidden • Sub-Team Scope Denied', 'This task belongs to another sub-team outside your role access.', 403, $boardRedirect, 'Back to Board');
        }

        $currentStage = classifyColumnStage($task['column_title']);
        $targetStage = classifyColumnStage($targetCol['title']);
        $columnChanged = ((int)$task['column_id'] !== $targetColumnId);

        if ($columnChanged && !canActOnLockedCard($task, $currentStage, $userId, $roleCtx)) {
            $owner = $task['locked_by_name'] ?: 'the assignee';
            denyAccess('403 Forbidden • Card WIP Locked', "Locked in In Progress by {$owner}. Only {$owner}, the Sub-Team Leader, or the Project Manager can move it before 50% of its estimated time elapses.", 403, $boardRedirect, 'Back to Board');
        }

        if ($columnChanged) {
            if ($targetStage === 'in_progress') {
                $stmtMove = $pdo->prepare("UPDATE `task_cards` SET `column_id` = ?, `locked_by_user_id` = ?, `locked_by_name` = ?, `in_progress_started_at` = NOW(), `updated_at` = NOW() WHERE `id` = ?");
                $stmtMove->execute([$targetColumnId, $userId, $user['name'], $taskId]);
                logActivity($pdo, $projectId, $user['name'], 'card_locked', "Moved \"{$task['title']}\" to {$targetCol['title']} (locked by {$user['name']})");
                setFlash("Task moved to {$targetCol['title']} (WIP locked)", 'success');
            } else {
                $stmtMove = $pdo->prepare("UPDATE `task_cards` SET `column_id` = ?, `locked_by_user_id` = NULL, `locked_by_name` = NULL, `in_progress_started_at` = NULL, `updated_at` = NOW() WHERE `id` = ?");
                $stmtMove->execute([$targetColumnId, $taskId]);
                if ($currentStage === 'in_progress' && $targetStage === 'todo') {
                    logActivity($pdo, $projectId, $user['name'], 'card_returned_reset', "Returned \"{$task['title']}\" to {$targetCol['title']} (timer reset & unlocked)");
                    setFlash('Returned to To Do — timer reset and unlocked for the team', 'success');
                } else {
                    logActivity($pdo, $projectId, $user['name'], 'card_moved', "Moved \"{$task['title']}\" to {$targetCol['title']}");
                    setFlash('Task moved', 'success');
                }
            }
        }
        redirect($boardRedirect);
    }

    if ($action === 'save_task') {
        $taskId = (int)($_POST['task_id'] ?? 0);
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $columnId = (int)($_POST['column_id'] ?? ($_POST['column_id_fallback'] ?? 0));
        $priority = 'medium';
        if (in_array($_POST['priority'] ?? '', ['low', 'medium', 'high'], true)) {
            $priority = $_POST['priority'];
        }
        $color = 'yellow';
        if (in_array($_POST['color'] ?? '', ['yellow', 'pink', 'green', 'blue', 'purple', 'orange'], true)) {
            $color = $_POST['color'];
        }
        $dueDate = null;
        if (!empty($_POST['due_date'])) {
            $dueDate = $_POST['due_date'];
        }
        $tags = trim($_POST['tags'] ?? '');

        $estRaw = trim($_POST['estimated_hours'] ?? '');
        $estHours = null;
        if ($estRaw !== '' && is_numeric($estRaw) && (float)$estRaw > 0) {
            $estHours = round((float)$estRaw, 2);
        }

        $targetSubIdRaw = (int)($_POST['sub_team_id'] ?? ($_POST['sub_team_id_fallback'] ?? 0));
        $targetSubId = null;
        if ($targetSubIdRaw > 0) {
            $targetSubId = $targetSubIdRaw;
        }

        if ($targetSubId !== null && !isset($subTeamsById[$targetSubId])) {
            setFlash('Invalid sub-team selected for task.', 'error');
            redirect($boardRedirect);
        }
        if (!canUserAccessSubTeam($roleCtx, $targetSubId)) {
            denyAccess('403 Forbidden • Sub-Team Scope Denied', 'You can only create or assign tasks within your assigned sub-team or General shared scope.', 403, $boardRedirect, 'Back to Board');
        }

        $parsedSubtasks = null;
        if (!empty($_POST['subtasks_json'])) {
            $decoded = json_decode($_POST['subtasks_json'], true);
            if (is_array($decoded)) {
                $parsedSubtasks = [];
                foreach ($decoded as $item) {
                    $txt = trim((string)($item['text'] ?? ''));
                    if ($txt !== '') {
                        $doneFlag = 0;
                        if (!empty($item['done'])) {
                            $doneFlag = 1;
                        }
                        $parsedSubtasks[] = ['text' => $txt, 'done' => $doneFlag];
                    }
                }
            }
        }
        $subtaskLines = [];
        if (isset($_POST['subtasks_text'])) {
            foreach (preg_split('/\r?\n/', $_POST['subtasks_text']) as $rawLine) {
                $cleanLine = trim($rawLine);
                if ($cleanLine !== '') {
                    $subtaskLines[] = $cleanLine;
                }
            }
        }

        if ($title === '' || $columnId <= 0) {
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

            $existingSubId = null;
            if (!empty($existing['sub_team_id'])) {
                $existingSubId = (int)$existing['sub_team_id'];
            }
            if (!canUserAccessSubTeam($roleCtx, $existingSubId)) {
                denyAccess('403 Forbidden • Sub-Team Scope Denied', 'This task belongs to another sub-team outside your role access.', 403, $boardRedirect, 'Back to Board');
            }

            $currentStage = classifyColumnStage($existing['column_title']);
            $colChanged = ((int)$existing['column_id'] !== $columnId);
            $existingEst = null;
            if ($existing['estimated_hours'] !== null) {
                $existingEst = round((float)$existing['estimated_hours'], 2);
            }
            $estChanged = ((string)$estHours !== (string)$existingEst);
            $subTeamChanged = ($existingSubId !== $targetSubId);

            if (($colChanged || $estChanged || $subTeamChanged) && !canActOnLockedCard($existing, $currentStage, $userId, $roleCtx)) {
                denyAccess('403 Forbidden • Card WIP Locked', 'Only the lock holder, Sub-Team Leader, or Project Manager can move, reassign sub-team, or change estimated time on a locked In Progress card.', 403, $boardRedirect, 'Back to Board');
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

            $sqlUp = "UPDATE `task_cards` SET `title` = ?, `description` = ?, `priority` = ?, `color` = ?, `due_date` = ?, `tags` = ?, `estimated_hours` = ?, `sub_team_id` = ?, `column_id` = ?{$lockSql}, `updated_at` = NOW() WHERE `id` = ?";
            $pdo->prepare($sqlUp)->execute(array_merge([$title, $description, $priority, $color, $dueDate, $tags, $estHours, $targetSubId, $columnId], $lockParams, [$taskId]));

            if ($parsedSubtasks !== null || isset($_POST['subtasks_text'])) {
                saveTaskSubtasks($pdo, $taskId, $parsedSubtasks, $subtaskLines);
            }

            if ($colChanged) {
                if ($currentStage === 'in_progress' && $targetStage === 'todo') {
                    $act = 'card_returned_reset';
                } elseif ($targetStage === 'in_progress') {
                    $act = 'card_locked';
                } else {
                    $act = 'card_moved';
                }
                logActivity($pdo, $projectId, $user['name'], $act, "Updated/moved \"{$title}\" to {$targetColTitle}");
            }
            setFlash('Task updated', 'success');
        } else {
            $stmtMax = $pdo->prepare("SELECT COALESCE(MAX(`sort_order`), 0) + 1 FROM `task_cards` WHERE `column_id` = ?");
            $stmtMax->execute([$columnId]);
            $nextOrder = (int)$stmtMax->fetchColumn();

            $lockedId = null;
            $lockedName = null;
            $startedSql = 'NULL';
            if ($targetStage === 'in_progress') {
                $lockedId = $userId;
                $lockedName = $user['name'];
                $startedSql = 'NOW()';
            }

            $sqlIns = "INSERT INTO `task_cards` (`project_id`, `column_id`, `sub_team_id`, `title`, `description`, `priority`, `color`, `due_date`, `tags`, `estimated_hours`, `locked_by_user_id`, `locked_by_name`, `in_progress_started_at`, `sort_order`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, {$startedSql}, ?)";
            $pdo->prepare($sqlIns)->execute([$projectId, $columnId, $targetSubId, $title, $description, $priority, $color, $dueDate, $tags, $estHours, $lockedId, $lockedName, $nextOrder]);
            $newTaskId = (int)$pdo->lastInsertId();

            saveTaskSubtasks($pdo, $newTaskId, $parsedSubtasks, $subtaskLines);
            logActivity($pdo, $projectId, $user['name'], 'card_created', "Created card \"{$title}\" in {$targetColTitle}");
            setFlash('New task added', 'success');
        }
        redirect($boardRedirect);
    }

    if ($action === 'delete_task') {
        $taskId = (int)($_POST['task_id'] ?? 0);
        $stmtFetch = $pdo->prepare("SELECT t.*, c.title AS column_title FROM `task_cards` t JOIN `board_columns` c ON c.id = t.column_id WHERE t.id = ? AND t.project_id = ?");
        $stmtFetch->execute([$taskId, $projectId]);
        $task = $stmtFetch->fetch();

        if ($task) {
            $taskSubId = null;
            if (!empty($task['sub_team_id'])) {
                $taskSubId = (int)$task['sub_team_id'];
            }
            if (!canUserAccessSubTeam($roleCtx, $taskSubId)) {
                denyAccess('403 Forbidden • Sub-Team Scope Denied', 'Cannot delete a task belonging to another sub-team.', 403, $boardRedirect, 'Back to Board');
            }
            $currentStage = classifyColumnStage($task['column_title']);
            if (!canActOnLockedCard($task, $currentStage, $userId, $roleCtx)) {
                denyAccess('403 Forbidden • Card WIP Locked', 'Only the lock holder, Sub-Team Leader, or Project Manager can delete a locked In Progress card.', 403, $boardRedirect, 'Back to Board');
            }
            $pdo->prepare("DELETE FROM `task_cards` WHERE `id` = ? AND `project_id` = ?")->execute([$taskId, $projectId]);
            logActivity($pdo, $projectId, $user['name'], 'card_deleted', "Deleted card \"{$task['title']}\"");
            setFlash('Task deleted', 'success');
        }
        redirect($boardRedirect);
    }

    if ($action === 'toggle_subtask') {
        $subId = (int)($_POST['subtask_id'] ?? 0);
        $done = 0;
        if (!empty($_POST['done'])) {
            $done = 1;
        }
        $stmtChk = $pdo->prepare("SELECT t.`sub_team_id` FROM `subtasks` s JOIN `task_cards` t ON t.id = s.task_id WHERE s.id = ? AND t.project_id = ?");
        $stmtChk->execute([$subId, $projectId]);
        $subTeamRow = $stmtChk->fetch();
        if ($subTeamRow) {
            $taskSubId = null;
            if (!empty($subTeamRow['sub_team_id'])) {
                $taskSubId = (int)$subTeamRow['sub_team_id'];
            }
            if (!canUserAccessSubTeam($roleCtx, $taskSubId)) {
                denyAccess('403 Forbidden • Sub-Team Scope Denied', 'Cannot modify subtasks on another sub-team card.', 403, $boardRedirect, 'Back to Board');
            }
            $pdo->prepare("UPDATE `subtasks` SET `is_done` = ? WHERE `id` = ?")->execute([$done, $subId]);
        }
        redirect($boardRedirect);
    }
}

// Read filter parameters and enforce Sub-Team RBAC on GET filter
$searchQuery = trim($_GET['search'] ?? '');
$priorityFilter = $_GET['priority'] ?? 'all';
$subTeamFilter = trim((string)($_GET['sub_team'] ?? 'all'));

if ($subTeamFilter !== 'all' && $subTeamFilter !== 'general') {
    $reqSubId = (int)$subTeamFilter;
    if ($reqSubId <= 0 || !isset($subTeamsById[$reqSubId]) || !canUserAccessSubTeam($roleCtx, $reqSubId)) {
        denyAccess('403 Forbidden • Sub-Team Scope Denied', 'You do not have permission to view cards belonging to this sub-team.', 403, "board.php?project_id={$projectId}", 'Back to Your Board');
    }
}

$stmtCols = $pdo->prepare("SELECT * FROM `board_columns` WHERE `project_id` = ? ORDER BY `sort_order` ASC, `id` ASC");
$stmtCols->execute([$projectId]);
$columns = $stmtCols->fetchAll();

[$scopeSql, $scopeParams] = buildSubTeamSqlFilter($roleCtx, 't');

$sqlTasks = "
    SELECT t.*, c.title AS column_title,
           st.name AS sub_team_name, st.color AS sub_team_color,
           TIMESTAMPDIFF(SECOND, t.in_progress_started_at, NOW()) AS elapsed_seconds
    FROM `task_cards` t
    JOIN `board_columns` c ON c.id = t.column_id
    LEFT JOIN `sub_teams` st ON st.id = t.sub_team_id
    WHERE t.project_id = ?{$scopeSql}
";
$params = array_merge([$projectId], $scopeParams);

if ($subTeamFilter === 'general') {
    $sqlTasks .= " AND t.sub_team_id IS NULL";
} elseif ($subTeamFilter !== 'all') {
    $sqlTasks .= " AND t.sub_team_id = ?";
    $params[] = (int)$subTeamFilter;
}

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

// Fetch subtasks in a single batch query
$subtasksByTask = [];
if (!empty($rawTasks)) {
    $ids = array_column($rawTasks, 'id');
    $inClause = implode(',', array_fill(0, count($ids), '?'));
    $stmtSub = $pdo->prepare("SELECT * FROM `subtasks` WHERE `task_id` IN ({$inClause}) ORDER BY `sort_order` ASC, `id` ASC");
    $stmtSub->execute($ids);
    foreach ($stmtSub->fetchAll() as $sub) {
        $subtasksByTask[(int)$sub['task_id']][] = [
            'id' => (int)$sub['id'],
            'text' => $sub['text'],
            'done' => (bool)$sub['is_done'],
        ];
    }
}

// Compute WIP lock state, timer remaining, and group cards into columns
$tasksByCol = [];
$completedTasksCount = 0;
$minRemainingSec = null;

foreach ($rawTasks as $t) {
    $stage = classifyColumnStage($t['column_title'] ?? '');
    if ($stage === 'done') {
        $completedTasksCount++;
    }

    $est = null;
    if ($t['estimated_hours'] !== null) {
        $est = (float)$t['estimated_hours'];
    }
    $lockedById = null;
    if ($t['locked_by_user_id'] !== null) {
        $lockedById = (int)$t['locked_by_user_id'];
    }
    $elapsedSec = null;
    if ($t['elapsed_seconds'] !== null) {
        $elapsedSec = max(0, (int)$t['elapsed_seconds']);
    }
    $limitSec = null;
    if ($est !== null && $est > 0) {
        $limitSec = $est * 1800;
    }

    $lockState = 'unlocked';
    $remainingSec = null;
    if ($stage === 'in_progress' && $limitSec !== null && $elapsedSec !== null) {
        $remainingSec = max(0, (int)round($limitSec - $elapsedSec));
        if ($elapsedSec >= ($limitSec * 0.75)) {
            $lockState = 'warning';
        } else {
            $lockState = 'locked';
        }
        if ($minRemainingSec === null || $remainingSec < $minRemainingSec) {
            $minRemainingSec = $remainingSec;
        }
    }

    $tSubTeamId = null;
    if (!empty($t['sub_team_id'])) {
        $tSubTeamId = (int)$t['sub_team_id'];
    }
    $canOverrideThisCard = $isPm || canUserOverrideSubTeamLock($roleCtx, $tSubTeamId);
    $isLockedForUser = ($stage === 'in_progress' && $lockedById !== null && $lockedById !== $userId && !$canOverrideThisCard);

    $lockLimitHours = null;
    if ($est !== null && $est > 0) {
        $lockLimitHours = round($est * 0.5, 2);
    }
    $elapsedHours = null;
    if ($stage === 'in_progress' && $elapsedSec !== null) {
        $elapsedHours = round($elapsedSec / 3600, 2);
    }
    $remainingHours = null;
    if ($remainingSec !== null) {
        $remainingHours = round($remainingSec / 3600, 2);
    }

    $t['column_stage'] = $stage;
    $t['sub_team_id'] = $tSubTeamId;
    $t['estimated_hours'] = $est;
    $t['lock_limit_hours'] = $lockLimitHours;
    $t['elapsed_hours'] = $elapsedHours;
    $t['remaining_lock_hours'] = $remainingHours;
    $t['lock_state'] = $lockState;
    $t['is_locked_for_user'] = $isLockedForUser;
    $t['is_leader_override'] = (!$isPm && $canOverrideThisCard && $lockedById !== null && $lockedById !== $userId);
    $t['subtasks'] = $subtasksByTask[(int)$t['id']] ?? [];

    $t['tags_list'] = [];
    if (!empty($t['tags'])) {
        foreach (explode(',', $t['tags']) as $rawTag) {
            $cleanTag = trim($rawTag);
            if ($cleanTag !== '') {
                $t['tags_list'][] = $cleanTag;
            }
        }
    }

    $tasksByCol[(int)$t['column_id']][] = $t;
}

$defaultModalSubTeam = (string)($roleCtx['assigned_sub_team_id'] ?? '0');
if ($subTeamFilter !== 'all' && $subTeamFilter !== 'general') {
    $defaultModalSubTeam = $subTeamFilter;
}

ob_start();
$clearSearchDisplay = 'none';
if ($searchQuery !== '') {
    $clearSearchDisplay = 'inline-flex';
}
$prioAllSel = '';
$prioHighSel = '';
$prioMedSel = '';
$prioLowSel = '';
if ($priorityFilter === 'high') {
    $prioHighSel = 'selected';
} elseif ($priorityFilter === 'medium') {
    $prioMedSel = 'selected';
} elseif ($priorityFilter === 'low') {
    $prioLowSel = 'selected';
} else {
    $prioAllSel = 'selected';
}
?>
<div id="boardToolbarActions" class="board-toolbar-group">
  <label class="search-field">
    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg>
    <input type="text" id="boardSearchInput" value="<?= e($searchQuery) ?>" placeholder="Search tasks or tags" oninput="BoardView.filterDom()">
    <button type="button" id="clearSearchBtn" aria-label="Clear search" style="display:<?= $clearSearchDisplay ?>" onclick="BoardView.clearSearch()">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m6 6 12 12M18 6 6 18"/></svg>
    </button>
  </label>

  <select id="boardPrioritySelect" aria-label="Filter by priority" onchange="BoardView.filterDom()">
    <option value="all" <?= $prioAllSel ?>>All priorities</option>
    <option value="high" <?= $prioHighSel ?>>High priority</option>
    <option value="medium" <?= $prioMedSel ?>>Medium priority</option>
    <option value="low" <?= $prioLowSel ?>>Low priority</option>
  </select>

  <?php if ($isPm): ?>
    <button type="button" class="button ghost desktop-action" onclick="BoardView.openAddColumnModal()" title="Add column (PM Only)">
      <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="7" height="16" rx="2"/><rect x="14" y="4" width="7" height="16" rx="2"/></svg>
      Add column
    </button>
  <?php endif; ?>

  <a href="team.php?project_id=<?= $projectId ?>" class="button ghost team-nav-button" title="Invite &amp; manage project team">
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>
    <span>Team</span>
    <span class="team-badge" id="boardMemberCountBadge"><?= (int)($project['member_count'] ?? 1) ?></span>
  </a>

  <a href="analytics.php?project_id=<?= $projectId ?>" class="button ghost analytics-nav-button" title="Agile &amp; Lean Analytics">
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 19v-6a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2h2a2 2 0 0 0 2-2Zm0 0V9a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v10m-6 0a2 2 0 0 0 2 2h2a2 2 0 0 0 2-2m0 0V5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-2a2 2 0 0 1-2-2Z"/></svg>
    <span>Analytics</span>
  </a>

  <button type="button" class="button primary" onclick="BoardView.openNewTaskModal()">
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
    New task
  </button>
</div>
<?php
$boardToolbarHtml = ob_get_clean();

$pageTitle = 'StickyFlow — ' . $project['title'];
$activePage = 'board';
$activeProjectId = $projectId;
include __DIR__ . '/includes/header.php';
?>

<main id="view-board">
  <section class="board-heading">
    <div>
      <div class="eyebrow">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 3 1.6 4.4L18 9l-4.4 1.6L12 15l-1.6-4.4L6 9l4.4-1.6Z"/></svg>
        Team workspace &bull; PM: <span id="boardProjectManager"><?= e($project['manager_name']) ?></span>
        <span class="role-tier-pill tier-<?= e($roleCtx['tier']) ?>" id="boardUserRoleBadge" style="margin-left:6px;"><?= e($roleCtx['badge']) ?></span>
      </div>
      <h2 id="boardProjectTitle"><?= e($project['title']) ?></h2>
      <p id="boardProjectDesc"><?= e($project['description'] ?: 'Keep the important work moving, one note at a time.') ?></p>
    </div>

    <div class="board-heading-right">
      <div class="board-summary">
        <div>
          <strong id="summaryTotalCount"><?= count($rawTasks) ?></strong>
          <span>Total tasks</span>
        </div>
        <div>
          <strong id="summaryCompletedCount"><?= (int)$completedTasksCount ?></strong>
          <span>Completed</span>
        </div>
        <div>
          <strong id="boardSummaryMemberCount"><?= (int)($project['member_count'] ?? 1) ?></strong>
          <span>Team members</span>
        </div>
      </div>
      <?php
        $inviteBtnLabel = 'View Team';
        if ($isPm || $isLeader) {
            $inviteBtnLabel = 'Invite Developers';
        }
      ?>
      <a href="team.php?project_id=<?= $projectId ?>" class="button ghost board-invite-btn" id="boardInviteDevsBtn" title="Manage sub-teams &amp; invite developers">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M19 8v6M22 11h-6"/></svg>
        <?= $inviteBtnLabel ?>
      </a>
    </div>
  </section>

  <?php if (!empty($subTeams)): ?>
    <?php
      $allTracksClass = 'subteam-tab';
      if ($subTeamFilter === 'all') {
          $allTracksClass = 'subteam-tab active';
      }
      $allTracksText = 'My Authorized Tracks';
      if ($isPm) {
          $allTracksText = 'All Tracks';
      }
      $generalTrackClass = 'subteam-tab';
      if ($subTeamFilter === 'general') {
          $generalTrackClass = 'subteam-tab active';
      }
    ?>
    <nav class="board-subteam-bar" id="boardSubTeamBar" aria-label="Filter by authorized sub-team">
      <span class="subteam-bar-label">Track Scope:</span>
      <a href="board.php?project_id=<?= $projectId ?>" class="<?= $allTracksClass ?>">
        <?= $allTracksText ?>
      </a>
      <a href="board.php?project_id=<?= $projectId ?>&sub_team=general" class="<?= $generalTrackClass ?>">
        General (Shared)
      </a>
      <?php foreach ($subTeams as $st):
        $stId = (int)$st['id'];
        if (!canUserAccessSubTeam($roleCtx, $stId)) {
            continue;
        }
        $isLedByMe = in_array($stId, $roleCtx['led_sub_team_ids'], true);
        $dotColor = $st['color'] ?: '#235c47';
        $leadTitle = 'No leader assigned';
        if (!empty($st['leader_name'])) {
            $leadTitle = 'Leader: ' . $st['leader_name'];
        }
        $stTabClass = 'subteam-tab';
        if ((string)$subTeamFilter === (string)$stId) {
            $stTabClass = 'subteam-tab active';
        }
      ?>
        <a href="board.php?project_id=<?= $projectId ?>&sub_team=<?= $stId ?>"
           class="<?= $stTabClass ?>"
           title="<?= e($leadTitle) ?>">
          <i class="subteam-dot" style="background:<?= e($dotColor) ?>;"></i>
          <?= e($st['name']) ?>
          <?php if ($isLedByMe): ?>
            <small class="subteam-tab-lead-tag">Lead</small>
          <?php endif; ?>
        </a>
      <?php endforeach; ?>
    </nav>
  <?php endif; ?>

  <form method="POST" action="board.php?project_id=<?= $projectId ?>" id="moveTaskForm" style="display:none;">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="move_task">
    <input type="hidden" name="project_id" value="<?= $projectId ?>">
    <input type="hidden" name="task_id" id="moveTaskId">
    <input type="hidden" name="target_column_id" id="moveTargetColId">
  </form>

  <section class="board" id="kanbanColumnsContainer" aria-label="Kanban board">
    <?php foreach ($columns as $colIdx => $col):
      $colId = (int)$col['id'];
      $colTasks = $tasksByCol[$colId] ?? [];
      $dotClass = '';
      if ($colIdx > 0) {
          $dotClass = 'dot-' . ($colIdx % 4);
      }
    ?>
      <article class="column kanban-column" data-column-id="<?= $colId ?>">
        <header class="column-header">
          <div class="column-name">
            <span class="column-dot <?= e($dotClass) ?>"></span>
            <h3><?= e($col['title']) ?></h3>
            <span class="count column-count"><?= count($colTasks) ?></span>
          </div>
          <div class="column-actions">
            <button type="button" title="Add task to <?= e($col['title']) ?>" aria-label="Add task to <?= e($col['title']) ?>" onclick="BoardView.openNewTaskModal(<?= $colId ?>)">
              <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14M5 12h14"/></svg>
            </button>
            <?php if ($isPm && count($columns) > 1): ?>
              <form method="POST" action="board.php?project_id=<?= $projectId ?>" onsubmit="return confirm('Delete &ldquo;<?= e(addslashes($col['title'])) ?>&rdquo; and all of its tasks?');" style="display:inline;">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="delete_column">
                <input type="hidden" name="column_id" value="<?= $colId ?>">
                <button type="submit" title="Delete column" aria-label="Delete <?= e($col['title']) ?>">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m6 6 12 12M18 6 6 18"/></svg>
                </button>
              </form>
            <?php endif; ?>
          </div>
        </header>

        <div class="card-list"
             ondragover="BoardView.handleDragOver(event)"
             ondragleave="BoardView.handleDragLeave(event)"
             ondrop="BoardView.handleDrop(event, <?= $colId ?>)">
          <?php if (!empty($colTasks)): ?>
            <?php foreach ($colTasks as $taskIdx => $task):
              $subtasks = $task['subtasks'];
              $doneCount = 0;
              foreach ($subtasks as $s) {
                  if (!empty($s['done'])) {
                      $doneCount++;
                  }
              }
              $subPct = 0;
              if (count($subtasks) > 0) {
                  $subPct = (int)round(($doneCount / count($subtasks)) * 100);
              }
              $colorClass = 'note-' . ($task['color'] ?: 'yellow');
              $lockedOtherClass = '';
              $draggableAttr = 'true';
              $lockedFlagAttr = '0';
              if ($task['is_locked_for_user']) {
                  $lockedOtherClass = 'note-locked-other';
                  $draggableAttr = 'false';
                  $lockedFlagAttr = '1';
              }
              $warningClass = '';
              if ($task['lock_state'] === 'warning') {
                  $warningClass = 'note-warning-pulse';
              }
              $tiltClass = '';
              if ($taskIdx % 3 === 0) {
                  $tiltClass = 'note-tilt-left';
              } elseif ($taskIdx % 3 === 1) {
                  $tiltClass = 'note-tilt-right';
              }
              $taskSubJson = '0';
              if ($task['sub_team_id'] !== null) {
                  $taskSubJson = (string)$task['sub_team_id'];
              }
              $taskJson = e(json_encode([
                  'id' => (int)$task['id'],
                  'title' => $task['title'],
                  'description' => $task['description'] ?? '',
                  'column_id' => (int)$task['column_id'],
                  'column_stage' => $task['column_stage'],
                  'sub_team_id' => $taskSubJson,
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
              $searchText = strtolower($task['title'] . ' ' . ($task['description'] ?? '') . ' ' . ($task['tags'] ?? '') . ' ' . ($task['sub_team_name'] ?? 'general'));
            ?>
              <article class="note sticky-card <?= e($colorClass) ?> <?= e($lockedOtherClass) ?> <?= e($warningClass) ?> <?= e($tiltClass) ?>"
                       draggable="<?= $draggableAttr ?>"
                       data-task-id="<?= (int)$task['id'] ?>"
                       data-priority="<?= e($task['priority']) ?>"
                       data-search="<?= e($searchText) ?>"
                       data-locked-for-user="<?= $lockedFlagAttr ?>"
                       data-locked-owner="<?= e($task['locked_by_name'] ?? '') ?>"
                       data-task="<?= $taskJson ?>"
                       ondragstart="BoardView.handleDragStart(event, this)"
                       ondragend="BoardView.handleDragEnd(event)"
                       ondblclick="BoardView.openEditTaskModal(this)">

                <div class="note-top">
                  <div style="display:flex;align-items:center;gap:5px;flex-wrap:wrap;">
                    <span class="priority priority-<?= e($task['priority']) ?>"><i></i><?= e($task['priority']) ?></span>
                    <?php if (!empty($task['sub_team_name'])): ?>
                      <span class="card-subteam-pill <?= e(getTrackColorClass($task['sub_team_color'] ?? '')) ?>"><?= e($task['sub_team_name']) ?></span>
                    <?php elseif (!empty($subTeams)): ?>
                      <span class="card-subteam-pill is-general">General</span>
                    <?php endif; ?>
                  </div>
                  <div style="display:flex; align-items:center; gap:4px;">
                    <?php if ($task['estimated_hours'] !== null): ?>
                      <span class="card-est-pill" title="Estimated finish time (<?= e(formatHoursLabel($task['lock_limit_hours'])) ?> WIP lock cap)">Est <?= e(formatHoursLabel($task['estimated_hours'])) ?></span>
                    <?php endif; ?>
                    <button type="button" class="note-edit" onclick="event.stopPropagation(); BoardView.openEditTaskModal(this.closest('.sticky-card'))" aria-label="Edit <?= e($task['title']) ?>">
                      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L8 18l-4 1 1-4Z"/></svg>
                    </button>
                  </div>
                </div>

                <h4><?= e($task['title']) ?></h4>
                <?php if (!empty($task['description'])): ?>
                  <p><?= e($task['description']) ?></p>
                <?php endif; ?>

                <?php if ($task['column_stage'] === 'in_progress' && !empty($task['locked_by_name'])): ?>
                  <?php
                    $ownerLabel = $task['locked_by_name'];
                    if ($task['is_locked_for_user']) {
                        $chipLabel = "🔒 Locked by {$ownerLabel}";
                        $lockChipClass = 'card-lock-chip locked-other';
                    } elseif ($isPm && (int)$task['locked_by_user_id'] !== $userId) {
                        $chipLabel = "🔒 Owner: {$ownerLabel} (PM Override)";
                        $lockChipClass = 'card-lock-chip locked-self';
                    } elseif (!empty($task['is_leader_override'])) {
                        $trackName = $task['sub_team_name'] ?? 'Sub-Team';
                        $chipLabel = "🔒 Owner: {$ownerLabel} ({$trackName} Leader Override)";
                        $lockChipClass = 'card-lock-chip locked-self';
                    } else {
                        $chipLabel = "🔒 Locked to You ({$ownerLabel})";
                        $lockChipClass = 'card-lock-chip locked-self';
                    }
                  ?>
                  <div class="<?= $lockChipClass ?>"><?= e($chipLabel) ?></div>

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
                  <div class="tags">
                    <?php foreach ($task['tags_list'] as $tag): ?>
                      <span><?= e($tag) ?></span>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>

                <footer>
                  <span>
                    <?php if (!empty($task['due_date'])): ?>
                      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/></svg>
                      <?= e(formatCardDate($task['due_date'])) ?>
                    <?php endif; ?>
                  </span>

                  <?php if (!empty($subtasks)): ?>
                    <span class="progress-label" title="<?= $doneCount ?> of <?= count($subtasks) ?> subtasks done">
                      <span class="mini-progress"><i style="width:<?= $subPct ?>%"></i></span>
                      <?= $doneCount ?>/<?= count($subtasks) ?>
                    </span>
                  <?php endif; ?>
                </footer>
              </article>
            <?php endforeach; ?>

            <button type="button" class="quick-add" onclick="BoardView.openNewTaskModal(<?= $colId ?>)">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14M5 12h14"/></svg>
              Add task
            </button>
          <?php else: ?>
            <button type="button" class="empty-column" onclick="BoardView.openNewTaskModal(<?= $colId ?>)">
              <span>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14M5 12h14"/></svg>
              </span>
              Add your first task
            </button>
          <?php endif; ?>
        </div>
      </article>
    <?php endforeach; ?>

    <?php if ($isPm): ?>
      <button type="button" class="add-column-card" onclick="BoardView.openAddColumnModal()">
        <span>
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14M5 12h14"/></svg>
        </span>
        Add another column
      </button>
    <?php endif; ?>
  </section>
</main>

<!-- MODAL: ADD COLUMN (PM Only) -->
<div class="modal-backdrop" id="addColumnModal" style="display: none;">
  <div class="modal" style="max-width:440px;" role="dialog" aria-modal="true" aria-labelledby="addColModalTitle">
    <header>
      <div>
        <span class="modal-kicker">Workflow lane</span>
        <h2 id="addColModalTitle">Add another column</h2>
      </div>
      <button type="button" class="icon-button" onclick="document.getElementById('addColumnModal').style.display='none'" aria-label="Close">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m6 6 12 12M18 6 6 18"/></svg>
      </button>
    </header>
    <form method="POST" action="board.php?project_id=<?= $projectId ?>">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="add_column">
      <div class="modal-body" style="grid-template-columns:1fr;">
        <label class="field full">
          <span>Column name</span>
          <input type="text" name="title" id="newColumnTitle" placeholder="e.g. QA Testing, Blocked" required>
        </label>
      </div>
      <footer class="modal-footer">
        <span></span>
        <div>
          <button type="button" class="button ghost" onclick="document.getElementById('addColumnModal').style.display='none'">Cancel</button>
          <button type="submit" class="button primary">Add column</button>
        </div>
      </footer>
    </form>
  </div>
</div>

<!-- MODAL: CREATE / EDIT STICKY NOTE TASK -->
<div class="modal-backdrop" id="taskModal" style="display: none;">
  <div class="modal" role="dialog" aria-modal="true" aria-labelledby="taskModalTitle">
    <header>
      <div>
        <span class="modal-kicker" id="taskModalKicker">New note</span>
        <h2 id="taskModalTitle">Capture a new task</h2>
      </div>
      <button type="button" class="icon-button" onclick="document.getElementById('taskModal').style.display='none'" aria-label="Close">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m6 6 12 12M18 6 6 18"/></svg>
      </button>
    </header>
    <form method="POST" action="board.php?project_id=<?= $projectId ?>" id="taskSaveForm">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="save_task">
      <input type="hidden" name="task_id" id="taskFormId">
      <input type="hidden" name="column_id_fallback" id="taskFormColumnFallback">
      <input type="hidden" name="sub_team_id_fallback" id="taskFormSubTeamFallback">
      <input type="hidden" name="subtasks_json" id="taskFormSubtasksJson">

      <div class="modal-body">
        <div id="taskModalLockInfo" class="task-modal-lock-info field full" style="display: none; margin-bottom: 0;"></div>

        <label class="field full">
          <span>Task title</span>
          <input type="text" name="title" id="taskFormTitle" placeholder="What needs to be done?" required>
        </label>

        <label class="field">
          <span>Column</span>
          <select name="column_id" id="taskFormColumn">
            <?php foreach ($columns as $c): ?>
              <option value="<?= (int)$c['id'] ?>"><?= e($c['title']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>

        <label class="field">
          <span>Priority</span>
          <select name="priority" id="taskFormPriority">
            <option value="low">Low</option>
            <option value="medium" selected>Medium</option>
            <option value="high">High</option>
          </select>
        </label>

        <label class="field full">
          <span>Sub-Team / Track</span>
          <select name="sub_team_id" id="taskFormSubTeam" data-default-subteam="<?= e($defaultModalSubTeam) ?>">
            <option value="0">General (Shared across project)</option>
            <?php foreach ($subTeams as $st):
              $stId = (int)$st['id'];
              if (!canUserAccessSubTeam($roleCtx, $stId)) {
                  continue;
              }
              $leadNote = '';
              if (!empty($st['leader_name'])) {
                  $leadNote = ' (Lead: ' . $st['leader_name'] . ')';
              }
            ?>
              <option value="<?= $stId ?>"><?= e($st['name'] . $leadNote) ?></option>
            <?php endforeach; ?>
          </select>
        </label>

        <fieldset class="field full color-field">
          <legend>Note color</legend>
          <div class="color-options">
            <?php foreach (['yellow' => 'Sun', 'pink' => 'Rose', 'green' => 'Mint', 'blue' => 'Sky', 'purple' => 'Lilac', 'orange' => 'Peach'] as $cKey => $cLabel):
              $checkedColorAttr = '';
              if ($cKey === 'yellow') {
                  $checkedColorAttr = 'checked';
              }
            ?>
              <label title="<?= e($cLabel) ?>">
                <input type="radio" name="color" value="<?= e($cKey) ?>" <?= $checkedColorAttr ?>>
                <span class="swatch swatch-<?= e($cKey) ?>">
                  <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m5 12 4 4L19 6"/></svg>
                </span>
              </label>
            <?php endforeach; ?>
          </div>
        </fieldset>

        <label class="field">
          <span>Due date</span>
          <input type="date" name="due_date" id="taskFormDueDate">
        </label>

        <label class="field">
          <span>Estimated time (hours)</span>
          <input type="number" step="0.05" min="0.05" name="estimated_hours" id="taskFormEstimatedHours" placeholder="e.g. 10 (50% lock = 5h)">
        </label>

        <label class="field full">
          <span>Tags</span>
          <input type="text" name="tags" id="taskFormTags" placeholder="Design, Research, WIP">
        </label>

        <label class="field full">
          <span>Description</span>
          <textarea name="description" id="taskFormDesc" rows="3" placeholder="Add a little more context..."></textarea>
        </label>

        <div class="field full">
          <span>Checklist</span>
          <div class="subtask-list" id="subtask-list"></div>
        </div>
      </div>

      <footer class="modal-footer">
        <button type="button" class="button danger" id="taskModalDeleteTrigger" style="display:none;" onclick="BoardView.deleteCurrentTask()">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m6 6 12 12M18 6 6 18"/></svg>
          Delete
        </button>
        <span id="taskModalFooterSpacer"></span>
        <div>
          <button type="button" class="button ghost" onclick="document.getElementById('taskModal').style.display='none'">Cancel</button>
          <button type="submit" class="button primary">
            Save task
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"/></svg>
          </button>
        </div>
      </footer>
    </form>

    <form method="POST" action="board.php?project_id=<?= $projectId ?>" id="taskDeleteForm" style="display:none;">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="delete_task">
      <input type="hidden" name="task_id" id="taskDeleteId">
    </form>
  </div>
</div>

<?php if ($minRemainingSec !== null && $minRemainingSec <= 3600): ?>
<script>
  setTimeout(function () { window.location.reload(); }, <?= max(5, (int)$minRemainingSec + 2) * 1000 ?>);
</script>
<?php endif; ?>

<script src="assets/js/board.js"></script>
<?php include __DIR__ . '/includes/footer.php'; ?>
