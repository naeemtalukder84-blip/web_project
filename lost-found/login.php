<?php
require __DIR__ . '/bootstrap.php';

if (current_user()) { header('Location: index.php'); exit; }

$error = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = strtolower(trim($_POST['email'] ?? ''));
    $password = $_POST['password'] ?? '';

    if (!csrf_check($_POST['csrf'] ?? null)) {
        $error = 'Session expired. Please try again.';
    } else {
        $st = db()->prepare('SELECT * FROM users WHERE email=?');
        $st->execute([$email]);
        $user = $st->fetch();

        if (!$user || !password_verify($password, $user['password_hash'])) {
            $error = 'Incorrect email or password.';
        } elseif (!$user['is_verified']) {
            $_SESSION['pending_email'] = $email;
            $cooldownOver = time() - strtotime((string)$user['last_sent_at']) >= RESEND_COOLDOWN_SECONDS;
            if ($cooldownOver) {
                issue_verification_code((int)$user['id'], $email, $user['name']);
            }
            flash('info', 'Please verify your email first. Enter the code we sent you.');
            header('Location: verify.php');
            exit;
        } else {
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int)$user['id'];
            header('Location: index.php');
            exit;
        }
    }
}

auth_start('Log in');
if ($error) echo '<div class="alert alert-error">' . e($error) . '</div>';
?>
<form method="post" class="form-stack">
    <?= csrf_field() ?>
    <label>Email<input type="email" name="email" value="<?= e($email) ?>" required></label>
    <label>Password<input type="password" name="password" required></label>
    <button class="btn btn-primary" type="submit">Log in</button>
</form>
<p class="auth-foot">New here? <a href="register.php">Create an account</a></p>
<?php auth_end();
