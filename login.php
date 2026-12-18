<?php
/**
 * StickyFlow Sign In & Password Recovery (WP-01 / Member 1)
 * Branch: feat/m1-auth | Spec: docs/work-packages/Member_1_Authentication_And_Workspace_Shell.pdf
 *
 * TODO (Member 1):
 *   1. Handle POST action="login": validate non-empty email & password, fetch `users` via PDO,
 *      verify PASSWORD_BCRYPT hash with password_verify() (HTTP 401 on invalid credentials),
 *      handle optional `keep_signed_in` persistent session cookie, populate $_SESSION['stickyflow_user'],
 *      set flash message, and PRG redirect to dashboard.php (or invitation_review.php?join=...).
 *   2. Handle POST action="forgot_password": validate `recovery_email` via FILTER_VALIDATE_EMAIL
 *      (HTTP 400 on invalid format), record recovery timestamp/flash notice.
 */
require_once __DIR__ . '/config/database.php';

if (getAuthUser()) {
    $joinId = isset($_GET['join']) ? (int)$_GET['join'] : 0;
    redirect($joinId > 0 ? "invitation_review.php?join={$joinId}" : 'dashboard.php');
}

$joinId = (int)($_REQUEST['join'] ?? 0);
$redirectTarget = trim($_REQUEST['redirect'] ?? '');
$errorMsg = '';
$recoveryMsg = '';
$typedEmail = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'login';
    $typedEmail = strtolower(trim($_POST['email'] ?? ''));

    // TODO (Member 1 / feat/m1-auth): Replace stub notice below with real PDO `users` + password_verify() authentication
    http_response_code(501);
    $errorMsg = 'TODO (Member 1 / feat/m1-auth): Wire POST ' . $action . ' to MySQL `users` table (FR-002 / FR-003).';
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
        <div>
          <h3>Sign in to StickyFlow</h3>
          <p>XAMPP Pure PHP Starter &bull; WP-01 (Member 1)</p>
        </div>
      </div>

      <?php if ($errorMsg !== ''): ?>
        <div class="auth-alert error" role="alert"><?= e($errorMsg) ?></div>
      <?php endif; ?>

      <form method="POST" action="login.php" style="display:flex; flex-direction:column; gap:14px;">
        <input type="hidden" name="action" value="login">
        <?php if ($joinId > 0): ?><input type="hidden" name="join" value="<?= $joinId ?>"><?php endif; ?>
        <?php if ($redirectTarget !== ''): ?><input type="hidden" name="redirect" value="<?= e($redirectTarget) ?>"><?php endif; ?>

        <label class="field">
          <span>Email address</span>
          <input type="email" name="email" id="loginEmail" required autocomplete="email" placeholder="alex@stickyflow.dev" value="<?= e($typedEmail) ?>">
        </label>

        <label class="field">
          <div style="display:flex; justify-content:space-between; align-items:center;">
            <span>Password</span>
            <a href="#forgot" onclick="document.getElementById('forgotPasswordModal').style.display='flex'; return false;" style="font-size:12px; color:var(--primary); font-weight:700; text-decoration:none;">Forgot password?</a>
          </div>
          <div class="password-wrap">
            <input type="password" name="password" id="loginPassword" required autocomplete="current-password" placeholder="Enter your password">
            <button type="button" class="password-toggle" id="loginToggle" onclick="const inp=document.getElementById('loginPassword'); const isPass=inp.type==='password'; inp.type=isPass?'text':'password'; this.innerText=isPass?'Hide':'Show';">Show</button>
          </div>
        </label>

        <label class="checkbox-row">
          <input type="checkbox" name="keep_signed_in" value="1">
          <span>Keep me signed in for 14 days</span>
        </label>

        <button type="submit" class="button primary" style="height:44px; justify-content:center; font-size:14px;">Sign in to Workspace &rarr;</button>
      </form>

      <div class="auth-divider"><span>New to StickyFlow?</span></div>
      <a href="register.php<?= $joinId > 0 ? '?join=' . $joinId : '' ?>" class="button ghost" style="width:100%; height:42px; justify-content:center; text-decoration:none;">Create a workspace account</a>

      <div class="note-card" style="margin-top:16px; background:var(--surface-soft); padding:12px 14px; border-radius:12px; font-size:12px; color:var(--muted);">
        <strong>Seeded accounts after setup:</strong> <code>alex@stickyflow.dev</code> / <code>StickyFlow2026!</code>
      </div>
    </div>
  </div>
</main>

<!-- Password Recovery Modal (#forgotPasswordModal, FR-003) -->
<div class="modal-backdrop" id="forgotPasswordModal" style="display: none;">
  <div class="modal-dialog" style="max-width:440px;">
    <div class="modal-header">
      <div>
        <h3 style="margin:0;">Reset your password</h3>
        <p style="margin:4px 0 0; color:var(--muted); font-size:13px;">Enter your workspace email to trigger password recovery.</p>
      </div>
      <button type="button" class="modal-close" onclick="document.getElementById('forgotPasswordModal').style.display='none'">&times;</button>
    </div>
    <form method="POST" action="login.php" style="display:flex; flex-direction:column; gap:14px;">
      <input type="hidden" name="action" value="forgot_password">
      <label class="field">
        <span>Workspace email</span>
        <input type="email" name="recovery_email" required placeholder="alex@stickyflow.dev">
      </label>
      <div class="modal-actions">
        <button type="button" class="button ghost" onclick="document.getElementById('forgotPasswordModal').style.display='none'">Cancel</button>
        <button type="submit" class="button primary">Send Recovery Link</button>
      </div>
    </form>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
