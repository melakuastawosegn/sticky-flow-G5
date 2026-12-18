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

$pageTitle = 'StickyFlow • Create Workspace';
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
        <h2 id="authFormHeading">Create your workspace</h2>
        <p id="authFormSub">Set up an account to manage your projects</p>
      </div>

      <div class="tabs-group" style="margin-bottom: 20px; width: 100%; justify-content: center;">
        <a href="login.php<?= $joinId ? '?join=' . $joinId : '' ?>" class="tab-btn" id="authTabLogin" style="text-decoration:none;text-align:center;">Sign In</a>
        <a href="register.php<?= $joinId ? '?join=' . $joinId : '' ?>" class="tab-btn active" id="authTabRegister" style="text-decoration:none;text-align:center;">Create Workspace</a>
      </div>

      <?php if ($errorMsg): ?>
        <div style="background:rgba(217,83,79,0.12);border:1px solid rgba(217,83,79,0.35);color:#d9534f;padding:10px 12px;border-radius:10px;font-size:12px;font-weight:700;margin-bottom:14px;">
          <?= e($errorMsg) ?>
        </div>
      <?php endif; ?>

      <form method="POST" action="register.php" id="authForm">
        <?php if ($joinId): ?><input type="hidden" name="join" value="<?= $joinId ?>"><?php endif; ?>

        <div class="form-group" id="authNameGroup" style="margin-bottom: 14px;">
          <label for="authName" style="display:block; font-size:12px; font-weight:700; margin-bottom:4px;">Full Name *</label>
          <input type="text" name="name" id="authName" value="<?= e($nameVal) ?>" placeholder="e.g. Alex Morgan" required style="width:100%; padding:10px 14px; border-radius:10px; border:1px solid var(--line); font-size:13px; background:var(--surface); color:var(--text);">
        </div>

        <div class="form-group" style="margin-bottom: 14px;">
          <label for="authEmail" style="display:block; font-size:12px; font-weight:700; margin-bottom:4px;">Email Address *</label>
          <input type="email" name="email" id="authEmail" value="<?= e($emailVal) ?>" placeholder="alex@stickyflow.dev" required style="width:100%; padding:10px 14px; border-radius:10px; border:1px solid var(--line); font-size:13px; background:var(--surface); color:var(--text);">
        </div>

        <div class="form-group" style="margin-bottom: 14px;">
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px;">
            <label for="authPassword" style="font-size:12px; font-weight:700;">Password *</label>
            <button type="button" onclick="var i=document.getElementById('authPassword'); i.type=i.type==='password'?'text':'password'; this.innerText=i.type==='text'?'Hide':'Show';" style="background:transparent; border:0; color:var(--muted); font-size:11px; cursor:pointer;" id="togglePwdBtn">Show</button>
          </div>
          <input type="password" name="password" id="authPassword" minlength="8" placeholder="Minimum 8 characters" required style="width:100%; padding:10px 14px; border-radius:10px; border:1px solid var(--line); font-size:13px; background:var(--surface); color:var(--text);">
        </div>

        <div id="authTermsGroup" style="margin-bottom: 18px; font-size: 12px; color: var(--muted);">
          <label style="display: flex; align-items: center; gap: 6px; cursor: pointer;">
            <input type="checkbox" name="terms" id="authTerms" value="1" required>
            <span>I agree to the Terms of Service &amp; Privacy Policy</span>
          </label>
        </div>

        <button type="submit" class="button primary" id="authSubmitBtn" style="width:100%; justify-content:center; height:44px;">
          Create my account
        </button>
      </form>
    </div>
  </div>
</main>

<?php include __DIR__ . '/includes/footer.php'; ?>
