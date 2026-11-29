<?php
require __DIR__ . '/bootstrap.php';

if (current_user()) { header('Location: index.php'); exit; }

$errors = [];
$name = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check($_POST['csrf'] ?? null)) {
        $errors[] = 'Session expired. Please try again.';
    }
    $name = trim($_POST['name'] ?? '');
    $email = strtolower(trim($_POST['email'] ?? ''));
    $password = $_POST['password'] ?? '';
    $confirm = $_POST['confirm'] ?? '';

    if ($name === '' || mb_strlen($name) > 100) $errors[] = 'Please enter your name.';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) $errors[] = 'Please enter a valid email address.';
    if (strlen($password) < 8) $errors[] = 'Password must be at least 8 characters.';
    if ($password !== $confirm) $errors[] = 'Passwords do not match.';

    if (!$errors) {
        $st = db()->prepare('SELECT id,is_verified FROM users WHERE email=?');
        $st->execute([$email]);
        $existing = $st->fetch();

        if ($existing && $existing['is_verified']) {
            $errors[] = 'This email is already registered. Please log in.';
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            if ($existing) {
                db()->prepare('UPDATE users SET name=?, password_hash=? WHERE id=?')->execute([$name, $hash, $existing['id']]);
                $uid = (int)$existing['id'];
            } else {
                db()->prepare('INSERT INTO users (name,email,password_hash) VALUES (?,?,?)')->execute([$name, $email, $hash]);
                $uid = (int)db()->lastInsertId();
            }
            $sent = issue_verification_code($uid, $email, $name);
            $_SESSION['pending_email'] = $email;
            flash($sent ? 'success' : 'error',
                $sent ? (DEMO_MODE ? 'Demo mode: your code is shown below.' : 'We sent a 6-digit code to ' . $email . '.')
                      : 'Account created, but the email could not be sent. Check SMTP settings in config.php, then press "Resend code".');
            header('Location: verify.php');
            exit;
        }
    }
}

auth_start('Create account');
foreach ($errors as $er) echo '<div class="alert alert-error">' . e($er) . '</div>';
?>
<form method="post" class="form-stack" autocomplete="off">
    <?= csrf_field() ?>
    <label>Full name<input type="text" name="name" value="<?= e($name) ?>" required maxlength="100"></label>
    <label>Email<input type="email" name="email" value="<?= e($email) ?>" required maxlength="150"></label>
    <label>Password (min 8 characters)<input type="password" name="password" required minlength="8"></label>
    <label>Confirm password<input type="password" name="confirm" required minlength="8"></label>
    <button class="btn btn-primary" type="submit">Sign up &amp; send code</button>
</form>
<p class="auth-foot">Already have an account? <a href="login.php">Log in</a></p>
<?php auth_end();
