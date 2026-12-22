<?php
// StickyFlow User Registration with Brevo 6-Digit Email OTP Authentication

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/mail_helper.php';

$inviteId = 0;
if (isset($_GET['invite'])) {
    $inviteId = (int)$_GET['invite'];
} elseif (isset($_POST['invite'])) {
    $inviteId = (int)$_POST['invite'];
} elseif (!empty($_SESSION['pending_signup_invite_id'])) {
    $inviteId = (int)$_SESSION['pending_signup_invite_id'];
}

$joinId = 0;
if (isset($_GET['join'])) {
    $joinId = (int)$_GET['join'];
} elseif (isset($_POST['join'])) {
    $joinId = (int)$_POST['join'];
} elseif (!empty($_SESSION['pending_signup_join_id'])) {
    $joinId = (int)$_SESSION['pending_signup_join_id'];
}

if (getAuthUser()) {
    if ($inviteId > 0) {
        redirect("invitation_review.php?id={$inviteId}");
    }
    if ($joinId > 0) {
        redirect("invitation_review.php?join={$joinId}");
    }
    redirect('dashboard.php');
}

$pdo = getDbConnection();

$errorMsg = '';
$infoNotice = '';
$nameVal = trim($_POST['name'] ?? '');
$emailVal = trim($_POST['email'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfOrFail('register.php', 'Back to Create Account');
    $action = $_POST['action'] ?? 'start_register';

    if ($action === 'cancel_otp') {
        unset($_SESSION['pending_signup_email'], $_SESSION['pending_signup_otp_preview'], $_SESSION['pending_signup_invite_id'], $_SESSION['pending_signup_join_id']);
        redirect('register.php');
    } elseif ($action === 'resend_otp') {
        $pendingEmail = strtolower(trim((string)($_SESSION['pending_signup_email'] ?? '')));
        if ($pendingEmail === '') {
            http_response_code(400);
            $errorMsg = 'Your registration session expired. Please fill out the signup form again.';
        } else {
            $stmtPending = $pdo->prepare("SELECT * FROM `email_verifications` WHERE LOWER(`email`) = ? LIMIT 1");
            $stmtPending->execute([$pendingEmail]);
            $pendingRow = $stmtPending->fetch();

            if (!$pendingRow) {
                unset($_SESSION['pending_signup_email'], $_SESSION['pending_signup_otp_preview']);
                http_response_code(400);
                $errorMsg = 'Verification session not found. Please register again.';
            } else {
                $otp = (string)random_int(100000, 999999);
                $otpHash = hash('sha256', $otp);
                $mailRes = sendSignupOtpEmail($pendingEmail, $pendingRow['name'], $otp);

                if ($mailRes['configured'] && !$mailRes['ok']) {
                    $safeErr = htmlspecialchars((string)$mailRes['error'], ENT_QUOTES, 'UTF-8');
                    if (($mailRes['error_type'] ?? '') === 'recipient') {
                        http_response_code(400);
                        $errorMsg = 'No email exists with the provided address (' . $safeErr . '). Please use a valid working email address.';
                    } else {
                        http_response_code(502);
                        $errorMsg = 'Brevo Email API Error: ' . $safeErr;
                    }
                } else {
                    $pdo->prepare("UPDATE `email_verifications` SET `otp_hash` = ?, `expires_at` = DATE_ADD(NOW(), INTERVAL 10 MINUTE) WHERE `id` = ?")
                        ->execute([$otpHash, (int)$pendingRow['id']]);
                    if (!$mailRes['configured']) {
                        $_SESSION['pending_signup_otp_preview'] = $otp;
                        $infoNotice = 'New 6-digit OTP generated (Brevo API key not set — see Local Preview code below).';
                    } else {
                        unset($_SESSION['pending_signup_otp_preview']);
                        $infoNotice = "A fresh 6-digit OTP from StickyFlow has been sent to {$pendingEmail}.";
                    }
                }
            }
        }
    } elseif ($action === 'verify_otp') {
        $pendingEmail = strtolower(trim((string)($_SESSION['pending_signup_email'] ?? '')));
        $otpInput = preg_replace('/\D+/', '', (string)($_POST['otp_code'] ?? ''));

        if ($pendingEmail === '') {
            http_response_code(400);
            $errorMsg = 'Your signup session expired. Please register again.';
        } elseif (strlen($otpInput) !== 6) {
            http_response_code(400);
            $errorMsg = 'Please enter the exact 6-digit OTP sent to your email.';
        } else {
            $stmtPending = $pdo->prepare("SELECT * FROM `email_verifications` WHERE LOWER(`email`) = ? AND `expires_at` > NOW() LIMIT 1");
            $stmtPending->execute([$pendingEmail]);
            $pendingRow = $stmtPending->fetch();

            if (!$pendingRow || !hash_equals($pendingRow['otp_hash'], hash('sha256', $otpInput))) {
                http_response_code(400);
                $errorMsg = 'Invalid or expired 6-digit verification code. Check your email or resend a new code.';
            } else {
                $stmtDup = $pdo->prepare("SELECT `id` FROM `users` WHERE LOWER(`email`) = ? LIMIT 1");
                $stmtDup->execute([$pendingEmail]);
                if ($stmtDup->fetch()) {
                    $pdo->prepare("DELETE FROM `email_verifications` WHERE LOWER(`email`) = ?")->execute([$pendingEmail]);
                    unset($_SESSION['pending_signup_email'], $_SESSION['pending_signup_otp_preview']);
                    http_response_code(400);
                    $errorMsg = 'An account with this email address already exists. Please sign in.';
                } else {
                    $pdo->beginTransaction();
                    try {
                        $stmtIns = $pdo->prepare("INSERT INTO `users` (`name`, `email`, `password_hash`, `avatar_color`, `email_verified_at`) VALUES (?, ?, ?, ?, NOW())");
                        $stmtIns->execute([
                            $pendingRow['name'],
                            $pendingEmail,
                            $pendingRow['password_hash'],
                            $pendingRow['avatar_color'],
                        ]);
                        $newId = (int)$pdo->lastInsertId();

                        // Link any pending team membership or invitations addressed to this verified email
                        $pdo->prepare("UPDATE `project_members` SET `user_id` = ? WHERE LOWER(`email`) = LOWER(?) AND `user_id` IS NULL")
                            ->execute([$newId, $pendingEmail]);

                        $stmtInvPending = $pdo->prepare("
                            SELECT pi.*, p.title AS project_title, st.name AS sub_team_name
                            FROM `project_invitations` pi
                            JOIN `projects` p ON p.id = pi.project_id
                            LEFT JOIN `sub_teams` st ON st.id = pi.sub_team_id
                            WHERE LOWER(pi.recipient_email) = LOWER(?) AND pi.status = 'pending'
                        ");
                        $stmtInvPending->execute([$pendingEmail]);
                        foreach ($stmtInvPending->fetchAll() as $invRow) {
                            $subLabel = $invRow['sub_team_name'] ?: 'General';
                            $roleDesc = $invRow['role'] . ' • ' . $subLabel;
                            $stmtChkNotif = $pdo->prepare("SELECT `id` FROM `notifications` WHERE `user_id` = ? AND `project_id` = ? AND `title` = 'Project Invitation' AND `is_read` = 0 LIMIT 1");
                            $stmtChkNotif->execute([$newId, (int)$invRow['project_id']]);
                            if (!$stmtChkNotif->fetch()) {
                                $pdo->prepare("
                                    INSERT INTO `notifications` (`user_id`, `sender_name`, `project_id`, `title`, `message`, `offered_role`, `is_read`)
                                    VALUES (?, ?, ?, 'Project Invitation', ?, ?, 0)
                                ")->execute([
                                    $newId,
                                    $invRow['sender_name'],
                                    (int)$invRow['project_id'],
                                    "{$invRow['sender_name']} invited you to join {$invRow['project_title']} ({$subLabel}) as {$invRow['role']}.",
                                    $roleDesc,
                                ]);
                            }
                        }

                        $pdo->prepare("DELETE FROM `email_verifications` WHERE LOWER(`email`) = ?")->execute([$pendingEmail]);
                        $pdo->commit();
                    } catch (Throwable $ex) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        throw $ex;
                    }

                    unset($_SESSION['pending_signup_email'], $_SESSION['pending_signup_otp_preview'], $_SESSION['pending_signup_invite_id'], $_SESSION['pending_signup_join_id']);
                    session_regenerate_id(true);
                    unset($_SESSION['stickyflow_csrf']);
                    csrfToken();
                    $_SESSION['stickyflow_user'] = [
                        'id' => $newId,
                        'name' => $pendingRow['name'],
                        'email' => $pendingEmail,
                        'avatar_color' => $pendingRow['avatar_color'],
                    ];

                    setFlash('Email verified! Welcome to StickyFlow.', 'success');
                    if ($inviteId > 0) {
                        redirect("invitation_review.php?id={$inviteId}");
                    }
                    if ($joinId > 0) {
                        redirect("invitation_review.php?join={$joinId}");
                    }
                    redirect('dashboard.php');
                }
            }
        }
    } else {
        $password = $_POST['password'] ?? '';
        $terms = !empty($_POST['terms']);

        if (empty($nameVal) || empty($emailVal) || empty($password)) {
            http_response_code(400);
            $errorMsg = 'All fields (Full Name, Email, Password) are required.';
        } elseif (!filter_var($emailVal, FILTER_VALIDATE_EMAIL)) {
            http_response_code(400);
            $errorMsg = 'Please enter a valid email address.';
        } elseif (strlen($password) < 8) {
            http_response_code(400);
            $errorMsg = 'Password must be at least 8 characters long (SRS NFR-009).';
        } elseif (!$terms) {
            http_response_code(400);
            $errorMsg = 'You must agree to the Terms of Service & Privacy Policy.';
        } else {
            $emailLower = strtolower($emailVal);
            $stmtCheck = $pdo->prepare("SELECT `id` FROM `users` WHERE LOWER(`email`) = ? LIMIT 1");
            $stmtCheck->execute([$emailLower]);
            if ($stmtCheck->fetch()) {
                http_response_code(400);
                $errorMsg = 'An account with this email address already exists.';
            } else {
                $otp = (string)random_int(100000, 999999);
                $mailRes = sendSignupOtpEmail($emailLower, $nameVal, $otp);

                if ($mailRes['configured'] && !$mailRes['ok']) {
                    $safeErr = htmlspecialchars((string)$mailRes['error'], ENT_QUOTES, 'UTF-8');
                    $safeEmailText = htmlspecialchars($emailVal, ENT_QUOTES, 'UTF-8');
                    if (($mailRes['error_type'] ?? '') === 'recipient') {
                        http_response_code(400);
                        $errorMsg = 'No valid email exists with "' . $safeEmailText . '" (' . $safeErr . '). Please enter a real, working email address.';
                    } else {
                        http_response_code(502);
                        $errorMsg = 'Brevo Email API Error: ' . $safeErr;
                    }
                } else {
                    $hash = password_hash($password, PASSWORD_BCRYPT);
                    $colors = ['#235c47', '#5795d6', '#a575ca', '#eeaf48', '#5ca980'];
                    $avatarColor = $colors[array_rand($colors)];
                    $otpHash = hash('sha256', $otp);

                    $stmtSaveOtp = $pdo->prepare("
                        INSERT INTO `email_verifications` (`name`, `email`, `password_hash`, `avatar_color`, `otp_hash`, `expires_at`)
                        VALUES (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE))
                        ON DUPLICATE KEY UPDATE
                            `name` = VALUES(`name`),
                            `password_hash` = VALUES(`password_hash`),
                            `avatar_color` = VALUES(`avatar_color`),
                            `otp_hash` = VALUES(`otp_hash`),
                            `expires_at` = VALUES(`expires_at`)
                    ");
                    $stmtSaveOtp->execute([$nameVal, $emailLower, $hash, $avatarColor, $otpHash]);

                    $_SESSION['pending_signup_email'] = $emailLower;
                    if ($inviteId > 0) {
                        $_SESSION['pending_signup_invite_id'] = $inviteId;
                    }
                    if ($joinId > 0) {
                        $_SESSION['pending_signup_join_id'] = $joinId;
                    }

                    if ($mailRes['configured']) {
                        unset($_SESSION['pending_signup_otp_preview']);
                        $infoNotice = "We sent a 6-digit OTP from StickyFlow to {$emailLower}. Please check your inbox and enter the code below.";
                    } else {
                        $_SESSION['pending_signup_otp_preview'] = $otp;
                        $infoNotice = "Brevo API key is not configured yet — use the Local Preview 6-digit OTP below to verify {$emailLower}.";
                    }
                }
            }
        }
    }
}

$pendingSignupEmail = strtolower(trim((string)($_SESSION['pending_signup_email'] ?? '')));
$pendingSignupRecord = null;
if ($pendingSignupEmail !== '') {
    $stmtPend = $pdo->prepare("SELECT `id`, `name`, `email`, `expires_at` FROM `email_verifications` WHERE LOWER(`email`) = ? LIMIT 1");
    $stmtPend->execute([$pendingSignupEmail]);
    $pendingSignupRecord = $stmtPend->fetch() ?: null;
    if (!$pendingSignupRecord) {
        unset($_SESSION['pending_signup_email'], $_SESSION['pending_signup_otp_preview']);
    }
}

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

$previewOtpCode = '';
if (!isBrevoConfigured() && !empty($_SESSION['pending_signup_otp_preview'])) {
    $previewOtpCode = (string)$_SESSION['pending_signup_otp_preview'];
}

$pageTitle = 'StickyFlow — Create Workspace';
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
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 3 1.6 4.4L18 9l-4.4 1.6L12 15l-1.6-4.4L6 9l4.4-1.6Z"/></svg>
        </span>
        <?php if ($pendingSignupRecord): ?>
          <h2 id="authFormHeading">Verify your email</h2>
          <p id="authFormSub">Enter the 6-digit OTP sent from StickyFlow to <?= $pendingSignupRecord['email'] ?>.</p>
        <?php else: ?>
          <h2 id="authFormHeading">Create your workspace</h2>
          <p id="authFormSub">Start organizing your ideas in just a few seconds.</p>
        <?php endif; ?>
      </div>

      <div class="auth-tabs">
        <a href="login.php<?= $authQuery ?>" style="display:contents;">
          <button type="button" id="authTabLogin">Sign in</button>
        </a>
        <a href="register.php<?= $authQuery ?>" style="display:contents;">
          <button type="button" class="active" id="authTabRegister">Create account</button>
        </a>
      </div>

      <?php if ($errorMsg): ?>
        <div class="auth-alert error" role="alert"><?= $errorMsg ?></div>
      <?php endif; ?>

      <?php if ($infoNotice || $previewOtpCode !== ''): ?>
        <div class="auth-alert info" id="otpStatusBox" role="status">
          <?php if ($infoNotice): ?>
            <div><?= $infoNotice ?></div>
          <?php endif; ?>
          <?php if ($previewOtpCode !== ''): ?>
            <div style="margin-top:8px;padding-top:8px;border-top:1px dashed currentColor;font-size:12px;">
              <strong>Local Preview OTP:</strong>
              <span id="localOtpPreviewValue" style="font-size:16px;font-weight:800;letter-spacing:3px;margin-left:6px;"><?= $previewOtpCode ?></span>
            </div>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <?php if ($pendingSignupRecord): ?>
        <form method="POST" action="register.php" class="auth-form" id="otpVerifyForm">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="verify_otp">
          <?php if ($inviteId): ?><input type="hidden" name="invite" value="<?= $inviteId ?>"><?php endif; ?>
          <?php if ($joinId): ?><input type="hidden" name="join" value="<?= $joinId ?>"><?php endif; ?>

          <label>
            <span class="auth-field-label">6-Digit Verification OTP</span>
            <div class="auth-input">
              <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg>
              <input type="text" name="otp_code" id="otpCodeInput" maxlength="6" pattern="[0-9]{6}" inputmode="numeric" placeholder="Enter 6-digit OTP" autocomplete="one-time-code" required>
            </div>
          </label>

          <button type="submit" class="auth-submit" id="verifyOtpSubmitBtn">
            Verify Email &amp; Create Account
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M14 7l5 5-5 5"/></svg>
          </button>
        </form>

        <div class="auth-options" style="margin-top:14px;">
          <form method="POST" action="register.php" style="display:inline;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="resend_otp">
            <button type="submit" class="text-button" id="resendOtpBtn">Resend 6-digit OTP</button>
          </form>
          <form method="POST" action="register.php" style="display:inline;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="cancel_otp">
            <button type="submit" class="text-button" id="cancelOtpBtn">Use a different email</button>
          </form>
        </div>
      <?php else: ?>
        <form method="POST" action="register.php" class="auth-form" id="authForm">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="start_register">
          <?php if ($inviteId): ?><input type="hidden" name="invite" value="<?= $inviteId ?>"><?php endif; ?>
          <?php if ($joinId): ?><input type="hidden" name="join" value="<?= $joinId ?>"><?php endif; ?>

          <label id="authNameGroup">
            <span class="auth-field-label">Full name</span>
            <div class="auth-input">
              <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>
              <input type="text" name="name" id="authName" value="<?= $nameVal ?>" placeholder="Your full name" autocomplete="name" required>
            </div>
          </label>

          <label>
            <span class="auth-field-label">Email address</span>
            <div class="auth-input">
              <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg>
              <input type="email" name="email" id="authEmail" value="<?= $emailVal ?>" placeholder="name@gmail.com" autocomplete="email" required>
            </div>
          </label>

          <label>
            <span class="auth-field-label">Password</span>
            <div class="auth-input">
              <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg>
              <input type="password" name="password" id="authPassword" minlength="8" placeholder="At least 8 characters" autocomplete="new-password" required>
              <button type="button" id="togglePwdBtn" onclick="StickyTheme.togglePassword('authPassword', this)" aria-label="Show password">
                <svg class="pwd-eye" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.5 12s3.5-6 9.5-6 9.5 6 9.5 6-3.5 6-9.5 6-9.5-6-9.5-6Z"/><circle cx="12" cy="12" r="2.5"/></svg>
                <svg class="pwd-eye-off" style="display:none;" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 3 18 18M10.5 6.2A9.7 9.7 0 0 1 12 6c6 0 9.5 6 9.5 6a15 15 0 0 1-2.1 2.7M6.2 6.2C3.8 7.8 2.5 12 2.5 12s3.5 6 9.5 6a9.8 9.8 0 0 0 3.1-.5M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>
              </button>
            </div>
            <span class="password-hint">Use 8 or more characters. We will send a 6-digit OTP to verify your email.</span>
          </label>

          <div class="auth-options" id="authTermsGroup">
            <label class="auth-check">
              <input type="checkbox" name="terms" id="authTerms" value="1" required>
              <span>I agree to the Terms and Privacy Policy</span>
            </label>
          </div>

          <button type="submit" class="auth-submit" id="authSubmitBtn">
            Send 6-digit verification code
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M14 7l5 5-5 5"/></svg>
          </button>
        </form>
      <?php endif; ?>

      <p class="auth-switch">
        Already have an account?
        <a href="login.php<?= $authQuery ?>"><button type="button">Sign in</button></a>
      </p>
    </div>
  </section>
</main>

<?php include __DIR__ . '/includes/footer.php'; ?>
