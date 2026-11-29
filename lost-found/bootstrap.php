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
