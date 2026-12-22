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

header('Content-Type: text/html; charset=utf-8');

require_once __DIR__ . '/../config/database.php';

$cfg = getAppConfig();

$host = $cfg['DB_HOST'];
if (isset($_POST['host'])) {
    $host = trim($_POST['host']);
}
$port = $cfg['DB_PORT'];
if (isset($_POST['port'])) {
    $port = trim($_POST['port']);
}
$dbNameRaw = $cfg['DB_NAME'];
if (isset($_POST['db_name'])) {
    $dbNameRaw = trim($_POST['db_name']);
}
$dbName = preg_replace('/[^a-zA-Z0-9_]/', '', $dbNameRaw);
if ($dbName === '') {
    $dbName = 'stickyflow';
}
$user = $cfg['DB_USER'];
if (isset($_POST['user'])) {
    $user = trim($_POST['user']);
}
$pass = $cfg['DB_PASS'];
if (isset($_POST['pass'])) {
    $pass = $_POST['pass'];
}

$brevoApiUrl = $cfg['BREVO_API_URL'];
if (isset($_POST['brevo_api_url']) && trim($_POST['brevo_api_url']) !== '') {
    $brevoApiUrl = trim($_POST['brevo_api_url']);
}
$mailFromEmail = $cfg['MAIL_FROM_EMAIL'];
if (isset($_POST['mail_from_email'])) {
    $mailFromEmail = trim($_POST['mail_from_email']);
}
$mailFromName = $cfg['MAIL_FROM_NAME'];
if (isset($_POST['mail_from_name']) && trim($_POST['mail_from_name']) !== '') {
    $mailFromName = trim($_POST['mail_from_name']);
}

$brevoKeyToSave = $cfg['BREVO_API_KEY'];
if (isset($_POST['clear_brevo_key']) && $_POST['clear_brevo_key'] === '1') {
    $brevoKeyToSave = '';
} elseif (isset($_POST['brevo_api_key']) && trim($_POST['brevo_api_key']) !== '') {
    $brevoKeyToSave = trim($_POST['brevo_api_key']);
}

if (isset($_POST['action'])) {
    $action = $_POST['action'];
} elseif (php_sapi_name() === 'cli') {
    $action = 'install';
} else {
    $action = '';
}

$testRecipient = '';
if (isset($_POST['test_email'])) {
    $testRecipient = trim($_POST['test_email']);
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
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;");
        $pdo->exec("USE `{$dbName}`;");
        $pdo->exec(file_get_contents(__DIR__ . '/schema.sql'));

        // 2. Run safe column & table upgrades if upgrading from an older schema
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

        ensureEmailAuthSchema($pdo);
        $pdo->exec("UPDATE `users` SET `email_verified_at` = COALESCE(`email_verified_at`, NOW()) WHERE `email_verified_at` IS NULL");

        // 3. Save database + Brevo API credentials locally for XAMPP persistence
        $saved = saveAppLocalConfig([
            'DB_HOST' => $host,
            'DB_PORT' => $port,
            'DB_NAME' => $dbName,
            'DB_USER' => $user,
            'DB_PASS' => $pass,
            'BREVO_API_KEY' => $brevoKeyToSave,
            'BREVO_API_URL' => $brevoApiUrl,
            'MAIL_FROM_EMAIL' => $mailFromEmail,
            'MAIL_FROM_NAME' => $mailFromName,
        ]);

        if (!$saved) {
            $error = 'Database initialized, but config/config.local.php could not be written (check folder permissions).';
        } else {
            $message = "Database '{$dbName}' initialized cleanly and config/config.local.php updated.";
        }
    } catch (PDOException $ex) {
        $error = "Installation Error: " . $ex->getMessage();
    }
} elseif ($action === 'save_api') {
    $saved = saveAppLocalConfig([
        'DB_HOST' => $host,
        'DB_PORT' => $port,
        'DB_NAME' => $dbName,
        'DB_USER' => $user,
        'DB_PASS' => $pass,
        'BREVO_API_KEY' => $brevoKeyToSave,
        'BREVO_API_URL' => $brevoApiUrl,
        'MAIL_FROM_EMAIL' => $mailFromEmail,
        'MAIL_FROM_NAME' => $mailFromName,
    ]);
    if ($saved) {
        $message = 'Database and Brevo API settings saved to config/config.local.php.';
    } else {
        $error = 'Failed to write config/config.local.php. Check file permissions.';
    }
} elseif ($action === 'test_email') {
    if (!filter_var($testRecipient, FILTER_VALIDATE_EMAIL)) {
        $error = 'Enter a valid recipient email address to send a Brevo test email.';
    } else {
        saveAppLocalConfig([
            'DB_HOST' => $host,
            'DB_PORT' => $port,
            'DB_NAME' => $dbName,
            'DB_USER' => $user,
            'DB_PASS' => $pass,
            'BREVO_API_KEY' => $brevoKeyToSave,
            'BREVO_API_URL' => $brevoApiUrl,
            'MAIL_FROM_EMAIL' => $mailFromEmail,
            'MAIL_FROM_NAME' => $mailFromName,
        ]);
        $testBody = buildStickyFlowEmailHtml(
            'StickyFlow Email Setup',
            'Brevo API Test Successful',
            '<p style="margin:0 0 12px;">Your StickyFlow transactional email integration is connected to Brevo REST API v3 and working properly.</p><p style="margin:0;">Sender: <strong>' . htmlspecialchars($mailFromName) . '</strong> (' . htmlspecialchars($mailFromEmail) . ')</p>'
        );
        $res = sendBrevoEmail($testRecipient, $testRecipient, 'StickyFlow — Brevo API Test Email', $testBody, 'Your StickyFlow transactional email integration with Brevo is working properly.');
        if (!empty($res['ok'])) {
            $msgId = $res['message_id'];
            $message = "Test email accepted by Brevo for {$testRecipient}. Message ID: {$msgId}";
        } else {
            $error = $res['error'];
        }
    }
}

$cfg = getAppConfig();
$hasBrevoKey = trim($cfg['BREVO_API_KEY']) !== '';
$hasSenderEmail = filter_var($cfg['MAIL_FROM_EMAIL'], FILTER_VALIDATE_EMAIL) !== false;
$maskedKeyHint = 'Enter your Brevo v3 API key (xkeysib-...)';
if ($hasBrevoKey) {
    $tail = substr($cfg['BREVO_API_KEY'], -4);
    $maskedKeyHint = 'Saved on file (••••' . $tail . ') — leave blank to keep';
}

if (php_sapi_name() === 'cli') {
    if ($error !== '') {
        fwrite(STDERR, $error . PHP_EOL);
        exit(1);
    }
    echo $message . PHP_EOL;
    exit(0);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>StickyFlow — Database &amp; Brevo API Setup</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background: #f5f5f0; color: #1c1e1c; padding: 36px 20px; margin: 0; }
        .wrap { max-width: 720px; margin: 0 auto; display: flex; flex-direction: column; gap: 20px; }
        .card { background: #ffffff; padding: 28px; border-radius: 18px; border: 1px solid #dedfd8; box-shadow: 0 10px 30px rgba(0,0,0,0.06); }
        h1 { font-size: 22px; font-weight: 800; color: #235c47; margin: 0 0 6px; }
        h2 { font-size: 16px; font-weight: 700; color: #1c1e1c; margin: 0 0 14px; padding-bottom: 8px; border-bottom: 1px solid #eceee7; }
        .grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
        .form-group { margin-bottom: 14px; }
        label { display: block; font-size: 12px; font-weight: 700; margin-bottom: 6px; color: #2f332e; }
        input[type="text"], input[type="password"], input[type="email"], input[type="url"] { width: 100%; box-sizing: border-box; padding: 10px 13px; border: 1px solid #dedfd8; border-radius: 10px; font-size: 13px; background: #fbfcf9; color: #1c1e1c; }
        input:focus { outline: none; border-color: #235c47; background: #ffffff; }
        .check-row { display: flex; align-items: center; gap: 8px; font-size: 12px; color: #555954; margin-top: 6px; }
        .btn-row { display: flex; gap: 10px; flex-wrap: wrap; margin-top: 10px; }
        button { background: #235c47; color: #ffffff; border: 0; padding: 11px 18px; border-radius: 10px; font-size: 13px; font-weight: 700; cursor: pointer; }
        button:hover { background: #194735; }
        button.secondary { background: #eceee7; color: #1c1e1c; }
        button.secondary:hover { background: #dfe2d8; }
        .success { background: #c3edd0; border: 1px solid #98dbad; color: #153e24; padding: 13px 15px; border-radius: 10px; font-size: 13px; font-weight: 600; }
        .error { background: #ffd6d6; border: 1px solid #e08585; color: #6b1414; padding: 13px 15px; border-radius: 10px; font-size: 13px; font-weight: 600; }
        .badge-row { display: flex; gap: 10px; flex-wrap: wrap; margin-top: 12px; }
        .status-pill { font-size: 12px; font-weight: 700; padding: 5px 11px; border-radius: 999px; background: #eceee7; color: #40443f; }
        .status-pill.ok { background: #d6f0de; color: #153e24; }
        .status-pill.warn { background: #fff0cb; color: #664906; }
        .nav-links { display: flex; justify-content: space-between; align-items: center; margin-top: 6px; font-size: 13px; }
        a { color: #235c47; font-weight: 700; text-decoration: none; }
        a:hover { text-decoration: underline; }
    </style>
</head>
<body>
    <div class="wrap">
        <div class="card">
            <h1>StickyFlow Database &amp; Brevo API Setup</h1>
            <p style="font-size: 13px; color: #666b65; margin: 0;">Configure your MySQL connection and Brevo REST API v3 email settings in <code>config/config.local.php</code>, initialize tables, or test live delivery.</p>
            <div class="badge-row">
                <span class="status-pill ok">MySQL Config: <?= htmlspecialchars($cfg['DB_USER']) ?>@<?= htmlspecialchars($cfg['DB_HOST']) ?>:<?= htmlspecialchars($cfg['DB_PORT']) ?>/<?= htmlspecialchars($cfg['DB_NAME']) ?></span>
                <?php if ($hasBrevoKey && $hasSenderEmail): ?>
                    <span class="status-pill ok">Brevo API: Configured (<?= htmlspecialchars($cfg['MAIL_FROM_EMAIL']) ?>)</span>
                <?php else: ?>
                    <span class="status-pill warn">Brevo API: Not yet configured (Local Preview fallback active)</span>
                <?php endif; ?>
            </div>
            <div class="nav-links">
                <a href="../index.php">&larr; Open StickyFlow App</a>
                <a href="../login.php">Sign In Page</a>
            </div>
        </div>

        <?php if ($message !== ''): ?>
            <div class="success"><?= htmlspecialchars($message) ?></div>
        <?php endif; ?>

        <?php if ($error !== ''): ?>
            <div class="error"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <form method="POST" class="card">
            <h2>1. MySQL Database &amp; Brevo API Configuration</h2>

            <div class="grid-2">
                <div class="form-group">
                    <label for="setupHost">MySQL Host</label>
                    <input type="text" id="setupHost" name="host" value="<?= htmlspecialchars($cfg['DB_HOST']) ?>" required>
                </div>
                <div class="form-group">
                    <label for="setupPort">MySQL Port</label>
                    <input type="text" id="setupPort" name="port" value="<?= htmlspecialchars($cfg['DB_PORT']) ?>" required>
                </div>
            </div>

            <div class="grid-2">
                <div class="form-group">
                    <label for="setupDbName">Database Name</label>
                    <input type="text" id="setupDbName" name="db_name" value="<?= htmlspecialchars($cfg['DB_NAME']) ?>" required>
                </div>
                <div class="form-group">
                    <label for="setupUser">MySQL User</label>
                    <input type="text" id="setupUser" name="user" value="<?= htmlspecialchars($cfg['DB_USER']) ?>" required>
                </div>
            </div>

            <div class="form-group">
                <label for="setupPass">MySQL Password</label>
                <input type="password" id="setupPass" name="pass" placeholder="Enter MySQL password" value="<?= htmlspecialchars($cfg['DB_PASS']) ?>">
            </div>

            <h2 style="margin-top: 20px;">2. Brevo Transactional Email API Settings</h2>
            <div class="form-group">
                <label for="setupBrevoKey">Brevo API Key (xkeysib-...)</label>
                <input type="password" id="setupBrevoKey" name="brevo_api_key" placeholder="<?= htmlspecialchars($maskedKeyHint) ?>" autocomplete="new-password">
                <?php if ($hasBrevoKey): ?>
                    <label class="check-row">
                        <input type="checkbox" name="clear_brevo_key" value="1">
                        Clear stored Brevo API key
                    </label>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label for="setupBrevoUrl">Brevo Endpoint URL</label>
                <input type="url" id="setupBrevoUrl" name="brevo_api_url" value="<?= htmlspecialchars($cfg['BREVO_API_URL']) ?>" required>
            </div>

            <div class="grid-2">
                <div class="form-group">
                    <label for="setupFromEmail">Verified Sender Email</label>
                    <input type="email" id="setupFromEmail" name="mail_from_email" placeholder="noreply@yourdomain.com" value="<?= htmlspecialchars($cfg['MAIL_FROM_EMAIL']) ?>">
                </div>
                <div class="form-group">
                    <label for="setupFromName">Sender Display Name</label>
                    <input type="text" id="setupFromName" name="mail_from_name" placeholder="StickyFlow" value="<?= htmlspecialchars($cfg['MAIL_FROM_NAME']) ?>">
                </div>
            </div>

            <div class="btn-row">
                <button type="submit" name="action" value="install">Initialize Database &amp; Save All Config</button>
                <button type="submit" name="action" value="save_api" class="secondary">Save Config Only</button>
            </div>

            <h2 style="margin-top: 26px;">3. Test Brevo Email Delivery</h2>
            <p style="font-size: 12px; color: #666b65; margin: 0 0 12px;">Uses the Brevo API key and verified sender above to send a real verification email.</p>
            <div class="form-group">
                <label for="testEmailInput">Recipient Email Address</label>
                <input type="email" id="testEmailInput" name="test_email" placeholder="you@example.com" value="<?= htmlspecialchars($testRecipient) ?>">
            </div>
            <button type="submit" name="action" value="test_email">Send Test Brevo Email</button>
        </form>
    </div>
</body>
</html>
