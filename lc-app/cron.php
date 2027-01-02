<?php
// Scheduled jobs (replaces Supabase pg_cron). Set up in cPanel → Cron Jobs:
//   daily  (07:00 SAST):  /usr/local/bin/php /home/<user>/lc-app/cron.php daily
//   watch  (every 5 min):  /usr/local/bin/php /home/<user>/lc-app/cron.php watch     (phone notifications for new emails and plan reminders)
//   weekly (Mon 06:00):   /usr/local/bin/php /home/<user>/lc-app/cron.php weekly
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/data.php';

$job = $argv[1] ?? 'daily';
$lock = fopen(__DIR__ . "/cache/cron-$job.lock", 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { fwrite(STDERR, "$job already running\n"); exit(0); }
@set_time_limit(0);

q('INSERT INTO cron_runs (job, started_at, status) VALUES (?, ?, ?)', [$job, now_db(), 'running']);
$runId = (int)db()->lastInsertId();
$notes = []; $failed = false;
$step = function (string $name, callable $fn) use (&$notes, &$failed) {
  try { $r = $fn(); $notes[] = "$name: " . (is_string($r) ? $r : 'ok'); }
  catch (Throwable $e) { $failed = true; log_error($e); $notes[] = "$name: FAILED (" . $e->getMessage() . ')'; }
};

if ($job === 'watch') $step('new emails', function () { schema_map(); require_once __DIR__ . '/lib/chat.php'; return mail_watch(); });
if ($job === 'watch') $step('plan reminders', function () { schema_map(); require_once __DIR__ . '/lib/plan27.php'; return plan_nudge(); });

if ($job === 'daily') {
  $step('tax dates', function () { schema_map(); require_once __DIR__ . '/lib/tax27.php'; return tax_nudge(); });
  $step('accountant', function () { require_once __DIR__ . '/lib/books29.php'; return books_auto() . ' sorted by itself'; });
  $step('partner', function () { schema_map(); require_once __DIR__ . '/lib/partner27.php'; return pt_late(); });
  $step('booking pages', function () { schema_map(); require_once __DIR__ . '/lib/shops27.php'; return bk_daily(); });
  $step('recurring invoices', function () {
    require_once __DIR__ . '/lib/invoicing.php';
    $r = run_recurring_invoices('cron', false);
    $made = count(array_filter($r['results'], fn($x) => ($x['action'] ?? '') === 'invoiced'));
    $mailed = count(array_filter($r['results'], fn($x) => !empty($x['emailed'])));
    $errs = count(array_filter($r['results'], fn($x) => ($x['action'] ?? '') === 'error' || (isset($x['emailed']) && !$x['emailed'])));
    return "$made created, $mailed emailed" . ($errs ? ", $errs problem(s)" : '');
  });
  $step('paystack retry', function () {
    if ((string)cfg('paystack_secret', '') === '') return 'skipped (no Paystack key)';
    require_once __DIR__ . '/lib/paystack.php';
    $r = fn_paystack_retry([], 'cron');
    q('INSERT INTO cron_runs (job, started_at, finished_at, status, message) VALUES (?,?,?,?,?)', ['paystack-retry', now_db(), now_db(), 'ok', 'checked ' . $r['checked']]);
    return 'checked ' . $r['checked'];
  });
  $step('billing alerts', function () { require_once __DIR__ . '/lib/alerts.php'; $r = fn_billing_alerts([], 'cron'); return ($r['new'] ?? 0) . ' new'; });
  $step('morning email', function () { schema_map(); require_once __DIR__ . '/lib/desk27.php'; return morning_email(); });
  $step('cleanup', function () {
    q('DELETE FROM rate_limits WHERE window_start < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);
    q('DELETE FROM portal_codes WHERE expires_at < ?', [now_db()]);
    $old = gmdate('Y-m-d H:i:s', time() - 180 * 86400);   // chats are kept for six months
    foreach (['chat_messages', 'push_subs'] as $t) q("DELETE FROM $t WHERE thread_id IN (SELECT id FROM chat_threads WHERE last_at < ?)", [$old]);
    q('DELETE FROM chat_threads WHERE last_at < ?', [$old]);
    q('DELETE FROM replies WHERE done = 1 AND kind <> \'ignore\' AND updated_at < ?', [gmdate('Y-m-d H:i:s', time() - 365 * 86400)]);
    foreach (glob(__DIR__ . '/cache/sessions/sess_*') ?: [] as $f) if (filemtime($f) < time() - 2 * 86400) @unlink($f);
    return 'ok';
  });
}

if ($job === 'weekly') {
  $step('site health', function () {
    require_once __DIR__ . '/lib/scan.php';
    $n = 0;
    foreach (q_all('SELECT site_id, url FROM sites WHERE monitor = 1 AND active = 1 AND url IS NOT NULL') as $s) {
      try { fn_site_scan(['url' => $s['url'], 'site_id' => $s['site_id'], 'trigger' => 'weekly'], 'cron'); $n++; } catch (Throwable $e) { log_error($e); }
    }
    return "$n scanned";
  });
  $step('retention', function () {
    $cut = gmdate('Y-m-d H:i:s', strtotime('-26 months'));
    q('DELETE FROM site_events WHERE ts < ?', [$cut]);
    q('DELETE FROM site_scans WHERE created_at < ?', [$cut]);
    q('DELETE FROM cron_runs WHERE started_at < ?', [gmdate('Y-m-d H:i:s', strtotime('-6 months'))]);
    return 'ok';
  });
}

q('UPDATE cron_runs SET finished_at = ?, status = ?, message = ? WHERE id = ?', [now_db(), $failed ? 'failed' : 'ok', mb_substr(implode('; ', $notes), 0, 2000), $runId]);
if ($job === 'watch' && !$failed) q('DELETE FROM cron_runs WHERE id = ?', [$runId]);   // runs every few minutes, so only problems are kept
echo implode("\n", $notes), "\n";
