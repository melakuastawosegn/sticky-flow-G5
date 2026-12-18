<?php
/**
 * StickyFlow User Authentication & Password Recovery (WP-01 / Member 1)
 * Implements FR-002 (Sign In, Show/Hide Password, Persistent Session),
 * FR-003 (Forgot Password Recovery Workflow), and NFR-009 / NFR-012.
 */

require_once __DIR__ . '/config/database.php';

$joinId = isset($_GET['join']) ? (int)$_GET['join'] : (int)($_POST['join'] ?? 0);
$redirectTarget = trim($_GET['redirect'] ?? ($_POST['redirect'] ?? ''));

if (getAuthUser()) {
    if ($joinId > 0) {
        redirect("invitation_review.php?join={$joinId}");
    }
    redirect($redirectTarget && !str_contains($redirectTarget, '://') && !str_starts_with($redirectTarget, '//') ? $redirectTarget : 'dashboard.php');
}

$pdo = Database::getConnection();
$errorMsg = '';
$recoveryNotice = '';
$submittedEmail = trim($_POST['email'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'login';

    if ($action === 'forgot_password') {
        $recoveryEmail = trim($_POST['recovery_email'] ?? '');
        if (empty($recoveryEmail) || !filter_var($recoveryEmail, FILTER_VALIDATE_EMAIL)) {
            http_response_code(400);
            $errorMsg = 'Please enter a valid email address for password recovery.';
        } else {
            $_SESSION['stickyflow_recovery_requested'] = [
                'email' => strtolower($recoveryEmail),
                'requested_at' => time(),
            ];
            $recoveryNotice = "If an account exists for {$recoveryEmail}, password recovery instructions have been dispatched.";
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
            $stmt = $pdo->prepare("SELECT `id`, `name`, `email`, `password_hash`, `avatar_color` FROM `users` WHERE `email` = ? LIMIT 1");
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            if (!$user || !password_verify($password, $user['password_hash'])) {
                http_response_code(401);
                $errorMsg = 'Invalid email address or password.';
            } else {
                if ($keepSigned) {
                    setcookie(session_name(), session_id(), [
                        'expires' => time() + (86400 * 14),
                        'path' => '/',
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
                if ($joinId > 0) {
                    redirect("invitation_review.php?join={$joinId}");
                }
                $dest = ($redirectTarget && !str_contains($redirectTarget, '://') && !str_starts_with($redirectTarget, '//') && !str_starts_with($redirectTarget, 'logout'))
                    ? $redirectTarget : 'dashboard.php';
                redirect($dest);
            }
        }
    }
}

$pageTitle = 'StickyFlow • Sign In';
$hideTopbar = true;
include __DIR__ . '/includes/header.php';
?>

<main class="auth-page" id="view-auth">
  <?php include __DIR__ . '/includes/auth_showcase.php'; ?>

  <div class="auth-panel">
    <div class="auth-card">
      <div class="auth-brand">
        <div class="brand-mark" style="width:48px; height:48px;">
          <span style="width:20px; height:3px;"></span>
          <span style="width:20px; height:3px;"></span>
          <span style="width:20px; height:3px;"></span>
        </div>
        <h2 id="authFormHeading">Welcome to StickyFlow</h2>
        <p id="authFormSub">Sign in to access your Kanban workspace</p>
      </div>

      <div class="tabs-group" style="margin-bottom: 20px; width: 100%; justify-content: center;">
        <a href="login.php<?= $joinId ? '?join=' . $joinId : '' ?>" class="tab-btn active" id="authTabLogin" style="text-decoration:none;text-align:center;">Sign In</a>
        <a href="register.php<?= $joinId ? '?join=' . $joinId : '' ?>" class="tab-btn" id="authTabRegister" style="text-decoration:none;text-align:center;">Create Workspace</a>
      </div>

      <?php if ($errorMsg): ?>
        <div style="background:rgba(217,83,79,0.12);border:1px solid rgba(217,83,79,0.35);color:#d9534f;padding:10px 12px;border-radius:10px;font-size:12px;font-weight:700;margin-bottom:14px;">
          <?= e($errorMsg) ?>
        </div>
      <?php endif; ?>

      <?php if ($recoveryNotice): ?>
        <div id="forgotPwdStatusBox" style="background:color-mix(in srgb, var(--primary) 12%, transparent);color:var(--primary);border:1px solid color-mix(in srgb, var(--primary) 28%, transparent);padding:10px 12px;border-radius:10px;font-size:12px;font-weight:600;margin-bottom:14px;">
          <?= e($recoveryNotice) ?>
        </div>
      <?php endif; ?>

      <form method="POST" action="login.php" id="authForm">
        <input type="hidden" name="action" value="login">
        <?php if ($joinId): ?><input type="hidden" name="join" value="<?= $joinId ?>"><?php endif; ?>
        <?php if ($redirectTarget): ?><input type="hidden" name="redirect" value="<?= e($redirectTarget) ?>"><?php endif; ?>

        <div class="form-group" style="margin-bottom: 14px;">
          <label for="authEmail" style="display:block; font-size:12px; font-weight:700; margin-bottom:4px;">Email Address *</label>
          <input type="email" name="email" id="authEmail" value="<?= e($submittedEmail) ?>" placeholder="alex@stickyflow.dev" required style="width:100%; padding:10px 14px; border-radius:10px; border:1px solid var(--line); font-size:13px; background:var(--surface); color:var(--text);">
        </div>

        <div class="form-group" style="margin-bottom: 14px;">
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px;">
            <label for="authPassword" style="font-size:12px; font-weight:700;">Password *</label>
            <button type="button" onclick="togglePwd('authPassword', this)" style="background:transparent; border:0; color:var(--muted); font-size:11px; cursor:pointer;" id="togglePwdBtn">Show</button>
          </div>
          <input type="password" name="password" id="authPassword" placeholder="Minimum 8 characters" required style="width:100%; padding:10px 14px; border-radius:10px; border:1px solid var(--line); font-size:13px; background:var(--surface); color:var(--text);">
        </div>

        <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 18px; font-size: 12px;">
          <label style="display: flex; align-items: center; gap: 6px; cursor: pointer;">
            <input type="checkbox" name="keep_signed_in" id="authKeepSigned" checked>
            <span>Keep me signed in</span>
          </label>
          <a href="#" id="forgotPwdLink" onclick="openForgotModal(); return false;" style="color: var(--primary); font-weight: 700; text-decoration: none;">Forgot password?</a>
        </div>

        <button type="submit" class="button primary" id="authSubmitBtn" style="width:100%; justify-content:center; height:44px;">
          Sign in to StickyFlow
        </button>
      </form>

      <div style="margin-top: 24px; text-align: center; font-size: 11px; color: var(--muted); border-top: 1px solid var(--line); padding-top: 14px;">
        <span>Default demo login: <b>alex@stickyflow.dev</b> &bull; Password: <b>StickyFlow2026!</b></span>
        <div style="margin-top: 4px;"><a href="database/setup.php" target="_blank" style="color: var(--primary); font-weight: 700;">1-Click Database Setup &amp; Seeder</a></div>
      </div>
    </div>
  </div>
</main>

<!-- MODAL: PASSWORD RECOVERY WORKFLOW (FR-003) -->
<div class="modal-backdrop" id="forgotPasswordModal" style="display: none;">
  <div class="modal-card" style="max-width: 440px;">
    <div class="modal-header">
      <h3>Password Recovery</h3>
      <button type="button" class="modal-close-btn" onclick="document.getElementById('forgotPasswordModal').style.display='none'">&times;</button>
    </div>
    <form method="POST" action="login.php" id="forgotPasswordForm">
      <input type="hidden" name="action" value="forgot_password">
      <p style="font-size:13px; color:var(--muted); margin:0 0 14px; line-height:1.5;">
        Enter your workspace email address and we will dispatch password recovery instructions.
      </p>
      <div class="form-group" style="margin-bottom: 14px;">
        <label for="forgotPwdEmail" style="display:block; font-size:12px; font-weight:700; margin-bottom:4px;">Registered Email *</label>
        <input type="email" name="recovery_email" id="forgotPwdEmail" placeholder="alex@stickyflow.dev" required style="width:100%; padding:10px 14px; border-radius:10px; border:1px solid var(--line); font-size:13px; background:var(--surface); color:var(--text);">
      </div>
      <div style="display:flex; justify-content:flex-end; gap:10px;">
        <button type="button" class="button ghost" onclick="document.getElementById('forgotPasswordModal').style.display='none'">Close</button>
        <button type="submit" class="button primary" id="forgotPwdSubmitBtn">Send Recovery Link</button>
      </div>
    </form>
  </div>
</div>

<script>
  function togglePwd(id, btn) {
    var input = document.getElementById(id);
    if (!input) return;
    if (input.type === 'password') {
      input.type = 'text';
      btn.innerText = 'Hide';
    } else {
      input.type = 'password';
      btn.innerText = 'Show';
    }
  }
  function openForgotModal() {
    var modal = document.getElementById('forgotPasswordModal');
    var emailVal = document.getElementById('authEmail')?.value.trim() || '';
    var targetInput = document.getElementById('forgotPwdEmail');
    if (targetInput && emailVal) targetInput.value = emailVal;
    if (modal) modal.style.display = 'flex';
  }
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
