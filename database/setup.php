<?php
// StickyFlow 1-Click Database & Table Installer
// Runs in browser or CLI to create schema and populate initial SRS sample data

header('Content-Type: text/html; charset=utf-8');

$localCfgPath = __DIR__ . '/../config/config.local.php';
$localCfg = file_exists($localCfgPath) ? (require $localCfgPath) : [];

$host = $_POST['host'] ?? ($localCfg['DB_HOST'] ?? 'localhost');
$port = $_POST['port'] ?? ($localCfg['DB_PORT'] ?? '3306');
$user = $_POST['user'] ?? ($localCfg['DB_USER'] ?? 'root');
$pass = $_POST['pass'] ?? ($localCfg['DB_PASS'] ?? '');
$action = $_POST['action'] ?? (php_sapi_name() === 'cli' ? 'install' : '');

$message = '';
$error = '';

if ($action === 'install') {
    try {
        $dsn = "mysql:host={$host};port={$port};charset=utf8mb4";
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]);

        // 1. Create Database
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `stickyflow` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;");
        $pdo->exec("USE `stickyflow`;");

        // 2. Load schema.sql
        $schemaSql = file_get_contents(__DIR__ . '/schema.sql');
        $pdo->exec($schemaSql);

        // 2b. Idempotent column migration for existing DB upgrades (WIP Lock & Sub-Teams RBAC)
        $existingCols = $pdo->query("SHOW COLUMNS FROM `task_cards`")->fetchAll(PDO::FETCH_COLUMN);
        $migrations = [
            'sub_team_id' => "ALTER TABLE `task_cards` ADD COLUMN `sub_team_id` INT DEFAULT NULL AFTER `column_id`, ADD INDEX (`sub_team_id`), ADD CONSTRAINT `fk_task_sub_team` FOREIGN KEY (`sub_team_id`) REFERENCES `sub_teams`(`id`) ON DELETE SET NULL",
            'estimated_hours' => "ALTER TABLE `task_cards` ADD COLUMN `estimated_hours` DECIMAL(6,2) DEFAULT NULL AFTER `tags`",
            'locked_by_user_id' => "ALTER TABLE `task_cards` ADD COLUMN `locked_by_user_id` INT DEFAULT NULL AFTER `estimated_hours`, ADD INDEX (`locked_by_user_id`)",
            'locked_by_name' => "ALTER TABLE `task_cards` ADD COLUMN `locked_by_name` VARCHAR(100) DEFAULT NULL AFTER `locked_by_user_id`",
            'in_progress_started_at' => "ALTER TABLE `task_cards` ADD COLUMN `in_progress_started_at` TIMESTAMP NULL DEFAULT NULL AFTER `locked_by_name`, ADD INDEX (`in_progress_started_at`)",
            'force_terminated_count' => "ALTER TABLE `task_cards` ADD COLUMN `force_terminated_count` INT DEFAULT 0 AFTER `in_progress_started_at`",
            'last_force_returned_at' => "ALTER TABLE `task_cards` ADD COLUMN `last_force_returned_at` TIMESTAMP NULL DEFAULT NULL AFTER `force_terminated_count`"
        ];
        foreach ($migrations as $colName => $alterSql) {
            if (!in_array($colName, $existingCols, true)) {
                $pdo->exec($alterSql);
            }
        }

        // Idempotent column migrations on project_members & project_invitations for Sub-Teams
        $pmCols = $pdo->query("SHOW COLUMNS FROM `project_members`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('sub_team_id', $pmCols, true)) {
            $pdo->exec("ALTER TABLE `project_members` ADD COLUMN `sub_team_id` INT DEFAULT NULL AFTER `user_id`, ADD INDEX (`sub_team_id`), ADD CONSTRAINT `fk_pm_sub_team` FOREIGN KEY (`sub_team_id`) REFERENCES `sub_teams`(`id`) ON DELETE SET NULL");
        }
        if (!in_array('access_role', $pmCols, true)) {
            $pdo->exec("ALTER TABLE `project_members` ADD COLUMN `access_role` ENUM('pm', 'leader', 'member') DEFAULT 'member' AFTER `role`");
        }

        $invCols = $pdo->query("SHOW COLUMNS FROM `project_invitations`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('sub_team_id', $invCols, true)) {
            $pdo->exec("ALTER TABLE `project_invitations` ADD COLUMN `sub_team_id` INT DEFAULT NULL AFTER `project_id`, ADD CONSTRAINT `fk_inv_sub_team` FOREIGN KEY (`sub_team_id`) REFERENCES `sub_teams`(`id`) ON DELETE SET NULL");
        }
        if (!in_array('invited_access_role', $invCols, true)) {
            $pdo->exec("ALTER TABLE `project_invitations` ADD COLUMN `invited_access_role` ENUM('leader', 'member') DEFAULT 'member' AFTER `role`");
        }

        // Backfill access_role='pm' for project owners
        $pdo->exec("UPDATE `project_members` pm JOIN `projects` p ON p.id = pm.project_id SET pm.access_role = 'pm' WHERE pm.user_id = p.manager_id AND pm.access_role != 'pm'");

        // Ensure pm_note column exists on projects (FR-012 / FR-020)
        $hasPmNote = $pdo->query("SHOW COLUMNS FROM `projects` LIKE 'pm_note'")->fetch();
        if (!$hasPmNote) {
            $pdo->exec("ALTER TABLE `projects` ADD COLUMN `pm_note` TEXT DEFAULT NULL AFTER `is_sample`;");
        }

        // 3. Seed Users if empty
        $stmt = $pdo->query("SELECT COUNT(*) FROM `users`");
        if ($stmt->fetchColumn() == 0) {
            $hashedPassword = password_hash('StickyFlow2026!', PASSWORD_BCRYPT);

            // Insert Alex Morgan (PM)
            $stmtUser = $pdo->prepare("INSERT INTO `users` (`name`, `email`, `password_hash`, `avatar_color`) VALUES (?, ?, ?, ?)");
            $stmtUser->execute(['Alex Morgan', 'alex@stickyflow.dev', $hashedPassword, '#235c47']);
            $alexId = (int)$pdo->lastInsertId();

            // Insert team members
            $stmtUser->execute(['Sarah Chen', 'sarah@stickyflow.dev', $hashedPassword, '#5795d6']);
            $sarahId = (int)$pdo->lastInsertId();
            $stmtUser->execute(['David Kim', 'david@stickyflow.dev', $hashedPassword, '#5ca980']);
            $davidId = (int)$pdo->lastInsertId();
            $stmtUser->execute(['Elena Rostova', 'elena@stickyflow.dev', $hashedPassword, '#a575ca']);
            $stmtUser->execute(['Devon Wright', 'devon@stickyflow.dev', $hashedPassword, '#eeaf48']);

            // 4. Seed Welcome Project (FR-005)
            $stmtProj = $pdo->prepare("INSERT INTO `projects` (`title`, `description`, `manager_id`, `manager_name`, `due_date`, `duration`, `sprints`, `is_sample`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $stmtProj->execute([
                'Welcome board',
                'A guided sample project to help you learn StickyFlow tactile Kanban mechanics, card aging, and team flow.',
                $alexId,
                'Alex Morgan',
                '2026-12-31',
                'Ongoing',
                'Continuous Flow',
                1
            ]);
            $welcomeId = $pdo->lastInsertId();

            // Seed Columns for Welcome Project (FR-008)
            $stmtCol = $pdo->prepare("INSERT INTO `board_columns` (`project_id`, `title`, `sort_order`) VALUES (?, ?, ?)");
            $stmtCol->execute([$welcomeId, 'To do', 1]);
            $colTodo = $pdo->lastInsertId();
            $stmtCol->execute([$welcomeId, 'In progress', 2]);
            $colDoing = $pdo->lastInsertId();
            $stmtCol->execute([$welcomeId, 'In review', 3]);
            $colReview = $pdo->lastInsertId();
            $stmtCol->execute([$welcomeId, 'Completed', 4]);
            $colDone = $pdo->lastInsertId();

            // Seed Task Cards for Welcome Project (FR-009 + WIP Lock Demo)
            $stmtCard = $pdo->prepare("INSERT INTO `task_cards` (`project_id`, `column_id`, `title`, `description`, `priority`, `color`, `due_date`, `tags`, `estimated_hours`, `locked_by_user_id`, `locked_by_name`, `in_progress_started_at`, `sort_order`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            
            $stmtCard->execute([$welcomeId, $colTodo, 'Explore tactile sticky notes', 'Double-click any card to edit details, customize color, or update priority.', 'high', 'yellow', '2026-11-28', 'Onboarding, UI', 6.00, null, null, null, 1]);
            $card1 = $pdo->lastInsertId();

            $stmtCard->execute([$welcomeId, $colDoing, 'Drag cards across columns', 'Locked in In Progress by Sarah Chen (10h est -> 5h max lock). Move back to To Do to reset.', 'medium', 'blue', '2026-11-30', 'Flow, Mechanics', 10.00, $sarahId, 'Sarah Chen', date('Y-m-d H:i:s', strtotime('-45 minutes')), 2]);
            $card2 = $pdo->lastInsertId();

            $stmtCard->execute([$welcomeId, $colReview, 'Schema review #SF-104', 'Review relational database foreign keys and Little\'s Law calculation engine.', 'high', 'yellow', '2026-11-26', 'Backend, Review', 8.00, null, null, null, 3]);
            $card3 = $pdo->lastInsertId();

            $stmtCard->execute([$welcomeId, $colDone, 'Install PHP & MySQL environment', 'Native Windows PHP 8.5 with PDO MySQL driver fully operational.', 'low', 'green', '2026-11-20', 'Setup, Complete', 4.00, null, null, null, 4]);
            $card4 = $pdo->lastInsertId();

            // Seed Subtasks
            $stmtSub = $pdo->prepare("INSERT INTO `subtasks` (`task_id`, `text`, `is_done`, `sort_order`) VALUES (?, ?, ?, ?)");
            $stmtSub->execute([$card1, 'Read card description', 1, 1]);
            $stmtSub->execute([$card1, 'Try changing card color', 0, 2]);
            $stmtSub->execute([$card2, 'Drag to In Review', 0, 1]);
            $stmtSub->execute([$card3, 'Check foreign keys', 1, 1]);
            $stmtSub->execute([$card3, 'Validate Little\'s Law', 1, 2]);

            // Seed Project Members for Welcome Project
            $stmtMem = $pdo->prepare("INSERT INTO `project_members` (`project_id`, `user_id`, `name`, `email`, `role`, `status`, `avatar_color`, `invited_at`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $stmtMem->execute([$welcomeId, $alexId, 'Alex Morgan', 'alex@stickyflow.dev', 'Project Manager', 'active', '#235c47', '2026-11-18']);
            $stmtMem->execute([$welcomeId, $sarahId, 'Sarah Chen', 'sarah@stickyflow.dev', 'Frontend Engineer', 'active', '#5795d6', '2026-11-18']);
            $stmtMem->execute([$welcomeId, $davidId, 'David Kim', 'david@stickyflow.dev', 'Backend Engineer', 'active', '#5ca980', '2026-11-18']);
            $stmtMem->execute([$welcomeId, null, 'Elena Rostova', 'elena@stickyflow.dev', 'UI/UX Designer', 'pending', '#a575ca', '2026-11-19']);

            // 5. Seed Project 2 ("StickyFlow 2") with active Invitation (FR-015, FR-016)
            $stmtProj->execute([
                'StickyFlow 2',
                'Next-generation tactile Kanban workspace. We are crafting a warm, editorial sticky-note board experience for engineering teams to turn scattered backlog thoughts into focused execution.',
                $alexId,
                'Alex Morgan',
                '2027-02-28',
                '3 Months',
                '6 Bi-weekly Sprints',
                0
            ]);
            $sf2Id = $pdo->lastInsertId();

            // Seed Columns for StickyFlow 2
            $stmtCol->execute([$sf2Id, 'Sprint Backlog', 1]);
            $sf2Todo = $pdo->lastInsertId();
            $stmtCol->execute([$sf2Id, 'In Progress', 2]);
            $sf2Doing = $pdo->lastInsertId();
            $stmtCol->execute([$sf2Id, 'Code Review', 3]);
            $sf2Review = $pdo->lastInsertId();
            $stmtCol->execute([$sf2Id, 'Shipped', 4]);
            $sf2Done = $pdo->lastInsertId();

            // Seed Cards for StickyFlow 2 (4.8h / 10h warning demo on Sarah's In Progress card)
            $stmtCard->execute([$sf2Id, $sf2Todo, 'Role suggestion text input', 'Enable quick chips for Frontend Engineer, Backend, and UI roles.', 'medium', 'yellow', '2026-12-05', 'Sprint 1, UI', 8.00, null, null, null, 1]);
            $stmtCard->execute([$sf2Id, $sf2Doing, 'Cumulative Flow Area Chart', 'Render 14-day stacked bands with Little\'s Law verification.', 'high', 'blue', '2026-11-30', 'Analytics, Core', 10.00, $sarahId, 'Sarah Chen', date('Y-m-d H:i:s', strtotime('-288 minutes')), 2]);
            $stmtCard->execute([$sf2Id, $sf2Review, 'Card Aging & Anti-Starvation', 'Highlight cards lingering in WIP beyond 7 days without progress.', 'high', 'purple', '2026-11-28', 'Lean Engine', 6.00, null, null, null, 3]);
            $stmtCard->execute([$sf2Id, $sf2Done, 'Executive KPI Ribbon metrics', 'Track completed cards, avg cycle time, and saturation limit.', 'medium', 'green', '2026-11-22', 'Shipped', 4.00, null, null, null, 4]);

            // Add PM & Sarah Chen to StickyFlow 2 so multi-user WIP lock tests work out of the box
            $stmtMem->execute([$sf2Id, $alexId, 'Alex Morgan', 'alex@stickyflow.dev', 'Project Manager', 'active', '#235c47', '2026-11-18']);
            $stmtMem->execute([$sf2Id, $sarahId, 'Sarah Chen', 'sarah@stickyflow.dev', 'Frontend Engineer', 'active', '#5795d6', '2026-11-18']);

            // Seed Active Pending Invitation for the current user (FR-015, FR-016)
            $stmtInv = $pdo->prepare("INSERT INTO `project_invitations` (`project_id`, `sender_id`, `sender_name`, `recipient_email`, `role`, `duration`, `sprints`, `start_date`, `due_date`, `note`, `status`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmtInv->execute([
                $sf2Id,
                $alexId,
                'Alex Morgan',
                'alex@stickyflow.dev', // Can be accepted by the logged in user
                'Frontend Engineer',
                '3 Months',
                '6 Bi-weekly Sprints',
                '2026-11-20',
                '2027-02-28',
                'Hey! We really need your frontend and UI skills to polish the sticky-note drag-and-drop feel. Would love to have you on board for this release!',
                'pending'
            ]);

            // Seed Notification for bell popover
            $stmtNotif = $pdo->prepare("INSERT INTO `notifications` (`user_id`, `sender_name`, `project_id`, `title`, `message`, `offered_role`, `is_read`) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmtNotif->execute([
                $alexId,
                'Alex Morgan',
                $sf2Id,
                'Project Invitation',
                'Alex Morgan invited you to join StickyFlow 2 as Frontend Engineer.',
                'Frontend Engineer',
                0
            ]);
        }

        // Seed default PM Notes on sample/initial boards if still empty (FR-020)
        $pdo->prepare("UPDATE `projects` SET `pm_note` = ? WHERE `title` = 'Welcome board' AND `pm_note` IS NULL")
            ->execute(['Keep WIP focused on two active cards at a time and test the 50% time-lock rule on Sarah Chen\'s In Progress card.']);
        $pdo->prepare("UPDATE `projects` SET `pm_note` = ? WHERE `title` = 'StickyFlow 2' AND `pm_note` IS NULL")
            ->execute(['Review sprint velocity vs target scope, unblock aged cards in Code Review, and keep WIP below the saturation limit.']);

        // Idempotent Sub-Teams Seed for StickyFlow 2 if no sub_teams exist yet
        $sf2Row = $pdo->query("SELECT `id` FROM `projects` WHERE `title` = 'StickyFlow 2' LIMIT 1")->fetch();
        if ($sf2Row) {
            $sf2ProjId = (int)$sf2Row['id'];
            $subTeamCount = (int)$pdo->query("SELECT COUNT(*) FROM `sub_teams` WHERE `project_id` = {$sf2ProjId}")->fetchColumn();
            if ($subTeamCount === 0) {
                $sarahRow = $pdo->query("SELECT `id`, `name` FROM `users` WHERE `email` = 'sarah@stickyflow.dev' LIMIT 1")->fetch();
                $sarahUid = $sarahRow ? (int)$sarahRow['id'] : null;
                $sarahName = $sarahRow ? $sarahRow['name'] : null;

                $stmtSubT = $pdo->prepare("INSERT INTO `sub_teams` (`project_id`, `name`, `description`, `color`, `leader_user_id`, `leader_name`) VALUES (?, ?, ?, ?, ?, ?)");
                $stmtSubT->execute([$sf2ProjId, 'Frontend', 'UI architecture, sticky notes UX, and interactive charts.', '#5795d6', $sarahUid, $sarahName]);
                $feTeamId = (int)$pdo->lastInsertId();
                $stmtSubT->execute([$sf2ProjId, 'Backend', 'MySQL persistence, WIP locks, and server routing.', '#5ca980', null, null]);
                $stmtSubT->execute([$sf2ProjId, 'Authentication', 'Login, registration, CSRF & password reset flows.', '#a575ca', null, null]);

                if ($sarahUid) {
                    $pdo->prepare("UPDATE `project_members` SET `sub_team_id` = ?, `access_role` = 'leader' WHERE `project_id` = ? AND `user_id` = ?")
                        ->execute([$feTeamId, $sf2ProjId, $sarahUid]);
                    $pdo->prepare("UPDATE `task_cards` SET `sub_team_id` = ? WHERE `project_id` = ? AND (`locked_by_user_id` = ? OR `title` LIKE '%Role%' OR `title` LIKE '%Chart%') AND `sub_team_id` IS NULL")
                        ->execute([$feTeamId, $sf2ProjId, $sarahUid]);
                }
            }
        }

        // Write config/config.local.php for seamless persistence
        $configFileContent = "<?php\n// Auto-generated by database/setup.php\nreturn [\n"
            . "    'DB_HOST' => " . var_export($host, true) . ",\n"
            . "    'DB_PORT' => " . var_export($port, true) . ",\n"
            . "    'DB_NAME' => 'stickyflow',\n"
            . "    'DB_USER' => " . var_export($user, true) . ",\n"
            . "    'DB_PASS' => " . var_export($pass, true) . ",\n"
            . "];\n";
        file_put_contents(__DIR__ . '/../config/config.local.php', $configFileContent);

        $message = "Database 'stickyflow' and all 11 tables (with Role-Based Sub-Teams) were successfully initialized! Local config saved.";
    } catch (PDOException $e) {
        $error = "Installation Error: " . $e->getMessage();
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
        <p style="font-size: 13px; color: #777b75; margin-bottom: 24px;">Initializes the MySQL <code>stickyflow</code> database, schema, foreign keys, and SRS initial seed data.</p>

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
