<?php
// ============ CONFIGURATION (edit this file) ============

// --- Database (XAMPP defaults) ---
define('DB_HOST', '127.0.0.1');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'lost_found_portal');   // created automatically

// --- SMTP (for sending verification codes) ---
// Gmail example: host smtp.gmail.com, port 587, secure 'tls',
// user = your Gmail address, pass = 16-char Google "App Password"
// (Google Account > Security > 2-Step Verification > App passwords)
define('SMTP_HOST', 'smtp.gmail.com');
define('SMTP_PORT', 587);
define('SMTP_SECURE', 'tls');             // 'tls' (port 587) or 'ssl' (port 465)
define('SMTP_USER', 'naeemtalukder84@gmail.com');                  // <-- your email address
define('SMTP_PASS', 'cskcoshuubpulwig');                  // <-- your app password
define('MAIL_FROM', SMTP_USER);
define('MAIL_FROM_NAME', 'Campus Lost & Found');
define('SMTP_VERIFY_PEER', false);        // false avoids CA-bundle problems on XAMPP/Windows

// If SMTP_USER is empty the app runs in DEMO MODE:
// no email is sent, the code is shown on screen and saved in storage/mail_log.txt
define('DEMO_MODE', SMTP_USER === '');

define('CODE_TTL_MINUTES', 15);
define('MAX_CODE_ATTEMPTS', 5);
define('RESEND_COOLDOWN_SECONDS', 60);
define('APP_TZ', 'Asia/Dhaka');

// --- Items / claims ---
// Leave APP_URL empty to auto-detect (e.g. http://localhost/lost-found).
// Set it if the links inside notification emails should point somewhere else.
define('APP_URL', '');
define('MAX_ITEM_IMAGES', 3);
define('MAX_CLAIM_IMAGES', 3);
define('MAX_IMAGE_BYTES', 3 * 1024 * 1024);   // 3 MB per picture
define('MAX_CLAIM_ATTEMPTS', 3);              // wrong tries per person per item
