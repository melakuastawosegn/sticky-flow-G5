<?php
// StickyFlow Lean & Agile Flow Analytics Engine (Scoped by Sub-Team RBAC)

require_once __DIR__ . '/config/database.php';

$pdo = getDbConnection();
$user = requireAuth();
$userId = (int)$user['id'];
$userEmail = $user['email'];

// Fetch accessible projects for #analyticsBoardSelect
$stmtProjs = $pdo->prepare("
    SELECT `id`, `title`, `manager_name`, `is_sample`
    FROM `projects`
    WHERE `manager_id` = ? OR `is_sample` = 1 OR `id` IN (
        SELECT `project_id` FROM `project_members` WHERE LOWER(`email`) = LOWER(?) AND `status` = 'active'
    )
    ORDER BY `is_sample` DESC, `id` ASC
");
$stmtProjs->execute([$userId, $userEmail]);
$accessibleProjects = $stmtProjs->fetchAll();

$projectId = (int)($_GET['project_id'] ?? ($_POST['project_id'] ?? 0));
$timeframe = (int)($_GET['timeframe'] ?? ($_POST['timeframe'] ?? 14));
if (!in_array($timeframe, [7, 14, 30], true)) {
    $timeframe = 14;
}
$initialTab = 'burndown';
if (in_array($_GET['tab'] ?? '', ['burndown', 'cfd', 'aging', 'workload'], true)) {
    $initialTab = $_GET['tab'];
}

if ($projectId <= 0 && !empty($accessibleProjects)) {
    $projectId = (int)$accessibleProjects[0]['id'];
}
if ($projectId <= 0) {
    setFlash('Create a project first to view Flow Analytics.', 'error');
    redirect('dashboard.php');
}

$project = checkProjectAccess($pdo, $projectId, $user);
if (!$project) {
    denyAccess('403 Forbidden • Analytics Access Denied', 'You do not have permission to view analytics for this private board.', 403);
}

$roleCtx = $project['role_ctx'];
$isPm = (bool)$roleCtx['is_pm'];
$subTeams = $roleCtx['sub_teams'];
$subTeamsById = $roleCtx['sub_teams_by_id'];
$subTeamFilter = trim((string)($_GET['sub_team'] ?? ($_POST['sub_team'] ?? 'all')));

if ($subTeamFilter !== 'all' && $subTeamFilter !== 'general') {
    $reqSubId = (int)$subTeamFilter;
    if ($reqSubId <= 0 || !isset($subTeamsById[$reqSubId]) || !canUserAccessSubTeam($roleCtx, $reqSubId)) {
        denyAccess('403 Forbidden • Sub-Team Scope Denied', 'You do not have permission to view analytics for this sub-team.', 403, "analytics.php?project_id={$projectId}", 'Back to Your Analytics');
    }
}

// Handle POST updates for Sprint PM Note and Blocker Timer Reset
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfOrFail("analytics.php?project_id={$projectId}", 'Back to Analytics');
    $action = $_POST['action'] ?? '';
    $postTf = (int)($_POST['timeframe'] ?? $timeframe);
    if (!in_array($postTf, [7, 14, 30], true)) {
        $postTf = 14;
    }

    if ($action === 'save_pm_note') {
        if (!$isPm) {
            denyAccess('403 Forbidden • PM Permission Required', 'Only the Project Manager can edit or post the Sprint PM Note (FR-012 / FR-020).', 403, "analytics.php?project_id={$projectId}", 'Back to Analytics');
        }
        $pmNoteInput = trim((string)($_POST['pm_note'] ?? ''));
        if ($pmNoteInput !== '') {
            $pmNoteVal = $pmNoteInput;
            $pmLogMsg = 'Updated Sprint PM Note';
        } else {
            $pmNoteVal = null;
            $pmLogMsg = 'Cleared Sprint PM Note';
        }
        $pdo->prepare("UPDATE `projects` SET `pm_note` = ? WHERE `id` = ?")
            ->execute([$pmNoteVal, $projectId]);
        logActivity($pdo, $projectId, $user['name'], 'pm_note_updated', $pmLogMsg);
        setFlash('PM Note updated!', 'success');
        redirect("analytics.php?project_id={$projectId}&timeframe={$postTf}&sub_team=" . urlencode($subTeamFilter));
    }

    if ($action === 'resolve_blocker') {
        $taskId = (int)($_POST['task_id'] ?? 0);
        if ($taskId > 0) {
            $stmtCard = $pdo->prepare("SELECT t.*, c.title AS column_title FROM `task_cards` t JOIN `board_columns` c ON c.id = t.column_id WHERE t.id = ? AND t.project_id = ?");
            $stmtCard->execute([$taskId, $projectId]);
            $targetCard = $stmtCard->fetch();

            if ($targetCard) {
                $cardSubId = null;
                if (!empty($targetCard['sub_team_id'])) {
                    $cardSubId = (int)$targetCard['sub_team_id'];
                }
                if (!canUserAccessSubTeam($roleCtx, $cardSubId)) {
                    denyAccess('403 Forbidden • Sub-Team Scope Denied', 'This task belongs to another sub-team outside your access scope.', 403, "analytics.php?project_id={$projectId}&tab=aging", 'Back to Aging Analytics');
                }
                $lockedBy = null;
                if ($targetCard['locked_by_user_id'] !== null) {
                    $lockedBy = (int)$targetCard['locked_by_user_id'];
                }
                $canLeaderOverride = canUserOverrideSubTeamLock($roleCtx, $cardSubId);
                if (!$isPm && !$canLeaderOverride && $lockedBy !== null && $lockedBy !== $userId) {
                    denyAccess('403 Forbidden • Card WIP Locked', 'Only the lock holder, Sub-Team Leader, or Project Manager can resolve/reset this WIP warning card.', 403, "analytics.php?project_id={$projectId}&tab=aging", 'Back to Aging Analytics');
                }
                $pdo->prepare("
                    UPDATE `task_cards`
                    SET `updated_at` = NOW(),
                        `in_progress_started_at` = CASE WHEN `in_progress_started_at` IS NOT NULL THEN NOW() ELSE NULL END
                    WHERE `id` = ? AND `project_id` = ?
                ")->execute([$taskId, $projectId]);
                logActivity($pdo, $projectId, $user['name'], 'blocker_resolved', "Reviewed & refreshed stalled card \"{$targetCard['title']}\"");
                setFlash("Blocker \"{$targetCard['title']}\" refreshed cleanly!", 'success');
            }
        }
        redirect("analytics.php?project_id={$projectId}&timeframe={$postTf}&sub_team=" . urlencode($subTeamFilter) . "&tab=aging");
    }
}

// 1. Query cards and team members scoped to user access and selected sub-team
[$scopeSql, $scopeParams] = buildSubTeamSqlFilter($roleCtx, 't');
$cardSql = "
    SELECT t.*, c.title AS column_title, st.name AS sub_team_name,
           TIMESTAMPDIFF(SECOND, COALESCE(t.updated_at, t.created_at), NOW()) AS idle_seconds,
           TIMESTAMPDIFF(SECOND, t.in_progress_started_at, NOW()) AS wip_elapsed_seconds
    FROM `task_cards` t
    JOIN `board_columns` c ON c.id = t.column_id
    LEFT JOIN `sub_teams` st ON st.id = t.sub_team_id
    WHERE t.project_id = ?{$scopeSql}
";
$cardParams = array_merge([$projectId], $scopeParams);
if ($subTeamFilter === 'general') {
    $cardSql .= " AND t.sub_team_id IS NULL";
} elseif ($subTeamFilter !== 'all') {
    $cardSql .= " AND t.sub_team_id = ?";
    $cardParams[] = (int)$subTeamFilter;
}
$cardSql .= " ORDER BY t.created_at ASC, t.id ASC";
$stmtCards = $pdo->prepare($cardSql);
$stmtCards->execute($cardParams);
$cards = $stmtCards->fetchAll();

[$memScopeSql, $memScopeParams] = buildSubTeamSqlFilter($roleCtx, 'pm');
$memSql = "
    SELECT pm.`id`, pm.`user_id`, pm.`sub_team_id`, pm.`name`, pm.`email`, pm.`role`, pm.`access_role`, pm.`status`, pm.`avatar_color`,
           st.`name` AS sub_team_name
    FROM `project_members` pm
    LEFT JOIN `sub_teams` st ON st.id = pm.sub_team_id
    WHERE pm.project_id = ?{$memScopeSql}
";
$memParams = array_merge([$projectId], $memScopeParams);
if ($subTeamFilter === 'general') {
    $memSql .= " AND pm.sub_team_id IS NULL";
} elseif ($subTeamFilter !== 'all') {
    $memSql .= " AND pm.sub_team_id = ?";
    $memParams[] = (int)$subTeamFilter;
}
$memSql .= " ORDER BY CASE WHEN pm.`status` = 'active' THEN 0 ELSE 1 END, pm.`id` ASC";
$stmtMembers = $pdo->prepare($memSql);
$stmtMembers->execute($memParams);
$members = $stmtMembers->fetchAll();

$stmtLogs = $pdo->prepare("SELECT `user_name`, `action`, `details`, `created_at` FROM `activity_logs` WHERE `project_id` = ? ORDER BY `created_at` ASC, `id` ASC");
$stmtLogs->execute([$projectId]);
$activityLogs = $stmtLogs->fetchAll();

// 2. Calculate stage distribution percentages summing cleanly to 100%
function computeDistPercentages(array $counts, int $total): array {
    $pcts = ['backlog' => 0, 'progress' => 0, 'review' => 0, 'done' => 0];
    if ($total <= 0) {
        return $pcts;
    }
    $remainders = [];
    $floorSum = 0;
    foreach ($counts as $k => $cnt) {
        $exact = ($cnt / $total) * 100.0;
        $fl = (int)floor($exact);
        $pcts[$k] = $fl;
        $floorSum += $fl;
        $remainders[$k] = $exact - $fl;
    }
    arsort($remainders);
    $diff = 100 - $floorSum;
    foreach ($remainders as $k => $_rem) {
        if ($diff <= 0) {
            break;
        }
        if ($counts[$k] > 0) {
            $pcts[$k]++;
            $diff--;
        }
    }
    return $pcts;
}

// 3. Build Burndown and CFD series for 7D, 14D, or 30D windows
function buildAnalyticsTimeframeSeries(
    int $days,
    array $cards,
    array $project,
    int $backlogCount,
    int $inProgressCount,
    int $reviewCount,
    int $doneCount
): array {
    $todayStr = date('Y-m-d');
    $labels = [];
    $cfdDone = [];
    $cfdReview = [];
    $cfdProgress = [];
    $cfdBacklog = [];
    $actualRemaining = [];
    $doneInWindow = 0;

    $totalCurrent = $backlogCount + $inProgressCount + $reviewCount + $doneCount;

    for ($i = 0; $i < $days; $i++) {
        $dayTs = strtotime("-" . ($days - 1 - $i) . " days");
        $dayStr = date('Y-m-d', $dayTs);
        $labels[] = date('M j', $dayTs);

        if ($dayStr === $todayStr) {
            $dDone = $doneCount;
            $dRev = $reviewCount;
            $dProg = $inProgressCount;
            $dTodo = $backlogCount;
        } else {
            $dDone = 0;
            $dRev = 0;
            $dProg = 0;
            $dTodo = 0;
            foreach ($cards as $c) {
                $created = substr((string)($c['created_at'] ?? $todayStr), 0, 10);
                if ($created > $dayStr) {
                    continue;
                }
                $updated = substr((string)($c['updated_at'] ?? $c['created_at'] ?? $todayStr), 0, 10);
                $wipStart = null;
                if (!empty($c['in_progress_started_at'])) {
                    $wipStart = substr((string)$c['in_progress_started_at'], 0, 10);
                }
                $stage = $c['stage'] ?? classifyColumnStage($c['column_title'] ?? '');

                if ($stage === 'done' && $updated <= $dayStr) {
                    $dDone++;
                } elseif ($stage === 'review' && $updated <= $dayStr) {
                    $dRev++;
                } elseif ($wipStart !== null && $wipStart <= $dayStr) {
                    $dProg++;
                } else {
                    $dTodo++;
                }
            }
        }

        $cumTotal = $dDone + $dRev + $dProg + $dTodo;
        $cfdDone[] = $dDone;
        $cfdReview[] = $dDone + $dRev;
        $cfdProgress[] = $dDone + $dRev + $dProg;
        $cfdBacklog[] = $cumTotal;
        $actualRemaining[] = max(0, $cumTotal - $dDone);
    }

    $windowStartStr = date('Y-m-d', strtotime("-" . ($days - 1) . " days"));
    foreach ($cards as $c) {
        $cStage = $c['stage'] ?? classifyColumnStage($c['column_title'] ?? '');
        if ($cStage === 'done') {
            $upd = substr((string)($c['updated_at'] ?? $c['created_at']), 0, 10);
            if ($upd >= $windowStartStr) {
                $doneInWindow++;
            }
        }
    }

    $maxActual = 0;
    if (!empty($actualRemaining)) {
        $maxActual = max($actualRemaining);
    }
    $startScope = max(0, $maxActual, $totalCurrent);
    $ideal = [];
    for ($i = 0; $i < $days; $i++) {
        if ($startScope > 0) {
            $ideal[] = round($startScope * (1.0 - ($i / max(1, $days - 1))), 1);
        } else {
            $ideal[] = 0;
        }
    }

    $projCreatedTs = strtotime($project['created_at'] ?? 'today');
    $spanDays = max(1, min($days, (int)ceil((time() - $projCreatedTs) / 86400.0)));
    $velocityVal = round($doneInWindow / $spanDays, 2);
    $velocityDisplay = '0.0 notes / day';
    if ($doneInWindow > 0) {
        $velocityDisplay = '~' . number_format($velocityVal, 1) . ' notes / day';
    }

    $currentRem = max(0, $totalCurrent - $doneCount);
    if ($totalCurrent === 0) {
        $projectedRelease = 'Add tasks to project release';
        $paceLabel = 'Empty Scope';
    } elseif ($currentRem === 0) {
        $projectedRelease = 'All Scope Complete';
        $paceLabel = '100% Complete';
    } elseif (!empty($project['due_date'])) {
        $projectedRelease = date('M d, Y', strtotime($project['due_date']));
        if ($doneCount > 0) {
            $paceLabel = 'Active Sprint Burn';
        } else {
            $paceLabel = 'Sprint Starting';
        }
    } elseif ($velocityVal > 0) {
        $estDaysLeft = (int)ceil($currentRem / $velocityVal);
        $projectedRelease = date('M d, Y', strtotime("+{$estDaysLeft} days"));
        $paceLabel = 'On Active Pace';
    } else {
        $projectedRelease = 'Pending First Completion';
        $paceLabel = 'Baseline Active';
    }

    return [
        'burndown' => [
            'labels' => $labels,
            'ideal' => $ideal,
            'actual' => $actualRemaining,
            'velocity' => $velocityDisplay,
            'velocity_num' => round($velocityVal, 1),
            'projected_release' => $projectedRelease,
            'pace_label' => $paceLabel,
        ],
        'cfd' => [
            'labels' => $labels,
            'done' => $cfdDone,
            'review' => $cfdReview,
            'progress' => $cfdProgress,
            'backlog' => $cfdBacklog,
        ],
    ];
}

// 4. Bucket live cards by stage, aging, cycle time, and escalation flags
$stageCards = ['todo' => [], 'in_progress' => [], 'review' => [], 'done' => []];
$agingCounts = [0, 0, 0, 0];
$escalatedCards = [];
$cycleDaysList = [];
$shippedThisWeek = 0;
$nowTs = time();

foreach ($cards as $idx => $card) {
    $stage = classifyColumnStage($card['column_title'] ?? '');
    $card['stage'] = $stage;
    $cards[$idx]['stage'] = $stage;
    $stageCards[$stage][] = $card;

    if ($stage === 'in_progress' || $stage === 'review') {
        $idleDays = max(0.0, ((float)($card['idle_seconds'] ?? 0)) / 86400.0);
        $estHours = null;
        if ($card['estimated_hours'] !== null && (float)$card['estimated_hours'] > 0) {
            $estHours = (float)$card['estimated_hours'];
        }
        $wipSec = 0.0;
        if ($card['wip_elapsed_seconds'] !== null) {
            $wipSec = max(0.0, (float)$card['wip_elapsed_seconds']);
        }
        $halfCapSec = null;
        if ($estHours !== null) {
            $halfCapSec = $estHours * 1800.0;
        }
        $isWipWarning = ($stage === 'in_progress' && $halfCapSec !== null && $wipSec >= ($halfCapSec * 0.75));

        if ($idleDays >= 7.0) {
            $agingCounts[3]++;
            $card['escalation_reason'] = 'Idle ' . round($idleDays, 1) . ' days in ' . $card['column_title'];
            $card['escalation_severity'] = 2;
            $escalatedCards[] = $card;
        } elseif ($isWipWarning) {
            $agingCounts[2]++;
            $elapsedHrs = round($wipSec / 3600.0, 1);
            $capHrs = round($estHours * 0.5, 1);
            $card['escalation_reason'] = "At {$elapsedHrs}h / {$capHrs}h 50% WIP lock threshold in {$card['column_title']}";
            $card['escalation_severity'] = 1;
            $escalatedCards[] = $card;
        } elseif ($idleDays >= 5.0) {
            $agingCounts[2]++;
        } elseif ($idleDays >= 3.0) {
            $agingCounts[1]++;
        } else {
            $agingCounts[0]++;
        }
    } elseif ($stage === 'done') {
        $startTs = strtotime($card['in_progress_started_at'] ?: $card['created_at']);
        $endTs = strtotime($card['updated_at'] ?: $card['created_at']);
        $rawDays = 0.0;
        if ($endTs > $startTs) {
            $rawDays = ($endTs - $startTs) / 86400.0;
        }
        if ($rawDays < 0.05 && $card['estimated_hours'] !== null && (float)$card['estimated_hours'] > 0) {
            $cycleDaysList[] = min(5.0, max(0.1, round(((float)$card['estimated_hours']) / 8.0, 1)));
        } else {
            $cycleDaysList[] = max(0.1, round($rawDays, 1));
        }
        if ($endTs >= ($nowTs - 7 * 86400)) {
            $shippedThisWeek++;
        }
    }
}

usort($escalatedCards, function ($a, $b) {
    return ($b['escalation_severity'] ?? 0) <=> ($a['escalation_severity'] ?? 0);
});

$totalCards = count($cards);
$backlogCount = count($stageCards['todo']);
$inProgressCount = count($stageCards['in_progress']);
$reviewCount = count($stageCards['review']);
$doneCount = count($stageCards['done']);
$activeWip = $inProgressCount + $reviewCount;

$targetCards = $totalCards;
$completionPct = 0;
if ($totalCards > 0) {
    $completionPct = (int)round(($doneCount / $totalCards) * 100);
}
$avgCycleTime = 0.0;
if (!empty($cycleDaysList)) {
    $avgCycleTime = round(array_sum($cycleDaysList) / count($cycleDaysList), 1);
}

$activeMemberCount = 0;
foreach ($members as $m) {
    if ($m['status'] === 'active') {
        $activeMemberCount++;
    }
}
$wipLimit = max(4, max(1, $activeMemberCount) * 2);
$blockedAlerts = count($escalatedCards);
$flaggedCard = $escalatedCards[0] ?? null;

$distCounts = [
    'backlog' => $backlogCount,
    'progress' => $inProgressCount,
    'review' => $reviewCount,
    'done' => $doneCount,
];
$distPcts = computeDistPercentages($distCounts, $totalCards);

// 5. Compute developer workload balance & roster throughput
$memberStats = [];
foreach ($members as $m) {
    $key = strtolower(trim($m['name']));
    $memberStats[$key] = [
        'name' => $m['name'],
        'role' => $m['role'] ?: 'Contributor',
        'status' => $m['status'],
        'active' => 0,
        'completed' => 0,
    ];
}

foreach (array_merge($stageCards['in_progress'], $stageCards['review']) as $wipCard) {
    $ownerName = trim((string)($wipCard['locked_by_name'] ?? ''));
    if ($ownerName !== '') {
        $ownerKey = strtolower($ownerName);
        if (!isset($memberStats[$ownerKey])) {
            $memberStats[$ownerKey] = ['name' => $ownerName, 'role' => 'Assignee', 'status' => 'active', 'active' => 0, 'completed' => 0];
        }
        $memberStats[$ownerKey]['active']++;
    }
}

$doneLogCredits = [];
foreach ($activityLogs as $lg) {
    $act = $lg['action'] ?? '';
    $det = strtolower($lg['details'] ?? '');
    if ($act === 'card_moved' && (str_contains($det, 'done') || str_contains($det, 'complete') || str_contains($det, 'shipped'))) {
        $uKey = strtolower(trim($lg['user_name']));
        $doneLogCredits[$uKey] = ($doneLogCredits[$uKey] ?? 0) + 1;
    }
}
$loggedDoneTotal = array_sum($doneLogCredits);
foreach ($doneLogCredits as $uKey => $cnt) {
    if (isset($memberStats[$uKey])) {
        $memberStats[$uKey]['completed'] += $cnt;
    }
}
if ($doneCount > $loggedDoneTotal) {
    $pmKey = strtolower(trim($project['manager_name']));
    $unattributed = $doneCount - $loggedDoneTotal;
    if (isset($memberStats[$pmKey])) {
        $memberStats[$pmKey]['completed'] += $unattributed;
    }
}

$workloadLabels = [];
$workloadActive = [];
$workloadCompleted = [];
$rosterRows = array_values($memberStats);
foreach ($rosterRows as $mr) {
    if (str_contains(strtolower($mr['role']), 'manager')) {
        $roleAbbr = 'PM';
    } else {
        $roleAbbr = explode(' ', trim($mr['role']))[0];
    }
    $workloadLabels[] = "{$mr['name']} ({$roleAbbr})";
    $workloadActive[] = (int)$mr['active'];
    $workloadCompleted[] = (int)$mr['completed'];
}

$timeframesPayload = [
    '7' => buildAnalyticsTimeframeSeries(7, $cards, $project, $backlogCount, $inProgressCount, $reviewCount, $doneCount),
    '14' => buildAnalyticsTimeframeSeries(14, $cards, $project, $backlogCount, $inProgressCount, $reviewCount, $doneCount),
    '30' => buildAnalyticsTimeframeSeries(30, $cards, $project, $backlogCount, $inProgressCount, $reviewCount, $doneCount),
];
$activeSeries = $timeframesPayload[(string)$timeframe];
$throughputPerDay = $activeSeries['burndown']['velocity_num'];

$defaultPmNote = 'Keep work-in-progress balanced across the team and review aged or 50%-cap cards promptly.';
$savedPmNote = trim((string)($project['pm_note'] ?? ''));
$pmNoteDisplay = $defaultPmNote;
if ($savedPmNote !== '') {
    $pmNoteDisplay = $savedPmNote;
}

if (empty($workloadLabels)) {
    $workloadLabels = ['Project Team (Empty)'];
    $workloadActive = [0];
    $workloadCompleted = [0];
}

$analyticsPayload = [
    'project_id' => $projectId,
    'project_title' => $project['title'],
    'manager_name' => $project['manager_name'],
    'timeframe' => $timeframe,
    'initial_tab' => $initialTab,
    'pm_note' => $pmNoteDisplay,
    'kpis' => [
        'completed_cards' => $doneCount,
        'completion_pct' => $completionPct,
        'target_cards' => $targetCards,
        'shipped_this_week' => $shippedThisWeek,
        'avg_cycle_time' => $avgCycleTime,
        'active_wip' => $activeWip,
        'wip_limit' => $wipLimit,
        'blocked_alerts' => $blockedAlerts,
    ],
    'burndown' => $activeSeries['burndown'],
    'cfd' => $activeSeries['cfd'],
    'timeframes' => $timeframesPayload,
    'aging' => [
        'labels' => ['0–2 Days (Fresh)', '3–4 Days (Active)', '5–6 Days (Approaching Limit)', '7+ Days (Escalated Stale)'],
        'data' => $agingCounts,
    ],
    'workload' => [
        'labels' => $workloadLabels,
        'active' => $workloadActive,
        'completed' => $workloadCompleted,
    ],
    'distribution' => [
        'backlog' => ['count' => $backlogCount, 'pct' => $distPcts['backlog']],
        'progress' => ['count' => $inProgressCount, 'pct' => $distPcts['progress']],
        'review' => ['count' => $reviewCount, 'pct' => $distPcts['review']],
        'done' => ['count' => $doneCount, 'pct' => $distPcts['done']],
    ],
];

$k = $analyticsPayload['kpis'];
$dist = $analyticsPayload['distribution'];
$isOverWip = ($k['active_wip'] > $k['wip_limit']);

$pageTitle = 'StickyFlow — Analytics (' . $project['title'] . ')';
$activePage = 'analytics';
$activeProjectId = $projectId;
include __DIR__ . '/includes/header.php';
?>

<main id="view-analytics" class="analytics-page-wrap">
  <div id="analyticsContent">
    <section class="board-heading" style="padding-top:10px;">
      <div>
        <div class="eyebrow">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
          Lean &amp; Agile Flow Analytics
          <span class="role-tier-pill tier-<?= e($roleCtx['tier']) ?>" style="margin-left:6px;"><?= e($roleCtx['badge']) ?></span>
        </div>
        <h2><?= e($project['title']) ?> &bull; Sprint Insights</h2>
        <?php
          $scopedHint = '';
          if (!$isPm) {
              $scopedHint = ' (Scoped to your authorized sub-team + General)';
          }
        ?>
        <p>Live MySQL throughput, cumulative flow, card aging and WIP balance<?= $scopedHint ?></p>
      </div>

      <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
        <select class="select-dropdown" id="analyticsBoardSelect" data-timeframe="<?= $timeframe ?>" onchange="AnalyticsView.changeFilters()">
          <?php foreach ($accessibleProjects as $ap):
            $boardSelAttr = '';
            if ((int)$ap['id'] === $projectId) {
                $boardSelAttr = 'selected';
            }
          ?>
            <option value="<?= (int)$ap['id'] ?>" <?= $boardSelAttr ?>><?= e($ap['title']) ?></option>
          <?php endforeach; ?>
        </select>

        <?php if (!empty($subTeams)): ?>
          <?php
            $allStLabel = 'My Authorized Tracks';
            if ($isPm) {
                $allStLabel = 'All Sub-Teams';
            }
            $allStSel = '';
            $genStSel = '';
            if ($subTeamFilter === 'all') {
                $allStSel = 'selected';
            } elseif ($subTeamFilter === 'general') {
                $genStSel = 'selected';
            }
          ?>
          <select class="select-dropdown" id="analyticsSubTeamSelect" onchange="AnalyticsView.changeFilters()">
            <option value="all" <?= $allStSel ?>><?= $allStLabel ?></option>
            <option value="general" <?= $genStSel ?>>General (Shared)</option>
            <?php foreach ($subTeams as $st):
              $stId = (int)$st['id'];
              if (!canUserAccessSubTeam($roleCtx, $stId)) {
                  continue;
              }
              $stOptSel = '';
              if ((string)$subTeamFilter === (string)$stId) {
                  $stOptSel = 'selected';
              }
            ?>
              <option value="<?= $stId ?>" <?= $stOptSel ?>><?= e($st['name']) ?></option>
            <?php endforeach; ?>
          </select>
        <?php endif; ?>

        <button type="button" class="button primary" onclick="AnalyticsView.exportReport()">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 16v1a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3v-1m-4-4-4 4m0 0-4-4m4 4V4"/></svg>
          Export Report
        </button>
      </div>
    </section>

    <?php
      $cycleBadgeText = 'Awaiting first completion';
      if ($k['completed_cards'] > 0) {
          $cycleBadgeText = 'Measured from live cards';
      }
      if ($isOverWip) {
          $wipColor = '#d9534f';
          $wipStatusText = 'Over WIP Limit';
      } else {
          $wipColor = '#eeaf48';
          $wipStatusText = '&check; Optimal WIP';
      }
      if ($k['blocked_alerts'] > 0) {
          $blockedDotColor = '#d9534f';
          $blockedBadgeColor = '#d9534f';
          $blockedBadgeText = 'Attention Required';
      } else {
          $blockedDotColor = '#5ca980';
          $blockedBadgeColor = '#235c47';
          $blockedBadgeText = '&check; All Dependencies Clear';
      }
      $alertsWord = 'alerts';
      if ((int)$k['blocked_alerts'] === 1) {
          $alertsWord = 'alert';
      }
      $blockedSubText = 'Zero stalled or warning cards in sprint';
      if ($flaggedCard) {
          $blockedSubText = $flaggedCard['title'];
      }
      $tabClasses = ['burndown' => 'tab-btn', 'cfd' => 'tab-btn', 'aging' => 'tab-btn', 'workload' => 'tab-btn'];
      if (isset($tabClasses[$initialTab])) {
          $tabClasses[$initialTab] = 'tab-btn active';
      }
      $tfClasses = [7 => 'time-btn', 14 => 'time-btn', 30 => 'time-btn'];
      if (isset($tfClasses[$timeframe])) {
          $tfClasses[$timeframe] = 'time-btn active';
      }
      $paneStyles = ['burndown' => 'style="display:none;"', 'cfd' => 'style="display:none;"', 'aging' => 'style="display:none;"', 'workload' => 'style="display:none;"'];
      if (isset($paneStyles[$initialTab])) {
          $paneStyles[$initialTab] = '';
      }
    ?>
    <!-- Executive KPI Ribbon -->
    <section class="kpi-grid">
      <div class="kpi-card">
        <div class="kpi-top"><span>Completed Cards</span><span class="kpi-dot" style="background:#5ca980;"></span></div>
        <div class="kpi-val" id="kpiCompletedVal"><?= (int)$k['completed_cards'] ?></div>
        <div class="kpi-badge"><span>+<?= (int)$k['shipped_this_week'] ?> shipped this week</span></div>
        <div class="kpi-sub">Target: <?= (int)$k['target_cards'] ?> cards (<?= (int)$k['completion_pct'] ?>% reached)</div>
      </div>

      <div class="kpi-card">
        <div class="kpi-top"><span>Avg Cycle Time</span><span class="kpi-dot" style="background:#5795d6;"></span></div>
        <div class="kpi-val" id="kpiCycleTimeVal"><?= number_format((float)$k['avg_cycle_time'], 1) ?> <small class="text-muted" style="font-size:16px; font-weight:600;">days</small></div>
        <div class="kpi-badge"><span><?= $cycleBadgeText ?></span></div>
        <div class="kpi-sub">From &lsquo;In Progress&rsquo; to &lsquo;Done&rsquo;</div>
      </div>

      <div class="kpi-card">
        <div class="kpi-top"><span>Active WIP Saturation</span><span class="kpi-dot" style="background:<?= $wipColor ?>;"></span></div>
        <div class="kpi-val" id="kpiWipVal"><?= (int)$k['active_wip'] ?> <small class="text-muted" style="font-size:16px; font-weight:600;">notes</small></div>
        <div class="kpi-badge" style="color:<?= $wipColor ?>;"><span><?= $wipStatusText ?> (Limit: <?= (int)$k['wip_limit'] ?>)</span></div>
        <div class="kpi-sub">Prevents multitasking bottlenecks</div>
      </div>

      <div class="kpi-card sticky-kpi">
        <div class="kpi-top"><span>Blocked &amp; Escalated</span><span class="kpi-dot" id="kpiBlockedDot" style="background:<?= $blockedDotColor ?>;"></span></div>
        <div class="kpi-val" id="kpiBlockedVal"><?= (int)$k['blocked_alerts'] ?> <small style="font-size:16px; font-weight:700;"><?= $alertsWord ?></small></div>
        <div class="kpi-badge" id="kpiBlockedBadge" style="color:<?= $blockedBadgeColor ?>;"><span><?= $blockedBadgeText ?></span></div>
        <div class="kpi-sub" id="kpiBlockedSub"><?= e($blockedSubText) ?></div>
      </div>
    </section>

    <!-- Tabs & Timeframe Switcher -->
    <section class="tabs-bar">
      <div class="tabs-group">
        <button type="button" class="<?= $tabClasses['burndown'] ?>" data-tab="burndown" onclick="AnalyticsView.switchTab('burndown')">📈 Sprint Burndown &amp; Velocity</button>
        <button type="button" class="<?= $tabClasses['cfd'] ?>" data-tab="cfd" onclick="AnalyticsView.switchTab('cfd')">🌊 Cumulative Flow (CFD)</button>
        <button type="button" class="<?= $tabClasses['aging'] ?>" data-tab="aging" onclick="AnalyticsView.switchTab('aging')">⏱️ Card Aging &amp; Anti-Starvation</button>
        <button type="button" class="<?= $tabClasses['workload'] ?>" data-tab="workload" onclick="AnalyticsView.switchTab('workload')">👥 Team Workload &amp; Allocation</button>
      </div>

      <div class="time-group">
        <span class="text-muted" style="font-size:11px; font-weight:700; margin-right:4px;">Timeframe:</span>
        <button type="button" class="<?= $tfClasses[7] ?>" data-timeframe="7" onclick="AnalyticsView.switchTimeframe(7)">7D</button>
        <button type="button" class="<?= $tfClasses[14] ?>" data-timeframe="14" onclick="AnalyticsView.switchTimeframe(14)">14D Sprint</button>
        <button type="button" class="<?= $tfClasses[30] ?>" data-timeframe="30" onclick="AnalyticsView.switchTimeframe(30)">All</button>
      </div>
    </section>

    <div id="analyticsTabContainer">
      <!-- Tab 1: Burndown -->
      <div class="analytics-tab-pane" id="tabPane-burndown" <?= $paneStyles['burndown'] ?>>
        <div class="analytics-content-grid">
          <div class="panel-card">
            <div class="panel-header">
              <div>
                <h3><span>Sprint Burndown Progress</span> <span id="burndownPaceBadge" class="role-tier-pill tier-pm"><?= e($analyticsPayload['burndown']['pace_label']) ?></span></h3>
                <p id="burndownSubtitle">Ideal task burn line vs actual remaining sticky notes across <?= $timeframe ?> sprint days</p>
              </div>
              <div class="text-muted" style="font-size:12px; font-weight:700; display:flex; gap:14px;">
                <span>&mdash; - Ideal Pace</span>
                <span class="text-primary">&bull; Actual Remaining</span>
              </div>
            </div>
            <div class="chart-container"><canvas id="burndownChartCanvas"></canvas></div>
            <div class="border-top-line text-muted" style="margin-top:14px; padding-top:10px; display:flex; justify-content:space-between; font-size:12px;">
              <span>Projected Release: <b id="burndownProjectedRelease"><?= e($analyticsPayload['burndown']['projected_release']) ?></b></span>
              <span>Velocity: <b id="burndownVelocity"><?= e($analyticsPayload['burndown']['velocity']) ?></b></span>
            </div>
          </div>

          <div class="side-stack">
            <div class="widget-card">
              <div class="widget-header"><span>Column Distribution</span><span class="text-muted" style="font-size:11px;"><?= (int)$totalCards ?> Total Notes</span></div>
              <div class="dist-row">
                <div class="dist-label"><span style="color:#eeaf48;">&bull; Backlog</span><span><?= (int)$dist['backlog']['count'] ?> cards (<?= (int)$dist['backlog']['pct'] ?>%)</span></div>
                <div class="dist-bar-track"><div class="dist-bar-fill" style="width:<?= (int)$dist['backlog']['pct'] ?>%; background:#eeaf48;"></div></div>
              </div>
              <div class="dist-row">
                <div class="dist-label"><span style="color:#5795d6;">&bull; In Progress (WIP)</span><span><?= (int)$dist['progress']['count'] ?> cards (<?= (int)$dist['progress']['pct'] ?>%)</span></div>
                <div class="dist-bar-track"><div class="dist-bar-fill" style="width:<?= (int)$dist['progress']['pct'] ?>%; background:#5795d6;"></div></div>
              </div>
              <div class="dist-row">
                <div class="dist-label"><span style="color:#a575ca;">&bull; Code Review</span><span><?= (int)$dist['review']['count'] ?> cards (<?= (int)$dist['review']['pct'] ?>%)</span></div>
                <div class="dist-bar-track"><div class="dist-bar-fill" style="width:<?= (int)$dist['review']['pct'] ?>%; background:#a575ca;"></div></div>
              </div>
              <div class="dist-row">
                <div class="dist-label"><span style="color:#5ca980;">&bull; Done &amp; Shipped</span><span><?= (int)$dist['done']['count'] ?> cards (<?= (int)$dist['done']['pct'] ?>%)</span></div>
                <div class="dist-bar-track"><div class="dist-bar-fill" style="width:<?= (int)$dist['done']['pct'] ?>%; background:#5ca980;"></div></div>
              </div>
            </div>

            <div class="note-box note-yellow" id="pmNoteBanner">
              <div class="pm-note-header">
                <div class="note-kicker" style="font-size:11px; font-weight:800; text-transform:uppercase; letter-spacing:0.06em;">✍️ PM Note &bull; <?= e($project['manager_name']) ?></div>
                <?php if ($isPm): ?>
                  <button type="button" class="pm-note-edit-btn" id="pmNoteEditToggleBtn" onclick="AnalyticsView.togglePmNoteEdit()">Edit Note</button>
                <?php endif; ?>
              </div>
              <div id="pmNoteDisplay">
                <p id="pmNoteText">&ldquo;<?= e($pmNoteDisplay) ?>&rdquo;</p>
                <div style="text-align:right; font-size:10px; font-weight:700;"><?= e($project['title']) ?> Release Lead</div>
              </div>
              <?php if ($isPm): ?>
                <form method="POST" action="analytics.php?project_id=<?= $projectId ?>" id="pmNoteEditForm" style="display:none;">
                  <?= csrfField() ?>
                  <input type="hidden" name="action" value="save_pm_note">
                  <input type="hidden" name="project_id" value="<?= $projectId ?>">
                  <input type="hidden" name="timeframe" value="<?= $timeframe ?>">
                  <input type="hidden" name="sub_team" value="<?= e($subTeamFilter) ?>">
                  <textarea name="pm_note" id="pmNoteInput" class="pm-note-textarea" rows="3" placeholder="Share sprint priorities or release notes..."><?= e($pmNoteDisplay) ?></textarea>
                  <div style="display:flex;justify-content:flex-end;gap:6px;">
                    <button type="button" class="button ghost" style="min-height:28px;font-size:11px;padding:0 10px;" onclick="AnalyticsView.togglePmNoteEdit()">Cancel</button>
                    <button type="submit" class="button primary" id="pmNoteSaveBtn" style="min-height:28px;font-size:11px;padding:0 12px;">Save PM Note</button>
                  </div>
                </form>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </div>

      <!-- Tab 2: CFD -->
      <?php
        $cfdStatusLabel = 'Stable Pipeline Flow';
        if ($isOverWip) {
            $cfdStatusLabel = 'WIP Bottleneck Alert';
        }
      ?>
      <div class="analytics-tab-pane" id="tabPane-cfd" <?= $paneStyles['cfd'] ?>>
        <div class="panel-card">
          <div class="panel-header">
            <div>
              <h3><span>Cumulative Flow Diagram (CFD)</span> <span class="role-tier-pill tier-pm"><?= $cfdStatusLabel ?></span></h3>
              <p id="cfdSubtitle">Work accumulation across columns derived from live database timestamps</p>
            </div>
          </div>
          <div class="chart-container" style="height:330px;"><canvas id="cfdChartCanvas"></canvas></div>
          <div class="border-top-line" style="margin-top:18px; padding-top:14px; display:grid; grid-template-columns:repeat(3, 1fr); gap:14px; font-size:12px;">
            <div class="surface-soft-box" style="padding:12px; border-radius:12px;"><strong>Uniform Band Width</strong><span class="text-muted" style="display:block;">Current Active WIP is <?= (int)$activeWip ?> cards against limit <?= (int)$wipLimit ?>.</span></div>
            <div class="surface-soft-box" style="padding:12px; border-radius:12px;"><strong>Departure Velocity</strong><span class="text-muted" style="display:block;">Cards clear Done at <?= number_format((float)$throughputPerDay, 1) ?> tasks/day.</span></div>
            <div class="surface-soft-box" style="padding:12px; border-radius:12px;"><strong>Little's Law Validation</strong><span class="text-muted" style="display:block;">Avg Cycle (<?= number_format((float)$avgCycleTime, 1) ?>d) &bull; Active WIP (<?= (int)$activeWip ?>) / Rate (<?= number_format((float)$throughputPerDay, 1) ?>/day).</span></div>
          </div>
        </div>
      </div>

      <!-- Tab 3: Card Aging -->
      <?php
        if ($blockedAlerts > 0) {
            $agingPillClass = 'role-tier-pill tier-leader';
            $agingPillText = "{$blockedAlerts} Note(s) Needing Attention";
        } else {
            $agingPillClass = 'role-tier-pill tier-pm';
            $agingPillText = 'All WIP Tasks Fresh';
        }
        if ($flaggedCard) {
            $antiStarveColor = '#d9534f';
            $antiStarveLabel = '⚠️ Anti-Starvation Trigger';
        } else {
            $antiStarveColor = '#235c47';
            $antiStarveLabel = '✓ Anti-Starvation Clear';
        }
      ?>
      <div class="analytics-tab-pane" id="tabPane-aging" <?= $paneStyles['aging'] ?>>
        <div class="analytics-content-grid">
          <div class="panel-card">
            <div class="panel-header">
              <div>
                <h3><span>WIP Card Aging Distribution</span> <span id="agingStatusBadge" class="<?= $agingPillClass ?>"><?= $agingPillText ?></span></h3>
                <p>Days active sticky notes have remained in progress or review without updates</p>
              </div>
              <div class="text-muted" style="font-size:12px; font-weight:700;">Escalation Threshold: <b>7 Days Idle / 50% Lock</b></div>
            </div>
            <div class="chart-container"><canvas id="agingChartCanvas"></canvas></div>
          </div>

          <div class="side-stack">
            <div class="widget-card">
              <div class="widget-header"><span style="color:<?= $antiStarveColor ?>;"><?= $antiStarveLabel ?></span></div>
              <?php if ($flaggedCard): ?>
                <div class="note-box note-yellow" style="padding:14px;">
                  <div style="display:flex; justify-content:space-between; font-size:10px; font-weight:800; text-transform:uppercase;">
                    <span id="blockerCardPill" style="background:#d9534f; color:#fff; padding:2px 6px; border-radius:6px;"><?= e($flaggedCard['priority']) ?> Priority</span>
                    <span>#TASK-<?= (int)$flaggedCard['id'] ?></span>
                  </div>
                  <h4 style="font-size:14px; font-weight:800; margin:8px 0 4px;"><?= e($flaggedCard['title']) ?></h4>
                  <p id="blockerCardDesc" style="font-size:11px; margin:0 0 8px; font-style:normal; line-height:1.4;"><?= e($flaggedCard['escalation_reason']) ?>.</p>
                  <div style="font-size:11px; font-weight:700; border-top:1px dashed rgba(60,60,50,0.2); padding-top:6px; display:flex; justify-content:space-between;">
                    <span>Owner: <?= e($flaggedCard['locked_by_name'] ?: $project['manager_name']) ?></span>
                    <span id="blockerCardFoot" style="color:#d9534f;">Active Warning</span>
                  </div>
                </div>
                <form method="POST" action="analytics.php?project_id=<?= $projectId ?>">
                  <?= csrfField() ?>
                  <input type="hidden" name="action" value="resolve_blocker">
                  <input type="hidden" name="task_id" value="<?= (int)$flaggedCard['id'] ?>">
                  <input type="hidden" name="timeframe" value="<?= $timeframe ?>">
                  <input type="hidden" name="sub_team" value="<?= e($subTeamFilter) ?>">
                  <button type="submit" id="resolveBlockerBtn" class="button primary" style="width:100%; margin-top:14px; font-size:12px;">
                    &check; Mark Reviewed &amp; Refresh Timer
                  </button>
                </form>
              <?php else: ?>
                <div class="note-box note-yellow" style="padding:14px;">
                  <div style="display:flex; justify-content:space-between; font-size:10px; font-weight:800; text-transform:uppercase;">
                    <span id="blockerCardPill" style="background:#5ca980; color:#fff; padding:2px 6px; border-radius:6px;">Healthy Flow</span>
                    <span>0 Alerts</span>
                  </div>
                  <h4 style="font-size:14px; font-weight:800; margin:8px 0 4px;">No Stalled Cards</h4>
                  <p id="blockerCardDesc" style="font-size:11px; margin:0; font-style:normal; line-height:1.4;">Zero cards have exceeded 7 days idle or approached the 50% WIP timeout threshold.</p>
                </div>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </div>

      <!-- Tab 4: Workload -->
      <?php
        $memberWord = 'Members';
        if (count($rosterRows) === 1) {
            $memberWord = 'Member';
        }
      ?>
      <div class="analytics-tab-pane" id="tabPane-workload" <?= $paneStyles['workload'] ?>>
        <div class="analytics-content-grid">
          <div class="panel-card">
            <div class="panel-header">
              <div>
                <h3><span>Developer Workload Balance</span></h3>
                <p>Live active WIP notes locked vs completed throughput per project member</p>
              </div>
            </div>
            <div class="chart-container"><canvas id="workloadChartCanvas"></canvas></div>
          </div>

          <div class="side-stack">
            <div class="widget-card">
              <div class="widget-header"><span>Roster Throughput</span><span class="text-muted" style="font-size:11px;"><?= count($rosterRows) ?> <?= $memberWord ?></span></div>
              <?php if (!empty($rosterRows)): ?>
                <?php foreach ($rosterRows as $idx => $mr):
                  $rowMarginStyle = '';
                  if ($idx === count($rosterRows) - 1) {
                      $rowMarginStyle = 'style="margin-bottom:0;"';
                  }
                  $pendingTag = '';
                  if ($mr['status'] === 'pending') {
                      $pendingTag = ' (Pending Invite)';
                  }
                ?>
                  <div class="roster-row" <?= $rowMarginStyle ?>>
                    <div>
                      <strong><?= e($mr['name']) ?></strong>
                      <div class="text-muted" style="font-size:10px;"><?= e($mr['role']) ?><?= $pendingTag ?></div>
                    </div>
                    <div style="text-align:right;">
                      <span class="text-primary" style="font-weight:800;"><?= (int)$mr['active'] ?> Active</span>
                      <div class="text-muted" style="font-size:10px;"><?= (int)$mr['completed'] ?> Shipped</div>
                    </div>
                  </div>
                <?php endforeach; ?>
              <?php else: ?>
                <div class="text-muted" style="font-size:12px; padding:10px 0;">No team members recorded for this board yet.</div>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </div>
    </div>

    <footer class="footer-bar">
      <div><strong>StickyFlow Lean Flow Engine Active</strong> <span>Little's Law, Cumulative Flow Diagram and WIP Saturation dynamically calculated from MySQL.</span></div>
      <div class="text-primary" style="font-weight:700;">&check; Flow Architecture Fully Synchronized</div>
    </footer>
  </div>
</main>

<script>
  window.ANALYTICS_DATA = <?= json_encode($analyticsPayload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>
<script src="assets/js/analytics.js"></script>
<?php include __DIR__ . '/includes/footer.php'; ?>
