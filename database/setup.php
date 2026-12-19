<?php
// StickyFlow 1-Click Database Installer & Schema Migrator
// Creates MySQL tables, upgrades missing columns, and seeds the default PM account + Welcome board.

header('Content-Type: text/html; charset=utf-8');

$localCfgPath = __DIR__ . '/../config/config.local.php';
$localCfg = [];
if (file_exists($localCfgPath)) {
    $localCfg = require $localCfgPath;
}

$host = $_POST['host'] ?? ($localCfg['DB_HOST'] ?? 'localhost');
$port = $_POST['port'] ?? ($localCfg['DB_PORT'] ?? '3306');
$user = $_POST['user'] ?? ($localCfg['DB_USER'] ?? 'root');
$pass = $_POST['pass'] ?? ($localCfg['DB_PASS'] ?? '');
if (isset($_POST['action'])) {
    $action = $_POST['action'];
} elseif (php_sapi_name() === 'cli') {
    $action = 'install';
} else {
    $action = '';
}

$message = '';
$error = '';

if ($action === 'install') {
    try {
        $dsn = "mysql:host={$host};port={$port};charset=utf8mb4";
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        // 1. Create database and apply full relational schema
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `stickyflow` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;");
        $pdo->exec("USE `stickyflow`;");
        $pdo->exec(file_get_contents(__DIR__ . '/schema.sql'));

        // 2. Run safe column upgrades if upgrading from an older schema
        $taskCols = $pdo->query("SHOW COLUMNS FROM `task_cards`")->fetchAll(PDO::FETCH_COLUMN);
        $taskUpgrades = [
            'sub_team_id' => "ALTER TABLE `task_cards` ADD COLUMN `sub_team_id` INT DEFAULT NULL AFTER `column_id`, ADD INDEX (`sub_team_id`), ADD CONSTRAINT `fk_task_sub_team` FOREIGN KEY (`sub_team_id`) REFERENCES `sub_teams`(`id`) ON DELETE SET NULL",
            'estimated_hours' => "ALTER TABLE `task_cards` ADD COLUMN `estimated_hours` DECIMAL(6,2) DEFAULT NULL AFTER `tags`",
            'locked_by_user_id' => "ALTER TABLE `task_cards` ADD COLUMN `locked_by_user_id` INT DEFAULT NULL AFTER `estimated_hours`, ADD INDEX (`locked_by_user_id`)",
            'locked_by_name' => "ALTER TABLE `task_cards` ADD COLUMN `locked_by_name` VARCHAR(100) DEFAULT NULL AFTER `locked_by_user_id`",
            'in_progress_started_at' => "ALTER TABLE `task_cards` ADD COLUMN `in_progress_started_at` TIMESTAMP NULL DEFAULT NULL AFTER `locked_by_name`, ADD INDEX (`in_progress_started_at`)",
            'force_terminated_count' => "ALTER TABLE `task_cards` ADD COLUMN `force_terminated_count` INT DEFAULT 0 AFTER `in_progress_started_at`",
            'last_force_returned_at' => "ALTER TABLE `task_cards` ADD COLUMN `last_force_returned_at` TIMESTAMP NULL DEFAULT NULL AFTER `force_terminated_count`",
        ];
        foreach ($taskUpgrades as $colName => $sql) {
            if (!in_array($colName, $taskCols, true)) {
                $pdo->exec($sql);
            }
        }

        $memberCols = $pdo->query("SHOW COLUMNS FROM `project_members`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('sub_team_id', $memberCols, true)) {
            $pdo->exec("ALTER TABLE `project_members` ADD COLUMN `sub_team_id` INT DEFAULT NULL AFTER `user_id`, ADD INDEX (`sub_team_id`), ADD CONSTRAINT `fk_pm_sub_team` FOREIGN KEY (`sub_team_id`) REFERENCES `sub_teams`(`id`) ON DELETE SET NULL");
        }
        if (!in_array('access_role', $memberCols, true)) {
            $pdo->exec("ALTER TABLE `project_members` ADD COLUMN `access_role` ENUM('pm', 'leader', 'member') DEFAULT 'member' AFTER `role`");
        }

        $invCols = $pdo->query("SHOW COLUMNS FROM `project_invitations`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('sub_team_id', $invCols, true)) {
            $pdo->exec("ALTER TABLE `project_invitations` ADD COLUMN `sub_team_id` INT DEFAULT NULL AFTER `project_id`, ADD CONSTRAINT `fk_inv_sub_team` FOREIGN KEY (`sub_team_id`) REFERENCES `sub_teams`(`id`) ON DELETE SET NULL");
        }
        if (!in_array('invited_access_role', $invCols, true)) {
            $pdo->exec("ALTER TABLE `project_invitations` ADD COLUMN `invited_access_role` ENUM('leader', 'member') DEFAULT 'member' AFTER `role`");
        }

        $projCols = $pdo->query("SHOW COLUMNS FROM `projects`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('pm_note', $projCols, true)) {
            $pdo->exec("ALTER TABLE `projects` ADD COLUMN `pm_note` TEXT DEFAULT NULL AFTER `is_sample`");
        }

        // 3. Minimal default setup: 1 default PM admin + 1 Welcome board with 4 columns
        $userCount = (int)$pdo->query("SELECT COUNT(*) FROM `users`")->fetchColumn();
        if ($userCount === 0) {
            $hashedPassword = password_hash('StickyFlow2026!', PASSWORD_BCRYPT);

            $stmtUser = $pdo->prepare("INSERT INTO `users` (`name`, `email`, `password_hash`, `avatar_color`) VALUES (?, ?, ?, ?)");
            $stmtUser->execute(['Alex Morgan', 'alex@stickyflow.dev', $hashedPassword, '#235c47']);
            $alexId = (int)$pdo->lastInsertId();

            $stmtProj = $pdo->prepare("INSERT INTO `projects` (`title`, `description`, `manager_id`, `manager_name`, `due_date`, `duration`, `sprints`, `is_sample`, `pm_note`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmtProj->execute([
                'Welcome board',
                'A clean starter Kanban workspace to organize tasks, invite collaborators, and track team flow.',
                $alexId,
                'Alex Morgan',
                '2026-12-31',
                'Ongoing',
                'Continuous Flow',
                1,
                'Add sticky note tasks, set up custom sub-teams in Team View, and drag cards across columns to begin.'
            ]);
            $welcomeId = (int)$pdo->lastInsertId();

            $stmtCol = $pdo->prepare("INSERT INTO `board_columns` (`project_id`, `title`, `sort_order`) VALUES (?, ?, ?)");
            $defaultColumns = ['To do', 'In progress', 'In review', 'Completed'];
            foreach ($defaultColumns as $idx => $colTitle) {
                $stmtCol->execute([$welcomeId, $colTitle, $idx + 1]);
            }

            $stmtMem = $pdo->prepare("INSERT INTO `project_members` (`project_id`, `user_id`, `name`, `email`, `role`, `access_role`, `status`, `avatar_color`) VALUES (?, ?, ?, ?, 'Project Manager', 'pm', 'active', '#235c47')");
            $stmtMem->execute([$welcomeId, $alexId, 'Alex Morgan', 'alex@stickyflow.dev']);
        }

        // 4. Save database credentials locally for XAMPP persistence
        $configFileContent = "<?php\n// Auto-generated by database/setup.php\nreturn [\n"
            . "    'DB_HOST' => " . var_export($host, true) . ",\n"
            . "    'DB_PORT' => " . var_export($port, true) . ",\n"
            . "    'DB_NAME' => 'stickyflow',\n"
            . "    'DB_USER' => " . var_export($user, true) . ",\n"
            . "    'DB_PASS' => " . var_export($pass, true) . ",\n"
            . "];\n";
        file_put_contents($localCfgPath, $configFileContent);

        $message = "Database 'stickyflow' initialized cleanly with schema and default starter board.";
    } catch (PDOException $ex) {
        $error = "Installation Error: " . $ex->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>StickyFlow Database Installer</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background: #f5f5f0; color: #1c1e1c; padding: 40px 20px; }
        .card { max-width: 520px; margin: 0 auto; background: #fff; padding: 32px; border-radius: 18px; border: 1px solid #dedfd8; box-shadow: 0 10px 30px rgba(0,0,0,0.06); }
        h1 { font-size: 22px; font-weight: 800; color: #235c47; margin-top: 0; }
        .form-group { margin-bottom: 16px; }
        label { display: block; font-size: 13px; font-weight: 700; margin-bottom: 6px; }
        input { width: 100%; box-sizing: border-box; padding: 10px 14px; border: 1px solid #dedfd8; border-radius: 10px; font-size: 14px; }
        button { background: #235c47; color: #fff; border: 0; padding: 12px 24px; border-radius: 10px; font-size: 14px; font-weight: 700; cursor: pointer; width: 100%; }
        button:hover { background: #194735; }
        .success { background: #c3edd0; border: 1px solid #98dbad; color: #153e24; padding: 14px; border-radius: 10px; margin-bottom: 20px; font-size: 13px; font-weight: 600; }
        .error { background: #ffd6d6; border: 1px solid #e08585; color: #6b1414; padding: 14px; border-radius: 10px; margin-bottom: 20px; font-size: 13px; font-weight: 600; }
    </style>
</head>
<body>
    <div class="card">
        <h1>StickyFlow Database Installer</h1>
        <p style="font-size: 13px; color: #777b75; margin-bottom: 24px;">Initializes the MySQL <code>stickyflow</code> database, tables, and default PM starter workspace.</p>

        <?php if ($message): ?>
            <div class="success"><?= htmlspecialchars($message) ?></div>
            <p><a href="../index.php" style="color: #235c47; font-weight: 700;">Proceed to StickyFlow Application &rarr;</a></p>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="error"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <form method="POST">
            <input type="hidden" name="action" value="install">
            <div class="form-group">
                <label>MySQL Host</label>
                <input type="text" name="host" value="<?= htmlspecialchars($host) ?>" required>
            </div>
            <div class="form-group">
                <label>MySQL Port</label>
                <input type="text" name="port" value="<?= htmlspecialchars($port) ?>" required>
            </div>
            <div class="form-group">
                <label>MySQL User</label>
                <input type="text" name="user" value="<?= htmlspecialchars($user) ?>" required>
            </div>
            <div class="form-group">
                <label>MySQL Password</label>
                <input type="password" name="pass" placeholder="Enter root password" value="<?= htmlspecialchars($pass) ?>">
            </div>
            <button type="submit">Initialize Database &amp; Install Schema</button>
        </form>
    </div>
</body>
</html>
