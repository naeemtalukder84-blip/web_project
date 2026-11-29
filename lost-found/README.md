# Campus Lost & Found Portal (PHP + MySQL + SMTP email verification)

## Run on XAMPP
1. Install XAMPP and start **Apache** and **MySQL** in the Control Panel.
2. Copy this folder to `C:\xampp\htdocs\lost-found` (macOS/Linux: `/opt/lampp/htdocs/lost-found`).
3. Open **http://localhost/lost-found/** in your browser.
   The database `lost_found_portal`, its tables and 6 sample items are created automatically.
   (Optional manual import: `database.sql` in phpMyAdmin.)
4. Click **Create account**, enter your details, then type the 6-digit code to verify.

## Enable real emails (SMTP)
Open `config.php` and fill in `SMTP_USER` and `SMTP_PASS`.
Gmail: enable 2-Step Verification, create an **App Password**, and paste the 16 characters
(host `smtp.gmail.com`, port 587, `tls`). Other providers: change host/port/secure.
Leave `SMTP_USER` empty for **Demo Mode**: the code is shown on the verify page
and saved in `storage/mail_log.txt` (handy when there is no internet in the lab).
SMTP errors are written to `storage/mail_error.log`.
Requires PHP 7.4+ with `openssl` enabled (default in XAMPP).

## Files
- `config.php` settings | `bootstrap.php` DB setup, session, CSRF, mail helper
- `lib/Smtp.php` built-in SMTP client (no Composer needed)
- `register.php`, `verify.php`, `login.php`, `logout.php` authentication flow
- `index.php` + `assets/app.js` + `assets/style.css` main board
- `api.php` JSON API (GET list; POST create / claim / delete)

## Viva summary
- Registration stores a bcrypt password hash and a SHA-256 hash of a random 6-digit code (15 min expiry, 5 attempts max); the code is emailed through SMTP and the account cannot log in until verified.
- Every page is protected by PHP sessions; all SQL uses PDO prepared statements, output is escaped, and every write request carries a CSRF token.
- The board loads from `api.php` with `fetch`; filtering/search happen in the browser, and claim/delete are allowed only for the report's owner.
