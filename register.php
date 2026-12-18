<?php
/**
 * StickyFlow User Registration Page (WP-01 / Member 1)
 * Implements FR-001 (Name, Unique Email, Password >= 8 chars, Terms Accepted) & NFR-009.
 */

require_once __DIR__ . '/config/database.php';

$joinId = isset($_GET['join']) ? (int)$_GET['join'] : (int)($_POST['join'] ?? 0);

if (getAuthUser()) {
    redirect($joinId > 0 ? "invitation_review.php?join={$joinId}" : 'dashboard.php');
}

$pdo = Database::getConnection();
$errorMsg = '';
$nameVal = trim($_POST['name'] ?? '');
$emailVal = trim($_POST['email'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfOrFail('register.php', 'Back to Create Account');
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
        $stmtCheck = $pdo->prepare("SELECT `id` FROM `users` WHERE `email` = ?");
        $stmtCheck->execute([strtolower($emailVal)]);
        if ($stmtCheck->fetch()) {
            http_response_code(400);
            $errorMsg = 'An account with this email address already exists.';
        } else {
            $hash = password_hash($password, PASSWORD_BCRYPT);
            $colors = ['#235c47', '#5795d6', '#a575ca', '#eeaf48', '#5ca980'];
            $avatarColor = $colors[array_rand($colors)];

            $stmt = $pdo->prepare("INSERT INTO `users` (`name`, `email`, `password_hash`, `avatar_color`) VALUES (?, ?, ?, ?)");
            $stmt->execute([$nameVal, strtolower($emailVal), $hash, $avatarColor]);
            $newId = (int)$pdo->lastInsertId();

            session_regenerate_id(true);
            unset($_SESSION['stickyflow_csrf']);
            csrfToken();
            $_SESSION['stickyflow_user'] = [
                'id' => $newId,
                'name' => $nameVal,
                'email' => strtolower($emailVal),
                'avatar_color' => $avatarColor,
            ];

            setFlash('Account created successfully! Welcome to StickyFlow.', 'success');
            redirect($joinId > 0 ? "invitation_review.php?join={$joinId}" : 'dashboard.php');
        }
    }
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
        <div class="brand-mark"><span></span><span></span><span></span></div>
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
        <h2 id="authFormHeading">Create your workspace</h2>
        <p id="authFormSub">Start organizing your ideas in just a few seconds.</p>
      </div>

      <div class="auth-tabs">
        <a href="login.php<?= $joinId ? '?join=' . $joinId : '' ?>" style="display:contents;">
          <button type="button" id="authTabLogin">Sign in</button>
        </a>
        <a href="register.php<?= $joinId ? '?join=' . $joinId : '' ?>" style="display:contents;">
          <button type="button" class="active" id="authTabRegister">Create account</button>
        </a>
      </div>

      <?php if ($errorMsg): ?>
        <div class="auth-alert error" role="alert"><?= e($errorMsg) ?></div>
      <?php endif; ?>

      <form method="POST" action="register.php" class="auth-form" id="authForm">
        <?= csrfField() ?>
        <?php if ($joinId): ?><input type="hidden" name="join" value="<?= $joinId ?>"><?php endif; ?>

        <label id="authNameGroup">
          <span>Full name</span>
          <div class="auth-input">
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>
            <input type="text" name="name" id="authName" value="<?= e($nameVal) ?>" placeholder="Alex Morgan" autocomplete="name" required>
          </div>
        </label>

        <label>
          <span>Email address</span>
          <div class="auth-input">
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg>
            <input type="email" name="email" id="authEmail" value="<?= e($emailVal) ?>" placeholder="alex@stickyflow.dev" autocomplete="email" required>
          </div>
        </label>

        <label>
          <span>Password</span>
          <div class="auth-input">
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg>
            <input type="password" name="password" id="authPassword" minlength="8" placeholder="At least 8 characters" autocomplete="new-password" required>
            <button type="button" id="togglePwdBtn" onclick="toggleRegPwd('authPassword', this)" aria-label="Show password">
              <svg class="pwd-eye" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.5 12s3.5-6 9.5-6 9.5 6 9.5 6-3.5 6-9.5 6-9.5-6-9.5-6Z"/><circle cx="12" cy="12" r="2.5"/></svg>
              <svg class="pwd-eye-off" style="display:none;" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 3 18 18M10.5 6.2A9.7 9.7 0 0 1 12 6c6 0 9.5 6 9.5 6a15 15 0 0 1-2.1 2.7M6.2 6.2C3.8 7.8 2.5 12 2.5 12s3.5 6 9.5 6a9.8 9.8 0 0 0 3.1-.5M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>
            </button>
          </div>
          <span class="password-hint">Use 8 or more characters for your password.</span>
        </label>

        <div class="auth-options" id="authTermsGroup">
          <label class="auth-check">
            <input type="checkbox" name="terms" id="authTerms" value="1" required>
            <span>I agree to the Terms and Privacy Policy</span>
          </label>
        </div>

        <button type="submit" class="auth-submit" id="authSubmitBtn">
          Create my account
          <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M14 7l5 5-5 5"/></svg>
        </button>
      </form>

      <p class="auth-switch">
        Already have an account?
        <a href="login.php<?= $joinId ? '?join=' . $joinId : '' ?>"><button type="button">Sign in</button></a>
      </p>
    </div>
  </section>
</main>

<script>
  function toggleRegPwd(id, btn) {
    var input = document.getElementById(id);
    if (!input) return;
    var showing = input.type === 'text';
    input.type = showing ? 'password' : 'text';
    btn.setAttribute('aria-label', showing ? 'Show password' : 'Hide password');
    var eye = btn.querySelector('.pwd-eye');
    var eyeOff = btn.querySelector('.pwd-eye-off');
    if (eye && eyeOff) {
      eye.style.display = showing ? 'block' : 'none';
      eyeOff.style.display = showing ? 'none' : 'block';
    }
  }
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
