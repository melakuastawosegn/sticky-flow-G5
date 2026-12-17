<?php
/**
 * StickyFlow REST API - Sticky Note Tasks, Subtasks & WIP Lock Engine (WP-03 / Member 3)
 * Branch: feat/m3-kanban
 * Reference: docs/work-packages/Member_3_Kanban_Board_And_Sticky_Note_Engine.pdf
 */

require_once __DIR__ . '/../config/database.php';

$user = requireAuth();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$pdo = Database::getConnection();

function isProjectManager(array $project, array $user): bool {
    return (int)($project['manager_id'] ?? 0) === (int)($user['id'] ?? 0);
}

function getFirstTodoColumnId(PDO $pdo, int $projectId, int $fallbackColumnId): int {
    $stmt = $pdo->prepare('SELECT id, title FROM `board_columns` WHERE project_id = ? ORDER BY sort_order ASC, id ASC');
    $stmt->execute([$projectId]);
    $cols = $stmt->fetchAll();

    foreach ($cols as $col) {
        if (classifyColumnStage((string)$col['title']) === 'todo') {
            return (int)$col['id'];
        }
    }
    if (!empty($cols)) {
        return (int)$cols[0]['id'];
    }
    return $fallbackColumnId;
}

function enforceWipCeiling(PDO $pdo, int $projectId, string $actorName): array {
    $sql = "
        SELECT tc.id, tc.title, tc.column_id, tc.estimated_hours, tc.in_progress_started_at,
               tc.force_terminated_count, bc.title AS column_title
        FROM `task_cards` tc
        INNER JOIN `board_columns` bc ON bc.id = tc.column_id
        WHERE tc.project_id = ?
          AND tc.estimated_hours IS NOT NULL
          AND tc.estimated_hours > 0
          AND tc.in_progress_started_at IS NOT NULL
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$projectId]);
    $candidates = $stmt->fetchAll();

    $returned = [];
    $now = time();

    foreach ($candidates as $row) {
        if (classifyColumnStage((string)$row['column_title']) !== 'in_progress') {
            continue;
        }
        $startedTs = strtotime((string)$row['in_progress_started_at']);
        if ($startedTs === false || $startedTs <= 0) {
            continue;
        }

        $elapsedHours = ($now - $startedTs) / 3600.0;
        $ceilingHours = (float)$row['estimated_hours'];

        if ($elapsedHours >= $ceilingHours) {
            $todoColId = getFirstTodoColumnId($pdo, $projectId, (int)$row['column_id']);
            $newCount = (int)$row['force_terminated_count'] + 1;

            $upd = $pdo->prepare("
                UPDATE `task_cards`
                SET column_id = ?,
                    locked_by_user_id = NULL,
                    locked_by_name = NULL,
                    in_progress_started_at = NULL,
                    force_terminated_count = ?,
                    last_force_returned_at = CURRENT_TIMESTAMP
                WHERE id = ? AND project_id = ?
            ");
            $upd->execute([$todoColId, $newCount, (int)$row['id'], $projectId]);

            logActivity(
                $pdo,
                $projectId,
                $actorName,
                'wip_force_return',
                sprintf('Task "%s" (#%d) reached %.2fh estimate and returned to To Do.', (string)$row['title'], (int)$row['id'], $ceilingHours)
            );

            $returned[] = [
                'id' => (int)$row['id'],
                'title' => (string)$row['title'],
                'column_id' => $todoColId,
                'force_terminated_count' => $newCount,
            ];
        }
    }

    return $returned;
}

function attachSubtasks(PDO $pdo, array $tasks): array {
    if (empty($tasks)) {
        return [];
    }

    $ids = array_map(fn($t) => (int)$t['id'], $tasks);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT id, task_id, text, is_done, sort_order FROM `subtasks` WHERE task_id IN ({$placeholders}) ORDER BY sort_order ASC, id ASC");
    $stmt->execute($ids);
    $rows = $stmt->fetchAll();

    $byTask = [];
    foreach ($rows as $r) {
        $tid = (int)$r['task_id'];
        $byTask[$tid][] = [
            'id' => (int)$r['id'],
            'task_id' => $tid,
            'text' => (string)$r['text'],
            'is_done' => (int)$r['is_done'],
            'sort_order' => (int)$r['sort_order'],
        ];
    }

    foreach ($tasks as &$task) {
        $tid = (int)$task['id'];
        $task['subtasks'] = $byTask[$tid] ?? [];
    }
    unset($task);

    return $tasks;
}

function syncSubtasks(PDO $pdo, int $taskId, array $subtasks): void {
    $del = $pdo->prepare('DELETE FROM `subtasks` WHERE task_id = ?');
    $del->execute([$taskId]);

    $ins = $pdo->prepare('INSERT INTO `subtasks` (task_id, text, is_done, sort_order) VALUES (?, ?, ?, ?)');
    $order = 0;
    foreach ($subtasks as $item) {
        if (is_string($item)) {
            $text = trim($item);
            $done = 0;
        } elseif (is_array($item)) {
            $text = trim((string)($item['text'] ?? ''));
            $done = !empty($item['is_done']) ? 1 : 0;
        } else {
            continue;
        }
        if ($text === '') {
            continue;
        }
        $ins->execute([$taskId, mb_substr($text, 0, 255), $done, $order]);
        $order++;
    }
}

if ($method === 'GET') {
    $projectId = isset($_GET['project_id']) ? (int)$_GET['project_id'] : 0;
    if ($projectId <= 0) {
        jsonResponse(['success' => false, 'error' => 'Valid project_id is required.'], 400);
    }

    $project = checkProjectAccess($pdo, $projectId, $user);
    if (!$project) {
        jsonResponse(['success' => false, 'error' => 'Access denied or project not found.'], 403);
    }

    $forceReturned = enforceWipCeiling($pdo, $projectId, (string)$user['name']);

    $taskIdFilter = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    if ($taskIdFilter > 0) {
        $stmt = $pdo->prepare('SELECT * FROM `task_cards` WHERE project_id = ? AND id = ? LIMIT 1');
        $stmt->execute([$projectId, $taskIdFilter]);
        $single = $stmt->fetch();
        if (!$single) {
            jsonResponse(['success' => false, 'error' => 'Task not found.'], 404);
        }
        $withSubs = attachSubtasks($pdo, [$single]);
        jsonResponse([
            'success' => true,
            'task' => $withSubs[0],
            'force_returned' => $forceReturned,
        ]);
    }

    $stmt = $pdo->prepare('SELECT * FROM `task_cards` WHERE project_id = ? ORDER BY id ASC');
    $stmt->execute([$projectId]);
    $tasks = attachSubtasks($pdo, $stmt->fetchAll());

    jsonResponse([
        'success' => true,
        'tasks' => $tasks,
        'force_returned' => $forceReturned,
    ]);
}

if ($method === 'POST') {
    $body = getRequestBody();
    $projectId = isset($body['project_id']) ? (int)$body['project_id'] : 0;
    $title = trim((string)($body['title'] ?? ''));

    if ($projectId <= 0) {
        jsonResponse(['success' => false, 'error' => 'Valid project_id is required.'], 400);
    }
    if ($title === '') {
        jsonResponse(['success' => false, 'error' => 'Task title is required.'], 400);
    }

    $project = checkProjectAccess($pdo, $projectId, $user);
    if (!$project) {
        jsonResponse(['success' => false, 'error' => 'Access denied or project not found.'], 403);
    }

    $columnId = isset($body['column_id']) ? (int)$body['column_id'] : 0;
    if ($columnId > 0) {
        $colStmt = $pdo->prepare('SELECT id, title FROM `board_columns` WHERE id = ? AND project_id = ? LIMIT 1');
        $colStmt->execute([$columnId, $projectId]);
        $col = $colStmt->fetch();
        if (!$col) {
            jsonResponse(['success' => false, 'error' => 'Target column does not belong to this project.'], 400);
        }
    } else {
        $colStmt = $pdo->prepare('SELECT id, title FROM `board_columns` WHERE project_id = ? ORDER BY sort_order ASC, id ASC LIMIT 1');
        $colStmt->execute([$projectId]);
        $col = $colStmt->fetch();
        if (!$col) {
            jsonResponse(['success' => false, 'error' => 'No board column exists for this project.'], 400);
        }
        $columnId = (int)$col['id'];
    }

    $description = isset($body['description']) ? trim((string)$body['description']) : null;
    if ($description === '') {
        $description = null;
    }

    $priority = strtolower(trim((string)($body['priority'] ?? 'medium')));
    if (!in_array($priority, ['low', 'medium', 'high'], true)) {
        $priority = 'medium';
    }

    $color = strtolower(trim((string)($body['color'] ?? 'yellow')));
    if (!in_array($color, ['yellow', 'pink', 'green', 'blue', 'purple', 'orange'], true)) {
        $color = 'yellow';
    }

    $dueDate = !empty($body['due_date']) ? trim((string)$body['due_date']) : null;
    $tags = trim((string)($body['tags'] ?? ''));

    $estHours = null;
    if (isset($body['estimated_hours']) && $body['estimated_hours'] !== '' && $body['estimated_hours'] !== null) {
        $parsedEst = (float)$body['estimated_hours'];
        if ($parsedEst > 0) {
            $estHours = round($parsedEst, 2);
        }
    }

    $stage = classifyColumnStage((string)$col['title']);
    $lockedByUserId = null;
    $lockedByName = null;
    $startedAt = null;
    if ($stage === 'in_progress') {
        $lockedByUserId = (int)$user['id'];
        $lockedByName = (string)$user['name'];
        $startedAt = date('Y-m-d H:i:s');
    }

    $ins = $pdo->prepare("
        INSERT INTO `task_cards` (
            project_id, column_id, title, description, priority, color,
            due_date, tags, estimated_hours, locked_by_user_id, locked_by_name, in_progress_started_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $ins->execute([
        $projectId,
        $columnId,
        mb_substr($title, 0, 200),
        $description,
        $priority,
        $color,
        $dueDate,
        mb_substr($tags, 0, 255),
        $estHours,
        $lockedByUserId,
        $lockedByName,
        $startedAt,
    ]);

    $newId = (int)$pdo->lastInsertId();
    if (isset($body['subtasks']) && is_array($body['subtasks'])) {
        syncSubtasks($pdo, $newId, $body['subtasks']);
    }

    logActivity(
        $pdo,
        $projectId,
        (string)$user['name'],
        'task_created',
        sprintf('Created task "%s" (#%d) in column "%s".', $title, $newId, (string)$col['title'])
    );

    $fetch = $pdo->prepare('SELECT * FROM `task_cards` WHERE id = ? LIMIT 1');
    $fetch->execute([$newId]);
    $created = attachSubtasks($pdo, [$fetch->fetch()]);

    jsonResponse(['success' => true, 'task' => $created[0]], 201);
}

if ($method === 'PUT') {
    $body = getRequestBody();
    $taskId = isset($body['id']) ? (int)$body['id'] : 0;
    if ($taskId <= 0) {
        jsonResponse(['success' => false, 'error' => 'Valid task id is required.'], 400);
    }

    $stmt = $pdo->prepare('SELECT * FROM `task_cards` WHERE id = ? LIMIT 1');
    $stmt->execute([$taskId]);
    $existing = $stmt->fetch();
    if (!$existing) {
        jsonResponse(['success' => false, 'error' => 'Task not found.'], 404);
    }

    $projectId = (int)$existing['project_id'];
    $project = checkProjectAccess($pdo, $projectId, $user);
    if (!$project) {
        jsonResponse(['success' => false, 'error' => 'Access denied or project not found.'], 403);
    }

    $forceReturned = enforceWipCeiling($pdo, $projectId, (string)$user['name']);

    // Reload task in case force-return moved it back to To Do
    $stmt->execute([$taskId]);
    $current = $stmt->fetch();
    if (!$current) {
        jsonResponse(['success' => false, 'error' => 'Task no longer exists.'], 404);
    }

    $isPm = isProjectManager($project, $user);
    $lockedById = $current['locked_by_user_id'] !== null ? (int)$current['locked_by_user_id'] : null;
    if ($lockedById !== null && $lockedById !== (int)$user['id'] && !$isPm) {
        jsonResponse([
            'success' => false,
            'error' => sprintf('Task is WIP-locked by %s.', (string)($current['locked_by_name'] ?? 'another team member')),
        ], 423);
    }

    $newColumnId = isset($body['column_id']) ? (int)$body['column_id'] : (int)$current['column_id'];
    $colStmt = $pdo->prepare('SELECT id, title FROM `board_columns` WHERE id = ? AND project_id = ? LIMIT 1');
    $colStmt->execute([$newColumnId, $projectId]);
    $targetCol = $colStmt->fetch();
    if (!$targetCol) {
        jsonResponse(['success' => false, 'error' => 'Target column not found in this project.'], 400);
    }

    $oldColStmt = $pdo->prepare('SELECT id, title FROM `board_columns` WHERE id = ? LIMIT 1');
    $oldColStmt->execute([(int)$current['column_id']]);
    $oldCol = $oldColStmt->fetch();

    $oldStage = $oldCol ? classifyColumnStage((string)$oldCol['title']) : 'todo';
    $newStage = classifyColumnStage((string)$targetCol['title']);

    $title = array_key_exists('title', $body) ? trim((string)$body['title']) : (string)$current['title'];
    if ($title === '') {
        jsonResponse(['success' => false, 'error' => 'Task title cannot be empty.'], 400);
    }

    $description = array_key_exists('description', $body)
        ? (trim((string)$body['description']) !== '' ? trim((string)$body['description']) : null)
        : $current['description'];

    $priority = array_key_exists('priority', $body) ? strtolower(trim((string)$body['priority'])) : (string)$current['priority'];
    if (!in_array($priority, ['low', 'medium', 'high'], true)) {
        $priority = (string)$current['priority'];
    }

    $color = array_key_exists('color', $body) ? strtolower(trim((string)$body['color'])) : (string)$current['color'];
    if (!in_array($color, ['yellow', 'pink', 'green', 'blue', 'purple', 'orange'], true)) {
        $color = (string)$current['color'];
    }

    $dueDate = array_key_exists('due_date', $body)
        ? (!empty($body['due_date']) ? trim((string)$body['due_date']) : null)
        : $current['due_date'];

    $tags = array_key_exists('tags', $body) ? trim((string)$body['tags']) : (string)($current['tags'] ?? '');

    $estHours = $current['estimated_hours'];
    if (array_key_exists('estimated_hours', $body)) {
        if ($body['estimated_hours'] === '' || $body['estimated_hours'] === null) {
            $estHours = null;
        } else {
            $val = (float)$body['estimated_hours'];
            if ($val > 0) {
                $estHours = round($val, 2);
            }
        }
    }

    $lockedByUserId = $current['locked_by_user_id'];
    $lockedByName = $current['locked_by_name'];
    $startedAt = $current['in_progress_started_at'];

    if ($newStage === 'in_progress') {
        if ($oldStage !== 'in_progress' || $startedAt === null) {
            $startedAt = date('Y-m-d H:i:s');
        }
        if ($lockedByUserId === null) {
            $lockedByUserId = (int)$user['id'];
            $lockedByName = (string)$user['name'];
        }
    } elseif ($oldStage === 'in_progress' && $newStage !== 'in_progress') {
        $lockedByUserId = null;
        $lockedByName = null;
        $startedAt = null;
    }

    $upd = $pdo->prepare("
        UPDATE `task_cards`
        SET column_id = ?,
            title = ?,
            description = ?,
            priority = ?,
            color = ?,
            due_date = ?,
            tags = ?,
            estimated_hours = ?,
            locked_by_user_id = ?,
            locked_by_name = ?,
            in_progress_started_at = ?
        WHERE id = ?
    ");
    $upd->execute([
        $newColumnId,
        mb_substr($title, 0, 200),
        $description,
        $priority,
        $color,
        $dueDate,
        mb_substr($tags, 0, 255),
        $estHours,
        $lockedByUserId,
        $lockedByName,
        $startedAt,
        $taskId,
    ]);

    if (isset($body['subtasks']) && is_array($body['subtasks'])) {
        syncSubtasks($pdo, $taskId, $body['subtasks']);
    }

    logActivity(
        $pdo,
        $projectId,
        (string)$user['name'],
        'task_updated',
        sprintf('Updated task "%s" (#%d) in column "%s".', $title, $taskId, (string)$targetCol['title'])
    );

    $fetch = $pdo->prepare('SELECT * FROM `task_cards` WHERE id = ? LIMIT 1');
    $fetch->execute([$taskId]);
    $updatedTask = attachSubtasks($pdo, [$fetch->fetch()]);

    jsonResponse([
        'success' => true,
        'task' => $updatedTask[0],
        'force_returned' => $forceReturned,
    ]);
}

if ($method === 'DELETE') {
    $taskId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    if ($taskId <= 0) {
        $body = getRequestBody();
        $taskId = isset($body['id']) ? (int)$body['id'] : 0;
    }
    if ($taskId <= 0) {
        jsonResponse(['success' => false, 'error' => 'Valid task id is required.'], 400);
    }

    $stmt = $pdo->prepare('SELECT * FROM `task_cards` WHERE id = ? LIMIT 1');
    $stmt->execute([$taskId]);
    $existing = $stmt->fetch();
    if (!$existing) {
        jsonResponse(['success' => false, 'error' => 'Task not found.'], 404);
    }

    $projectId = (int)$existing['project_id'];
    $project = checkProjectAccess($pdo, $projectId, $user);
    if (!$project) {
        jsonResponse(['success' => false, 'error' => 'Access denied or project not found.'], 403);
    }

    $isPm = isProjectManager($project, $user);
    $lockedById = $existing['locked_by_user_id'] !== null ? (int)$existing['locked_by_user_id'] : null;
    if ($lockedById !== null && $lockedById !== (int)$user['id'] && !$isPm) {
        jsonResponse([
            'success' => false,
            'error' => sprintf('Task is WIP-locked by %s.', (string)($existing['locked_by_name'] ?? 'another team member')),
        ], 423);
    }

    $del = $pdo->prepare('DELETE FROM `task_cards` WHERE id = ?');
    $del->execute([$taskId]);

    logActivity(
        $pdo,
        $projectId,
        (string)$user['name'],
        'task_deleted',
        sprintf('Deleted task "%s" (#%d).', (string)$existing['title'], $taskId)
    );

    jsonResponse(['success' => true, 'deleted_id' => $taskId]);
}

jsonResponse([
    'success' => false,
    'error' => "Method {$method} not allowed on api/tasks.php.",
], 405);