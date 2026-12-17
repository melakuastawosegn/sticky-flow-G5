<?php
/**
 * StickyFlow REST API — Lean & Agile Flow Analytics Engine (WP-05 / Member 5)
 * Branch: feat/m5-analytics
 * SRS Scope: FR-017 (KPIs), FR-018 (Tabs & Timeframes), FR-019 (Burndown & Velocity), FR-020 (CFD / Distribution)
 * Test Cases: TC-017, TC-018, TC-019, TC-020
 */

require_once __DIR__ . '/../config/database.php';

$user = requireAuth();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// TODO (Member 5 / feat/m5-analytics): Implement GET ?project_id=&timeframe={7|14|30} returning exact
// JSON schema keys (project_title, kpis, burndown, cfd, aging, workload, distribution).
// Reference: docs/work-packages/Member_5_Lean_Flow_Analytics_And_Reporting.pdf
jsonResponse([
    'success' => false,
    'error' => "TODO (Member 5): Implement {$method} api/analytics.php on branch feat/m5-analytics.",
], 501);
