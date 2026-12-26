<?php
// The director's page (/director): somebody Lazarus chose can look at the accountant, and nothing else. It is a separate login with its own cookie. The only thing they can change: say what a card payment of theirs was for.
declare(strict_types=1);
require_once __DIR__ . '/books29.php';

const VIEW_DAYS = 14;
function upgrade_viewers(): void {
  db()->exec("CREATE TABLE IF NOT EXISTS viewers (id CHAR(36) PRIMARY KEY, name VARCHAR(120) NOT NULL, email VARCHAR(190) NOT NULL UNIQUE, password_hash VARCHAR(255) NULL, ver INT NOT NULL DEFAULT 1, scope VARCHAR(10) NOT NULL DEFAULT 'lcgh', tax_mail TINYINT(1) NOT NULL DEFAULT 1, is_on TINYINT(1) NOT NULL DEFAULT 1, last_login_at DATETIME(6) NULL, created_at DATETIME(6) NULL, updated_at DATETIME(6) NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}
function view_link(): string { return rtrim((string)cfg('site_url'), '/') . '/director'; }

/* ------------------------------------------------------------------ signing in ------------------------------------------------------------------ */
function view_sign(array $v, int $exp): string { return hash_hmac('sha256', "director|{$v['id']}|{$v['ver']}|$exp|" . hash('sha256', (string)$v['password_hash']), (string)cfg('app_secret')); }
function view_cookie(string $c, int $exp): void { setcookie('lc_director', $c, ['expires' => $exp, 'path' => '/', 'secure' => PHP_SAPI !== 'cli-server', 'httponly' => true, 'samesite' => 'Strict']); }
function view_open(array $v): void { $exp = time() + VIEW_DAYS * 86400; view_cookie("{$v['id']}.$exp." . view_sign($v, $exp), $exp); q('UPDATE viewers SET last_login_at = ? WHERE id = ?', [now_db(), $v['id']]); }
/** The person who is signed in. Removing them, or a new password, ends every old session at once. */
function view_who(): array {
  $p = explode('.', (string)($_COOKIE['lc_director'] ?? '')); if (count($p) !== 3 || !preg_match('/^[a-f0-9-]{36}$/', $p[0]) || !ctype_digit($p[1]) || (int)$p[1] < time()) throw new ApiError('Please sign in.', 401);
  $v = q_one('SELECT * FROM viewers WHERE id = ? AND is_on = 1 AND password_hash IS NOT NULL', [$p[0]]); if (!$v || !hash_equals(view_sign($v, (int)$p[1]), $p[2])) throw new ApiError('Please sign in again.', 401); return $v;
}
function view_email(array $b): string { $e = strtolower(trim((string)($b['email'] ?? ''))); if (strlen($e) > 190 || !filter_var($e, FILTER_VALIDATE_EMAIL)) throw new ApiError('Type your email address.'); return $e; }
/** The first time, or after a forgotten password: a code goes to the email address, so only its owner can make the password. */
function view_code(array $b): array {
  $e = view_email($b); if (rate_limited(visitor_key('vcode'), 8, 3600) || rate_limited('vcode:' . hash('sha256', $e), 4, 3600)) throw new ApiError('Too many tries. Please wait an hour.', 429);
  after_reply(function () use ($e) { if (!q_val('SELECT 1 FROM viewers WHERE email = ? AND is_on = 1', [$e])) return; $code = (string)random_int(100000, 999999); q('REPLACE INTO portal_codes (email, code_hash, tries, expires_at) VALUES (?,?,0,?)', ['director:' . $e, password_hash($code, PASSWORD_DEFAULT), gmdate('Y-m-d H:i:s', time() + 900)]); require_once APP_DIR . '/lib/mailer.php';
    send_mail($e, "Your LC Global Holdings code: $code", '<div style="font:16px/1.6 Arial,sans-serif;color:#0C1224"><p>Here is your code to make your password for the LC Global Holdings accounts page:</p><p style="font-size:34px;font-weight:bold;letter-spacing:6px;color:#0059E0;margin:14px 0">' . $code . '</p><p>It works for 15 minutes. Do not give it to anyone. If you did not ask for it, you can ignore this email.</p></div>', ['kind' => 'director_code']); });
  return ['ok' => true];   // the same answer for every email address
}
function view_password(array $b): array {
  $e = view_email($b); $c = preg_replace('/\D/', '', (string)($b['code'] ?? '')); $p = (string)($b['password'] ?? ''); if (rate_limited(visitor_key('vset'), 20, 3600)) throw new ApiError('Too many tries. Please wait an hour.', 429);
  if (mb_strlen($p) < 10) throw new ApiError('Use at least 10 letters or numbers for the password.'); if (strlen($p) > 200) throw new ApiError('That password is too long.'); if (in_array(strtolower($p), [$e, 'password123', '1234567890', 'password1234', strstr($e, '@', true)], true)) throw new ApiError('That password is too easy to guess.');
  $r = q_one('SELECT * FROM portal_codes WHERE email = ?', ['director:' . $e]); $bad = new ApiError('That code is wrong or too old. Ask for a new one.'); if (!$r || strtotime($r['expires_at'] . ' UTC') < time() || (int)$r['tries'] >= 5) throw $bad;
  q('UPDATE portal_codes SET tries = tries + 1 WHERE email = ?', ['director:' . $e]); if (!password_verify($c, $r['code_hash'])) throw $bad; $v = q_one('SELECT * FROM viewers WHERE email = ? AND is_on = 1', [$e]); if (!$v) throw $bad; q('DELETE FROM portal_codes WHERE email = ?', ['director:' . $e]); $first = $v['password_hash'] === null;
  q('UPDATE viewers SET password_hash = ?, ver = ver + 1, updated_at = ? WHERE id = ?', [password_hash($p, PASSWORD_DEFAULT), now_db(), $v['id']]); q('DELETE FROM rate_limits WHERE bucket = ?', ['vlogin:' . hash('sha256', $e)]); view_open(q_one('SELECT * FROM viewers WHERE id = ?', [$v['id']]));
  alert_me($v['name'] . ($first ? ' opened the accounts page' : ' made a new password'), ['Who' => $v['name'], 'Page' => 'Director page', 'If this was not them' => 'Remove them on your Accountant page'], 'books'); return ['ok' => true];
}
function view_login(array $b): array {
  $e = view_email($b); $k = 'vlogin:' . hash('sha256', $e); if (rate_limited(visitor_key('vlogin'), 15, 900) || rate_limited($k, 8, 900)) throw new ApiError('Too many tries. Please wait 15 minutes.', 429);
  $v = q_one('SELECT * FROM viewers WHERE email = ? AND is_on = 1', [$e]); $h = $v['password_hash'] ?? '$2y$10$HxHY6ulR6RDHjTSOCJDHN.n6cKOjHITRsp2VVrrjcqcnhglICwXjK'; if (!password_verify((string)($b['password'] ?? ''), $h) || !$v || $v['password_hash'] === null) throw new ApiError('That email or password is wrong. The first time, tap "Make my password".'); q('DELETE FROM rate_limits WHERE bucket = ?', [$k]); view_open($v); return ['ok' => true];
}

/* ------------------------------------------------------------------ what the director sees ------------------------------------------------------------------ */
function view_home(array $b): array {
  $v = view_who(); $t = sa_today(); $m = preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', (string)($b['month'] ?? '')) ? $b['month'] : substr($t, 0, 7); $from = "$m-01"; $to = (new DateTimeImmutable($from))->modify('+1 month')->format('Y-m-d'); $books = $v['scope'] === 'all' ? ['lcgh', 'lcds'] : ['lcgh']; $parts = [];
  foreach ($books as $k) {
    $s = ['in' => 0.0, 'cost' => 0.0, 'me' => 0.0, 'saved' => 0.0, 'other' => 0.0, 'client' => 0.0]; $by = [];
    foreach (q_all("SELECT direction, category, SUM(amount) v FROM bank_tx WHERE book = ? AND status = 'ok' AND happened_at >= ? AND happened_at < ? GROUP BY 1, 2 ORDER BY v DESC", [$k, $from, $to]) as $r) { $x = (float)$r['v']; $c = $r['category']; if ($c === 'Between my accounts') continue; if ($c === 'Saving for a goal') { $s['saved'] += $x; continue; } if ($c === 'Back from savings') { $s['saved'] -= $x; continue; } if ($r['direction'] === 'in') { $s['in'] += $x; if (in_array($c, ['Client payment', 'Other money in'], true)) $s['client'] += $x; if ($c === 'Refund') $s['cost'] -= $x; } elseif ($c === 'Money to me') $s['me'] += $x; elseif ($c === 'Money to the other director') $s['other'] += $x; else { if ($c !== 'Tax') $s['cost'] += $x; $by[] = [$c, $x]; } }
    $parts[] = ['name' => BOOKS[$k], 'sum' => array_map(fn($x) => round($x, 2), $s) + ['made' => round($s['client'] - $s['cost'], 2)], 'by' => $by, 'waiting' => (int)q_val("SELECT COUNT(*) FROM bank_tx WHERE book = ? AND status = 'ask'", [$k]),
      'bank' => array_map(fn($a) => ['tail' => substr($a['tail'], -4), 'balance' => (float)$a['balance'], 'at' => substr((string)$a['balance_at'], 0, 10)], q_all('SELECT tail, balance, balance_at FROM bank_accounts WHERE book = ? AND balance IS NOT NULL', [$k])),
      'list' => array_map(fn($r) => ['day' => substr($r['happened_at'], 0, 10), 'in' => $r['direction'] === 'in', 'amount' => (float)$r['amount'], 'who' => hide_numbers((string)$r['who']), 'what' => $r['status'] !== 'ok' ? 'Not sorted yet' : ['Money to me' => 'Taken out by Lazarus', 'Money to the other director' => 'Used by the other director', 'Money I put in' => 'Put in by Lazarus', 'Between my accounts' => 'Between our accounts'][$r['category']] ?? $r['category']], q_all('SELECT happened_at, direction, amount, who, category, status FROM bank_tx WHERE book = ? AND doubt = 0 AND happened_at >= ? AND happened_at < ? ORDER BY happened_at DESC LIMIT 500', [$k, $from, $to]))];
  }
  $x = tax_view(null, $from); $g = goals_view(); $p = tax_plan();
  return ['name' => $v['name'], 'today' => $t, 'month' => $m, 'mine' => view_mine($v), 'kinds' => VIEW_KINDS, 'parts' => $parts, 'tax' => array_intersect_key($x, array_flip(['year', 'in', 'cost', 'made', 'paid', 'aside', 'pct'])), 'jobs' => $p['jobs'], 'done' => $p['done'], 'goals' => array_intersect_key($g, array_flip(['goals', 'saved', 'free', 'pace', 'profit', 'seen', 'unsorted']))];
}

/* ------------------------------------------------------------------ Lazarus decides who may look ------------------------------------------------------------------ */
function viewers_list(): array { return ['link' => view_link(), 'people' => array_map(fn($v) => ['id' => $v['id'], 'name' => $v['name'], 'email' => $v['email'], 'scope' => $v['scope'], 'tax_mail' => (bool)$v['tax_mail'], 'ready' => $v['password_hash'] !== null, 'last' => $v['last_login_at'] ? iso_from_db($v['last_login_at']) : null], q_all('SELECT * FROM viewers WHERE is_on = 1 ORDER BY created_at'))]; }
function viewers_set(array $b): string {
  $id = (string)($b['id'] ?? ''); $v = $id !== '' ? q_one('SELECT * FROM viewers WHERE id = ?', [$id]) : null; if ($id !== '' && !$v) throw new ApiError('That person is not on the list any more.', 404);
  switch ($b['do']) {
    case 'viewer-save': $n = mb_substr(trim((string)($b['name'] ?? '')), 0, 120); if (mb_strlen($n) < 2) throw new ApiError('Type the name.'); $e = view_email($b); $s = (string)($b['scope'] ?? ''); if (!in_array($s, ['lcgh', 'all'], true)) throw new ApiError('Choose which money this person can see.'); $o = q_one('SELECT * FROM viewers WHERE email = ? AND id <> ?', [$e, $id]); if ($o) throw new ApiError('That email address is already on the list.'); if (q_val('SELECT 1 FROM admin_users WHERE email = ?', [$e])) throw new ApiError('That is your own login. Use the other person’s email.');
      if ($v) { $new = $e !== $v['email']; q('UPDATE viewers SET name = ?, email = ?, scope = ?, tax_mail = ?, password_hash = ?, ver = ver + ?, updated_at = ? WHERE id = ?', [$n, $e, $s, !empty($b['tax_mail']) ? 1 : 0, $new ? null : $v['password_hash'], $new ? 1 : 0, now_db(), $id]); return $new ? 'Saved. They make a new password with the new email.' : 'Saved.'; }
      if ((int)q_val('SELECT COUNT(*) FROM viewers') >= 10) throw new ApiError('10 people is the most.'); row_insert('viewers', ['name' => $n, 'email' => $e, 'scope' => $s, 'tax_mail' => !empty($b['tax_mail'])]); return $n . ' can now make a password.';
    case 'viewer-invite': require_once APP_DIR . '/lib/mailer.php'; if (rate_limited('vinvite:' . $id, 5, 86400)) throw new ApiError('You already sent this a few times today.', 429); $f = strtok($v['name'], ' ');
      $r = send_mail($v['email'], 'Your LC Global Holdings accounts page', '<div style="font:16px/1.6 Arial,sans-serif;color:#0C1224"><p>Hi ' . h($f) . ',</p><p>I made you a page where you can follow the money of LC Global Holdings: what came in, what went out, our goals, and when the tax returns must be done.</p><p><a href="' . h(view_link()) . '" style="display:inline-block;padding:12px 20px;border-radius:10px;background:#0059E0;color:#fff;text-decoration:none">Open the page</a></p><p>The first time, tap <b>Make my password</b> and use this email address. You get a code by email, then you choose your own password.</p><p>Lazarus</p></div>', ['kind' => 'director_invite']); if (!$r['sent']) throw new ApiError($r['error'] ?: 'The email did not go out.'); return 'Sent to ' . $v['email'] . '.';
    case 'viewer-remove': q('UPDATE bank_tx SET ask_who = NULL, ask_at = NULL, ask_new = 0 WHERE ask_who = ?', [$id]); q('DELETE FROM viewers WHERE id = ?', [$id]); q('DELETE FROM portal_codes WHERE email = ?', ['director:' . $v['email']]); return $v['name'] . ' cannot open the page any more.';
  }
  throw new ApiError('Unknown action.', 404);
}
/** The tax reminders also go to the people who asked for them. */
function viewers_tax(string $subject, array $lines): void {
  foreach (q_all('SELECT * FROM viewers WHERE is_on = 1 AND tax_mail = 1 AND password_hash IS NOT NULL') as $v) try { require_once APP_DIR . '/lib/mailer.php'; $h = ''; foreach ($lines as $k => $x) $h .= '<p style="margin:0 0 10px"><b>' . h($k) . ':</b> ' . h($x) . '</p>'; send_mail($v['email'], $subject, '<div style="font:16px/1.6 Arial,sans-serif;color:#0C1224">' . $h . '<p><a href="' . h(view_link()) . '">Open the accounts page</a></p></div>', ['kind' => 'director_tax']); } catch (Throwable $e) { log_error($e); }
}

/* ------------------------------------------------------------------ the shared card: the director says what their payments were for ------------------------------------------------------------------ */
const VIEW_KINDS = ['Transport', 'Fuel', 'Meals', 'Data', 'Equipment', 'Software', 'Hosting', 'Marketing', 'Freelancers', 'Car costs', 'Other', 'Money to the other director'];
function upgrade_viewers2(): void { foreach (['ask_who CHAR(36) NULL', 'ask_at DATETIME(6) NULL', 'ask_new TINYINT(1) NOT NULL DEFAULT 0'] as $c) try { db()->exec("ALTER TABLE bank_tx ADD COLUMN $c"); } catch (PDOException $e) { if (($e->errorInfo[1] ?? 0) !== 1060) throw $e; } }
/** Lazarus asks the director about payments, or takes the question back. */
function ask_who(array $b): string {
  $w = (string)($b['who'] ?? ''); $v = $w === '' ? null : q_one('SELECT * FROM viewers WHERE id = ? AND is_on = 1', [$w]); if ($w !== '' && !$v) throw new ApiError('That person is not on the list any more.', 404); $n = 0;
  foreach (array_slice(array_filter((array)($b['ids'] ?? []), 'is_string'), 0, 200) as $i) $n += q("UPDATE bank_tx SET ask_who = ?, ask_at = ?, ask_new = ? WHERE id = ? AND status = 'ask' AND direction = 'out' AND doubt = 0 AND book IN ('lcds','lcgh')", [$v['id'] ?? null, $v ? now_db() : null, $v ? 1 : 0, $i])->rowCount();
  if (!$n) throw new ApiError('Those payments are sorted already.'); return $v ? strtok($v['name'], ' ') . ' gets one email about ' . ($n === 1 ? 'this payment.' : "these $n payments.") : 'Back on your list.';
}
/** What waits for this person: what Lazarus asked them, and other unexplained payments in the part they may see. */
function view_mine(array $v): array {
  $f = fn($r) => ['id' => $r['id'], 'day' => substr($r['happened_at'], 0, 10), 'time' => $r['how'] === 'Statement' ? null : substr($r['happened_at'], 11, 5), 'amount' => (float)$r['amount'], 'who' => hide_numbers((string)$r['who']), 'word' => rule_word($r['who'])]; $c = "SELECT id, happened_at, how, amount, who FROM bank_tx WHERE status = 'ask' AND direction = 'out' AND doubt = 0"; $s = $v['scope'] === 'all' ? "'lcgh','lcds'" : "'lcgh'";
  return ['asked' => array_map($f, q_all("$c AND book IN ('lcgh','lcds') AND ask_who = ? ORDER BY happened_at DESC LIMIT 200", [$v['id']])), 'open' => array_map($f, q_all("$c AND book IN ($s) AND ask_who IS NULL ORDER BY happened_at DESC LIMIT 200"))];
}
function view_answer(array $b): array {
  $v = view_who(); if (rate_limited('vans:' . $v['id'], 400, 86400)) throw new ApiError('That is enough for today. Carry on tomorrow.', 429); $may = $v['scope'] === 'all' ? ['lcgh', 'lcds'] : ['lcgh']; $me = strtok($v['name'], ' '); $not = !empty($b['not_me']); $k = (string)($b['kind'] ?? ''); $note = mb_substr(trim((string)($b['note'] ?? '')), 0, 200);
  if (!$not) { if (!in_array($k, VIEW_KINDS, true)) throw new ApiError('Tap what it was for.'); if (mb_strlen($note) < 3) throw new ApiError('Type in a few words what you bought and why.'); } $n = 0; $w = null;
  foreach (array_slice(array_filter((array)($b['ids'] ?? []), 'is_string'), 0, 200) as $i) {
    $t = q_one("SELECT * FROM bank_tx WHERE id = ? AND status = 'ask' AND direction = 'out' AND doubt = 0", [mb_substr($i, 0, 36)]); if (!$t || !in_array($t['book'], ['lcgh', 'lcds'], true)) continue; $asked = $t['ask_who'] === $v['id'];
    if (!$asked && ($not || $t['ask_who'] !== null || !in_array($t['book'], $may, true))) continue; $w ??= rule_word($t['who']); if (rule_word($t['who']) !== $w) continue;   // one answer is only for payments with the same name
    if ($not) $n += q("UPDATE bank_tx SET ask_who = NULL, ask_at = NULL, ask_new = 0, note = ?, updated_at = ? WHERE id = ? AND status = 'ask'", ["$me says: not me", now_db(), $t['id']])->rowCount();
    else { $x = q("UPDATE bank_tx SET category = ?, status = 'ok', auto = 0, note = ?, ask_who = ?, ask_new = 0, updated_at = ? WHERE id = ? AND status = 'ask'", [$k, "$me: $note", $v['id'], now_db(), $t['id']])->rowCount(); if ($x) tx_expense($t['id']); $n += $x; }
  }
  if (!$n) throw new ApiError('Somebody already answered this one. Open the page again.'); return ['ok' => true, 'n' => $n];
}
/** When Lazarus gets the email with questions, the director gets one too, about the payments they may see. Whoever knows it answers. */
function viewers_help(): void {
  foreach (q_all('SELECT * FROM viewers WHERE is_on = 1') as $v) try {
    $m = view_mine($v); $all = array_merge($m['asked'], $m['open']); if (!$all) continue; $g = []; foreach ($all as $r) $g[$r['word']][] = $r; $n = count($all); $h = ''; foreach (array_slice(array_values($g), 0, 12) as $l) { $c = count($l); $h .= '<li style="margin:0 0 6px">' . h(rand2(array_sum(array_column($l, 'amount'))) . ' to ' . $l[0]['who'] . ($c > 1 ? " ($c payments)" : ', ' . pretty_day($l[0]['day']))) . '</li>'; } if (count($g) > 12) $h .= '<li>And ' . (count($g) - 12) . ' more on the page.</li>'; require_once APP_DIR . '/lib/mailer.php';
    $r = send_mail($v['email'], $n === 1 ? 'Do you know what this payment was for?' : "Do you know what these $n payments were for?", '<div style="font:16px/1.6 Arial,sans-serif;color:#0C1224"><p>Hi ' . h(strtok($v['name'], ' ')) . ',</p><p>Lazarus and you use the same company card, and these payments still need an answer:</p><ul style="padding-left:20px">' . $h . '</ul><p><a href="' . h(view_link()) . '" style="display:inline-block;padding:12px 20px;border-radius:10px;background:#0059E0;color:#fff;text-decoration:none">Answer yours on the page</a></p><p>Only answer the ones you made. Lazarus got the same question and answers his own.</p><p>LC Global Holdings accounts</p></div>', ['kind' => 'director_help']);
    if ($r['sent']) { put_setting('vask_' . substr($v['id'], 0, 8), sa_today()); q("UPDATE bank_tx SET ask_new = 0 WHERE ask_who = ? AND status = 'ask'", [$v['id']]); }
  } catch (Throwable $e) { log_error($e); }
}
/** One email a day at most, ten minutes after Lazarus stopped tapping. */
function viewers_ask(): void {
  $t = sa_today(); $h = (int)gmdate('G', time() + 7200); if ($h < 7 || $h > 20) return;
  foreach (q_all("SELECT v.*, COUNT(*) n, SUM(t.amount) s, MAX(t.ask_at) last FROM bank_tx t JOIN viewers v ON v.id = t.ask_who AND v.is_on = 1 WHERE t.status = 'ask' AND t.ask_new = 1 GROUP BY v.id") as $v) {
    if (strtotime($v['last'] . ' UTC') > time() - 600 || site_setting('vask_' . substr($v['id'], 0, 8)) === $t) continue; put_setting('vask_' . substr($v['id'], 0, 8), $t); require_once APP_DIR . '/lib/mailer.php'; $one = (int)$v['n'] === 1;
    try { $r = send_mail($v['email'], $one ? 'What was this payment for?' : "What were these {$v['n']} payments for?", '<div style="font:16px/1.6 Arial,sans-serif;color:#0C1224"><p>Hi ' . h(strtok($v['name'], ' ')) . ',</p><p>We both use the company card, and I need to know what ' . ($one ? 'one payment' : $v['n'] . ' payments') . ' (' . rand2($v['s']) . ($one ? '' : ' together') . ') ' . ($one ? 'was' : 'were') . ' for, so our tax records are right.</p><p><a href="' . h(view_link()) . '" style="display:inline-block;padding:12px 20px;border-radius:10px;background:#0059E0;color:#fff;text-decoration:none">Answer on the page</a></p><p>If a payment was not yours, tap <b>Not me</b>.</p><p>Lazarus</p></div>', ['kind' => 'director_ask']); if ($r['sent']) q("UPDATE bank_tx SET ask_new = 0 WHERE ask_who = ? AND status = 'ask'", [$v['id']]); } catch (Throwable $e) { log_error($e); }
  }
}
