-- L.C Digital Solution WebCraft Studios — MySQL / MariaDB schema (replaces Supabase Postgres)
-- Conventions:
--   ids       CHAR(36) UUIDs generated in PHP (site_events uses BIGINT auto-increment)
--   times     DATETIME(6), always stored in UTC; the API returns ISO-8601 with +00:00
--   json      LONGTEXT with COMMENT 'json'  (the API decodes/encodes these automatically)
--   arrays    LONGTEXT with COMMENT 'array' (Postgres text[] → JSON array)
--   booleans  TINYINT(1)
-- Safe to re-run (CREATE TABLE IF NOT EXISTS).

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS admin_users (
  id CHAR(36) PRIMARY KEY,
  email VARCHAR(190) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  created_at DATETIME(6) NOT NULL,
  last_login_at DATETIME(6) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rate_limits (
  bucket VARCHAR(190) NOT NULL,
  hits INT NOT NULL DEFAULT 0,
  window_start DATETIME(6) NOT NULL,
  PRIMARY KEY (bucket)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cron_runs (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  job VARCHAR(64) NOT NULL,
  started_at DATETIME(6) NOT NULL,
  finished_at DATETIME(6) NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'running',
  message TEXT NULL,
  KEY cron_runs_job (job, started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS storage_objects (
  bucket VARCHAR(64) NOT NULL,
  path VARCHAR(400) NOT NULL,
  mime VARCHAR(120) NULL,
  size INT NULL,
  created_at DATETIME(6) NOT NULL,
  PRIMARY KEY (bucket, path(250))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS portfolios (
  id CHAR(36) PRIMARY KEY,
  title TEXT NOT NULL,
  description TEXT NOT NULL,
  client TEXT NULL,
  category VARCHAR(40) NOT NULL,
  logo_url TEXT NULL,
  project_url TEXT NULL,
  completion_date DATE NULL,
  technologies LONGTEXT NULL COMMENT 'array',
  featured TINYINT(1) DEFAULT 0,
  sort_order INT DEFAULT 0,
  is_test TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME(6) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS reviews (
  id CHAR(36) PRIMARY KEY,
  name TEXT NOT NULL,
  company TEXT NULL,
  review_text TEXT NOT NULL,
  rating INT NOT NULL,
  photo_url TEXT NULL,
  approved TINYINT(1) DEFAULT 0,
  created_at DATETIME(6) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS messages (
  id CHAR(36) PRIMARY KEY,
  name TEXT NOT NULL,
  email TEXT NOT NULL,
  phone TEXT NULL,
  service TEXT NULL,
  message TEXT NOT NULL,
  `read` TINYINT(1) DEFAULT 0,
  created_at DATETIME(6) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS business_settings (
  id INT PRIMARY KEY DEFAULT 1,
  company_name TEXT NOT NULL,
  registration_no TEXT NULL,
  tax_no TEXT NULL,
  company_address TEXT NULL,
  company_address2 TEXT NULL,
  company_phone TEXT NULL,
  company_email TEXT NULL,
  website TEXT NULL,
  vat_number TEXT NULL,
  bank_name TEXT NULL,
  bank_account_holder TEXT NULL,
  bank_account_number TEXT NULL,
  bank_branch_code TEXT NULL,
  bank_branch_name TEXT NULL,
  bank_account_type TEXT NULL,
  bank_swift_code TEXT NULL,
  logo_url LONGTEXT NULL,
  invoice_prefix VARCHAR(40) DEFAULT 'LCD-INV',
  invoice_footer_note TEXT NULL,
  vat_enabled TINYINT(1) NOT NULL DEFAULT 0,
  vat_percent DECIMAL(5,2) NOT NULL DEFAULT 15,
  payment_terms TEXT NULL,
  signer_name TEXT NULL,
  signer_title TEXT NULL,
  signer_place TEXT NULL,
  provider_signature LONGTEXT NULL,
  contract_prefix VARCHAR(40) DEFAULT 'LCD-CON',
  quote_prefix VARCHAR(40) DEFAULT 'LCD-QUO',
  receipt_prefix VARCHAR(40) DEFAULT 'LCD-REC',
  -- emailed invoices (new)
  invoice_email_subject TEXT NULL,
  invoice_email_message TEXT NULL,
  invoice_due_days INT NOT NULL DEFAULT 7,
  invoice_bcc_self TINYINT(1) NOT NULL DEFAULT 1,
  updated_at DATETIME(6) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS doc_counters (
  kind VARCHAR(20) NOT NULL,
  year INT NOT NULL,
  last INT NOT NULL DEFAULT 0,
  PRIMARY KEY (kind, year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS clients (
  id CHAR(36) PRIMARY KEY,
  name TEXT NOT NULL,
  company TEXT NULL, email VARCHAR(255) NULL, phone VARCHAR(60) NULL, address TEXT NULL, id_or_reg_no TEXT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'active',
  archived_at DATETIME(6) NULL, archive_reason TEXT NULL,
  anonymised TINYINT(1) NOT NULL DEFAULT 0,
  is_test TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME(6) NULL, updated_at DATETIME(6) NULL,
  KEY clients_status_idx (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS contract_templates (
  id CHAR(36) PRIMARY KEY,
  name TEXT NOT NULL,
  body LONGTEXT NOT NULL,
  default_deposit_percent DECIMAL(5,2) DEFAULT 50,
  created_at DATETIME(6) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS contracts (
  id CHAR(36) PRIMARY KEY,
  token VARCHAR(100) NOT NULL UNIQUE,
  template_id CHAR(36) NULL,
  contract_number VARCHAR(60) NULL UNIQUE,
  client_id CHAR(36) NULL,
  client_name TEXT NOT NULL,
  client_email VARCHAR(255) NULL,
  client_phone VARCHAR(60) NULL,
  client_company TEXT NULL,
  client_address TEXT NULL,
  client_id_no TEXT NULL,
  service_type VARCHAR(30) DEFAULT 'website',
  service_description TEXT NULL,
  scope LONGTEXT NULL,
  deliverables LONGTEXT NULL COMMENT 'json',
  timeline TEXT NULL,
  revisions INT DEFAULT 2,
  start_date DATE NULL,
  total_amount DECIMAL(12,2) NULL,
  deposit_amount DECIMAL(12,2) NULL,
  deposit_percent DECIMAL(5,2) NULL,
  contract_body LONGTEXT NOT NULL,
  additional_terms LONGTEXT NULL,
  instalments INT NOT NULL DEFAULT 1,
  status VARCHAR(20) NOT NULL DEFAULT 'draft',
  payment_method VARCHAR(20) NOT NULL DEFAULT 'eft',
  billing_type VARCHAR(20) NOT NULL DEFAULT 'once_off',
  billing_interval VARCHAR(20) NULL,
  recurring_amount DECIMAL(12,2) NULL,
  notice_days INT NOT NULL DEFAULT 30,
  payment_schedule LONGTEXT NULL COMMENT 'json',
  clauses LONGTEXT NULL COMMENT 'json',
  paystack_plan_code VARCHAR(100) NULL,
  paystack_subscription_code VARCHAR(100) NULL,
  paystack_customer_code VARCHAR(100) NULL,
  paystack_email_token VARCHAR(100) NULL,
  subscription_status VARCHAR(20) NULL,
  next_payment_date DATETIME(6) NULL,
  source VARCHAR(30) NULL,
  auto_retry TINYINT(1) NOT NULL DEFAULT 1,
  payment_failed_at DATETIME(6) NULL,
  notice_given_at DATETIME(6) NULL,
  cancel_effective_at DATETIME(6) NULL,
  amount_paid DECIMAL(12,2) NOT NULL DEFAULT 0,
  payment_status VARCHAR(20) NOT NULL DEFAULT 'unpaid',
  last_paid_at DATETIME(6) NULL,
  signed_name TEXT NULL,
  signed_phone VARCHAR(60) NULL,
  signed_email VARCHAR(255) NULL,
  signed_signature_data LONGTEXT NULL,
  signature_type VARCHAR(10) NULL,
  signed_at DATETIME(6) NULL,
  signed_ip VARCHAR(80) NULL,
  signed_user_agent VARCHAR(400) NULL,
  doc_hash VARCHAR(64) NULL,
  provider_signed_at DATETIME(6) NULL,
  agreed_to_terms TINYINT(1) DEFAULT 0,
  viewed_at DATETIME(6) NULL,
  kept_permanently TINYINT(1) NOT NULL DEFAULT 0,
  is_test TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME(6) NULL,
  KEY contracts_sub_idx (paystack_subscription_code),
  KEY contracts_doc_hash_idx (doc_hash),
  KEY contracts_client (client_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS invoices (
  id CHAR(36) PRIMARY KEY,
  invoice_number VARCHAR(60) NOT NULL UNIQUE,
  client_id CHAR(36) NULL,
  contract_id CHAR(36) NULL,
  recurring_id CHAR(36) NULL,
  client_name TEXT NOT NULL,
  client_email VARCHAR(255) NULL,
  client_phone VARCHAR(60) NULL,
  client_company TEXT NULL,
  client_address TEXT NULL,
  issue_date DATE NOT NULL,
  due_date DATE NULL,
  items LONGTEXT NOT NULL COMMENT 'json',
  subtotal DECIMAL(12,2) NOT NULL DEFAULT 0,
  vat_percent DECIMAL(5,2) NOT NULL DEFAULT 15,
  vat_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  discount DECIMAL(12,2) NOT NULL DEFAULT 0,
  total DECIMAL(12,2) NOT NULL DEFAULT 0,
  deposit_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  amount_paid DECIMAL(12,2) NOT NULL DEFAULT 0,
  notes TEXT NULL,
  payment_terms TEXT NULL,
  payment_method VARCHAR(20) NOT NULL DEFAULT 'eft',
  status VARCHAR(20) NOT NULL DEFAULT 'draft',
  token VARCHAR(100) NULL UNIQUE,
  source VARCHAR(20) NOT NULL DEFAULT 'manual',
  paystack_reference VARCHAR(120) NULL,
  emailed_at DATETIME(6) NULL,
  email_count INT NOT NULL DEFAULT 0,
  last_email_error TEXT NULL,
  is_test TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME(6) NULL,
  updated_at DATETIME(6) NULL,
  KEY invoices_contract (contract_id),
  KEY invoices_client (client_id),
  KEY invoices_recurring (recurring_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payments (
  id CHAR(36) PRIMARY KEY,
  invoice_id CHAR(36) NULL,
  contract_id CHAR(36) NULL,
  client_id CHAR(36) NULL,
  reference VARCHAR(160) NULL UNIQUE,
  amount DECIMAL(12,2) NOT NULL,
  currency VARCHAR(8) NOT NULL DEFAULT 'ZAR',
  method VARCHAR(20) NOT NULL DEFAULT 'paystack',
  channel VARCHAR(60) NULL,
  paid_at DATETIME(6) NOT NULL,
  receipt_number VARCHAR(60) NULL,
  raw LONGTEXT NULL COMMENT 'json',
  is_test TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME(6) NULL,
  KEY payments_invoice_idx (invoice_id),
  KEY payments_contract_idx (contract_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS paystack_events (
  id CHAR(36) PRIMARY KEY,
  event VARCHAR(80) NOT NULL, reference VARCHAR(160) NULL, subscription_code VARCHAR(100) NULL, customer_email VARCHAR(255) NULL,
  payload LONGTEXT NULL COMMENT 'json', created_at DATETIME(6) NULL,
  KEY pe_sub (subscription_code, event)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS paystack_plans (
  id CHAR(36) PRIMARY KEY,
  plan_key VARCHAR(255) NOT NULL UNIQUE,
  plan_code VARCHAR(100) NOT NULL, name TEXT NULL, amount_cents INT NULL, `interval` VARCHAR(20) NULL,
  created_at DATETIME(6) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payment_retry_log (
  id CHAR(36) PRIMARY KEY,
  run_id VARCHAR(64) NOT NULL, run_at DATETIME(6) NULL, dry TINYINT(1) NOT NULL DEFAULT 0,
  subscription_code VARCHAR(100) NULL, customer_email VARCHAR(255) NULL,
  action VARCHAR(60) NOT NULL, day_count INT NULL, amount_cents INT NULL, detail LONGTEXT NULL COMMENT 'json',
  KEY retry_log_run_idx (run_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_audit (
  id CHAR(36) PRIMARY KEY,
  actor TEXT NULL, action VARCHAR(120) NOT NULL, target_type VARCHAR(60) NULL, target_id VARCHAR(120) NULL, reason TEXT NULL,
  detail LONGTEXT NULL COMMENT 'json', created_at DATETIME(6) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS billing_alerts (
  id CHAR(36) PRIMARY KEY,
  kind VARCHAR(20) NOT NULL,
  ref_type VARCHAR(20) NOT NULL,
  ref_id VARCHAR(120) NOT NULL,
  due_date DATE NULL,
  due_key DATE AS (COALESCE(due_date, '1970-01-01')) STORED,
  client_id CHAR(36) NULL,
  client_name TEXT NULL,
  amount DECIMAL(12,2) NULL,
  detail LONGTEXT NULL COMMENT 'json',
  created_at DATETIME(6) NOT NULL,
  emailed_at DATETIME(6) NULL,
  email_error TEXT NULL,
  UNIQUE KEY billing_alerts_uniq (kind, ref_type, ref_id, due_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS graphic_design_services (
  id CHAR(36) PRIMARY KEY,
  category VARCHAR(120) NOT NULL,
  title VARCHAR(255) NOT NULL,
  description TEXT NULL,
  starting_price DECIMAL(12,2) NULL,
  price_note TEXT NULL,
  icon VARCHAR(80) NULL,
  image_url TEXT NULL,
  sort_order INT DEFAULT 0,
  is_visible TINYINT(1) DEFAULT 1,
  default_interval VARCHAR(20) NULL,
  is_test TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME(6) NULL,
  updated_at DATETIME(6) NULL,
  KEY gd_services_order_idx (sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS design_quote_requests (
  id CHAR(36) PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(200) NOT NULL,
  phone VARCHAR(60) NULL,
  company TEXT NULL,
  services LONGTEXT NOT NULL COMMENT 'array',
  budget TEXT NULL,
  deadline DATE NULL,
  details TEXT NULL,
  attachment_url TEXT NULL,
  status VARCHAR(20) DEFAULT 'new',
  created_at DATETIME(6) NULL,
  KEY design_quotes_created_idx (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sites (
  id CHAR(36) PRIMARY KEY,
  site_id VARCHAR(32) NOT NULL UNIQUE,
  name TEXT NOT NULL,
  url TEXT NULL,
  client_id CHAR(36) NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  monitor TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME(6) NOT NULL,
  updated_at DATETIME(6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_events (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  site_id VARCHAR(32) NOT NULL,
  ts DATETIME(6) NOT NULL,
  kind VARCHAR(10) NOT NULL,
  path VARCHAR(255) NULL,
  src VARCHAR(80) NULL,
  device VARCHAR(10) NULL,
  country CHAR(2) NULL,
  click_type VARCHAR(20) NULL,
  vid VARCHAR(32) NULL,
  KEY site_events_site_ts (site_id, ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_scans (
  id CHAR(36) PRIMARY KEY,
  created_at DATETIME(6) NOT NULL,
  url TEXT NOT NULL,
  host VARCHAR(255) NOT NULL,
  site_id VARCHAR(32) NULL,
  overall INT NOT NULL,
  sections LONGTEXT NOT NULL COMMENT 'json',
  result LONGTEXT NOT NULL COMMENT 'json',
  alerts LONGTEXT NOT NULL COMMENT 'json',
  `partial` TINYINT(1) NOT NULL DEFAULT 0,
  `trigger` VARCHAR(10) NOT NULL DEFAULT 'manual',
  scanned_by VARCHAR(255) NULL,
  KEY site_scans_host_time (host, created_at),
  KEY site_scans_time (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== NEW: emailed recurring invoices =====
-- One row per client billing profile. The daily cron creates + emails an invoice on next_run_date,
-- then moves next_run_date forward by the interval. Works for clients with or without a contract.
CREATE TABLE IF NOT EXISTS recurring_invoices (
  id CHAR(36) PRIMARY KEY,
  client_id CHAR(36) NULL,
  contract_id CHAR(36) NULL,
  client_name TEXT NOT NULL,
  client_email VARCHAR(255) NOT NULL,
  cc_emails TEXT NULL,
  client_phone VARCHAR(60) NULL,
  client_company TEXT NULL,
  client_address TEXT NULL,
  items LONGTEXT NOT NULL COMMENT 'json',
  amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  billing_interval VARCHAR(20) NOT NULL DEFAULT 'monthly',
  bill_day INT NOT NULL DEFAULT 1,
  next_run_date DATE NOT NULL,
  end_date DATE NULL,
  due_days INT NULL,
  payment_method VARCHAR(20) NOT NULL DEFAULT 'eft',
  notes TEXT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  last_run_at DATETIME(6) NULL,
  last_invoice_id CHAR(36) NULL,
  last_error TEXT NULL,
  is_test TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME(6) NULL,
  updated_at DATETIME(6) NULL,
  KEY ri_due (active, next_run_date),
  KEY ri_contract (contract_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Prevents the same billing period being invoiced twice (e.g. if cron runs twice).
CREATE TABLE IF NOT EXISTS recurring_invoice_runs (
  recurring_id CHAR(36) NOT NULL,
  period_date DATE NOT NULL,
  invoice_id CHAR(36) NULL,
  created_at DATETIME(6) NOT NULL,
  PRIMARY KEY (recurring_id, period_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS email_log (
  id CHAR(36) PRIMARY KEY,
  created_at DATETIME(6) NOT NULL,
  to_email TEXT NOT NULL,
  subject TEXT NULL,
  kind VARCHAR(30) NULL,
  ref_id CHAR(36) NULL,
  ok TINYINT(1) NOT NULL DEFAULT 0,
  error TEXT NULL,
  KEY email_log_ref (ref_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------ 2027 website + dashboard ------------------------------------------------------------------
-- These are created automatically the first time the new version runs (lib/upgrade27.php).
CREATE TABLE IF NOT EXISTS site_settings (
  id VARCHAR(60) PRIMARY KEY,
  value LONGTEXT NULL,
  updated_at DATETIME(6) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS apps (
  id CHAR(36) PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  tagline VARCHAR(200) NULL,
  description TEXT NULL,
  features LONGTEXT NULL COMMENT 'array',
  image_url TEXT NULL,
  colour VARCHAR(20) NULL,
  web_url TEXT NULL,
  android_url TEXT NULL,
  ios_url TEXT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'hidden',
  sort_order INT NOT NULL DEFAULT 0,
  created_at DATETIME(6) NULL,
  updated_at DATETIME(6) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ads (
  id CHAR(36) PRIMARY KEY,
  title VARCHAR(120) NOT NULL,
  body VARCHAR(400) NULL,
  media_url TEXT NULL,
  button_text VARCHAR(60) NULL,
  button_link TEXT NULL,
  start_date DATE NULL,
  end_date DATE NULL,
  delay_seconds INT NOT NULL DEFAULT 35,
  active TINYINT(1) NOT NULL DEFAULT 0,
  views INT NOT NULL DEFAULT 0,
  clicks INT NOT NULL DEFAULT 0,
  created_at DATETIME(6) NULL,
  updated_at DATETIME(6) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS videos (
  id CHAR(36) PRIMARY KEY,
  title VARCHAR(120) NOT NULL,
  description VARCHAR(300) NULL,
  video_url TEXT NOT NULL,
  poster_url TEXT NULL,
  is_visible TINYINT(1) NOT NULL DEFAULT 1,
  sort_order INT NOT NULL DEFAULT 0,
  created_at DATETIME(6) NULL,
  updated_at DATETIME(6) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS leads (
  id CHAR(36) PRIMARY KEY,
  name VARCHAR(160) NOT NULL,
  company VARCHAR(200) NULL,
  phone VARCHAR(60) NULL,
  email VARCHAR(255) NULL,
  source VARCHAR(60) NULL,
  interest VARCHAR(300) NULL,
  stage VARCHAR(20) NOT NULL DEFAULT 'new',
  value DECIMAL(12,2) NULL,
  follow_up DATE NULL,
  notes TEXT NULL,
  client_id CHAR(36) NULL,
  created_at DATETIME(6) NULL,
  updated_at DATETIME(6) NULL,
  KEY leads_stage (stage),
  KEY leads_follow (follow_up)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bookings (
  id CHAR(36) PRIMARY KEY,
  name VARCHAR(160) NOT NULL,
  phone VARCHAR(60) NOT NULL,
  call_date DATE NOT NULL,
  call_time VARCHAR(5) NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'booked',
  slot_lock VARCHAR(20) NULL UNIQUE,
  notes TEXT NULL,
  created_at DATETIME(6) NULL,
  updated_at DATETIME(6) NULL,
  KEY bookings_date (call_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS reminders (
  id CHAR(36) PRIMARY KEY,
  title VARCHAR(250) NOT NULL,
  due_date DATE NOT NULL,
  done TINYINT(1) NOT NULL DEFAULT 0,
  notes TEXT NULL,
  client_id CHAR(36) NULL,
  created_at DATETIME(6) NULL,
  updated_at DATETIME(6) NULL,
  KEY reminders_due (done, due_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS expenses (
  id CHAR(36) PRIMARY KEY,
  spent_on DATE NOT NULL,
  description VARCHAR(250) NOT NULL,
  category VARCHAR(60) NULL,
  amount DECIMAL(12,2) NOT NULL,
  created_at DATETIME(6) NULL,
  updated_at DATETIME(6) NULL,
  KEY expenses_date (spent_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS domain_renewals (
  id CHAR(36) PRIMARY KEY,
  domain VARCHAR(190) NOT NULL,
  client_id CHAR(36) NULL,
  renews_on DATE NOT NULL,
  price DECIMAL(12,2) NULL,
  notes TEXT NULL,
  created_at DATETIME(6) NULL,
  updated_at DATETIME(6) NULL,
  KEY domains_date (renews_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS client_projects (
  id CHAR(36) PRIMARY KEY,
  client_id CHAR(36) NOT NULL,
  title VARCHAR(200) NOT NULL,
  stage VARCHAR(20) NOT NULL DEFAULT 'plan',
  percent INT NOT NULL DEFAULT 10,
  note TEXT NULL,
  preview_url TEXT NULL,
  needs_approval TINYINT(1) NOT NULL DEFAULT 0,
  approved_at DATETIME(6) NULL,
  is_visible TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME(6) NULL,
  updated_at DATETIME(6) NULL,
  KEY cp_client (client_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS portal_messages (
  id CHAR(36) PRIMARY KEY,
  client_id CHAR(36) NOT NULL,
  from_client TINYINT(1) NOT NULL DEFAULT 0,
  body TEXT NULL,
  file_path VARCHAR(255) NULL,
  file_name VARCHAR(200) NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME(6) NULL,
  KEY pm_client (client_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS portal_codes (
  email VARCHAR(255) PRIMARY KEY,
  code_hash VARCHAR(255) NOT NULL,
  tries INT NOT NULL DEFAULT 0,
  expires_at DATETIME(6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Live chat on the website
CREATE TABLE IF NOT EXISTS chat_threads (
  id CHAR(36) PRIMARY KEY,
  token_hash CHAR(64) NOT NULL,
  name VARCHAR(160) NULL,
  contact VARCHAR(255) NULL,
  page VARCHAR(200) NULL,
  human TINYINT(1) NOT NULL DEFAULT 0,
  unread INT NOT NULL DEFAULT 0,
  last_text VARCHAR(300) NULL,
  last_who VARCHAR(10) NULL,
  last_at DATETIME(6) NULL,
  seen_at DATETIME(6) NULL,
  admin_seen_at DATETIME(6) NULL,
  created_at DATETIME(6) NULL,
  updated_at DATETIME(6) NULL,
  UNIQUE KEY ct_token (token_hash),
  KEY ct_last (last_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chat_messages (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  thread_id CHAR(36) NOT NULL,
  who VARCHAR(10) NOT NULL,
  body TEXT NOT NULL,
  created_at DATETIME(6) NOT NULL,
  KEY cm_thread (thread_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Phones and computers that get notifications
CREATE TABLE IF NOT EXISTS push_subs (
  id CHAR(36) PRIMARY KEY,
  thread_id CHAR(36) NULL,
  endpoint TEXT NOT NULL,
  endpoint_hash CHAR(64) NOT NULL,
  p256dh VARCHAR(120) NOT NULL,
  auth VARCHAR(40) NOT NULL,
  label VARCHAR(120) NULL,
  created_at DATETIME(6) NULL,
  updated_at DATETIME(6) NULL,
  UNIQUE KEY ps_endpoint (endpoint_hash),
  KEY ps_thread (thread_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
