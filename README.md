# L.C Digital Solution WebCraft Studios — cPanel edition

Website + admin dashboard for lcdigitalsolution.co.za, running on cPanel (PHP 8 + MariaDB). Replaces the old Supabase backend.

- `public_html/` — the website (HTML/CSS/JS) and the PHP API in `public_html/api/`
- `lc-app/` — private app code, copied to `~/lc-app` (outside the web root). Holds `config.php` (secrets, NOT in git), the database schema, the cron script and PHP libraries (PHPMailer, FPDF).

## Deploy an update
cPanel → **Git™ Version Control** → this repo → **Pull or Deploy** → *Update from Remote* → *Deploy HEAD Commit*.

## Scheduled jobs (cPanel → Cron Jobs)
- Daily 07:00: `/usr/local/bin/php /home/lcdigita/lc-app/cron.php daily` — emails due monthly invoices, Paystack retries, billing alerts
- Every 5 minutes: `/usr/local/bin/php /home/lcdigita/lc-app/cron.php watch >/dev/null 2>&1` — new emails and bank payments, phone notifications
- Mondays 06:00: `/usr/local/bin/php /home/lcdigita/lc-app/cron.php weekly` — site health checks, data retention

## Secrets
Only in `~/lc-app/config.php` (see `config.sample.php`): database, Paystack secret key, mailbox password, app secrets.

## 2027 update

- New tables are created by themselves on the first visit after a deploy (`lc-app/lib/upgrade27.php`, SQL in `schema.sql`).
- Public endpoints: `api/site.php` (content, free check, bookings, assistant, care plans) and `api/portal.php` (client area at `/client`).
- Dashboard areas: `js/studio.js` + `lib/desk27.php` (today, AI writer), `lib/inbox.php` (reads the cPanel mailbox live over IMAP).
- Add `'claude_api_key' => '...'` to `lc-app/config.php` to switch on the website assistant and "Write with AI".
- The free check never writes the address or the result to the database. A signed cookie on the visitor's device counts the 3 checks.

## Replies and promises (Dec 2026)
`lc-app/lib/replies27.php` reads new emails, puts people who reply on the leads board, and keeps "Promised to come back" on the dashboard.
It looks for new emails every 5 minutes when the `watch` cron job is set up. Without that job it looks when the dashboard is open or someone visits the website.

## Accountant (Dec 2026)
`lc-app/lib/books27.php` reads the emails FNB sends about each payment (forwarded to the business mailbox), writes them down in `bank_tx`, and sorts them from your answers (`bank_rules`). Accounts marked personal are never written down.
`lc-app/lib/books28.php` adds bank statements (CSV), slips (private storage), warnings, the tax folder, the Monday money report and "Ask your accountant" (needs `claude_api_key`).
