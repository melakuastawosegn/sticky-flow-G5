<?php
/**
 * StickyFlow REST API — Kanban Columns CRUD (WP-03 / Member 3)
 * Branch: feat/m3-kanban
 * SRS Scope: FR-008 (Dynamic Column CRUD & Order), WIP Lock Delete Guard
 */

require_once __DIR__ . '/../config/database.php';

$user = requireAuth();
$pdo = Database::getConnection();
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

/**
 * Read an integer ID from query parameters or request body.
 */
function getIntegerId(array $body, string $key = 'id'): int {
    if (isset($_GET[$key]) && is_numeric($_GET[$key])) {
        return (int)$_GET[$key];
    }
    if (isset($body[$key]) && is_numeric($body[$key])) {
        return (int)$body[$key];
    }
    return 0;
}

if ($method === 'GET') {
    $projectId = getIntegerId([], 'project_id');
    if ($projectId <= 0) {
        jsonResponse(['success' => false, 'error' => 'Valid project_id is required.'], 400);
    }

    $project = checkProjectAccess($pdo, $projectId, $user);
    if (!$project) {
        jsonResponse(['success' => false, 'error' => 'Project not found or access denied.'], 403);
    }

    $stmt = $pdo->prepare("
        SELECT id, project_id, title, sort_order, created_at
        FROM `board_columns`
        WHERE project_id = ?
        ORDER BY sort_order ASC, id ASC
    ");
    $stmt->execute([$projectId]);
    $columns = $stmt->fetchAll();

    jsonResponse([
        'success' => true,
        'columns' => $columns,
    ]);
}

if ($method === 'POST') {
    $body = getRequestBody();
    $projectId = isset($body['project_id']) && is_numeric($body['project_id']) ? (int)$body['project_id'] : 0;
    $title = trim((string)($body['title'] ?? ''));

    if ($projectId <= 0) {
        jsonResponse(['success' => false, 'error' => 'Valid project_id is required.'], 400);
    }
    if ($title === '') {
        jsonResponse(['success' => false, 'error' => 'Column title cannot be empty.'], 400);
    }
    if (mb_strlen($title) > 100) {
        jsonResponse(['success' => false, 'error' => 'Column title must be 100 characters or fewer.'], 400);
    }

    $project = checkProjectAccess($pdo, $projectId, $user);
    if (!$project) {
        jsonResponse(['success' => false, 'error' => 'Project not found or access denied.'], 403);
    }

    // Append new column at the end of the project's column sequence
    $orderStmt = $pdo->prepare("SELECT COALESCE(MAX(sort_order), -1) + 1 AS next_order FROM `board_columns` WHERE project_id = ?");
    $orderStmt->execute([$projectId]);
    $nextOrder = (int)($orderStmt->fetchColumn() ?? 0);

    $insertStmt = $pdo->prepare("
        INSERT INTO `board_columns` (`project_id`, `title`, `sort_order`)
        VALUES (?, ?, ?)
    ");
    $insertStmt->execute([$projectId, $title, $nextOrder]);
    $columnId = (int)$pdo->lastInsertId();

    $actorName = (string)($user['name'] ?? 'Member');
    logActivity($pdo, $projectId, $actorName, 'COLUMN_CREATED', "Added column \"{$title}\"");

    $fetchStmt = $pdo->prepare("
        SELECT id, project_id, title, sort_order, created_at
        FROM `board_columns`
        WHERE id = ?
        LIMIT 1
    ");
    $fetchStmt->execute([$columnId]);
    $createdColumn = $fetchStmt->fetch();

    jsonResponse([
        'success' => true,
        'column' => $createdColumn,
    ], 201);
}

if ($method === 'DELETE') {
    $body = getRequestBody();
    $columnId = getIntegerId($body, 'id');
    if ($columnId <= 0) {
        jsonResponse(['success' => false, 'error' => 'Valid column id is required.'], 400);
    }

    $colStmt = $pdo->prepare("SELECT id, project_id, title FROM `board_columns` WHERE id = ? LIMIT 1");
    $colStmt->execute([$columnId]);
    $column = $colStmt->fetch();

    if (!$column) {
        jsonResponse(['success' => false, 'error' => 'Column not found.'], 404);
    }

    $projectId = (int)$column['project_id'];
    $project = checkProjectAccess($pdo, $projectId, $user);
    if (!$project) {
        jsonResponse(['success' => false, 'error' => 'Project not found or access denied.'], 403);
    }

    // Block deleting a column holding cards locked by another developer
    $lockStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM `task_cards`
        WHERE column_id = ?
          AND locked_by_user_id IS NOT NULL
          AND locked_by_user_id <> ?
    ");
    $lockStmt->execute([$columnId, (int)$user['id']]);
    $foreignLocks = (int)$lockStmt->fetchColumn();

    if ($foreignLocks > 0) {
        jsonResponse([
            'success' => false,
            'error' => 'Cannot delete column while another developer has locked In Progress cards in it.',
        ], 409);
    }

    $deleteStmt = $pdo->prepare("DELETE FROM `board_columns` WHERE id = ?");
    $deleteStmt->execute([$columnId]);

    $actorName = (string)($user['name'] ?? 'Member');
    logActivity($pdo, $projectId, $actorName, 'COLUMN_DELETED', "Deleted column \"{$column['title']}\"");

    jsonResponse([
        'success' => true,
        'deleted_id' => $columnId,
    ]);
}

jsonResponse([
    'success' => false,
    'error' => "Method {$method} not allowed on api/columns.php.",
], 405);
