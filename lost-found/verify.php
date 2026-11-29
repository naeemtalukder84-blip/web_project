<?php
require __DIR__ . '/bootstrap.php';

$email = $_SESSION['pending_email'] ?? '';
if ($email === '') { header('Location: login.php'); exit; }

$st = db()->prepare('SELECT * FROM users WHERE email=?');
$st->execute([$email]);
$user = $st->fetch();
if (!$user) { unset($_SESSION['pending_email']); header('Location: register.php'); exit; }
if ($user['is_verified']) { header('Location: login.php'); exit; }

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check($_POST['csrf'] ?? null)) {
        $error = 'Session expired. Please try again.';
    } elseif (($_POST['action'] ?? '') === 'resend') {
        $wait = RESEND_COOLDOWN_SECONDS - (time() - strtotime((string)$user['last_sent_at']));
        if ($wait > 0) {
            $error = "Please wait $wait seconds before requesting a new code.";
        } else {
            $ok = issue_verification_code((int)$user['id'], $email, $user['name']);
            flash($ok ? 'success' : 'error', $ok ? 'A new code has been sent.' : 'Email could not be sent. Check SMTP settings in config.php.');
            header('Location: verify.php');
            exit;
        }
    } else {
        $code = preg_replace('/\D/', '', $_POST['code'] ?? '');
        if ((int)$user['verify_attempts'] >= MAX_CODE_ATTEMPTS) {
            $error = 'Too many wrong attempts. Please request a new code.';
        } elseif (!$user['verify_expires'] || strtotime($user['verify_expires']) < time()) {
            $error = 'This code has expired. Please request a new one.';
        } elseif (strlen($code) === 6 && hash_equals($user['verify_code_hash'], hash('sha256', $code))) {
            db()->prepare('UPDATE users SET is_verified=1, verify_code_hash=NULL, verify_expires=NULL WHERE id=?')->execute([$user['id']]);
            unset($_SESSION['pending_email'], $_SESSION['demo_code']);
            flash('success', 'Email verified! You can now log in.');
            header('Location: login.php');
            exit;
        } else {
            db()->prepare('UPDATE users SET verify_attempts=verify_attempts+1 WHERE id=?')->execute([$user['id']]);
            $left = MAX_CODE_ATTEMPTS - ((int)$user['verify_attempts'] + 1);
            $error = 'Incorrect code. Attempts left: ' . max(0, $left) . '.';
        }
    }
}

auth_start('Verify your email');
if ($error) echo '<div class="alert alert-error">' . e($error) . '</div>';
?>
<p class="muted">Enter the 6-digit code sent to <b><?= e($email) ?></b>.</p>
<?php if (DEMO_MODE && !empty($_SESSION['demo_code'])): ?>
    <div class="alert alert-info">DEMO MODE (SMTP not configured) &mdash; your code is <b><?= e($_SESSION['demo_code']) ?></b></div>
<?php endif; ?>
<form method="post" class="form-stack">
    <?= csrf_field() ?>
    <input class="code-input" type="text" name="code" inputmode="numeric" pattern="\d{6}" maxlength="6" placeholder="000000" required autofocus>
    <button class="btn btn-primary" type="submit">Verify</button>
</form>
<form method="post" class="inline-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="resend">
    <button class="link-btn" type="submit">Resend code</button>
</form>
<p class="auth-foot"><a href="login.php">Back to login</a></p>
<?php auth_end();
