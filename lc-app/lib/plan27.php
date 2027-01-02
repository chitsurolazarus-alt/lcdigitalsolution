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

/* ---- reminders on his phone, three times a day, until he says Done ---- */
const PLAN_HOURS = [8, 13, 18];   // South African time

/** What still has to be done: jobs that run today, and jobs that should have been finished. Weekly jobs only count on their own day. */
function plan_open(string $today): array {
  return q_all("SELECT id, title, kind, start_date, end_date FROM plan_items WHERE done = 0 AND start_date <= ? AND (end_date >= ? OR kind = 'goal') ORDER BY end_date, start_date, id", [$today, $today]);
}
/** Sends one reminder for each open job (one for all of them if there are more than three). Returns [jobs, accepted by his devices]. */
function plan_remind(DateTimeImmutable $now, int $hour): array {
  require_once __DIR__ . '/push.php';
  $today = $now->format('Y-m-d'); $L = plan_open($today); $subs = $L ? q_all('SELECT * FROM push_subs WHERE thread_id IS NULL') : [];
  if (!$L || !$subs) return [count($L), 0];
  $badge = (int)q_val('SELECT COALESCE(SUM(unread > 0), 0) FROM chat_threads'); $ok = 0;
  $ask = $hour < 12 ? 'On your plan for today' : ($hour < 17 ? 'Have you done this yet?' : 'Still open today');
  $send = function (string $title, string $body, string $to, string $tag) use ($subs, $badge, &$ok) { $ok += push_send($subs, ['title' => $title, 'body' => $body, 'url' => "/dashboard.html#$to", 'tag' => $tag, 'admin' => true, 'count' => $badge]); };
  if (count($L) > 3) {
    $late = count(array_filter($L, fn($r) => $r['end_date'] < $today));
    $send(count($L) . ' jobs to do' . ($late ? ", $late late" : ''), implode('. ', array_map(fn($r) => mb_strimwidth($r['title'], 0, 52, '...', 'UTF-8'), array_slice($L, 0, 3))) . '. Tap to mark them as done.', 'plan-todo', 'plan-todo');
  } else foreach ($L as $r) $send($r['end_date'] < $today ? 'This one is late' : $ask, rtrim($r['title'], '.') . '. Tap here when it is done.', 'plan-' . $r['id'], 'plan-' . $r['id']);
  return [count($L), $ok];
}
/** The 5 minute timer calls this. Each of the three times is sent once; if the phone company does not answer, it tries again 5 minutes later. */
function plan_nudge(?DateTimeImmutable $now = null): string {
  require_once __DIR__ . '/replies27.php';
  $now ??= new DateTimeImmutable('now', new DateTimeZone('Africa/Johannesburg')); $h = (int)$now->format('G'); $slot = null;
  foreach (PLAN_HOURS as $x) if ($h >= $x && $h < $x + 3) $slot = $x;
  if ($slot === null) return 'not now';
  if (q_val("SELECT value FROM site_settings WHERE id = 'plan_remind'") === 'off') return 'switched off';
  $key = $now->format('Y-m-d') . " $slot"; if (q_val("SELECT value FROM site_settings WHERE id = 'plan_nudged'") === $key) return 'already sent';
  [$n, $ok] = plan_remind($now, $slot); if ($n && !$ok) return "$n open, no device got it";
  setting_put('plan_nudged', $key); return "$n open, sent";
}
function plan_remind_set(array $b): array {
  require_once __DIR__ . '/replies27.php'; $sent = null;
  if (isset($b['on'])) setting_put('plan_remind', $b['on'] ? 'on' : 'off');
  if (!empty($b['test'])) { $now = new DateTimeImmutable('now', new DateTimeZone('Africa/Johannesburg')); [$open, $sent] = plan_remind($now, (int)$now->format('G')); }
  return ['on' => q_val("SELECT value FROM site_settings WHERE id = 'plan_remind'") !== 'off', 'devices' => (int)q_val('SELECT COUNT(*) FROM push_subs WHERE thread_id IS NULL'), 'sent' => $sent, 'open' => $open ?? null];
}
