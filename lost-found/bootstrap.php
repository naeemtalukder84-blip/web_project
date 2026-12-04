<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
require __DIR__ . '/lib/Smtp.php';

session_start();
date_default_timezone_set(APP_TZ);

const CATEGORIES = ['ID Cards', 'Electronics', 'Books', 'Keys', 'Others'];

function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/** PDO connection. Creates the database, tables and seed data on first run. */
function db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    $opts = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    try {
        $boot = new PDO('mysql:host=' . DB_HOST . ';charset=utf8mb4', DB_USER, DB_PASS, $opts);
        $boot->exec('CREATE DATABASE IF NOT EXISTS `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, $opts);
    } catch (PDOException $ex) {
        http_response_code(500);
        exit('<h2>Database connection failed</h2><p>Start <b>MySQL</b> in the XAMPP Control Panel and check config.php.</p><pre>'
            . e($ex->getMessage()) . '</pre>');
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        email VARCHAR(150) NOT NULL UNIQUE,
        password_hash VARCHAR(255) NOT NULL,
        is_verified TINYINT(1) NOT NULL DEFAULT 0,
        verify_code_hash CHAR(64) NULL,
        verify_expires DATETIME NULL,
        verify_attempts INT NOT NULL DEFAULT 0,
        last_sent_at DATETIME NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB");

    $pdo->exec("CREATE TABLE IF NOT EXISTS items (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NULL,
        report_type ENUM('Lost','Found') NOT NULL,
        title VARCHAR(150) NOT NULL,
        category ENUM('ID Cards','Electronics','Books','Keys','Others') NOT NULL,
        location VARCHAR(150) NOT NULL,
        description TEXT,
        reporter_name VARCHAR(100) NOT NULL,
        contact_info VARCHAR(100) NOT NULL,
        status ENUM('Active','Claimed') NOT NULL DEFAULT 'Active',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB");

    // Upgrade older installs: private verification detail for matching claims
    if (!$pdo->query("SHOW COLUMNS FROM items LIKE 'secret_detail'")->fetch()) {
        $pdo->exec('ALTER TABLE items ADD COLUMN secret_detail TEXT NULL AFTER description');
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS claims (
        id INT AUTO_INCREMENT PRIMARY KEY,
        item_id INT NOT NULL,
        claimant_id INT NOT NULL,
        message TEXT NOT NULL,
        status ENUM('Matched','Rejected') NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (item_id) REFERENCES items(id) ON DELETE CASCADE,
        FOREIGN KEY (claimant_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB");

    $pdo->exec("CREATE TABLE IF NOT EXISTS images (
        id INT AUTO_INCREMENT PRIMARY KEY,
        item_id INT NULL,
        claim_id INT NULL,
        filename VARCHAR(80) NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (item_id) REFERENCES items(id) ON DELETE CASCADE,
        FOREIGN KEY (claim_id) REFERENCES claims(id) ON DELETE CASCADE
    ) ENGINE=InnoDB");

    if ((int)$pdo->query('SELECT COUNT(*) FROM items')->fetchColumn() === 0) {
        $seed = [
            ['Found', 'Student ID Card', 'ID Cards', 'Canteen', 'Blue lanyard, CSE department student ID card found on a table.', 'Rahim Uddin', '01711-000001', 'Active', 5],
            ['Lost', 'Scientific Calculator (Casio fx-991)', 'Electronics', 'CSE Building Room 405', 'Black Casio calculator with a name sticker on the back.', 'Nusrat Jahan', '01811-000002', 'Active', 4],
            ['Found', 'Black Keychain', 'Keys', 'Central Library', 'Three keys on a black keychain with a small torch.', 'Tanvir Hasan', '01911-000003', 'Active', 3],
            ['Lost', 'Data Structures Book', 'Books', 'Central Library', 'Textbook with a yellow cover and notes on the first pages.', 'Sadia Islam', '2021-1-60-045', 'Active', 2],
            ['Found', 'Wireless Earbuds Case', 'Electronics', 'Auditorium Lobby', 'White earbuds charging case, no earbuds inside.', 'Imran Khan', '01611-000005', 'Claimed', 6],
            ['Lost', 'Blue Umbrella', 'Others', 'Bus Stop near Main Gate', 'Large blue umbrella with a wooden handle.', 'Mim Akter', '01511-000006', 'Active', 1],
        ];
        $st = $pdo->prepare('INSERT INTO items (report_type,title,category,location,description,reporter_name,contact_info,status,created_at)
                             VALUES (?,?,?,?,?,?,?,?, DATE_SUB(NOW(), INTERVAL ? HOUR))');
        foreach ($seed as $row) {
            $st->execute($row);
        }
    }
    return $pdo;
}

/* ---------- CSRF ---------- */
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_check(?string $token): bool
{
    return is_string($token) && isset($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

/* ---------- Auth helpers ---------- */
function current_user(): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    $st = db()->prepare('SELECT id,name,email FROM users WHERE id=? AND is_verified=1');
    $st->execute([$_SESSION['user_id']]);
    return $st->fetch() ?: null;
}

function require_login(): array
{
    $user = current_user();
    if (!$user) {
        header('Location: login.php');
        exit;
    }
    return $user;
}

function flash(string $type, string $msg): void
{
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg];
}

function take_flash(): ?array
{
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

/* ---------- Verification code + email ---------- */
function issue_verification_code(int $userId, string $email, string $name): bool
{
    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $expires = date('Y-m-d H:i:s', time() + CODE_TTL_MINUTES * 60);
    db()->prepare('UPDATE users SET verify_code_hash=?, verify_expires=?, verify_attempts=0, last_sent_at=? WHERE id=?')
        ->execute([hash('sha256', $code), $expires, date('Y-m-d H:i:s'), $userId]);

    $subject = 'Your verification code: ' . $code;
    $text = "Hi $name,\n\nYour Campus Lost & Found verification code is: $code\n"
          . "It expires in " . CODE_TTL_MINUTES . " minutes.\n\nIf you did not sign up, ignore this email.";
    $html = '<div style="font-family:Arial,sans-serif;max-width:480px;margin:auto;padding:24px;border:1px solid #e5e7eb;border-radius:12px">'
          . '<h2 style="margin-top:0;color:#4f46e5">Campus Lost &amp; Found</h2>'
          . '<p>Hi ' . e($name) . ',</p><p>Use this code to verify your email address:</p>'
          . '<p style="font-size:32px;letter-spacing:8px;font-weight:bold;text-align:center;background:#eef2ff;padding:14px;border-radius:8px">' . $code . '</p>'
          . '<p style="color:#6b7280;font-size:13px">Expires in ' . CODE_TTL_MINUTES . ' minutes. If you did not sign up, ignore this email.</p></div>';

    if (DEMO_MODE) {
        @file_put_contents(__DIR__ . '/storage/mail_log.txt',
            '[' . date('c') . "] To: $email | Code: $code\n", FILE_APPEND);
        $_SESSION['demo_code'] = $code;
        return true;
    }

    try {
        (new SimpleSmtp())->send($email, $subject, $html, $text);
        return true;
    } catch (Throwable $ex) {
        @file_put_contents(__DIR__ . '/storage/mail_error.log', '[' . date('c') . '] ' . $ex->getMessage() . "\n", FILE_APPEND);
        return false;
    }
}

/* ---------- General mail helpers ---------- */
function app_url(): string
{
    if (APP_URL !== '') {
        return rtrim(APP_URL, '/');
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')
        . rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
}

function mail_layout(string $title, string $innerHtml): string
{
    return '<div style="font-family:Arial,sans-serif;max-width:520px;margin:auto;padding:24px;border:1px solid #e5e7eb;border-radius:12px">'
         . '<h2 style="margin-top:0;color:#4f46e5">' . e($title) . '</h2>' . $innerHtml
         . '<p style="color:#9ca3af;font-size:12px;margin-top:24px">Campus Lost &amp; Found Portal</p></div>';
}

/** Send many emails (one SMTP connection). Demo mode just logs them. */
function send_mail_batch(array $messages): void
{
    if (!$messages) {
        return;
    }
    if (DEMO_MODE) {
        foreach ($messages as $m) {
            @file_put_contents(__DIR__ . '/storage/mail_log.txt',
                '[' . date('c') . '] To: ' . $m['to'] . ' | Subject: ' . $m['subject'] . "\n" . $m['text'] . "\n----\n", FILE_APPEND);
        }
        return;
    }
    try {
        [$sent, $errors] = (new SimpleSmtp())->sendBatch($messages);
        foreach ($errors as $err) {
            @file_put_contents(__DIR__ . '/storage/mail_error.log', '[' . date('c') . '] ' . $err . "\n", FILE_APPEND);
        }
    } catch (Throwable $ex) {
        @file_put_contents(__DIR__ . '/storage/mail_error.log', '[' . date('c') . '] ' . $ex->getMessage() . "\n", FILE_APPEND);
    }
}

function send_mail(string $to, string $subject, string $html, string $text): void
{
    send_mail_batch([['to' => $to, 'subject' => $subject, 'html' => $html, 'text' => $text]]);
}

/** Email every verified user (except the poster) about a new report. */
function notify_new_post(array $item, int $posterId): void
{
    $st = db()->prepare('SELECT email,name FROM users WHERE is_verified=1 AND id<>?');
    $st->execute([$posterId]);
    $users = $st->fetchAll();
    if (!$users) {
        return;
    }
    $kind = strtoupper($item['report_type']);
    $link = app_url() . '/index.php';
    $subject = "New $kind item: " . $item['title'];
    $messages = [];
    foreach ($users as $u) {
        $hint = $item['report_type'] === 'Found'
            ? 'If this is yours, open the portal and use "This is mine" to prove it with a description.'
            : 'If you found it, open the portal and use "I found this" to tell the owner.';
        $text = "Hi {$u['name']},\n\nA new $kind report was posted.\n\nItem: {$item['title']}\nCategory: {$item['category']}\n"
              . "Location: {$item['location']}\nDescription: {$item['description']}\n\n$hint\n$link\n";
        $html = mail_layout('New ' . $kind . ' item', '<p>Hi ' . e($u['name']) . ',</p>'
              . '<p>A new <b>' . e($kind) . '</b> report was posted on the portal:</p>'
              . '<table style="font-size:14px;border-collapse:collapse">'
              . '<tr><td style="padding:3px 12px 3px 0;color:#6b7280">Item</td><td><b>' . e($item['title']) . '</b></td></tr>'
              . '<tr><td style="padding:3px 12px 3px 0;color:#6b7280">Category</td><td>' . e($item['category']) . '</td></tr>'
              . '<tr><td style="padding:3px 12px 3px 0;color:#6b7280">Location</td><td>' . e($item['location']) . '</td></tr>'
              . '<tr><td style="padding:3px 12px 3px 0;color:#6b7280;vertical-align:top">Description</td><td>' . nl2br(e($item['description'])) . '</td></tr></table>'
              . '<p>' . e($hint) . '</p>'
              . '<p><a href="' . e($link) . '" style="background:#4f46e5;color:#fff;padding:10px 18px;border-radius:8px;text-decoration:none;display:inline-block">Open portal</a></p>');
        $messages[] = ['to' => $u['email'], 'subject' => $subject, 'html' => $html, 'text' => $text];
    }
    send_mail_batch($messages);
}

/* ---------- Images ---------- */
const UPLOAD_DIR_NAME = 'uploads';

/**
 * Validate and store uploaded pictures from $_FILES[$field].
 * Returns the list of saved file names. Throws RuntimeException with a user-friendly message.
 */
function save_uploaded_images(string $field, int $max): array
{
    if (empty($_FILES[$field]) || !is_array($_FILES[$field]['name'])) {
        return [];
    }
    $f = $_FILES[$field];
    $count = count($f['name']);
    $todo = [];
    for ($i = 0; $i < $count; $i++) {
        if ($f['error'][$i] === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $todo[] = $i;
    }
    if (count($todo) > $max) {
        throw new RuntimeException("You can upload at most $max pictures.");
    }
    $types = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    $dir = __DIR__ . '/' . UPLOAD_DIR_NAME;
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $saved = [];
    try {
        foreach ($todo as $i) {
            if ($f['error'][$i] !== UPLOAD_ERR_OK) {
                throw new RuntimeException('A picture could not be uploaded (error ' . $f['error'][$i] . '). Try a smaller file.');
            }
            if ($f['size'][$i] > MAX_IMAGE_BYTES) {
                throw new RuntimeException('Each picture must be under ' . (MAX_IMAGE_BYTES / 1024 / 1024) . ' MB.');
            }
            if (!is_uploaded_file($f['tmp_name'][$i])) {
                throw new RuntimeException('Invalid upload.');
            }
            $info = @getimagesize($f['tmp_name'][$i]);
            if (!$info || !isset($types[$info['mime']])) {
                throw new RuntimeException('Only JPG, PNG, GIF or WEBP pictures are allowed.');
            }
            $name = bin2hex(random_bytes(12)) . '.' . $types[$info['mime']];
            if (!move_uploaded_file($f['tmp_name'][$i], $dir . '/' . $name)) {
                throw new RuntimeException('Could not save the picture. Check that the uploads folder is writable.');
            }
            $saved[] = $name;
        }
    } catch (RuntimeException $ex) {
        foreach ($saved as $n) {
            @unlink($dir . '/' . $n);
        }
        throw $ex;
    }
    return $saved;
}

function delete_image_files(array $names): void
{
    foreach ($names as $n) {
        if (preg_match('/^[a-f0-9]{24}\.(jpg|png|gif|webp)$/', $n)) {
            @unlink(__DIR__ . '/' . UPLOAD_DIR_NAME . '/' . $n);
        }
    }
}

/* ---------- Description matching ---------- */
function match_tokens(string $text): array
{
    static $stop = ['the','a','an','and','or','of','to','in','on','at','is','it','its','this','that','with','for','from','by','as',
        'was','were','be','are','my','mine','me','i','we','you','your','has','have','had','there','some','very','near','into',
        'one','also','not','no','but','so','than','then','they','them','their','found','lost','item','which','while','been'];
    $text = mb_strtolower($text, 'UTF-8');
    $parts = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $out = [];
    foreach ($parts as $w) {
        if (in_array($w, $stop, true)) {
            continue;
        }
        if (mb_strlen($w) < 2 && !ctype_digit($w)) {
            continue;
        }
        if (mb_strlen($w) > 3 && substr($w, -1) === 's' && substr($w, -2) !== 'ss') {
            $w = mb_substr($w, 0, -1);   // very light plural stemming
        }
        $out[$w] = true;
    }
    return array_keys($out);
}

/**
 * Compare a claimant's description with what the poster wrote.
 * The private verification detail is used when present, otherwise the public description.
 * Matched when enough of the reference keywords appear in the claim (about half, 2 to 5 words).
 */
function description_matches(string $reference, string $claim): bool
{
    $ref = match_tokens($reference);
    if (!$ref) {
        return false;
    }
    $cl = array_slice(match_tokens($claim), 0, 60);
    $hits = count(array_intersect($ref, $cl));
    $need = min(count($ref), max(2, min(5, (int)ceil(count($ref) / 2))));
    return $hits >= $need;
}

/* ---------- Shared page layout for auth screens ---------- */
function auth_start(string $title): void
{
    $flash = take_flash();
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>' . e($title) . ' - Campus Lost &amp; Found</title>'
       . '<link rel="stylesheet" href="assets/style.css"></head><body class="auth-body">'
       . '<main class="auth-card"><div class="auth-logo">&#128269;</div>'
       . '<h1>' . e($title) . '</h1>';
    if ($flash) {
        echo '<div class="alert alert-' . e($flash['type']) . '">' . e($flash['msg']) . '</div>';
    }
}

function auth_end(): void
{
    echo '</main></body></html>';
}
