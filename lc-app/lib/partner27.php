<?php
// The partner's page (/partner): somebody who does part of the work for shared clients sees her own clients, payments, contracts and invoices, and nothing else.
// She has her own login and cookie. She can never see or change bank details, other clients, websites, email or the accountant.
declare(strict_types=1);
require_once __DIR__ . '/share27.php';
require_once __DIR__ . '/books29.php';
require_once __DIR__ . '/billing.php';
require_once __DIR__ . '/report27.php';

const PT_DAYS = 14;
function upgrade_partner(): void {
  $e = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
  db()->exec("CREATE TABLE IF NOT EXISTS partner_invoices (invoice_id CHAR(36) PRIMARY KEY, client_id CHAR(36) NOT NULL, month CHAR(7) NOT NULL, KEY pinv_client (client_id)) $e");
  db()->exec("CREATE TABLE IF NOT EXISTS partner_clients (id CHAR(36) PRIMARY KEY, name VARCHAR(160) NOT NULL, company VARCHAR(160) NULL, email VARCHAR(190) NULL, phone VARCHAR(60) NULL, address VARCHAR(300) NULL, id_no VARCHAR(80) NULL, package VARCHAR(160) NOT NULL, accounts VARCHAR(200) NULL, price DECIMAL(12,2) NOT NULL, start_date DATE NOT NULL, since CHAR(7) NOT NULL, pay_day INT NOT NULL DEFAULT 1, status VARCHAR(10) NOT NULL DEFAULT 'active', stopped_on DATE NULL, contract_id CHAR(36) NULL, by_partner TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME(6) NULL, updated_at DATETIME(6) NULL) $e");
  db()->exec("CREATE TABLE IF NOT EXISTS partner_pays (id CHAR(36) PRIMARY KEY, client_id CHAR(36) NOT NULL, month CHAR(7) NOT NULL, amount DECIMAL(12,2) NOT NULL, price DECIMAL(12,2) NOT NULL, cut DECIMAL(12,2) NOT NULL, paid_on DATE NOT NULL, by_who VARCHAR(10) NOT NULL, seen TINYINT(1) NOT NULL DEFAULT 0, gone TINYINT(1) NOT NULL DEFAULT 0, tx_id CHAR(36) NULL UNIQUE, invoice_id CHAR(36) NULL UNIQUE, payment_id CHAR(36) NULL UNIQUE, cut_sent DATE NULL, cut_got DATE NULL, cut_tx CHAR(36) NULL, created_at DATETIME(6) NULL, updated_at DATETIME(6) NULL, KEY pp_client (client_id, month)) $e");
  foreach (['provider_name VARCHAR(160) NULL', 'provider_title VARCHAR(160) NULL'] as $c) try { db()->exec("ALTER TABLE contracts ADD COLUMN $c"); } catch (PDOException $x) { if (($x->errorInfo[1] ?? 0) !== 1060) throw $x; }
  // this table comes last: when it is there, everything is there
  db()->exec("CREATE TABLE IF NOT EXISTS partners (id CHAR(36) PRIMARY KEY, name VARCHAR(120) NOT NULL, business VARCHAR(120) NOT NULL, email VARCHAR(190) NOT NULL UNIQUE, part DECIMAL(5,2) NOT NULL DEFAULT 70, password_hash VARCHAR(255) NULL, ver INT NOT NULL DEFAULT 1, packages TEXT NULL, template CHAR(36) NULL, late_told TEXT NULL, late_on DATE NULL, last_login_at DATETIME(6) NULL, created_at DATETIME(6) NULL, updated_at DATETIME(6) NULL) $e");
}
/** How each client pays: by card every month (Paystack), or by EFT after an invoice. Runs once. */
function upgrade_partner2(): void {
  try { db()->exec("ALTER TABLE partner_clients ADD COLUMN pay_by VARCHAR(10) NOT NULL DEFAULT 'paystack'"); } catch (PDOException $e) { if (($e->errorInfo[1] ?? 0) !== 1060) throw $e; }
  q("UPDATE partner_clients p JOIN contracts c ON c.id = p.contract_id SET p.pay_by = 'eft' WHERE c.payment_method <> 'paystack'");
}
/** The first month in two payments: half upfront, the rest later. The full price starts in the second month. Runs once. */
function upgrade_partner3(): void {
  foreach (['contracts ADD COLUMN card_from DATE NULL', 'contracts ADD COLUMN split TEXT NULL', 'partner_clients ADD COLUMN split_on DATE NULL'] as $c) try { db()->exec("ALTER TABLE $c"); } catch (PDOException $e) { if (($e->errorInfo[1] ?? 0) !== 1060) throw $e; }
}
/** [first part, second part, when the first is due, when the second is due, when the full price starts], or nothing. */
function pt_split(array $c): ?array {
  if (empty($c['split_on'])) return null; $s = substr($c['start_date'], 0, 10); $a = round((float)$c['price'] / 2, 2); $from = pt_due($c, pt_next(substr($s, 0, 7)));
  return ['a' => $a, 'b' => round((float)$c['price'] - $a, 2), 'a_by' => $s, 'b_by' => substr($c['split_on'], 0, 10), 'from' => $from, 'month' => substr($s, 0, 7)];
}
/** Puts the two payments of the first month in the contract. Only the sentences about paying change. */
function pt_split_words(array $cl, array $sp, bool $eft, float $price): array {
  $z = fn($v) => pt_amounts($v)[0]; $f = pt_long($sp['from']); $end = (new DateTimeImmutable($sp['from']))->modify('-1 day')->format('Y-m-d'); $n = (int)substr($sp['from'], 8); $th = $n . ($n % 100 >= 11 && $n % 100 <= 13 ? 'th' : (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th')); $hit = array_fill(0, 5, 0);
  $re = $eft ? [] : [
    '/Payment is made online through Paystack\. The Service Provider will send the Client a secure payment link\./u' => "For the first month, payment is made by EFT to the banking details shown with this agreement and on each invoice, using the document number as the payment reference. From $f, payment is made online through Paystack, and the Service Provider will send the Client a secure payment link.",
    '/The client authorises (.{3,80}?) to charge their card/u' => "From $f, the client authorises \$1 to charge their card",
    '/Subscription start date: ([^.]*)\./u' => "Service start date: \$1. First card payment: $f.",
    '/Payment is made by monthly subscription through Paystack and is charged automatically each month on the same date as the start date\./u' => "The first month is paid in two parts, as set out under Fees & Payment. From $f, payment is made by monthly subscription through Paystack and is charged automatically on the $th of each month.",
  ];
  foreach ($cl as &$k) { $o = [];
    foreach ($k['paras'] ?? [] as $x) { $i = 0; foreach ($re as $a => $b) { $x = preg_replace($a, $b, (string)$x, -1, $m); $hit[$i++] += $m; } $o[] = $x;
      if (!$hit[4] && preg_match('/^The Client will pay .+ every month/u', $x)) { $hit[4] = 1; $o[] = 'First month only (' . pt_long($sp['a_by']) . ' to ' . pt_long($end) . '): at the request of the Client, the fee of ' . $z($price) . ' is paid in two parts. ' . $z($sp['a']) . ' is paid upfront, by ' . pt_long($sp['a_by']) . ', and the remaining ' . $z($sp['b']) . ' is paid by ' . pt_long($sp['b_by']) . '.'; $o[] = "From the second month, which starts on $f, the Client pays the full " . $z($price) . ' every month. The two parts are for the first month only.'; } }
    $k['paras'] = $o; } unset($k);
  if (!$hit[4] || (!$eft && in_array(0, $hit, true))) { log_error(new RuntimeException('split contract: a sentence was not found: ' . json_encode($hit))); throw new ApiError('The two payments could not be put in the contract. Ask Lazarus.'); } return $cl;
}
function pt_link(): string { return rtrim((string)cfg('site_url'), '/') . '/partner'; }
function pt_the(): ?array { return q_one('SELECT * FROM partners ORDER BY created_at LIMIT 1'); }
function pt_first(string $n): string { return (string)strtok($n, ' '); }

/* ------------------------------------------------------------------ signing in ------------------------------------------------------------------ */
function pt_sign(array $p, int $exp): string { return hash_hmac('sha256', "partner|{$p['id']}|{$p['ver']}|$exp|" . hash('sha256', (string)$p['password_hash']), (string)cfg('app_secret')); }
function pt_cookie(string $c, int $exp): void { setcookie('lc_partner', $c, ['expires' => $exp, 'path' => '/', 'secure' => PHP_SAPI !== 'cli-server', 'httponly' => true, 'samesite' => 'Strict']); }
function pt_open(array $p): void { $exp = time() + PT_DAYS * 86400; pt_cookie("{$p['id']}.$exp." . pt_sign($p, $exp), $exp); q('UPDATE partners SET last_login_at = ? WHERE id = ?', [now_db(), $p['id']]); }
/** Who is signed in. A new password, or removing the partner, ends every old session at once. */
function pt_who(): array {
  $c = explode('.', (string)($_COOKIE['lc_partner'] ?? '')); if (count($c) !== 3 || !preg_match('/^[a-f0-9-]{36}$/', $c[0]) || !ctype_digit($c[1]) || (int)$c[1] < time()) throw new ApiError('Please sign in.', 401);
  $p = q_one('SELECT * FROM partners WHERE id = ? AND password_hash IS NOT NULL', [$c[0]]); if (!$p || !hash_equals(pt_sign($p, (int)$c[1]), $c[2])) throw new ApiError('Please sign in again.', 401); return $p;
}
function pt_mail(array $b): string { $e = strtolower(trim((string)($b['email'] ?? ''))); if (strlen($e) > 190 || !filter_var($e, FILTER_VALIDATE_EMAIL)) throw new ApiError('Type your email address.'); return $e; }
function pt_wrap(string $h): string { return '<div style="font:16px/1.6 Arial,sans-serif;color:#0C1224">' . $h . '</div>'; }
function pt_button(string $u, string $t): string { return '<p><a href="' . h($u) . '" style="display:inline-block;background:#0059E0;color:#fff;text-decoration:none;font-weight:bold;padding:13px 22px;border-radius:10px">' . h($t) . '</a></p>'; }
/** The first time, or after a forgotten password: a code goes to her email address, so only she can make the password. */
function pt_code(array $b): array {
  $e = pt_mail($b); if (rate_limited(visitor_key('ptcode'), 8, 3600) || rate_limited('ptcode:' . hash('sha256', $e), 4, 3600)) throw new ApiError('Too many tries. Please wait an hour.', 429);
  after_reply(function () use ($e) {
    if (!q_val('SELECT 1 FROM partners WHERE email = ?', [$e])) return; $code = (string)random_int(100000, 999999); q('REPLACE INTO portal_codes (email, code_hash, tries, expires_at) VALUES (?,?,0,?)', ['partner:' . $e, password_hash($code, PASSWORD_DEFAULT), gmdate('Y-m-d H:i:s', time() + 900)]); require_once APP_DIR . '/lib/mailer.php';
    send_mail($e, "Your partner page code: $code", pt_wrap('<p>Here is your code to make your password:</p><p style="font-size:34px;font-weight:bold;letter-spacing:6px;color:#0059E0;margin:14px 0">' . $code . '</p><p>It works for 15 minutes. If you did not ask for it, you can ignore this email.</p>'), ['kind' => 'partner_code']);
  });
  return ['ok' => true];   // the same answer for every email address
}
function pt_password(array $b): array {
  $e = pt_mail($b); $c = preg_replace('/\D/', '', (string)($b['code'] ?? '')); $w = (string)($b['password'] ?? ''); if (rate_limited(visitor_key('ptset'), 20, 3600)) throw new ApiError('Too many tries. Please wait an hour.', 429);
  if (mb_strlen($w) < 10) throw new ApiError('Use at least 10 letters or numbers for the password.'); if (strlen($w) > 200) throw new ApiError('That password is too long.'); if (in_array(strtolower($w), [$e, 'password123', '1234567890', 'password1234', strstr($e, '@', true)], true)) throw new ApiError('That password is too easy to guess.');
  $r = q_one('SELECT * FROM portal_codes WHERE email = ?', ['partner:' . $e]); $bad = new ApiError('That code is wrong or too old. Ask for a new one.'); if (!$r || strtotime($r['expires_at'] . ' UTC') < time() || (int)$r['tries'] >= 5) throw $bad;
  q('UPDATE portal_codes SET tries = tries + 1 WHERE email = ?', ['partner:' . $e]); if (!password_verify($c, $r['code_hash'])) throw $bad; $p = q_one('SELECT * FROM partners WHERE email = ?', [$e]); if (!$p) throw $bad; q('DELETE FROM portal_codes WHERE email = ?', ['partner:' . $e]); $first = $p['password_hash'] === null;
  q('UPDATE partners SET password_hash = ?, ver = ver + 1, updated_at = ? WHERE id = ?', [password_hash($w, PASSWORD_DEFAULT), now_db(), $p['id']]); q('DELETE FROM rate_limits WHERE bucket = ?', ['ptlogin:' . hash('sha256', $e)]); pt_open(q_one('SELECT * FROM partners WHERE id = ?', [$p['id']]));
  after_reply(fn() => alert_me($p['name'] . ($first ? ' opened the partner page' : ' made a new password'), ['Who' => $p['name'], 'If this was not them' => 'Remove them on your Partner page'], 'partner')); return ['ok' => true];
}
function pt_login(array $b): array {
  $e = pt_mail($b); $k = 'ptlogin:' . hash('sha256', $e); if (rate_limited(visitor_key('ptlogin'), 15, 900) || rate_limited($k, 8, 900)) throw new ApiError('Too many tries. Please wait 15 minutes.', 429);
  $p = q_one('SELECT * FROM partners WHERE email = ?', [$e]); $h = $p['password_hash'] ?? '$2y$10$HxHY6ulR6RDHjTSOCJDHN.n6cKOjHITRsp2VVrrjcqcnhglICwXjK'; if (!password_verify((string)($b['password'] ?? ''), $h) || !$p || $p['password_hash'] === null) throw new ApiError('That email or password is wrong. The first time, tap "Make my password".');
  q('DELETE FROM rate_limits WHERE bucket = ?', [$k]); pt_open($p); return ['ok' => true];
}

/* ------------------------------------------------------------------ months and money ------------------------------------------------------------------ */
function pt_next(string $m, int $n = 1): string { return (new DateTimeImmutable("$m-01"))->modify(($n < 0 ? '' : '+') . "$n month")->format('Y-m'); }
function pt_due(array $c, string $m): string { $d = "$m-" . str_pad((string)min((int)$c['pay_day'], (int)(new DateTimeImmutable("$m-01"))->format('t')), 2, '0', STR_PAD_LEFT); return max($d, substr($c['start_date'], 0, 10)); }
/** Every month of this client up to now (or longer when paid early): what was due, what was paid, and whether it is late. */
function pt_months(array $c, array $pays): array {
  $t = sa_today(); $end = $c['stopped_on'] ? substr($c['stopped_on'], 0, 7) : substr($t, 0, 7); foreach ($pays as $p) $end = max($end, $p['month']); $o = [];
  for ($m = $c['since'], $i = 0; $m <= $end && $i < 240; $m = pt_next($m), $i++) {
    $l = array_filter($pays, fn($p) => $p['month'] === $m); $need = $l ? (float)end($l)['price'] : (float)$c['price']; $got = array_sum(array_map(fn($p) => (float)$p['amount'], $l)); $due = pt_due($c, $m); $sp = $m === substr($c['start_date'], 0, 7) ? pt_split($c) : null; $half = $sp && $got + 0.005 < $sp['a']; if ($sp && !$half) $due = $sp['b_by'];
    $o[$m] = ['month' => $m, 'need' => $need, 'got' => round($got, 2), 'owed' => round(max(0, ($half && $t <= $sp['b_by'] ? $sp['a'] : $need) - $got), 2), 'due' => $due, 'state' => $got + 0.005 >= $need ? 'paid' : ($due < $t ? 'late' : 'soon')];
  }
  return $o;
}
/** The month a new payment is for: the oldest one that is not paid. */
function pt_open_month(array $c, array $pays, string $day): string {
  foreach (pt_months($c, $pays) as $m) if ($m['state'] !== 'paid') return $m['month']; $x = array_keys(pt_months($c, $pays)); return $x ? pt_next(end($x)) : max($c['since'], substr($day, 0, 7));
}
function pt_pays(string $client): array { return q_all('SELECT * FROM partner_pays WHERE client_id = ? AND gone = 0 ORDER BY paid_on, created_at', [$client]); }
function pt_client(string $id): array { $c = q_one('SELECT * FROM partner_clients WHERE id = ?', [mb_substr($id, 0, 36)]); if (!$c) throw new ApiError('That client is not there any more.', 404); return $c; }
function pt_add_pay(array $p, array $c, float $amount, string $day, string $by, array $x = []): array {
  db()->beginTransaction();
  try {
    q_one('SELECT id FROM partner_clients WHERE id = ? FOR UPDATE', [$c['id']]); $pays = pt_pays($c['id']); $m = $x['month'] ?? pt_open_month($c, $pays, $day);
    if (!$x && (pt_months($c, $pays)[$m]['state'] ?? '') === 'paid') throw new ApiError((new DateTimeImmutable("$m-01"))->format('F Y') . ' is paid already.');
    $r = row_insert('partner_pays', ['client_id' => $c['id'], 'month' => $m, 'amount' => $amount, 'price' => (float)$c['price'], 'cut' => round($amount * (float)$p['part'] / 100, 2), 'paid_on' => $day, 'by_who' => $by, 'seen' => $by !== 'partner', 'tx_id' => $x['tx_id'] ?? null, 'invoice_id' => $x['invoice_id'] ?? null, 'payment_id' => $x['payment_id'] ?? null]); db()->commit(); return $r;
  } catch (Throwable $e) { db()->rollBack(); throw $e; }
}
/** An invoice and a payment for the same month belong together. When Lazarus says the money is in, the invoice is paid too. */
function pt_settle(string $payId): void {
  $y = q_one('SELECT * FROM partner_pays WHERE id = ? AND gone = 0 AND seen = 1 AND invoice_id IS NULL', [$payId]); if (!$y) return;
  $i = q_one("SELECT i.* FROM partner_invoices n JOIN invoices i ON i.id = n.invoice_id WHERE n.client_id = ? AND n.month = ? AND i.status IN ('sent','viewed','overdue') AND i.amount_paid = 0 AND i.total = ? ORDER BY i.created_at LIMIT 1", [$y['client_id'], $y['month'], $y['amount']]); if (!$i) return;
  require_once __DIR__ . '/data.php'; db()->beginTransaction();
  try {
    $r = row_insert('payments', before_write('payments', ['invoice_id' => $i['id'], 'client_id' => $i['client_id'], 'amount' => (float)$y['amount'], 'method' => 'eft', 'reference' => 'PARTNER-' . strtoupper(substr($y['id'], 0, 8)), 'paid_at' => substr($y['paid_on'], 0, 10) . 'T12:00:00+02:00', 'receipt_number' => next_doc_number('receipt')], null));
    q("UPDATE invoices SET amount_paid = total, status = 'paid', updated_at = ? WHERE id = ?", [now_db(), $i['id']]); q('UPDATE partner_pays SET invoice_id = ? WHERE id = ?', [$i['id'], $y['id']]); db()->commit();
  } catch (Throwable $e) { db()->rollBack(); throw $e; }
  after_write('payments', null, q_one('SELECT * FROM payments WHERE id = ?', [$r['id']]));
}
/** Keeps this page in step with the accountant: money from a shared client, paid invoices, and money that went to the partner. */
function pt_sync(): void {
  $p = pt_the(); if (!$p) return; partner_auto();
  foreach (q_all("SELECT n.*, i.total, (SELECT MAX(y.paid_at) FROM payments y WHERE y.invoice_id = i.id) paid FROM partner_invoices n JOIN invoices i ON i.id = n.invoice_id WHERE i.status = 'paid' AND NOT EXISTS (SELECT 1 FROM partner_pays x WHERE x.invoice_id = n.invoice_id)") as $r) {
    $day = $r['paid'] ? substr(iso_from_db($r['paid']), 0, 10) : sa_today(); $same = q_one('SELECT * FROM partner_pays WHERE client_id = ? AND month = ? AND amount = ? AND invoice_id IS NULL AND gone = 0 LIMIT 1', [$r['client_id'], $r['month'], $r['total']]);
    if ($same) q('UPDATE partner_pays SET invoice_id = ?, seen = 1, updated_at = ? WHERE id = ?', [$r['invoice_id'], now_db(), $same['id']]); else pt_add_pay($p, pt_client($r['client_id']), (float)$r['total'], $day, 'bank', ['invoice_id' => $r['invoice_id'], 'month' => $r['month']]);
  }
  // card payments and other payments that are already written on the contract
  foreach (q_all("SELECT y.*, c.id cid FROM payments y JOIN partner_clients c ON c.contract_id = y.contract_id WHERE y.is_test = 0 AND y.amount > 0 AND NOT EXISTS (SELECT 1 FROM partner_pays x WHERE x.payment_id = y.id OR (x.invoice_id IS NOT NULL AND x.invoice_id = y.invoice_id)) ORDER BY y.paid_at LIMIT 200") as $y) {
    $day = substr(gmdate('Y-m-d H:i:s', strtotime($y['paid_at'] . ' UTC') + 7200), 0, 10); $same = q_one('SELECT id FROM partner_pays WHERE client_id = ? AND amount = ? AND payment_id IS NULL AND gone = 0 AND ABS(DATEDIFF(paid_on, ?)) <= 10 ORDER BY ABS(DATEDIFF(paid_on, ?)) LIMIT 1', [$y['cid'], $y['amount'], $day, $day]);
    if ($same) q('UPDATE partner_pays SET payment_id = ?, seen = 1, updated_at = ? WHERE id = ?', [$y['id'], now_db(), $same['id']]); else pt_add_pay($p, pt_client($y['cid']), (float)$y['amount'], $day, 'bank', ['payment_id' => $y['id']]);
  }
  // what the client filled in when they signed
  q("UPDATE partner_clients p JOIN contracts c ON c.id = p.contract_id SET p.email = COALESCE(p.email, LEFT(LOWER(c.client_email), 190)), p.phone = COALESCE(p.phone, LEFT(c.client_phone, 60)), p.address = COALESCE(p.address, LEFT(c.client_address, 300)), p.id_no = COALESCE(p.id_no, LEFT(c.client_id_no, 80)) WHERE c.status = 'signed' AND (p.email IS NULL OR p.phone IS NULL OR p.address IS NULL OR p.id_no IS NULL)");
  $all = q_all('SELECT * FROM partner_clients');
  foreach (q_all("SELECT t.*, y.invoice_id paid_inv FROM bank_tx t LEFT JOIN payments y ON y.id = t.payment_id WHERE t.direction = 'in' AND t.status = 'ok' AND t.category = 'Client payment' AND t.plan_for = 'partner' AND NOT EXISTS (SELECT 1 FROM partner_pays x WHERE x.tx_id = t.id) ORDER BY t.happened_at LIMIT 200") as $t) {
    if ($t['payment_id'] && ($same = q_one('SELECT id FROM partner_pays WHERE (payment_id = ? OR invoice_id = ?) AND tx_id IS NULL', [$t['payment_id'], $t['paid_inv'] ?: '-']))) { q('UPDATE partner_pays SET tx_id = ?, seen = 1 WHERE id = ?', [$t['id'], $same['id']]); continue; }
    $day = substr($t['happened_at'], 0, 10); $a = (float)$t['amount']; $w = name_words($t['who'] . ' ' . partner_key($t)); $fit = array_values(array_filter($all, fn($c) => (abs((float)$c['price'] - $a) < 0.005 || (($sp = pt_split($c)) && (abs($sp['a'] - $a) < 0.005 || abs($sp['b'] - $a) < 0.005) && pt_open_month($c, pt_pays($c['id']), $day) === $sp['month'])) && $day >= (new DateTimeImmutable($c['since'] . '-01'))->modify('-10 days')->format('Y-m-d')));
    $named = array_values(array_filter($fit, fn($c) => array_intersect($w, array_merge(name_words($c['name']), name_words((string)$c['company']))))); $c = count($named) === 1 ? $named[0] : (!$named && count($fit) === 1 ? $fit[0] : null); if (!$c) continue;
    $same = q_one("SELECT * FROM partner_pays WHERE client_id = ? AND amount = ? AND tx_id IS NULL AND gone = 0 AND ABS(DATEDIFF(paid_on, ?)) <= 10 ORDER BY ABS(DATEDIFF(paid_on, ?)) LIMIT 1", [$c['id'], $a, $day, $day]);
    if ($same) { q('UPDATE partner_pays SET tx_id = ?, seen = 1, updated_at = ? WHERE id = ?', [$t['id'], now_db(), $same['id']]); pt_settle($same['id']); } else pt_settle(pt_add_pay($p, $c, $a, $day, 'bank', ['tx_id' => $t['id']])['id']);
  }
  foreach (q_all("SELECT * FROM bank_tx t WHERE t.direction = 'out' AND t.status = 'ok' AND t.category = 'Partner pay' AND NOT EXISTS (SELECT 1 FROM partner_pays x WHERE x.cut_tx = t.id) ORDER BY t.happened_at LIMIT 200") as $t) {
    $day = substr($t['happened_at'], 0, 10); $l = q_all('SELECT * FROM partner_pays WHERE gone = 0 AND seen = 1 AND cut_tx IS NULL AND (cut_sent IS NULL OR ABS(DATEDIFF(cut_sent, ?)) <= 5) ORDER BY paid_on', [$day]); $one = array_values(array_filter($l, fn($y) => abs((float)$y['cut'] - (float)$t['amount']) < 0.005)); $hit = $one ? [$one[0]] : (count($l) > 1 && abs(array_sum(array_column($l, 'cut')) - (float)$t['amount']) < 0.005 ? $l : []);
    foreach ($hit as $y) q('UPDATE partner_pays SET cut_sent = COALESCE(cut_sent, ?), cut_tx = ?, updated_at = ? WHERE id = ?', [$day, $t['id'], now_db(), $y['id']]);
  }
}

/* ------------------------------------------------------------------ what both of them see ------------------------------------------------------------------ */
function pt_view(array $p, bool $boss): array {
  try { pt_sync(); } catch (Throwable $e) { log_error($e); }
  $t = sa_today(); $m = substr($t, 0, 7); $cl = []; $s = ['clients' => 0, 'in' => 0.0, 'cut' => 0.0, 'wait' => 0.0, 'late' => 0.0, 'all' => 0.0]; $bars = []; for ($i = 5; $i >= 0; $i--) $bars[pt_next($m, -$i)] = 0.0; $site = rtrim((string)cfg('site_url'), '/');
  foreach (q_all("SELECT * FROM partner_clients ORDER BY status = 'active' DESC, name") as $c) {
    $pays = pt_pays($c['id']); $mo = pt_months($c, $pays); $late = array_values(array_filter($mo, fn($x) => $x['state'] === 'late')); $k = $c['contract_id'] ? q_one('SELECT contract_number, token, status, signed_at, signed_name FROM contracts WHERE id = ?', [$c['contract_id']]) : null; if ($c['status'] === 'active') $s['clients']++; $s['late'] += array_sum(array_column($late, 'owed'));
    foreach ($pays as $y) { $a = (float)$y['cut']; $d = substr($y['paid_on'], 0, 7); if ($d === $m) { $s['in'] += (float)$y['amount']; $s['cut'] += $a; } if (isset($bars[$d])) $bars[$d] += $a; if ($y['cut_sent'] || $y['cut_got']) $s['all'] += $a; else $s['wait'] += $a; }
    $cl[] = ['id' => $c['id'], 'name' => $c['name'], 'company' => $c['company'], 'email' => $c['email'], 'phone' => $c['phone'], 'address' => $c['address'], 'id_no' => $c['id_no'], 'package' => $c['package'], 'accounts' => $c['accounts'], 'pay_by' => $c['pay_by'], 'price' => (float)$c['price'], 'cut' => round((float)$c['price'] * (float)$p['part'] / 100, 2), 'start' => substr($c['start_date'], 0, 10), 'since' => $c['since'], 'pay_day' => (int)$c['pay_day'], 'on' => $c['status'] === 'active', 'split' => pt_split($c), 'by_partner' => (bool)$c['by_partner'],
      'months' => array_values(array_reverse($mo)), 'late' => round(array_sum(array_column($late, 'owed')), 2), 'next' => pt_open_month($c, $pays, $t), 'total' => round(array_sum(array_map(fn($y) => (float)$y['amount'], $pays)), 2), 'contract_id' => $boss ? $c['contract_id'] : null,
      'contract' => $k ? ['number' => $k['contract_number'], 'link' => $site . '/contract-sign.html?token=' . $k['token'], 'signed' => $k['signed_at'] ? iso_from_db($k['signed_at']) : null, 'by' => $k['signed_name'], 'status' => $k['status']] : null,
      'pays' => array_map(fn($y) => ['id' => $y['id'], 'month' => $y['month'], 'amount' => (float)$y['amount'], 'cut' => (float)$y['cut'], 'day' => substr($y['paid_on'], 0, 10), 'by' => $y['by_who'], 'seen' => (bool)$y['seen'], 'sent' => $y['cut_sent'], 'got' => $y['cut_got']], array_reverse($pays)),
      'reports' => rp_list($c['id']),
      'invoices' => array_map(fn($i) => ['id' => $i['id'], 'number' => $i['invoice_number'], 'month' => $i['month'], 'total' => (float)$i['total'], 'due' => $i['due_date'], 'status' => $i['status'], 'emailed' => (bool)$i['emailed_at'], 'link' => $site . '/invoice.html?token=' . $i['token']], q_all("SELECT i.*, n.month FROM partner_invoices n JOIN invoices i ON i.id = n.invoice_id WHERE n.client_id = ? AND i.status <> 'cancelled' ORDER BY i.created_at DESC LIMIT 24", [$c['id']]))];
  }
  $o = ['name' => $p['name'], 'business' => $p['business'], 'part' => (float)$p['part'], 'today' => $t, 'month' => $m, 'stats' => array_map(fn($x) => is_float($x) ? round($x, 2) : $x, $s), 'bars' => array_map(fn($k, $v) => [$k, round($v, 2)], array_keys($bars), $bars), 'packages' => pt_packs($p), 'has_contract' => (bool)$p['template'], 'apps' => rp_apps(), 'clients' => $cl];
  return $boss ? $o + ['email' => $p['email'], 'ready' => $p['password_hash'] !== null, 'last' => $p['last_login_at'] ? iso_from_db($p['last_login_at']) : null, 'link' => pt_link(), 'template' => $p['template']] : $o;
}

/* ------------------------------------------------------------------ clients and the contract ------------------------------------------------------------------ */
function pt_money(string $s, string $what): float { $n = preg_replace('/[R\s\x{00A0}]/iu', '', $s); $n = preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $n) ? str_replace(',', '', $n) : str_replace(',', '.', $n); if (!is_numeric($n) || $n <= 0 || $n > 1000000) throw new ApiError("Check $what."); return round((float)$n, 2); }
function pt_date(string $s, string $what): string { if (!preg_match('/^(20\d\d)-(\d\d)-(\d\d)$/', $s, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) throw new ApiError("Choose $what."); return $s; }
function pt_long(string $d): string { return (new DateTimeImmutable(substr($d, 0, 10)))->format('j F Y'); }
/** The packages to start with: name, price a month, how many social media accounts, and what is in it. */
const PT_PACKS = [
  ['Starter Package', 1500.0, 1, ['8 posts per month (2 per week)', 'Content planning and scheduling', 'Captions and hashtag research', 'Basic audience engagement support', 'Monthly account performance report']],
  ['Growth Package', 2000.0, 2, ['8 content pieces per month, adapted for both accounts', 'Content planning and scheduling', 'Captions, hashtags, and creative content ideas', 'Basic audience engagement support', 'Combined monthly performance report']],
];
function pt_packs(array $p): array { $x = json_decode((string)$p['packages'], true); return is_array($x) && $x ? $x : PT_PACKS; }
function pt_words(int $n): string {
  $o = ['', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen']; $t = ['', '', 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'];
  if ($n < 20) return $o[$n]; if ($n < 100) return $t[intdiv($n, 10)] . ($n % 10 ? '-' . $o[$n % 10] : ''); if ($n < 1000) return $o[intdiv($n, 100)] . ' hundred' . ($n % 100 ? ' and ' . pt_words($n % 100) : '');
  $r = $n % 1000; return pt_words(intdiv($n, 1000)) . ' thousand' . ($r ? ($r < 100 ? ' and ' : ' ') . pt_words($r) : '');
}
/** Every way an amount is written in a contract, so the old amount can be swapped for the new one. */
function pt_amounts(float $v): array {
  $i = (int)floor($v + 0.0001); $c = (int)round(($v - $i) * 100); $f = fn($g) => number_format($i, 0, '', $g); $d = '.' . str_pad((string)$c, 2, '0', STR_PAD_LEFT); $z = $c ? $d : ''; $n = "\u{00A0}"; $w = '(' . pt_words($i) . ' rand' . ($c ? ' and ' . pt_words($c) . ' cents' : '') . ')';
  return ['R' . $n . $f($n) . $d, 'R ' . $f(' ') . $d, 'R' . $f(' ') . $d, 'R' . $f(',') . $d, 'R' . $i . $d, 'R' . $f(',') . $z, 'R' . $f($n) . $z, 'R' . $f(' ') . $z, 'R ' . $f(' ') . $z, 'R' . $n . $f($n) . $z, 'R' . $i . $z, $w];
}
/** Lazarus's own signed contract is the example. The words stay the same; only the client, the package, the accounts, the price and the dates change. */
function pt_copy(array $s, array $c, array $packs): array {
  if (!is_array($s['clauses']) || !$s['clauses']) throw new ApiError('That contract cannot be copied. Choose another one.');
  $all = json_encode([$s['clauses'], $s['scope'], $s['additional_terms']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); $new = null; $old = null; foreach ($packs as $k) { if ($k[0] === $c['package']) $new = $k; if (stripos($all, $k[0]) !== false) $old = $k; } if (!$new) throw new ApiError('Choose one of the packages, so the contract has the right words.');
  $acc = trim((string)$c['accounts']); $n = max(1, (int)$new[2]); if ($acc === '') throw new ApiError($n > 1 ? 'Type which social media accounts it is for.' : 'Type which social media account it is for.');
  $who = fn($n, $co) => $co ? "$n ($co)" : $n; $day = substr((string)$s['start_date'], 0, 10); $yr = fn($d) => pt_long((new DateTimeImmutable($d))->modify('+1 year')->format('Y-m-d')); $start = substr($c['start_date'], 0, 10);
  $map = [$who($s['client_name'], $s['client_company']) => $who($c['name'], $c['company']), $s['client_name'] => $c['name']]; if ($s['client_company']) $map[$s['client_company']] = $c['company'] ?: $c['name'];
  foreach (array_combine(pt_amounts((float)$s['recurring_amount']), pt_amounts((float)$c['price'])) as $x => $y) $map[$x] = $y; if ($day) $map += [pt_long($day) => pt_long($start), $yr($day) => $yr($start)]; if ($old) $map[$old[0]] = $new[0];
  $num = ['zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine'][min(9, $n)]; $was = '';
  if (preg_match('/\w+ \(\d+\) social media accounts?: ([^.]+)\./u', (string)$s['scope'], $m)) { $was = trim($m[1]); $map[$m[0]] = "$num ($n) social media " . ($n > 1 ? 'accounts' : 'account') . ": $acc."; $map["$was account"] = $acc . ($n > 1 ? ' accounts' : ' account'); $map["$was account set-up"] = "$acc account set-up"; $map[$was] = $acc; }
  // the example is a card contract. For EFT, only the sentences about paying change
  $eft = $c['pay_by'] === 'eft'; if ($s['payment_method'] !== 'paystack') throw new ApiError('Choose a contract that is paid through Paystack as the example.');
  $re = $eft ? [
    '/Payment is made online through Paystack\. The Service Provider will send the Client a secure payment link\./u' => 'Payment is made by EFT to the banking details shown with this agreement and on each invoice, using the document number as the payment reference.',
    '/The client authorises [^.]*?(?:L\.C[^.]*)? to charge their card the agreed amount every month via Paystack until the subscription is cancelled in writing\./u' => 'The Client will pay the agreed amount every month by EFT. The Service Provider will issue an invoice for each month.',
    '/Card payment; the subscription renews automatically\./u' => 'Paid by EFT; the service continues every month until it is cancelled.',
    '/Failed card payments will be retried automatically for up to 14 days; if payment cannot be collected the Client will be sent a payment request\./u' => 'If an invoice is not paid on time, the Client will be sent a payment request.',
    '/Payment is made by monthly subscription through Paystack and is charged automatically each month on the same date as the start date\./u' => 'Payment is made by EFT each month, on the same date as the start date, after an invoice is sent to the client.',
    '/Failed payments: If a Paystack payment fails, it will be retried\./u' => 'Late payments: If an invoice is not paid on time, the client will be reminded.',
  ] : [];
  if ($n > 1) $map['a monthly account performance report'] = 'a combined monthly performance report'; unset($map['']); $f = fn($t) => $t === null ? null : strtr($re ? preg_replace(array_keys($re), array_values($re), (string)$t) : (string)$t, $map);
  // the same package keeps its own list from the example. Another package gets its own list, with the free set-up from the example at the end
  $had = array_values(array_map('strval', (array)$s['deliverables'])); $list = $old && $old[0] === $new[0] ? array_map($f, $had) : array_merge($new[3] ?? [], array_map($f, array_values(array_filter($had, fn($x) => stripos($x, 'set-up') !== false))));
  $cl = array_map(function ($k) use ($f, $list) { $k['paras'] = array_map($f, $k['paras'] ?? []); $b = $k['bullets'] ?? []; $k['bullets'] = $b && $b[0] === 'Deliverables:' ? array_merge(['Deliverables:'], $list) : array_map($f, $b); return $k; }, $s['clauses']); $body = []; $sp = pt_split($c); if ($sp) $cl = pt_split_words($cl, $sp, $eft, (float)$c['price']);
  foreach ($cl as $k) { $body[] = "{$k['no']}. {$k['title']}"; foreach ($k['paras'] as $x) $body[] = $x; foreach ($k['bullets'] as $x) $body[] = str_ends_with($x, ':') ? $x : "  \u{2022} $x"; $body[] = ''; } $body = trim(implode("\n", $body));
  // nothing of the old client may stay behind
  $same = json_encode([$c['name'], $c['company'], $c['email'], $c['phone'], $c['address'], $c['id_no'], $acc], JSON_UNESCAPED_UNICODE); $left = [$s['client_name'], $s['client_company'], $s['client_email'], $s['client_phone'], $s['client_address'], $s['client_id_no']]; if ($was !== $acc) $left[] = $was; if (abs((float)$s['recurring_amount'] - (float)$c['price']) > 0.004) $left = array_merge($left, pt_amounts((float)$s['recurring_amount'])); if ($day && $day !== $start) array_push($left, pt_long($day));
  foreach ($left as $x) if (mb_strlen((string)$x) > 2 && !str_contains($same, (string)$x) && preg_match('/(?<![\p{L}\d])' . preg_quote((string)$x, '/') . '(?![\p{L}\d]|,\d)/u', $body)) { log_error(new RuntimeException('partner contract: old words left over')); throw new ApiError('The contract could not be made, because something of the example client was left in it. Ask Lazarus.'); }
  if ($eft && preg_match('/paystack|\bcard\b/i', $body)) throw new ApiError('The contract still says card or Paystack somewhere, so it was not made. Ask Lazarus.');
  if (!str_contains($body, pt_amounts((float)$c['price'])[0]) || !str_contains($body, $c['name'])) throw new ApiError('The contract could not be made. Ask Lazarus to choose another example.');
  return ['service_type' => $s['service_type'], 'service_description' => $f($s['service_description']), 'scope' => $f($s['scope']), 'deliverables' => $list, 'timeline' => $f($s['timeline']), 'revisions' => $s['revisions'], 'notice_days' => $s['notice_days'], 'billing_type' => $s['billing_type'], 'billing_interval' => $s['billing_interval'], 'payment_method' => $eft ? 'eft' : 'paystack', 'additional_terms' => $f($s['additional_terms']), 'clauses' => $cl, 'contract_body' => $body];
}
/** Makes the contract, or makes it again after a change, as long as nobody has signed it. The partner's name is signed on it for the business. */
function pt_contract(array $p, array $c): ?string {
  if (!$p['template']) return null; $k = $c['contract_id'] ? q_one('SELECT * FROM contracts WHERE id = ?', [$c['contract_id']]) : null; if ($k && ($k['status'] === 'signed' || $k['source'] !== 'partner')) return $k['id'];
  $s = q_one('SELECT * FROM contracts WHERE id = ?', [$p['template']]); if (!$s) throw new ApiError('The example contract is gone. Lazarus must choose another one.'); $s = decode_row('contracts', $s);
  $v = pt_copy($s, $c, pt_packs($p)) + ['client_name' => $c['name'], 'client_email' => $c['email'], 'client_phone' => $c['phone'], 'client_company' => $c['company'], 'client_address' => $c['address'], 'client_id_no' => $c['id_no'], 'start_date' => substr($c['start_date'], 0, 10), 'recurring_amount' => (float)$c['price'], 'total_amount' => 0, 'deposit_amount' => 0, 'deposit_percent' => 0, 'provider_name' => $c['by_partner'] ? $p['name'] : null, 'provider_title' => $c['by_partner'] ? $p['business'] : null];
  $sp = pt_split($c); $v['split'] = $sp ? json_encode($sp) : null; $v['card_from'] = $sp && $v['payment_method'] === 'paystack' ? $sp['from'] : null;
  $v['subscription_status'] = $v['payment_method'] === 'paystack' ? 'pending' : null; $v['paystack_plan_code'] = null;
  if ($k) { row_update('contracts', $v + ['status' => 'sent'], ['id' => $k['id']]); $id = $k['id']; } else { $id = row_insert('contracts', $v + ['contract_number' => next_doc_number('contract'), 'token' => rand_hex(24), 'status' => 'sent', 'source' => 'partner', 'payment_schedule' => []])['id']; q('UPDATE partner_clients SET contract_id = ? WHERE id = ?', [$id, $c['id']]); }
  if ($v['payment_method'] === 'paystack' && (string)cfg('paystack_secret', '') !== '') try { require_once __DIR__ . '/paystack.php'; fn_paystack_plan(['contract_id' => $id]); } catch (Throwable $e) { log_error($e); }
  return $id;
}
function pt_save_client(array $p, array $b, bool $boss): string {
  $id = (string)($b['id'] ?? ''); $o = $id !== '' ? pt_client($id) : null; $x = fn($k, $n) => mb_substr(trim((string)($b[$k] ?? '')), 0, $n); $k = $o && $o['contract_id'] ? q_one('SELECT status, source FROM contracts WHERE id = ?', [$o['contract_id']]) : null;
  if ($o && !$boss && (!$o['by_partner'] || ($k && ($k['status'] === 'signed' || $k['source'] !== 'partner')))) throw new ApiError('This contract is signed, so it cannot be changed here. Ask Lazarus.');
  $v = ['name' => $x('name', 160), 'company' => $x('company', 160) ?: null, 'email' => strtolower($x('email', 190)) ?: null, 'phone' => $x('phone', 60) ?: null, 'address' => $x('address', 300) ?: null, 'id_no' => $x('id_no', 80) ?: null, 'package' => $x('package', 160), 'accounts' => $x('accounts', 200) ?: null, 'pay_by' => (string)($b['pay_by'] ?? ''), 'price' => pt_money((string)($b['price'] ?? ''), 'the price'), 'start_date' => pt_date((string)($b['start'] ?? ''), 'the start date')]; $v['pay_day'] = (int)($b['pay_day'] ?? 0) ?: (int)substr($v['start_date'], 8);
  if (!in_array($v['pay_by'], ['paystack', 'eft'], true)) throw new ApiError('Choose how the client will pay.'); $v['split_on'] = null;
  if (!empty($b['split'])) { $v['split_on'] = pt_date((string)($b['split_on'] ?? ''), 'the last day for the second half'); $sp = pt_split($v); if ($v['split_on'] <= $v['start_date'] || $v['split_on'] >= $sp['from']) throw new ApiError('The second half must be paid after ' . pt_long($v['start_date']) . ' and before ' . pt_long($sp['from']) . ', when the full price starts.'); }
  if (mb_strlen($v['name']) < 2) throw new ApiError('Type the full name of the client.'); if ($v['email'] !== null && !filter_var($v['email'], FILTER_VALIDATE_EMAIL)) throw new ApiError('Check the email address.'); if ($v['package'] === '') throw new ApiError('Choose the package.'); if ($v['pay_day'] < 1 || $v['pay_day'] > 31) throw new ApiError('The payment day must be from 1 to 31.');
  if (!$boss) { $pk = array_values(array_filter(pt_packs($p), fn($k) => $k[0] === $v['package'])); if (!$pk) throw new ApiError('Choose one of the packages.'); if ($v['accounts'] === null) throw new ApiError('Type which social media account it is for.'); if ($v['email'] === null) throw new ApiError('Type the email address of the client.'); if ($v['phone'] === null) throw new ApiError('Type the phone number of the client.'); }
  $s = (string)($b['since'] ?? ''); $v['since'] = $boss && preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', $s) ? $s : ($o && substr($o['start_date'], 0, 10) === $v['start_date'] ? $o['since'] : substr($v['start_date'], 0, 7)); if ($v['since'] < '2025-01') throw new ApiError('Choose a later first month.');
  if ($o) { if (($f = q_val('SELECT MIN(month) FROM partner_pays WHERE client_id = ? AND gone = 0', [$id])) && $f < $v['since']) $v['since'] = $f; }
  if ($boss && array_key_exists('contract_id', $b)) { $q = (string)$b['contract_id']; if ($q !== '' && !q_val('SELECT 1 FROM contracts WHERE id = ?', [$q])) throw new ApiError('That contract is not there any more.'); $v['contract_id'] = $q ?: null; }
  if (!$o && !$boss && rate_limited('ptnew', 30, 86400)) throw new ApiError('That is enough new clients for one day.', 429); $made = null;
  $make = !$boss || ($o && $o['by_partner']) || !empty($b['make']) || ($k && $k['source'] === 'partner' && $k['status'] !== 'signed'); if (!empty($b['make']) && !$p['template']) throw new ApiError('Choose the example contract first.'); if (!empty($b['make']) && $v['accounts'] === null) throw new ApiError('Type which social media account it is for.');
  if ($p['template'] && $make) { $s = q_one('SELECT * FROM contracts WHERE id = ?', [$p['template']]); if ($s) pt_copy(decode_row('contracts', $s), $v, pt_packs($p)); }   // say what is missing before anything is saved
  if ($o) row_update('partner_clients', $v, ['id' => $id]); else $id = row_insert('partner_clients', $v + ['by_partner' => !$boss])['id'];
  if ($make) $made = pt_contract($p, pt_client($id));
  if (!$boss) after_reply(fn() => alert_me(pt_first($p['name']) . ($o ? ' changed a client' : ' added a new client'), ['Client' => $v['name'] . ($v['company'] ? ', ' . $v['company'] : ''), 'Package' => $v['package'], 'Price' => rand2($v['price']) . ' a month', 'Pays by' => $v['pay_by'] === 'eft' ? 'EFT, with an invoice each month' : 'Card every month, through Paystack', 'Starts' => pt_long($v['start_date'])], 'partner'));
  return $v['name'] . ' is saved.' . (!$o && $made ? ' The contract is ready to send.' : '');
}

/* ------------------------------------------------------------------ invoices: the bank details always come from Lazarus's own settings ------------------------------------------------------------------ */
function pt_invoice(array $p, array $b, string $by): string {
  $c = pt_client((string)($b['id'] ?? '')); if ($by === 'partner' && rate_limited('ptinv', 40, 86400)) throw new ApiError('That is enough invoices for one day.', 429); $m = (string)($b['month'] ?? ''); if (!preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', $m)) throw new ApiError('Choose the month.'); $due = pt_date((string)($b['due'] ?? ''), 'the last day to pay'); if ($due < sa_today()) throw new ApiError('The last day to pay must be today or later.');
  $it = []; foreach (array_slice((array)($b['lines'] ?? []), 0, 12) as $l) { $d = mb_substr(trim((string)($l['what'] ?? '')), 0, 200); $a = trim((string)($l['amount'] ?? '')); if ($d === '' && $a === '') continue; if ($d === '') throw new ApiError('Type what each amount is for.'); $it[] = ['description' => $d, 'quantity' => 1, 'unit_price' => pt_money($a, 'the amount for ' . $d)]; } if (!$it) throw new ApiError('Type what the invoice is for.');
  if (q_val("SELECT 1 FROM partner_invoices n JOIN invoices i ON i.id = n.invoice_id WHERE n.client_id = ? AND n.month = ? AND i.status NOT IN ('cancelled')", [$c['id'], $m]) && empty($b['again']) && !(($sp = pt_split($c)) && $sp['month'] === $m && (int)q_val("SELECT COUNT(*) FROM partner_invoices n JOIN invoices i ON i.id = n.invoice_id WHERE n.client_id = ? AND n.month = ? AND i.status <> 'cancelled'", [$c['id'], $m]) < 2)) throw new ApiError('There is already an invoice for ' . (new DateTimeImmutable("$m-01"))->format('F Y') . '.', 409);
  $s = settings(); $sub = array_sum(array_column($it, 'unit_price')); $pct = !empty($s['vat_enabled']) ? (float)($s['vat_percent'] ?? 15) : 0.0; $vat = money2($sub * $pct / 100); $k = $c['contract_id'] ? q_one("SELECT id, client_id FROM contracts WHERE id = ? AND status = 'signed'", [$c['contract_id']]) : null;
  $i = row_insert('invoices', ['invoice_number' => next_doc_number('invoice'), 'client_id' => $k['client_id'] ?? null, 'contract_id' => $k['id'] ?? null, 'client_name' => $c['name'], 'client_email' => $c['email'], 'client_phone' => $c['phone'], 'client_company' => $c['company'], 'client_address' => $c['address'], 'issue_date' => sa_today(), 'due_date' => $due, 'items' => $it, 'subtotal' => money2($sub), 'vat_percent' => $pct, 'vat_amount' => $vat, 'discount' => 0, 'total' => money2($sub + $vat), 'payment_method' => 'eft', 'source' => 'partner', 'status' => 'sent', 'token' => rand_hex(18)]);
  q('INSERT INTO partner_invoices (invoice_id, client_id, month) VALUES (?,?,?)', [$i['id'], $c['id'], $m]); $say = 'Invoice ' . $i['invoice_number'] . ' is ready.';
  if (!empty($b['email'])) $say .= ' ' . pt_send_invoice($i['id'], $by); if ($by === 'partner') after_reply(fn() => alert_me(pt_first($p['name']) . ' made an invoice', ['Invoice' => $i['invoice_number'], 'Client' => $c['name'], 'Amount' => rand2($i['total'])], 'partner')); return $say;
}
function pt_send_invoice(string $id, string $by): string {
  $n = q_one("SELECT i.* FROM partner_invoices n JOIN invoices i ON i.id = n.invoice_id WHERE i.id = ? AND i.status <> 'cancelled'", [mb_substr($id, 0, 36)]); if (!$n) throw new ApiError('That invoice is not there any more.', 404); if (!$n['client_email']) return 'It was not emailed, because this client has no email address.'; if (rate_limited('ptsend:' . $id, 4, 86400)) throw new ApiError('You already emailed this one a few times today.', 429);
  require_once __DIR__ . '/invoicing.php'; $r = send_invoice_email($n['id'], $by); return $r['sent'] ? 'Emailed to ' . $n['client_email'] . '.' : 'The email did not go out. Share the link instead.';
}

/* ------------------------------------------------------------------ actions ------------------------------------------------------------------ */
function pt_pay_day(array $b): string { $d = pt_date((string)($b['day'] ?? sa_today()), 'the day it was paid'); if ($d > sa_today()) throw new ApiError('That day is still coming.'); return $d; }
/** What the partner may do on her own page. */
function pt_do(array $b): array {
  $p = pt_who(); if (rate_limited('ptdo:' . $p['id'], 300, 3600)) throw new ApiError('Please wait a bit and try again.', 429); $me = pt_first($p['name']); $say = '';
  switch ((string)($b['do'] ?? '')) {
    case 'client': $say = pt_save_client($p, $b, false); break;
    case 'paid': $c = pt_client((string)($b['id'] ?? '')); $a = pt_money((string)($b['amount'] ?? ''), 'the amount'); $day = pt_pay_day($b); pt_add_pay($p, $c, $a, $day, 'partner'); after_reply(fn() => alert_me("$me says {$c['name']} paid", ['Amount' => rand2($a), 'Paid on' => pt_long($day), 'What to do' => 'Look in your bank account, then tap "Yes, it is in" on your Partner page.'], 'partner')); $say = 'Saved. Lazarus checks his bank account.'; break;
    case 'undo': $n = q('UPDATE partner_pays SET gone = 1, updated_at = ? WHERE id = ? AND by_who = \'partner\' AND seen = 0 AND gone = 0', [now_db(), (string)($b['pay'] ?? '')])->rowCount(); if (!$n) throw new ApiError('Lazarus already confirmed this one. Ask him to change it.'); $say = 'Taken away.'; break;
    case 'got': $y = q_one('SELECT y.*, c.name FROM partner_pays y JOIN partner_clients c ON c.id = y.client_id WHERE y.id = ? AND y.gone = 0', [(string)($b['pay'] ?? '')]); if (!$y || !$y['seen']) throw new ApiError('Lazarus has not confirmed this payment yet.'); q('UPDATE partner_pays SET cut_got = ?, cut_sent = COALESCE(cut_sent, ?), updated_at = ? WHERE id = ?', [sa_today(), sa_today(), now_db(), $y['id']]); after_reply(fn() => alert_me("$me got her money", ['For' => $y['name'], 'Amount' => rand2($y['cut'])], 'partner')); $say = 'Saved.'; break;
    case 'notgot': q('UPDATE partner_pays SET cut_got = NULL, updated_at = ? WHERE id = ? AND gone = 0', [now_db(), (string)($b['pay'] ?? '')]); $say = 'Changed.'; break;
    case 'invoice': $say = pt_invoice($p, $b, 'partner'); break;
    case 'mail': $say = pt_send_invoice((string)($b['invoice'] ?? ''), 'partner'); break;
    case 'report': case 'report-mail': case 'report-delete': $say = rp_do($b); if ($b['do'] === 'report-mail') { $c = pt_client(rp_get((string)$b['report'])['client_id']); after_reply(fn() => alert_me("$me sent a report", ['Client' => $c['name']], 'partner')); } break;
    default: throw new ApiError('Unknown action.', 404);
  }
  return pt_view($p, false) + ['say' => $say];
}
/** Lazarus's side. */
function pt_boss(): array {
  $p = pt_the(); $con = array_map(fn($k) => ['id' => $k['id'], 'name' => $k['contract_number'] . ', ' . $k['client_name'] . ($k['recurring_amount'] > 0 ? ', ' . rand2($k['recurring_amount']) . ' a month' : ''), 'signed' => $k['status'] === 'signed', 'mine' => $k['source'] !== 'partner' && $k['billing_type'] === 'recurring', 'd' => [$k['client_name'], $k['client_company'], $k['client_email'], $k['client_phone'], $k['client_address'], $k['client_id_no'], (float)$k['recurring_amount'], $k['start_date'] ? substr($k['start_date'], 0, 10) : '', preg_match('/social media accounts?: ([^.]+)\\./u', (string)$k['scope'], $m) ? trim($m[1]) : '', $k['payment_method'] === 'paystack' ? 'paystack' : 'eft']], q_all("SELECT * FROM contracts WHERE is_test = 0 AND status IN ('sent','viewed','signed') ORDER BY created_at DESC LIMIT 200")); $a = partner_get();
  return $p ? pt_view($p, true) + ['contracts' => $con] : ['none' => true, 'contracts' => $con, 'guess' => ['business' => $a['name'] ?? '', 'part' => $a['part'] ?? 70]];
}
function pt_boss_set(array $b): array {
  $p = pt_the(); $do = (string)($b['do'] ?? ''); $say = ''; if (!$p && $do !== 'partner') throw new ApiError('Add your partner first.');
  switch ($do) {
    case 'partner':
      $n = mb_substr(trim((string)($b['name'] ?? '')), 0, 120); $z = mb_substr(trim((string)($b['business'] ?? '')), 0, 60); $e = pt_mail($b); if (mb_strlen($n) < 2) throw new ApiError('Type the name of your partner.'); if ($z === '') throw new ApiError('Type the name of the business.'); $x = str_replace([',', '%', ' '], ['.', '', ''], (string)($b['part'] ?? '')); if (!is_numeric($x) || $x <= 0 || $x > 100) throw new ApiError('Their part must be between 1 and 100.');
      if ($p) { $new = $e !== $p['email']; q('UPDATE partners SET name = ?, business = ?, email = ?, part = ?, password_hash = ?, ver = ver + ?, updated_at = ? WHERE id = ?', [$n, $z, $e, round((float)$x, 2), $new ? null : $p['password_hash'], $new ? 1 : 0, now_db(), $p['id']]); } else row_insert('partners', ['name' => $n, 'business' => $z, 'email' => $e, 'part' => round((float)$x, 2)]);
      partner_set(['name' => $z, 'part' => $x]); $say = 'Saved.'; break;   // the accountant uses the same name and the same part
    case 'invite': if (rate_limited('ptinvite', 5, 86400)) throw new ApiError('You already sent this a few times today.', 429); require_once APP_DIR . '/lib/mailer.php';
      $r = send_mail($p['email'], 'Your partner page is ready', pt_wrap('<p>Hi ' . h(pt_first($p['name'])) . ',</p><p>I made you a page where you can follow our shared clients: who paid, your part of the money, the contracts and the invoices. You can add a new client there too.</p>' . pt_button(pt_link(), 'Open your page') . '<p>The first time, tap <b>Make my password</b> and type this email address. You get a code by email, and then you choose your own password.</p><p>Lazarus</p>'), ['kind' => 'partner_invite', 'reply_to' => (string)cfg('mail_from')]); if (!$r['sent']) throw new ApiError('The email did not go out: ' . $r['error']); $say = 'The link is on its way to ' . $p['email'] . '.'; break;
    case 'remove': q('DELETE FROM portal_codes WHERE email = ?', ['partner:' . $p['email']]); q('UPDATE partners SET password_hash = NULL, ver = ver + 1 WHERE id = ?', [$p['id']]); $say = pt_first($p['name']) . ' is signed out everywhere and needs a new password.'; break;
    case 'packages': $o = [];
      foreach (preg_split('/\R/u', (string)($b['text'] ?? '')) as $l) {
        $l = trim($l); if ($l === '') continue; if (preg_match('/^[-\x{2022}*]\s*(.+)$/u', $l, $x)) { if (!$o) throw new ApiError('Start with the name of a package.'); $o[count($o) - 1][3][] = mb_substr($x[1], 0, 200); continue; }
        if (!preg_match('/^(.{1,120}?)\s*:\s*(R?\s*\d[\d\s.\x{00A0}]*(?:,\d{3})*)\s*(?:,\s*(\d)\s*accounts?)?$/iu', $l, $x)) throw new ApiError('Write this line like Starter Package: 1500, 1 account. The line now is: ' . mb_substr($l, 0, 60)); if (count($o) >= 20) throw new ApiError('20 packages is the most.'); $o[] = [trim($x[1]), pt_money($x[2], 'the price on this line: ' . mb_substr($l, 0, 60)), max(1, (int)($x[3] ?? 1)), []];
      }
      if (!$o) throw new ApiError('Type at least one package.'); foreach ($o as $x) if (!$x[3]) throw new ApiError("Say what is in {$x[0]}. Start each line with a - in front."); q('UPDATE partners SET packages = ?, updated_at = ? WHERE id = ?', [json_encode($o, JSON_UNESCAPED_UNICODE), now_db(), $p['id']]); $say = 'The packages are saved.'; break;
    case 'template': $s = q_one("SELECT * FROM contracts WHERE id = ? AND is_test = 0", [(string)($b['contract'] ?? '')]); if (!$s) throw new ApiError('Choose the contract.'); $s = decode_row('contracts', $s); if ($s['source'] === 'partner') throw new ApiError('Choose a contract that you made yourself.'); if ($s['billing_type'] !== 'recurring') throw new ApiError('Choose a contract with a monthly price.');
      foreach (pt_packs($p) as $k) foreach (['paystack', 'eft'] as $how) pt_copy($s, ['pay_by' => $how, 'name' => 'New Client Name', 'company' => 'New Company Name', 'email' => 'new@client.example', 'phone' => '0000000000', 'address' => 'New Address', 'id_no' => '0000', 'package' => $k[0], 'accounts' => $k[2] > 1 ? 'Threads and Pinterest' : 'Threads', 'price' => $k[1] + 111, 'start_date' => '2031-03-14'], pt_packs($p));   // try it once with every package
      q('UPDATE partners SET template = ?, updated_at = ? WHERE id = ?', [$s['id'], now_db(), $p['id']]); $say = 'Saved. New clients get the same contract as ' . $s['client_name'] . ', with their own details.'; break;
    case 'client': $say = pt_save_client($p, $b, true); break;
    case 'stop': $c = pt_client((string)($b['id'] ?? '')); $on = $c['status'] !== 'active'; q('UPDATE partner_clients SET status = ?, stopped_on = ?, updated_at = ? WHERE id = ?', [$on ? 'active' : 'stopped', $on ? null : sa_today(), now_db(), $c['id']]); $say = $on ? $c['name'] . ' is active again.' : $c['name'] . ' is stopped.'; break;
    case 'delete': $c = pt_client((string)($b['id'] ?? '')); if (pt_pays($c['id']) || q_val('SELECT 1 FROM partner_invoices WHERE client_id = ?', [$c['id']])) throw new ApiError('This client has payments or invoices. Stop the client instead.'); if ($c['contract_id']) q("DELETE FROM contracts WHERE id = ? AND source = 'partner' AND status <> 'signed'", [$c['contract_id']]); foreach (rp_list($c['id']) as $r) rp_delete($r['id']); q('DELETE FROM partner_clients WHERE id = ?', [$c['id']]); $say = $c['name'] . ' is deleted.'; break;
    case 'paid': $c = pt_client((string)($b['id'] ?? '')); $y = pt_add_pay($p, $c, pt_money((string)($b['amount'] ?? ''), 'the amount'), pt_pay_day($b), 'owner'); pt_settle($y['id']); $say = 'Saved. ' . rand2($y['cut']) . ' is for ' . $p['business'] . '.'; break;
    case 'seen': $y = q_one('SELECT * FROM partner_pays WHERE id = ? AND gone = 0', [(string)($b['pay'] ?? '')]); if (!$y) throw new ApiError('That payment is not there any more.', 404); q('UPDATE partner_pays SET seen = 1, updated_at = ? WHERE id = ?', [now_db(), $y['id']]); pt_settle($y['id']); $say = 'Confirmed. ' . rand2($y['cut']) . ' is for ' . $p['business'] . '.'; break;
    case 'unpaid': $y = q_one('SELECT * FROM partner_pays WHERE id = ? AND gone = 0', [(string)($b['pay'] ?? '')]); if (!$y) throw new ApiError('That payment is not there any more.', 404); if ($y['invoice_id'] && q_val("SELECT 1 FROM invoices WHERE id = ? AND status = 'paid'", [$y['invoice_id']])) throw new ApiError('This payment is on an invoice. Change it on your Invoices page first.'); q('UPDATE partner_pays SET gone = 1, updated_at = ? WHERE id = ?', [now_db(), $y['id']]); $say = 'Taken away.'; break;   // the row stays, so the bank payment does not come back by itself
    case 'sent': $n = q('UPDATE partner_pays SET cut_sent = ?, updated_at = ? WHERE id = ? AND gone = 0 AND seen = 1 AND cut_sent IS NULL', [sa_today(), now_db(), (string)($b['pay'] ?? '')])->rowCount(); if (!$n) throw new ApiError('Confirm the payment first.'); $say = 'Saved. ' . pt_first($p['name']) . ' sees it on her page.'; break;
    case 'notsent': q('UPDATE partner_pays SET cut_sent = NULL, cut_got = NULL, cut_tx = NULL, updated_at = ? WHERE id = ? AND gone = 0', [now_db(), (string)($b['pay'] ?? '')]); $say = 'Changed.'; break;
    case 'invoice': $say = pt_invoice($p, $b, 'owner'); break;
    case 'mail': $say = pt_send_invoice((string)($b['invoice'] ?? ''), 'owner'); break;
    case 'report': case 'report-mail': case 'report-delete': $say = rp_do($b); break;
    default: throw new ApiError('Unknown action.', 404);
  }
  return pt_boss() + ['say' => $say];
}

/* ------------------------------------------------------------------ the email about clients who did not pay ------------------------------------------------------------------ */
/** Every morning: when a payment is late, the partner gets one email with all of them. Again after 7 days, or when a new one is late. */
function pt_late(): string {
  // the day the card payments start: Lazarus sends the client the link
  foreach (q_all("SELECT * FROM contracts WHERE status = 'signed' AND payment_method = 'paystack' AND card_from = ? AND subscription_status = 'pending'", [sa_today()]) as $k) { require_once __DIR__ . '/push.php'; require_once __DIR__ . '/site27.php'; alert_me($k['client_name'] . ' starts paying the full price today', ['Do this' => 'Send them the link, so they can start the card payment', 'Amount' => rand2($k['recurring_amount']) . ' every month', 'Link' => rtrim((string)cfg('site_url'), '/') . '/contract-sign.html?token=' . $k['token']], 'partner'); }
  $p = pt_the(); if (!$p || $p['password_hash'] === null) return 'no partner'; pt_sync(); $l = []; $keys = [];
  foreach (q_all('SELECT * FROM partner_clients') as $c) foreach (pt_months($c, pt_pays($c['id'])) as $m) if ($m['state'] === 'late') { $l[] = [$c, $m]; $keys[] = $c['id'] . $m['month']; }
  if (!$l) { if ($p['late_told'] !== null) q('UPDATE partners SET late_told = NULL, late_on = NULL WHERE id = ?', [$p['id']]); return 'nobody is late'; }
  $old = json_decode((string)$p['late_told'], true) ?: []; $t = sa_today(); if (!array_diff($keys, $old) && $p['late_on'] && (new DateTimeImmutable($p['late_on']))->modify('+7 days')->format('Y-m-d') > $t) return 'told already';
  $h = ''; $sum = 0; foreach ($l as [$c, $m]) { $sum += $m['owed']; $h .= '<li style="margin:0 0 8px"><b>' . h($c['name'] . ($c['company'] ? ', ' . $c['company'] : '')) . '</b><br>' . h(rand2($m['owed']) . ' for ' . (new DateTimeImmutable($m['month'] . '-01'))->format('F Y') . '. It was due on ' . pt_long($m['due']) . '.') . ($c['phone'] ? '<br>' . h($c['phone']) : '') . '</li>'; } $n = count(array_unique(array_map(fn($x) => $x[0]['id'], $l)));
  require_once APP_DIR . '/lib/mailer.php'; $r = send_mail($p['email'], $n === 1 ? $l[0][0]['name'] . ' has not paid yet' : "$n clients have not paid yet", pt_wrap('<p>Hi ' . h(pt_first($p['name'])) . ',</p><p>' . h(rand2($sum)) . ' is still outstanding:</p><ul style="padding-left:20px">' . $h . '</ul>' . pt_button(pt_link(), 'Open your page') . '<p>If somebody paid already, mark it on your page.</p>'), ['kind' => 'partner_late', 'reply_to' => (string)cfg('mail_from')]);
  if (!$r['sent']) throw new RuntimeException((string)$r['error']); q('UPDATE partners SET late_told = ?, late_on = ? WHERE id = ?', [json_encode($keys), $t, $p['id']]); return "told about $n";
}
