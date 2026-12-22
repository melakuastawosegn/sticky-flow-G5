<?php
/**
 * StickyFlow User Authentication & Password Recovery (WP-01 / Member 1)
 * Implements FR-002 (Sign In, Show/Hide Password, Persistent Session),
 * FR-003 (Forgot Password Recovery Workflow), and NFR-009 / NFR-012.
 */

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/mail_helper.php';

$inviteId = 0;
if (isset($_GET['invite'])) {
    $inviteId = (int)$_GET['invite'];
} elseif (isset($_POST['invite'])) {
    $inviteId = (int)$_POST['invite'];
}

$joinId = 0;
if (isset($_GET['join'])) {
    $joinId = (int)$_GET['join'];
} elseif (isset($_POST['join'])) {
    $joinId = (int)$_POST['join'];
}
$redirectTarget = trim($_GET['redirect'] ?? ($_POST['redirect'] ?? ''));

if (getAuthUser()) {
    if ($inviteId > 0) {
        redirect("invitation_review.php?id={$inviteId}");
    }
    if ($joinId > 0) {
        redirect("invitation_review.php?join={$joinId}");
    }
    if ($redirectTarget && !str_contains($redirectTarget, '://') && !str_starts_with($redirectTarget, '//')) {
        redirect($redirectTarget);
    }
    redirect('dashboard.php');
}

$pdo = getDbConnection();
$errorMsg = '';
$recoveryNotice = '';
$localResetLink = '';
$submittedEmail = trim($_POST['email'] ?? '');
$resetToken = trim($_GET['reset_token'] ?? ($_POST['reset_token'] ?? ''));
$resetTokenRecord = null;

if ($resetToken !== '') {
    $stmtTok = $pdo->prepare("
        SELECT pr.*, u.`name` AS `user_name`
        FROM `password_resets` pr
        JOIN `users` u ON u.`id` = pr.`user_id`
        WHERE pr.`token_hash` = ? AND pr.`used_at` IS NULL AND pr.`expires_at` > NOW()
        LIMIT 1
    ");
    $stmtTok->execute([hash('sha256', $resetToken)]);
    $resetTokenRecord = $stmtTok->fetch() ?: null;
    if (!$resetTokenRecord && $_SERVER['REQUEST_METHOD'] !== 'POST') {
        $errorMsg = 'This password reset link is invalid or has expired. Please request a new recovery link.';
        $resetToken = '';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfOrFail('login.php', 'Back to Sign In');
    $action = $_POST['action'] ?? 'login';

    if ($action === 'forgot_password') {
        $recoveryEmail = trim($_POST['recovery_email'] ?? '');
        if (empty($recoveryEmail) || !filter_var($recoveryEmail, FILTER_VALIDATE_EMAIL)) {
            http_response_code(400);
            $errorMsg = 'Please enter a valid email address for password recovery.';
        } else {
            $normalizedEmail = strtolower($recoveryEmail);
            $_SESSION['stickyflow_recovery_requested'] = [
                'email' => $normalizedEmail,
                'requested_at' => time(),
            ];

            $stmtLookup = $pdo->prepare("SELECT `id`, `name`, `email` FROM `users` WHERE LOWER(`email`) = ? LIMIT 1");
            $stmtLookup->execute([$normalizedEmail]);
            $targetUser = $stmtLookup->fetch();

            $resetEmailSent = false;
            $resetEmailFailed = '';
            if ($targetUser) {
                $rawToken = bin2hex(random_bytes(24));
                $tokenHash = hash('sha256', $rawToken);
                $pdo->prepare("UPDATE `password_resets` SET `used_at` = NOW() WHERE `user_id` = ? AND `used_at` IS NULL")
                    ->execute([(int)$targetUser['id']]);
                $pdo->prepare("INSERT INTO `password_resets` (`user_id`, `email`, `token_hash`, `expires_at`) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR))")
                    ->execute([(int)$targetUser['id'], $targetUser['email'], $tokenHash]);

                $resetUrl = appUrl('login.php?reset_token=' . urlencode($rawToken));
                $mailRes = sendPasswordResetEmail($targetUser['email'], $targetUser['name'], $resetUrl);
                if ($mailRes['ok']) {
                    $resetEmailSent = true;
                } elseif (!$mailRes['configured']) {
                    $localResetLink = 'login.php?reset_token=' . urlencode($rawToken);
                } else {
                    $resetEmailFailed = $mailRes['error'];
                }
            }

            if ($resetEmailFailed !== '') {
                http_response_code(500);
                $errorMsg = 'Could not send password reset email via Brevo: ' . htmlspecialchars($resetEmailFailed, ENT_QUOTES, 'UTF-8');
            } elseif ($resetEmailSent) {
                $recoveryNotice = "Password reset email sent to {$recoveryEmail}! Click the Reset Password button in your email to continue.";
                setFlash($recoveryNotice, 'success');
            } else {
                $recoveryNotice = "If an account exists for {$recoveryEmail}, password recovery instructions have been dispatched.";
                setFlash($recoveryNotice, 'success');
            }
        }
    } elseif ($action === 'reset_password') {
        $newPassword = $_POST['new_password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';
        if (!$resetTokenRecord) {
            http_response_code(400);
            $errorMsg = 'This password reset token is invalid or expired. Please request a fresh recovery link.';
            $resetToken = '';
        } elseif (strlen($newPassword) < 8) {
            http_response_code(400);
            $errorMsg = 'New password must be at least 8 characters long (SRS NFR-009).';
        } elseif ($newPassword !== $confirmPassword) {
            http_response_code(400);
            $errorMsg = 'Password confirmation does not match.';
        } else {
            $newHash = password_hash($newPassword, PASSWORD_BCRYPT);
            $pdo->prepare("UPDATE `users` SET `password_hash` = ? WHERE `id` = ?")
                ->execute([$newHash, (int)$resetTokenRecord['user_id']]);
            $pdo->prepare("UPDATE `password_resets` SET `used_at` = NOW() WHERE `id` = ?")
                ->execute([(int)$resetTokenRecord['id']]);
            $submittedEmail = $resetTokenRecord['email'];
            $resetTokenRecord = null;
            $resetToken = '';
            $recoveryNotice = 'Your password has been updated cleanly. Sign in with your new password below.';
            setFlash($recoveryNotice, 'success');
        }
    } else {
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $keepSigned = !empty($_POST['keep_signed_in']);

        if (empty($email) || empty($password)) {
            http_response_code(400);
            $errorMsg = 'Email and password are required.';
        } else {
            $stmt = $pdo->prepare("SELECT `id`, `name`, `email`, `password_hash`, `avatar_color`, `email_verified_at` FROM `users` WHERE LOWER(`email`) = ? LIMIT 1");
            $stmt->execute([strtolower($email)]);
            $user = $stmt->fetch();

            if (!$user || !password_verify($password, $user['password_hash'])) {
                http_response_code(401);
                $errorMsg = 'Invalid email address or password.';
            } elseif (empty($user['email_verified_at'])) {
                http_response_code(403);
                $errorMsg = 'Please verify your email address via the 6-digit OTP on Create Account before signing in.';
            } else {
                session_regenerate_id(true);
                unset($_SESSION['stickyflow_csrf']);
                csrfToken();
                if ($keepSigned) {
                    $isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
                    setcookie(session_name(), session_id(), [
                        'expires' => time() + (86400 * 14),
                        'path' => '/',
                        'secure' => $isHttps,
                        'httponly' => true,
                        'samesite' => 'Lax',
                    ]);
                }
                $_SESSION['stickyflow_user'] = [
                    'id' => (int)$user['id'],
                    'name' => $user['name'],
                    'email' => $user['email'],
                    'avatar_color' => $user['avatar_color'],
                ];
                setFlash('Signed in successfully!', 'success');
                if ($inviteId > 0) {
                    redirect("invitation_review.php?id={$inviteId}");
                }
                if ($joinId > 0) {
                    redirect("invitation_review.php?join={$joinId}");
                }
                $dest = 'dashboard.php';
                if ($redirectTarget && !str_contains($redirectTarget, '://') && !str_starts_with($redirectTarget, '//') && !str_starts_with($redirectTarget, 'logout')) {
                    $dest = $redirectTarget;
                }
                redirect($dest);
            }
        }
    }
}

$pageTitle = 'StickyFlow — Sign In';
$hideTopbar = true;
include __DIR__ . '/includes/header.php';
?>

<main class="auth-page" id="view-auth">
  <?php include __DIR__ . '/includes/auth_showcase.php'; ?>

  <section class="auth-panel">
    <div class="auth-mobile-top">
      <a href="login.php" class="brand">
        <div class="brand-mark"><span class="brand-note-1"></span><span class="brand-note-2"></span><span class="brand-note-3"></span></div>
        <div>
          <h1>StickyFlow</h1>
          <p>Ideas into action</p>
        </div>
      </a>
      <button type="button" class="auth-theme" data-action="toggle-theme" aria-label="Toggle color theme">
        <svg class="icon-sun" style="display: none;" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>
        <svg class="icon-moon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20.5 14.2A8 8 0 0 1 9.8 3.5 8.5 8.5 0 1 0 20.5 14.2Z"/></svg>
      </button>
    </div>

    <div class="auth-form-wrap">
      <div class="auth-form-heading">
        <span class="auth-form-icon">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>
        </span>
        <h2 id="authFormHeading">Welcome back</h2>
        <p id="authFormSub">Sign in to pick up right where you left off.</p>
      </div>

      <?php
        $authQuery = '';
        $queryParts = [];
        if ($inviteId > 0) {
            $queryParts[] = 'invite=' . $inviteId;
        }
        if ($joinId > 0) {
            $queryParts[] = 'join=' . $joinId;
        }
        if (!empty($queryParts)) {
            $authQuery = '?' . implode('&', $queryParts);
        }
      ?>
      <div class="auth-tabs">
        <a href="login.php<?= $authQuery ?>" style="display:contents;">
          <button type="button" class="active" id="authTabLogin">Sign in</button>
        </a>
        <a href="register.php<?= $authQuery ?>" style="display:contents;">
          <button type="button" id="authTabRegister">Create account</button>
        </a>
      </div>

      <?php if ($errorMsg): ?>
        <div class="auth-alert error" role="alert"><?= $errorMsg ?></div>
      <?php endif; ?>

      <?php if ($recoveryNotice): ?>
        <div class="auth-alert info" id="forgotPwdStatusBox" role="status">
          <div><?= $recoveryNotice ?></div>
          <?php if ($localResetLink): ?>
            <div style="margin-top:8px;padding-top:8px;border-top:1px dashed currentColor;font-size:12px;">
              <strong>XAMPP Local Preview:</strong>
              <a href="<?= $localResetLink ?>" id="resetPasswordNowLink" style="color:inherit;text-decoration:underline;font-weight:700;">Set New Password Now &rarr;</a>
            </div>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <?php if ($resetTokenRecord): ?>
        <form method="POST" action="login.php" class="auth-form" id="resetPasswordForm">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="reset_password">
          <input type="hidden" name="reset_token" value="<?= $resetToken ?>">
          <div class="auth-alert info" style="margin-bottom:4px;">
            Resetting password for <strong><?= $resetTokenRecord['email'] ?></strong>
          </div>
          <label>
            <span class="auth-field-label">New password</span>
            <div class="auth-input">
              <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg>
              <input type="password" name="new_password" id="resetNewPassword" minlength="8" placeholder="At least 8 characters" autocomplete="new-password" required>
            </div>
          </label>
          <label>
            <span class="auth-field-label">Confirm new password</span>
            <div class="auth-input">
              <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg>
              <input type="password" name="confirm_password" id="resetConfirmPassword" minlength="8" placeholder="Re-enter new password" autocomplete="new-password" required>
            </div>
          </label>
          <button type="submit" class="auth-submit" id="resetPwdSubmitBtn">
            Save new password
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M14 7l5 5-5 5"/></svg>
          </button>
          <p class="auth-switch" style="margin-top:6px;">
            <a href="login.php"><button type="button">&larr; Back to sign in</button></a>
          </p>
        </form>
      <?php else: ?>
      <form method="POST" action="login.php" class="auth-form" id="authForm">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="login">
        <?php if ($inviteId): ?><input type="hidden" name="invite" value="<?= $inviteId ?>"><?php endif; ?>
        <?php if ($joinId): ?><input type="hidden" name="join" value="<?= $joinId ?>"><?php endif; ?>
        <?php if ($redirectTarget): ?><input type="hidden" name="redirect" value="<?= $redirectTarget ?>"><?php endif; ?>

        <label>
          <span class="auth-field-label">Email address</span>
          <div class="auth-input">
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg>
            <input type="email" name="email" id="authEmail" value="<?= $submittedEmail ?>" placeholder="you@example.com" autocomplete="email" required>
          </div>
        </label>

        <label>
          <span class="auth-field-label">Password</span>
          <div class="auth-input">
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg>
            <input type="password" name="password" id="authPassword" placeholder="Enter your password" autocomplete="current-password" required>
            <button type="button" id="togglePwdBtn" onclick="StickyTheme.togglePassword('authPassword', this)" aria-label="Show password">
              <svg class="pwd-eye" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.5 12s3.5-6 9.5-6 9.5 6 9.5 6-3.5 6-9.5 6-9.5-6-9.5-6Z"/><circle cx="12" cy="12" r="2.5"/></svg>
              <svg class="pwd-eye-off" style="display:none;" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 3 18 18M10.5 6.2A9.7 9.7 0 0 1 12 6c6 0 9.5 6 9.5 6a15 15 0 0 1-2.1 2.7M6.2 6.2C3.8 7.8 2.5 12 2.5 12s3.5 6 9.5 6a9.8 9.8 0 0 0 3.1-.5M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>
            </button>
          </div>
        </label>

        <div class="auth-options">
          <label class="auth-check">
            <input type="checkbox" name="keep_signed_in" id="authKeepSigned" checked>
            <span>Keep me signed in</span>
          </label>
          <button type="button" class="text-button" id="forgotPwdLink" onclick="StickyTheme.openForgotModal()">Forgot password?</button>
        </div>

        <button type="submit" class="auth-submit" id="authSubmitBtn">
          Sign in to StickyFlow
          <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M14 7l5 5-5 5"/></svg>
        </button>
      </form>
      <?php endif; ?>

      <p class="auth-switch">
        New to StickyFlow?
        <a href="register.php<?= $authQuery ?>"><button type="button">Create an account</button></a>
      </p>
    </div>
  </section>
</main>

<!-- MODAL: PASSWORD RECOVERY WORKFLOW (FR-003) -->
<div class="modal-backdrop" id="forgotPasswordModal" style="display: none;">
  <div class="modal" style="max-width: 450px;" role="dialog" aria-modal="true" aria-labelledby="forgotModalTitle">
    <header>
      <div>
        <span class="modal-kicker">Account Security</span>
        <h2 id="forgotModalTitle">Password recovery</h2>
      </div>
      <button type="button" class="icon-button" onclick="document.getElementById('forgotPasswordModal').style.display='none'" aria-label="Close">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m6 6 12 12M18 6 6 18"/></svg>
      </button>
    </header>
    <form method="POST" action="login.php" id="forgotPasswordForm">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="forgot_password">
      <div class="modal-body" style="grid-template-columns:1fr;">
        <p class="text-muted" style="font-size:13px; line-height:1.5;">
          Enter your workspace email address and we will dispatch password recovery instructions.
        </p>
        <label class="field full">
          <span>Registered email</span>
          <input type="email" name="recovery_email" id="forgotPwdEmail" placeholder="you@example.com" required>
        </label>
      </div>
      <footer class="modal-footer">
        <span></span>
        <div>
          <button type="button" class="button ghost" onclick="document.getElementById('forgotPasswordModal').style.display='none'">Close</button>
          <button type="submit" class="button primary" id="forgotPwdSubmitBtn">Send recovery link</button>
        </div>
      </footer>
    </form>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
