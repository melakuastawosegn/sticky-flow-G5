<?php
/**
 * StickyFlow Database Connection & Shared PHP Core Utilities (XAMPP Pure Multi-Page Stack)
 * Aligned with SRS v1.2 (FR-007 Isolation, Security NFR-009, NFR-010, NFR-012)
 */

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

class Database {
    private static ?PDO $instance = null;

    public static function getConnection(): PDO {
        if (self::$instance === null) {
            $localConfig = file_exists(__DIR__ . '/config.local.php') ? (include __DIR__ . '/config.local.php') : [];
            if (!is_array($localConfig)) {
                $localConfig = [];
            }

            $host = getenv('DB_HOST') ?: ($localConfig['DB_HOST'] ?? 'localhost');
            $port = getenv('DB_PORT') ?: ($localConfig['DB_PORT'] ?? '3306');
            $dbname = getenv('DB_NAME') ?: ($localConfig['DB_NAME'] ?? 'stickyflow');
            $user = getenv('DB_USER') ?: ($localConfig['DB_USER'] ?? 'root');
            $pass = getenv('DB_PASS') !== false ? getenv('DB_PASS') : ($localConfig['DB_PASS'] ?? '');

            $dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4";
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ];

            try {
                self::$instance = new PDO($dsn, $user, $pass, $options);
            } catch (PDOException $e) {
                http_response_code(500);
                $safeMsg = htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
                echo "<!DOCTYPE html><html lang='en'><body style='font-family:Segoe UI,sans-serif;padding:40px;background:#f5f5f0;color:#1c1e1c;'>"
                    . "<div style='max-width:560px;margin:0 auto;background:#fff;padding:28px;border-radius:16px;border:1px solid #dedfd8;'>"
                    . "<h2 style='margin-top:0;color:#235c47;'>StickyFlow Database Setup Required</h2>"
                    . "<p style='color:#777b75;font-size:14px;'>Could not connect to MySQL database <code>stickyflow</code>: {$safeMsg}</p>"
                    . "<p><a href='database/setup.php' style='display:inline-block;padding:10px 18px;background:#235c47;color:#fff;border-radius:10px;text-decoration:none;font-weight:700;'>Open 1-Click Database Setup &rarr;</a></p>"
                    . "</div></body></html>";
                exit;
            }
        }
        return self::$instance;
    }
}

/**
 * XSS-safe HTML entity escaping (NFR-012).
 */
function e(mixed $value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/**
 * Safe relative HTTP redirect helper.
 */
function redirect(string $url): void {
    header("Location: {$url}");
    exit;
}

/**
 * Store a one-time flash notification message rendered by includes/footer.php.
 */
function setFlash(string $message, string $type = 'success'): void {
    $_SESSION['stickyflow_flash'] = [
        'message' => $message,
        'type' => $type,
    ];
}

/**
 * Consume and return the pending flash message, if any.
 */
function getFlash(): ?array {
    if (empty($_SESSION['stickyflow_flash'])) {
        return null;
    }
    $flash = $_SESSION['stickyflow_flash'];
    unset($_SESSION['stickyflow_flash']);
    return $flash;
}

/**
 * Return authenticated session user array or null when signed out.
 */
function getAuthUser(): ?array {
    return $_SESSION['stickyflow_user'] ?? null;
}

/**
 * Protect PHP pages by redirecting unauthenticated visitors to login.php.
 */
function requireAuth(): array {
    $user = getAuthUser();
    if (!$user) {
        setFlash('Please sign in to access your StickyFlow workspace.', 'error');
        $target = $_SERVER['REQUEST_URI'] ?? '';
        $suffix = $target ? '?redirect=' . urlencode(basename($target)) : '';
        redirect('login.php' . $suffix);
    }
    return $user;
}

/**
 * Build an absolute/shareable application URL relative to the current XAMPP directory.
 */
function appUrl(string $relativePath): string {
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return "{$protocol}://{$host}{$dir}/" . ltrim($relativePath, '/');
}

/**
 * Render an HTTP 403/404 access-denied notice and halt execution cleanly.
 */
function denyAccess(string $title, string $message, int $statusCode = 403, string $backHref = 'dashboard.php', string $backLabel = 'Back to Projects'): void {
    http_response_code($statusCode);
    setFlash($message, 'error');
    include __DIR__ . '/../includes/header.php';
    echo '<main class="main-wrap" style="padding-top:40px;"><div class="panel-card" style="max-width:560px;margin:0 auto;text-align:center;padding:36px;">';
    echo '<h2 style="margin-top:0;color:#d9534f;">' . e($title) . '</h2>';
    echo '<p style="color:var(--muted);line-height:1.6;">' . e($message) . '</p>';
    echo '<div style="margin-top:20px;"><a href="' . e($backHref) . '" class="button primary">&larr; ' . e($backLabel) . '</a></div>';
    echo '</div></main>';
    include __DIR__ . '/../includes/footer.php';
    exit;
}

/**
 * Generate or return the per-session CSRF synchronization token (NFR-012).
 */
function csrfToken(): string {
    if (empty($_SESSION['stickyflow_csrf']) || !is_string($_SESSION['stickyflow_csrf'])) {
        $_SESSION['stickyflow_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['stickyflow_csrf'];
}

/**
 * Render a hidden CSRF input field for HTML forms.
 */
function csrfField(): string {
    return '<input type="hidden" name="csrf_token" value="' . e(csrfToken()) . '">';
}

/**
 * Verify submitted CSRF token and halt with 403 Forbidden if invalid.
 */
function verifyCsrfOrFail(string $backHref = 'dashboard.php', string $backLabel = 'Return safely'): void {
    $submitted = (string)($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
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

/**
 * Normalize workflow column title to canonical stage bucket.
 */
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

/**
 * Compute full Role-Based Sub-Team Access context for a user on a project.
 */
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
        $st['leader_user_id'] = $st['leader_user_id'] !== null ? (int)$st['leader_user_id'] : null;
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

    $assignedSubTeamId = ($memberRow && !empty($memberRow['sub_team_id'])) ? (int)$memberRow['sub_team_id'] : null;
    if ($assignedSubTeamId !== null && !isset($subTeamsById[$assignedSubTeamId])) {
        $assignedSubTeamId = null;
    }

    $isLeader = !$isPm && !empty($ledSubTeamIds);
    $allowedSubTeamIds = array_values(array_unique(array_merge(
        $ledSubTeamIds,
        $assignedSubTeamId !== null ? [$assignedSubTeamId] : []
    )));

    if ($isPm) {
        $tier = 'pm';
        $badge = 'Project Manager';
    } elseif ($isLeader) {
        $tier = 'leader';
        $badge = implode(' & ', array_map(fn($st) => $st['name'], $ledSubTeams)) . ' Leader';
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

/**
 * Determine whether user may view/work on a given sub-team track (NULL = General/Shared).
 */
function canUserAccessSubTeam(array $roleCtx, ?int $subTeamId): bool {
    if (!empty($roleCtx['is_pm'])) {
        return true;
    }
    if ($subTeamId === null || $subTeamId === 0) {
        return true;
    }
    return in_array($subTeamId, $roleCtx['allowed_sub_team_ids'], true);
}

/**
 * Determine whether user may override 50% WIP locks inside a given sub-team track.
 */
function canUserOverrideSubTeamLock(array $roleCtx, ?int $subTeamId): bool {
    if (!empty($roleCtx['is_pm'])) {
        return true;
    }
    return $subTeamId !== null && $subTeamId > 0 && in_array($subTeamId, $roleCtx['led_sub_team_ids'], true);
}

/**
 * Build SQL AND predicate filtering task cards to user's permitted sub-teams + General (NULL).
 */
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

/**
 * Enforce FR-007 team-level project visibility and compute PM + Sub-Team RBAC context.
 */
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

/**
 * Record an event in activity_logs for flow analytics & audit history.
 */
function logActivity(PDO $pdo, int $projectId, string $userName, string $action, string $details): void {
    $stmt = $pdo->prepare("
        INSERT INTO `activity_logs` (`project_id`, `user_name`, `action`, `details`)
        VALUES (?, ?, ?, ?)
    ");
    $stmt->execute([$projectId, $userName, $action, $details]);
}
