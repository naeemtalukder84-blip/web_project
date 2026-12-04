# Campus Lost & Found Portal (PHP + MySQL + Gmail SMTP)

## Run on XAMPP
1. Start **Apache** and **MySQL** in the XAMPP Control Panel.
2. Copy the `lost-found` folder to `C:\\xampp\\htdocs\\lost-found`.
3. Open **http://localhost/lost-found/** - the database, tables and sample items are created automatically
   (older installs are upgraded automatically too).
4. Create an account, enter the 6-digit code that arrives in your Gmail inbox, then log in.

## Real Gmail sending (required for real emails)
Open `config.php` and set `SMTP_USER` (your Gmail) and `SMTP_PASS`.
Gmail: Google Account > Security > turn on 2-Step Verification > **App passwords** > create one and paste the 16 characters
(no normal password). Host `smtp.gmail.com`, port 587, `tls` are already set.
Leave `SMTP_USER` empty for **Demo Mode** (nothing is sent; codes and emails are written to `storage/mail_log.txt`).
SMTP errors go to `storage/mail_error.log`. Gmail allows about 500 emails per day for a normal account.
If the links inside emails must point to another address, set `APP_URL` in `config.php`.

## How it works
- **Register**: email + password -> 6-digit code emailed (15 min, 5 tries) -> account verified -> login.
- **Post lost/found**: title, category, location, description, optional **private verification detail**,
  and up to 3 pictures. Every other verified user gets an email about the new post.
- **Claim**: any other user presses **"This is mine"** (on Found items) or **"I found this"** (on Lost items),
  writes a description and may attach pictures. The text is compared with the poster's private detail
  (or the public description if none was given). Matching words are counted (about half of the keywords, 2 to 5).
- **Match = success**: the poster gets a success email with the claimant's name, email, description;
  the claimant sees the poster's contact details. The poster sees "N matches" on the card and can open the
  claimant's description and pictures, then press **Mark as Claimed** after handover.
- **No match**: the claimant is told to add more detail. Each person has 3 attempts per item.

## Files
`config.php` settings | `bootstrap.php` DB, session, CSRF, mail, image upload, matching |
`lib/Smtp.php` SMTP client | `api.php` JSON API | `index.php` + `assets/` board |
`register.php`, `verify.php`, `login.php`, `logout.php` | `uploads/` pictures (PHP execution blocked) |
`storage/` logs (web access blocked)

## Notes
- Tip for good matching: the poster should put something only the true owner knows in the private detail.
- Pictures are shown to everyone on the board; claim pictures are shown only to the poster.
