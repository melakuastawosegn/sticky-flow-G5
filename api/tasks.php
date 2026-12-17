<?php
/**
 * StickyFlow REST API — Sticky Note Tasks, Subtasks & WIP 50% Lock Engine (WP-03 / Member 3)
 * Branch: feat/m3-kanban
 * SRS Scope: FR-009, FR-010, FR-011 + WIP Owner Lock / 50% Ceiling / On-Card Warning / Force-Return
 * Test Cases: TC-009, TC-010, TC-011
 */

require_once __DIR__ . '/../config/database.php';

$user = requireAuth();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// TODO (Member 3 / feat/m3-kanban): Implement GET, POST, PUT, DELETE + enforceWipLocks()
// using checkProjectAccess(), classifyColumnStage(), and logActivity() from config/database.php.
// Reference: docs/work-packages/Member_3_Kanban_Board_And_Sticky_Note_Engine.pdf
jsonResponse([
    'success' => false,
    'error' => "TODO (Member 3): Implement {$method} api/tasks.php on branch feat/m3-kanban.",
], 501);
