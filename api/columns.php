<?php
/**
 * StickyFlow REST API — Kanban Columns CRUD (WP-03 / Member 3)
 * Branch: feat/m3-kanban
 * SRS Scope: FR-008 (Dynamic Column CRUD & Order), WIP Lock Delete Guard
 * Test Cases: TC-008
 */

require_once __DIR__ . '/../config/database.php';

$user = requireAuth();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// TODO (Member 3 / feat/m3-kanban): Implement GET (?project_id=), POST ({ project_id, title }),
// and DELETE (?id= guarding against deleting columns holding other developers' locked In Progress cards).
// Reference: docs/work-packages/Member_3_Kanban_Board_And_Sticky_Note_Engine.pdf
jsonResponse([
    'success' => false,
    'error' => "TODO (Member 3): Implement {$method} api/columns.php on branch feat/m3-kanban.",
], 501);
