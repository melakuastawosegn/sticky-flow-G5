<?php
// StickyFlow Database Connection & Shared Procedural Helpers

if (session_status() === PHP_SESSION_NONE) {
    $isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// Connect to MySQL once per request using PDO prepared statements
function getDbConnection(): PDO {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $localConfig = [];
    if (file_exists(__DIR__ . '/config.local.php')) {
        $loaded = include __DIR__ . '/config.local.php';
        if (is_array($loaded)) {
            $localConfig = $loaded;
        }
    }

    $host = getenv('DB_HOST') ?: ($localConfig['DB_HOST'] ?? 'localhost');
    $port = getenv('DB_PORT') ?: ($localConfig['DB_PORT'] ?? '3306');
    $dbname = getenv('DB_NAME') ?: ($localConfig['DB_NAME'] ?? 'stickyflow');
    $user = getenv('DB_USER') ?: ($localConfig['DB_USER'] ?? 'root');
    $passEnv = getenv('DB_PASS');
    if ($passEnv !== false) {
        $pass = $passEnv;
    } else {
        $pass = $localConfig['DB_PASS'] ?? '';
    }

    $dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4";
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    try {
        $pdo = new PDO($dsn, $user, $pass, $options);
        return $pdo;
    } catch (PDOException $ex) {
        http_response_code(500);
        $safeMsg = htmlspecialchars($ex->getMessage(), ENT_QUOTES, 'UTF-8');
        echo "<!DOCTYPE html><html lang='en'><body style='font-family:Segoe UI,sans-serif;padding:40px;background:#f5f5f0;color:#1c1e1c;'>"
            . "<div style='max-width:560px;margin:0 auto;background:#fff;padding:28px;border-radius:16px;border:1px solid #dedfd8;'>"
            . "<h2 style='margin-top:0;color:#235c47;'>StickyFlow Database Setup Required</h2>"
            . "<p style='color:#777b75;font-size:14px;'>Could not connect to MySQL database <code>stickyflow</code>: {$safeMsg}</p>"
            . "<p><a href='database/setup.php' style='display:inline-block;padding:10px 18px;background:#235c47;color:#fff;border-radius:10px;text-decoration:none;font-weight:700;'>Open 1-Click Database Setup &rarr;</a></p>"
            . "</div></body></html>";
        exit;
    }
}

// Escape output safely for HTML
function e(mixed $value): string {
    if ($value === null) {
        return '';
    }
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function redirect(string $url): void {
    header("Location: {$url}");
    exit;
}

function setFlash(string $message, string $type = 'success'): void {
    $_SESSION['stickyflow_flash'] = [
        'message' => $message,
        'type' => $type,
    ];
}

function getFlash(): ?array {
    if (empty($_SESSION['stickyflow_flash'])) {
        return null;
    }
    $flash = $_SESSION['stickyflow_flash'];
    unset($_SESSION['stickyflow_flash']);
    return $flash;
}

function getAuthUser(): ?array {
    return $_SESSION['stickyflow_user'] ?? null;
}

function requireAuth(): array {
    $user = getAuthUser();
    if (!$user) {
        setFlash('Please sign in to access your StickyFlow workspace.', 'error');
        $target = $_SERVER['REQUEST_URI'] ?? '';
        $suffix = '';
        if ($target !== '') {
            $suffix = '?redirect=' . urlencode(basename($target));
        }
        redirect('login.php' . $suffix);
    }
    return $user;
}

function appUrl(string $relativePath): string {
    $protocol = 'http';
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        $protocol = 'https';
    }
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return "{$protocol}://{$host}{$dir}/" . ltrim($relativePath, '/');
}

function csrfToken(): string {
    if (empty($_SESSION['stickyflow_csrf']) || !is_string($_SESSION['stickyflow_csrf'])) {
        $_SESSION['stickyflow_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['stickyflow_csrf'];
}

function csrfField(): string {
    return '<input type="hidden" name="csrf_token" value="' . e(csrfToken()) . '">';
}

function verifyCsrfOrFail(string $backHref = 'dashboard.php', string $backLabel = 'Return safely'): void {
    $submitted = (string)($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    $expected = csrfToken();
    if ($submitted === '' || !hash_equals($expected, $submitted)) {
        denyAccess(
            '403 Forbidden • Invalid Security Token',
            'Your session security token is missing or expired. Please reload the page and try again.',
            403,
            $backHref,
            $backLabel
        );
    }
}

function denyAccess(string $title, string $message, int $statusCode = 403, string $backHref = 'dashboard.php', string $backLabel = 'Back to Projects'): void {
    http_response_code($statusCode);
    setFlash($message, 'error');
    include __DIR__ . '/../includes/header.php';
    echo '<main class="main-wrap" style="padding-top:40px;"><div class="panel-card" style="max-width:560px;margin:0 auto;text-align:center;padding:36px;">';
    echo '<h2 style="margin-top:0;color:#d9534f;">' . e($title) . '</h2>';
    echo '<p class="text-muted" style="line-height:1.6;">' . e($message) . '</p>';
    echo '<div style="margin-top:20px;"><a href="' . e($backHref) . '" class="button primary">&larr; ' . e($backLabel) . '</a></div>';
    echo '</div></main>';
    include __DIR__ . '/../includes/footer.php';
    exit;
}

// Map column titles to standard workflow stages
function classifyColumnStage(string $title): string {
    $lower = strtolower(trim($title));
    if (str_contains($lower, 'done') || str_contains($lower, 'complete') || str_contains($lower, 'shipped')) {
        return 'done';
    }
    if (str_contains($lower, 'review') || str_contains($lower, 'test')) {
        return 'review';
    }
    if (str_contains($lower, 'progress') || str_contains($lower, 'doing') || str_contains($lower, 'wip')) {
        return 'in_progress';
    }
    return 'todo';
}

// Map sub-team hex color to a clean CSS helper class
function getTrackColorClass(?string $hex): string {
    $clean = strtolower(trim((string)$hex));
    $map = [
        '#5795d6' => 'track-blue',
        '#5ca980' => 'track-green',
        '#a575ca' => 'track-purple',
        '#eeaf48' => 'track-amber',
        '#d9534f' => 'track-red',
        '#235c47' => 'track-forest',
    ];
    return $map[$clean] ?? 'track-forest';
}

function resolveRoleBadgeClass(string $role): string {
    $r = strtolower($role);
    if (str_contains($r, 'manager') || str_contains($r, 'pm')) return 'role-pm';
    if (str_contains($r, 'front')) return 'role-frontend';
    if (str_contains($r, 'back')) return 'role-backend';
    if (str_contains($r, 'ui') || str_contains($r, 'ux') || str_contains($r, 'design')) return 'role-uiux';
    if (str_contains($r, 'qa') || str_contains($r, 'test')) return 'role-qa';
    if (str_contains($r, 'dev')) return 'role-devops';
    return 'role-fullstack';
}

// Find the first accessible project when project_id is omitted
function findDefaultProjectId(PDO $pdo, array $user): int {
    $stmt = $pdo->prepare("
        SELECT `id` FROM `projects`
        WHERE `manager_id` = ? OR `is_sample` = 1 OR `id` IN (
            SELECT `project_id` FROM `project_members` WHERE LOWER(`email`) = LOWER(?) AND `status` = 'active'
        )
        ORDER BY `is_sample` DESC, `id` ASC
        LIMIT 1
    ");
    $stmt->execute([(int)$user['id'], $user['email']]);
    return (int)$stmt->fetchColumn();
}

// Build role and sub-team permission context for a user inside a project
function getProjectRoleContext(PDO $pdo, array $project, array $user): array {
    $projectId = (int)$project['id'];
    $userId = (int)$user['id'];
    $isPm = ((int)$project['manager_id'] === $userId);

    $stmtTeams = $pdo->prepare("SELECT * FROM `sub_teams` WHERE `project_id` = ? ORDER BY `id` ASC");
    $stmtTeams->execute([$projectId]);
    $subTeams = $stmtTeams->fetchAll();

    $subTeamsById = [];
    $ledSubTeams = [];
    $ledSubTeamIds = [];
    foreach ($subTeams as $st) {
        $stId = (int)$st['id'];
        $st['id'] = $stId;
        if ($st['leader_user_id'] !== null) {
            $st['leader_user_id'] = (int)$st['leader_user_id'];
        } else {
            $st['leader_user_id'] = null;
        }
        $subTeamsById[$stId] = $st;
        if ($st['leader_user_id'] === $userId) {
            $ledSubTeams[] = $st;
            $ledSubTeamIds[] = $stId;
        }
    }

    $stmtMem = $pdo->prepare("
        SELECT `id`, `sub_team_id`, `role`, `access_role`, `status`
        FROM `project_members`
        WHERE `project_id` = ? AND (`user_id` = ? OR LOWER(`email`) = LOWER(?)) AND `status` = 'active'
        LIMIT 1
    ");
    $stmtMem->execute([$projectId, $userId, $user['email']]);
    $memberRow = $stmtMem->fetch() ?: null;

    $assignedSubTeamId = null;
    if ($memberRow && !empty($memberRow['sub_team_id'])) {
        $candidateId = (int)$memberRow['sub_team_id'];
        if (isset($subTeamsById[$candidateId])) {
            $assignedSubTeamId = $candidateId;
        }
    }

    $isLeader = !$isPm && !empty($ledSubTeamIds);
    $allowedSubTeamIds = $ledSubTeamIds;
    if ($assignedSubTeamId !== null && !in_array($assignedSubTeamId, $allowedSubTeamIds, true)) {
        $allowedSubTeamIds[] = $assignedSubTeamId;
    }

    if ($isPm) {
        $tier = 'pm';
        $badge = 'Project Manager';
    } elseif ($isLeader) {
        $tier = 'leader';
        $names = [];
        foreach ($ledSubTeams as $led) {
            $names[] = $led['name'];
        }
        $badge = implode(' & ', $names) . ' Leader';
    } elseif ($assignedSubTeamId !== null && isset($subTeamsById[$assignedSubTeamId])) {
        $tier = 'member';
        $badge = $subTeamsById[$assignedSubTeamId]['name'] . ' Member';
    } else {
        $tier = 'member';
        $badge = 'General Member';
    }

    return [
        'tier' => $tier,
        'badge' => $badge,
        'is_pm' => $isPm,
        'is_leader' => $isLeader,
        'sub_teams' => $subTeams,
        'sub_teams_by_id' => $subTeamsById,
        'assigned_sub_team_id' => $assignedSubTeamId,
        'led_sub_team_ids' => $ledSubTeamIds,
        'led_sub_teams' => $ledSubTeams,
        'allowed_sub_team_ids' => $allowedSubTeamIds,
        'member_row' => $memberRow,
    ];
}

function canUserAccessSubTeam(array $roleCtx, ?int $subTeamId): bool {
    if (!empty($roleCtx['is_pm'])) {
        return true;
    }
    if ($subTeamId === null || $subTeamId === 0) {
        return true;
    }
    return in_array($subTeamId, $roleCtx['allowed_sub_team_ids'], true);
}

function canUserOverrideSubTeamLock(array $roleCtx, ?int $subTeamId): bool {
    if (!empty($roleCtx['is_pm'])) {
        return true;
    }
    return $subTeamId !== null && $subTeamId > 0 && in_array($subTeamId, $roleCtx['led_sub_team_ids'], true);
}

function buildSubTeamSqlFilter(array $roleCtx, string $alias = 't'): array {
    if (!empty($roleCtx['is_pm'])) {
        return ['', []];
    }
    $ids = $roleCtx['allowed_sub_team_ids'] ?? [];
    if (empty($ids)) {
        return [" AND {$alias}.`sub_team_id` IS NULL", []];
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    return [" AND ({$alias}.`sub_team_id` IS NULL OR {$alias}.`sub_team_id` IN ({$placeholders}))", $ids];
}

// Verify project membership/ownership and load its sub-team RBAC context
function checkProjectAccess(PDO $pdo, int $projectId, array $user): ?array {
    $stmt = $pdo->prepare("
        SELECT p.*,
               (SELECT COUNT(*) FROM `project_members` pm_cnt WHERE pm_cnt.project_id = p.id) AS member_count
        FROM `projects` p
        WHERE p.id = ? AND (
            p.manager_id = ?
            OR p.is_sample = 1
            OR p.id IN (
                SELECT pm.project_id FROM `project_members` pm
                WHERE LOWER(pm.email) = LOWER(?) AND pm.status = 'active'
            )
        )
        LIMIT 1
    ");
    $stmt->execute([$projectId, (int)$user['id'], $user['email']]);
    $project = $stmt->fetch();
    if (!$project) {
        return null;
    }
    $project['is_pm'] = ((int)$project['manager_id'] === (int)$user['id']);
    $project['role_ctx'] = getProjectRoleContext($pdo, $project, $user);
    return $project;
}

function logActivity(PDO $pdo, int $projectId, string $userName, string $action, string $details): void {
    $stmt = $pdo->prepare("
        INSERT INTO `activity_logs` (`project_id`, `user_name`, `action`, `details`)
        VALUES (?, ?, ?, ?)
    ");
    $stmt->execute([$projectId, $userName, $action, $details]);
}
