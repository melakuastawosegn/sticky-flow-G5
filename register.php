<?php
/**
 * StickyFlow Workspace Registration (WP-01 / Member 1)
 * Branch: feat/m1-auth | Spec: docs/work-packages/Member_1_Authentication_And_Workspace_Shell.pdf
 *
 * TODO (Member 1):
 *   Validate non-empty `name`, valid unique lowercase `email`, `password` >= 8 chars,
 *   and checked `terms`. Hash password via password_hash($password, PASSWORD_BCRYPT) (NFR-009),
 *   insert into `users`, set $_SESSION['stickyflow_user'], and PRG redirect to dashboard.php
 *   (or invitation_review.php?join=...). Return HTTP 400 on invalid input or duplicate email.
 */
require_once __DIR__ . '/config/database.php';

if (getAuthUser()) {
    redirect('dashboard.php');
}

$joinId = (int)($_REQUEST['join'] ?? 0);
$errorMsg = '';
$typedName = '';
$typedEmail = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $typedName = trim($_POST['name'] ?? '');
    $typedEmail = strtolower(trim($_POST['email'] ?? ''));

    // TODO (Member 1 / feat/m1-auth): Implement BCrypt registration INSERT into `users`
    http_response_code(501);
    $errorMsg = 'TODO (Member 1 / feat/m1-auth): Implement registration INSERT with PASSWORD_BCRYPT (FR-001).';
}

$pageTitle = 'StickyFlow • Create Workspace';
$hideTopbar = true;
include __DIR__ . '/includes/header.php';
?>

<main class="auth-page" id="view-register">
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
          <h3>Create your workspace</h3>
          <p>XAMPP Pure PHP Starter &bull; WP-01 (Member 1)</p>
        </div>
      </div>

      <?php if ($errorMsg !== ''): ?>
        <div class="auth-alert error" role="alert"><?= e($errorMsg) ?></div>
      <?php endif; ?>

      <form method="POST" action="register.php" style="display:flex; flex-direction:column; gap:14px;">
        <?php if ($joinId > 0): ?><input type="hidden" name="join" value="<?= $joinId ?>"><?php endif; ?>

        <label class="field">
          <span>Full name</span>
          <input type="text" name="name" id="signupName" required placeholder="Alex Morgan" value="<?= e($typedName) ?>">
        </label>

        <label class="field">
          <span>Work email</span>
          <input type="email" name="email" id="signupEmail" required placeholder="you@stickyflow.dev" value="<?= e($typedEmail) ?>">
        </label>

        <label class="field">
          <span>Password (min. 8 characters)</span>
          <div class="password-wrap">
            <input type="password" name="password" id="signupPassword" required minlength="8" placeholder="At least 8 characters">
            <button type="button" class="password-toggle" id="signupToggle" onclick="const inp=document.getElementById('signupPassword'); const isPass=inp.type==='password'; inp.type=isPass?'text':'password'; this.innerText=isPass?'Hide':'Show';">Show</button>
          </div>
        </label>

        <label class="checkbox-row">
          <input type="checkbox" name="terms" value="1" required>
          <span>I agree to the StickyFlow workspace Terms &amp; Collaboration Policy</span>
        </label>

        <button type="submit" class="button primary" style="height:44px; justify-content:center; font-size:14px;">Create Workspace Account &rarr;</button>
      </form>

      <div class="auth-divider"><span>Already have an account?</span></div>
      <a href="login.php<?= $joinId > 0 ? '?join=' . $joinId : '' ?>" class="button ghost" style="width:100%; height:42px; justify-content:center; text-decoration:none;">Sign in instead</a>
    </div>
  </div>
</main>

<?php include __DIR__ . '/includes/footer.php'; ?>
