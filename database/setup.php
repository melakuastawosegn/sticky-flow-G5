<?php
// StickyFlow CLI Database Installer & Schema Migrator
// Disabled on web requests (returns 404 Not Found so users cannot configure or alter the database).

if (php_sapi_name() !== 'cli') {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo "<!DOCTYPE html><html lang='en'><head><meta charset='UTF-8'><title>404 Not Found</title></head><body style='font-family:Segoe UI,sans-serif;padding:48px 20px;background:#f5f5f0;color:#1c1e1c;margin:0;'>"
        . "<div style='max-width:480px;margin:0 auto;background:#ffffff;padding:28px;border-radius:16px;border:1px solid #dedfd8;'>"
        . "<h1 style='margin:0 0 8px;font-size:22px;color:#1c1e1c;'>404 Not Found</h1>"
        . "<p style='margin:0;color:#777b75;font-size:14px;'>The requested page could not be found.</p>"
        . "</div></body></html>";
    exit;
}

require_once __DIR__ . '/../config/database.php';

$cfg = getAppConfig();
$host = $cfg['DB_HOST'];
$port = $cfg['DB_PORT'];
$dbName = preg_replace('/[^a-zA-Z0-9_]/', '', $cfg['DB_NAME']);
if ($dbName === '') {
    $dbName = 'stickyflow';
}
$user = $cfg['DB_USER'];
$pass = $cfg['DB_PASS'];

try {
    $dsn = "mysql:host={$host};port={$port};charset=utf8mb4";
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    // 1. Create database and apply full relational schema (includes users.email_verified_at & email_verifications)
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;");
    $pdo->exec("USE `{$dbName}`;");
    $pdo->exec(file_get_contents(__DIR__ . '/schema.sql'));

    // 2. Run one-time column upgrades when migrating an older database via CLI
    $userCols = $pdo->query("SHOW COLUMNS FROM `users`")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('email_verified_at', $userCols, true)) {
        $pdo->exec("ALTER TABLE `users` ADD COLUMN `email_verified_at` TIMESTAMP NULL DEFAULT NULL AFTER `avatar_color`");
    }
    $pdo->exec("UPDATE `users` SET `email_verified_at` = COALESCE(`email_verified_at`, NOW()) WHERE `email_verified_at` IS NULL");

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

    // 3. Persist merged config locally for CLI/XAMPP use
    $saved = saveAppLocalConfig([
        'DB_HOST' => $host,
        'DB_PORT' => $port,
        'DB_NAME' => $dbName,
        'DB_USER' => $user,
        'DB_PASS' => $pass,
        'BREVO_API_KEY' => $cfg['BREVO_API_KEY'],
        'BREVO_API_URL' => $cfg['BREVO_API_URL'],
        'MAIL_FROM_EMAIL' => $cfg['MAIL_FROM_EMAIL'],
        'MAIL_FROM_NAME' => $cfg['MAIL_FROM_NAME'],
    ]);

    if (!$saved) {
        fwrite(STDERR, "Database initialized, but config/config.local.php could not be written." . PHP_EOL);
        exit(1);
    }

    echo "Database '{$dbName}' initialized cleanly and config/config.local.php updated." . PHP_EOL;
    exit(0);
} catch (PDOException $ex) {
    fwrite(STDERR, "Installation Error: " . $ex->getMessage() . PHP_EOL);
    exit(1);
}
