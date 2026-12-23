<?php
// The year plan: monthly focus and targets, and the jobs on the calendar.
// The plan itself is private, so plan27.dat is encrypted. The owner opens it once with a code on the plan page.
declare(strict_types=1);

/** Creates the two plan tables. Runs once, by itself, after the update is deployed. */
function upgrade_plan(): void {
  db()->exec("CREATE TABLE IF NOT EXISTS plan_months (
    id CHAR(7) PRIMARY KEY, focus VARCHAR(250) NOT NULL, done_when VARCHAR(250) NULL, helper VARCHAR(250) NULL,
    t_sales INT NULL, t_care INT NULL, t_money DECIMAL(12,2) NULL, t_car DECIMAL(12,2) NULL,
    sales INT NULL, care INT NULL, car DECIMAL(12,2) NULL, created_at DATETIME(6) NULL, updated_at DATETIME(6) NULL
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
  db()->exec("CREATE TABLE IF NOT EXISTS plan_items (
    id CHAR(36) PRIMARY KEY, title VARCHAR(250) NOT NULL, notes TEXT NULL, kind VARCHAR(10) NOT NULL DEFAULT 'goal',
    start_date DATE NOT NULL, end_date DATE NOT NULL, done TINYINT(1) NOT NULL DEFAULT 0, done_at DATETIME(6) NULL,
    created_at DATETIME(6) NULL, updated_at DATETIME(6) NULL, KEY plan_items_dates (start_date, end_date)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function plan_load(array $b): array {
  if (rate_limited('plan-load', 20, 3600)) throw new ApiError('Too many tries. Please wait an hour.', 429);
  $raw = base64_decode((string)@file_get_contents(__DIR__ . '/plan27.dat'), true);
  $code = preg_replace('/[^a-z0-9]/', '', strtolower((string)($b['code'] ?? '')));
  $txt = $raw ? openssl_decrypt(substr($raw, 28), 'aes-256-gcm', hash('sha256', 'lc-plan-2027|' . $code, true), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16)) : false;
  $p = $txt === false ? null : json_decode((string)gzuncompress($txt), true);
  if (!is_array($p)) throw new ApiError('That code is not right. Copy it again from your chat with Claude.', 400);
  $now = now_db(); db()->beginTransaction();
  try {
    if ((int)q_val('SELECT COUNT(*) FROM plan_months FOR UPDATE') > 0) { db()->rollBack(); return ['ok' => true, 'already' => true]; }
    foreach ($p['months'] as $m) q('INSERT INTO plan_months (id,focus,done_when,helper,t_sales,t_care,t_money,t_car,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)', [...$m, $now, $now]);
    foreach ($p['items'] as $n => $i) q('INSERT INTO plan_items (id,start_date,end_date,kind,title,notes,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)', [sprintf('27000000-0000-4000-8000-%012d', $n + 1), $i[0], $i[1], $i[2], $i[3], $i[4] !== '' ? $i[4] : null, $now, $now]);
    db()->commit();
  } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
  return ['ok' => true, 'jobs' => count($p['items'])];
}
