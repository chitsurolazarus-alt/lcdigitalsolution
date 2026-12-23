<?php
// Copy this file to config.php (same folder, OUTSIDE public_html) and fill it in.
// This file holds every secret the site uses. It is never served to browsers.
return [
  // MySQL database created in cPanel → MySQL Databases
  'db_host' => 'localhost',
  'db_name' => 'CPANELUSER_lcsite',
  'db_user' => 'CPANELUSER_lcsite',
  'db_pass' => '',

  // Public address of the website (no trailing slash)
  'site_url' => 'https://www.lcdigitalsolution.co.za',

  // Paystack SECRET key (sk_live_… or sk_test_…). Never put this in a .js or .html file.
  'paystack_secret' => '',

  // Outgoing email: your cPanel mailbox (cPanel → Email Accounts → Connect Devices shows these)
  'smtp_host' => 'mail.lcdigitalsolution.co.za',
  'smtp_port' => 465,              // 465 = SSL, 587 = STARTTLS
  'smtp_secure' => 'ssl',          // 'ssl' or 'tls'
  'smtp_user' => 'lazaruschitsuro@lcdigitalsolution.co.za',
  'smtp_pass' => '',
  'mail_from' => 'lazaruschitsuro@lcdigitalsolution.co.za',
  'mail_from_name' => 'L.C Digital Solution',
  'alert_email' => 'lazaruschitsuro@lcdigitalsolution.co.za',   // where billing / site alerts go

  // Long random strings. Generate with:  php -r "echo bin2hex(random_bytes(32));"
  'app_secret' => '',      // signs private file links + analytics visitor hash
  'cron_secret' => '',     // only needed if you trigger cron over HTTP instead of the PHP command

  // Reading your inbox inside the dashboard. Leave out to use the same mailbox as above.
  // 'imap_host' => 'mail.lcdigitalsolution.co.za', 'imap_port' => 993,

  // Claude (https://platform.claude.com, API keys). Used by the website assistant and by "Write with AI" in the dashboard.
  'claude_api_key' => '',
  'claude_daily_chats' => 300,     // the website assistant stops after this many messages a day

  // Optional
  'pagespeed_api_key' => '',
  'timezone' => 'Africa/Johannesburg',
];
