<?php
// StickyFlow Database Connection & Common Utilities
// Aligned with SRS v1.2 (Section 3.5 & Security NFR-009, NFR-010, NFR-012)

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

class Database {
    private static ?PDO $instance = null;

    public static function getConnection(): PDO {
        if (self::$instance === null) {
            $localConfig = file_exists(__DIR__ . '/config.local.php') ? (include __DIR__ . '/config.local.php') : [];
            if (!is_array($localConfig)) $localConfig = [];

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
                // Return a clean JSON error if called from an API endpoint
                http_response_code(500);
                echo json_encode([
                    'success' => false,
                    'error' => 'Database connection failed: ' . $e->getMessage(),
                    'help' => 'Please verify your MySQL server is running and check config/database.php or visit database/setup.php to configure.'
                ]);
                exit;
            }
        }
        return self::$instance;
    }
}

// Helper: Standard JSON Response
function jsonResponse(mixed $data, int $statusCode = 200): void {
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

// Helper: Get parsed JSON request body
function getRequestBody(): array {
    $raw = file_get_contents('php://input');
    if (empty($raw)) {
        return $_POST;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : $_POST;
}

// Helper: Authenticated User Info
function getAuthUser(): ?array {
    return $_SESSION['stickyflow_user'] ?? null;
}

// Helper: Enforce Authentication on Protected Endpoints
function requireAuth(): array {
    $user = getAuthUser();
    if (!$user) {
        jsonResponse(['success' => false, 'error' => 'Unauthorized. Please sign in.'], 401);
    }
    return $user;
}

// Helper: Normalize workflow column title to canonical stage bucket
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

// Helper: Verify project access (FR-007 & NFR-010) and resolve PM ownership
function checkProjectAccess(PDO $pdo, int $projectId, array $user): ?array {
    $stmt = $pdo->prepare("
        SELECT p.*
        FROM `projects` p
        WHERE p.id = ? AND (
            p.manager_id = ?
            OR p.is_sample = 1
            OR p.id IN (
                SELECT pm.project_id FROM `project_members` pm
                WHERE pm.email = ? AND pm.status = 'active'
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
    return $project;
}

// Helper: Append deterministic audit entry to activity_logs
function logActivity(PDO $pdo, int $projectId, string $userName, string $action, string $details): void {
    $stmt = $pdo->prepare("
        INSERT INTO `activity_logs` (`project_id`, `user_name`, `action`, `details`)
        VALUES (?, ?, ?, ?)
    ");
    $stmt->execute([$projectId, $userName, $action, $details]);
}
