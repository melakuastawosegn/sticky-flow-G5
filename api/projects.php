<?php
/**
 * StickyFlow REST API — Projects & Workspace Dashboard (WP-02 / Member 2)
 * Branch: feat/m2-projects
 * SRS Scope: FR-004, FR-005, FR-006, FR-007 (Project Isolation), FR-021
 * Test Cases: TC-004, TC-005, TC-006, TC-007
 */

require_once __DIR__ . '/../config/database.php';

$user = requireAuth();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// TODO (Member 2 / feat/m2-projects): Implement GET (list / ?id=), POST (transactional create
// seeding 4 default board_columns + active PM project_members row), and DELETE (?id= PM-only, non-sample).
// Reference: docs/work-packages/Member_2_Project_Portfolio_And_Dashboard.pdf
jsonResponse([
    'success' => false,
    'error' => "TODO (Member 2): Implement {$method} api/projects.php on branch feat/m2-projects.",
], 501);
