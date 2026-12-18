<?php
/**
 * StickyFlow Lean & Agile Flow Analytics (WP-05 / Member 5)
 * Branch: feat/m5-analytics | Spec: docs/work-packages/Member_5_Lean_Flow_Analytics_And_Reporting.pdf
 *
 * TODO (Member 5):
 *   1. Enforce requireAuth() AND checkProjectAccess($pdo, $projectId, $user) -> denyAccess(..., 403).
 *   2. Aggregate FR-007 accessible boards for #analyticsBoardSelect and validate ?timeframe={7|14|30}.
 *   3. Query `board_columns`, `task_cards`, `activity_logs` via classifyColumnStage() to compute
 *      KPI metrics, Sprint Burndown, CFD, Card Aging, Team Workload, and Column Distribution.
 *   4. Inject computed data directly into `window.ANALYTICS_DATA = <?= json_encode($analyticsPayload) ?>;`
 *      for zero-API offline Chart.js rendering in assets/js/analytics.js.
 */
require_once __DIR__ . '/config/database.php';

$user = requireAuth();
$pdo = Database::getConnection();
$projectId = (int)($_GET['project_id'] ?? 1);
$timeframe = in_array((int)($_GET['timeframe'] ?? 14), [7, 14, 30], true) ? (int)($_GET['timeframe'] ?? 14) : 14;

$analyticsPayload = null; // TODO (Member 5 / feat/m5-analytics): Populate associative array for Chart.js

$pageTitle = 'StickyFlow • Flow Analytics';
$activePage = 'analytics';
$activeProjectId = $projectId;
include __DIR__ . '/includes/header.php';
?>

<main id="view-analytics" class="analytics-main main-wrap">
  <section class="board-heading">
    <div>
      <div class="eyebrow"><span>Lean &amp; Agile Flow Intelligence</span></div>
      <h2>WP-05 Analytics Starter (Member 5)</h2>
      <p>Compute server-side flow metrics from MySQL and inject <code>window.ANALYTICS_DATA</code> for offline Chart.js on branch <code>feat/m5-analytics</code>.</p>
    </div>

    <div style="display:flex; align-items:center; gap:10px;">
      <select id="analyticsBoardSelect" class="select-dropdown">
        <option value="<?= $projectId ?>">Project #<?= $projectId ?></option>
      </select>
      <button type="button" class="button primary" onclick="AnalyticsView.exportReport()">Export Report</button>
    </div>
  </section>

  <section class="kpi-grid">
    <div class="kpi-card"><div class="kpi-top"><span>Completed Cards</span></div><div class="kpi-val">0</div></div>
    <div class="kpi-card"><div class="kpi-top"><span>Avg Cycle Time</span></div><div class="kpi-val">--</div></div>
    <div class="kpi-card"><div class="kpi-top"><span>Active WIP Saturation</span></div><div class="kpi-val">0</div></div>
    <div class="kpi-card"><div class="kpi-top"><span>Blocked &amp; Escalated</span></div><div class="kpi-val" id="kpiBlockedVal">0</div></div>
  </section>

  <section class="tabs-bar">
    <div class="tabs-group">
      <button type="button" class="tab-btn active" data-tab="burndown" onclick="AnalyticsView.switchTab('burndown')">Sprint Burndown</button>
      <button type="button" class="tab-btn" data-tab="cfd" onclick="AnalyticsView.switchTab('cfd')">Cumulative Flow (CFD)</button>
      <button type="button" class="tab-btn" data-tab="aging" onclick="AnalyticsView.switchTab('aging')">Card Aging</button>
      <button type="button" class="tab-btn" data-tab="workload" onclick="AnalyticsView.switchTab('workload')">Team Workload</button>
    </div>
    <div class="time-group">
      <a href="analytics.php?project_id=<?= $projectId ?>&timeframe=7" class="time-btn <?= $timeframe === 7 ? 'active' : '' ?>" style="text-decoration:none;">7D</a>
      <a href="analytics.php?project_id=<?= $projectId ?>&timeframe=14" class="time-btn <?= $timeframe === 14 ? 'active' : '' ?>" style="text-decoration:none;">14D Sprint</a>
      <a href="analytics.php?project_id=<?= $projectId ?>&timeframe=30" class="time-btn <?= $timeframe === 30 ? 'active' : '' ?>" style="text-decoration:none;">All</a>
    </div>
  </section>

  <section class="panel-card" style="min-height:280px;">
    <div id="tabPane-burndown" class="analytics-tab-pane"><canvas id="burndownChartCanvas"></canvas></div>
    <div id="tabPane-cfd" class="analytics-tab-pane" style="display:none;"><canvas id="cfdChartCanvas"></canvas></div>
    <div id="tabPane-aging" class="analytics-tab-pane" style="display:none;"><canvas id="agingChartCanvas"></canvas></div>
    <div id="tabPane-workload" class="analytics-tab-pane" style="display:none;"><canvas id="workloadChartCanvas"></canvas></div>
  </section>
</main>

<script>
  window.ANALYTICS_DATA = <?= json_encode($analyticsPayload, JSON_UNESCAPED_SLASHES) ?>;
</script>
<script src="assets/js/analytics.js"></script>
<?php include __DIR__ . '/includes/footer.php'; ?>
