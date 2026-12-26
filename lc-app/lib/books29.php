<?php
// The accountant works by itself: it sorts what it is sure of, records client payments that fit exactly, remembers answers, and only writes when it needs help. Also the savings goals and the Bolt car sums.
declare(strict_types=1);
require_once __DIR__ . '/tax27.php';
require_once __DIR__ . '/share27.php';

const SURE = ['Hosting', 'Software', 'Bank fees', 'Tax', 'Between my accounts'];   // a wrong guess here is unlikely, and every one can be changed
/** Estimates for Gauteng, 45 hours a week. Every number can be changed on the page. */
const BOLT = ['price' => 65000, 'start' => 15000, 'week' => 5500, 'fee' => 18, 'km' => 1000, 'use' => 6.8, 'petrol' => 29.88, 'insure' => 1800, 'repair' => 1500, 'other' => 500, 'trips' => 80, 'basic' => 5900, 'trip' => 0, 'hours' => 45, 'rent' => 2000, 'rate' => 14.75, 'months' => 48, 'deposit' => 10];
const WAGE = 30.23;   // national minimum wage per hour from 1 March 2026

function upgrade_books4(): void { try { db()->exec('ALTER TABLE bank_tx ADD COLUMN auto TINYINT(1) NOT NULL DEFAULT 0'); } catch (PDOException $e) { if (($e->errorInfo[1] ?? 0) !== 1060) throw $e; } }

/** Sorts everything it can without asking. Safe to run at any time. */
function books_auto(): int { $n = books_auto_sort(); partner_auto(); return $n; }
function books_auto_sort(): int {
  $rows = q_all("SELECT * FROM bank_tx WHERE status = 'ask' AND doubt = 0 AND ask_who IS NULL AND book IN ('lcds','lcgh') ORDER BY happened_at LIMIT 400"); if (!$rows) return 0; $open = null; $n = 0;
  foreach ($rows as $t) {
    if ($t['direction'] === 'in') { $open ??= q_all(OPEN_INV); $m = tx_matches($t, $open);
      // only when the invoice number AND the exact amount fit, and no other invoice fits as well
      if ($m) { if ($m[0]['score'] >= 9 && ($m[1]['score'] ?? 0) < $m[0]['score']) { try { tx_pay($t, $m[0]['invoice_id'], $m[0]['payment_id']); q('UPDATE bank_tx SET auto = 1 WHERE id = ?', [$t['id']]); $n++; $open = null; } catch (ApiError $e) {} } continue; } }
    $k = rule_find($t['direction'], $t['who']); if (!$k && $t['direction'] === 'in' && preg_match('/\bpaystack/i', $t['who']) && !rule_mixed('in', $t['who'])) $k = 'Client payment'; if (!$k && $t['direction'] === 'out') { $k = in_array($t['guess'], SURE, true) ? $t['guess'] : null; if ($k && rule_mixed('out', $t['who'])) $k = null; }
    if (!$k) continue; q("UPDATE bank_tx SET category = ?, status = 'ok', auto = 1, updated_at = ? WHERE id = ? AND status = 'ask'", [$k, now_db(), $t['id']]); tx_expense($t['id']); $n++;
  }
  return $n;
}
/** One answer is enough: the next payment with this name is sorted the same way. A name you answer in two ways is always asked. */
function books_learn(array $t, string $k): void { $w = rule_word($t['who']); if ($w === '' || mb_strlen($w) < 3) return; $old = q_val('SELECT category FROM bank_rules WHERE direction = ? AND word = ?', [$t['direction'], $w]); if ($old === $k || $old === '?') return;
  q('INSERT INTO bank_rules (id, direction, word, category, created_at, updated_at) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE category = VALUES(category), updated_at = VALUES(updated_at)', [uuid4(), $t['direction'], $w, $old ? '?' : $k, now_db(), now_db()]); }
function rule_mixed(string $dir, string $who): bool { return (bool)q_val("SELECT 1 FROM bank_rules WHERE direction = ? AND word = ? AND category = '?'", [$dir, rule_word($who)]); }

/* ------------------------------------------------------------------ asking for help ------------------------------------------------------------------ */
/** What it cannot do alone, in plain words. */
function books_needs(): array {
  $o = []; foreach (q_all("SELECT tail, label FROM bank_accounts WHERE book = 'ask'") as $a) $o['account-' . $a['tail']] = "Whose account is {$a['label']} ..{$a['tail']}?"; $g = [];
  foreach (q_all("SELECT id, who, amount, direction, doubt, guess, happened_at FROM bank_tx WHERE status = 'ask' AND ask_who IS NULL AND book IN ('lcds','lcgh') ORDER BY happened_at DESC LIMIT 400") as $r) $g[$r['direction'] . rule_word($r['who']) . $r['doubt']][] = $r;
  foreach ($g as $l) { $r = $l[0]; $c = count($l); $sum = array_sum(array_column($l, 'amount')); $o['tx-' . $r['id']] = $r['doubt'] ? 'I could not confirm that FNB sent this: ' . rand2($sum) . ', ' . $r['who'] . '. Check your bank app.' : ($r['direction'] === 'in' ? ($c > 1 ? "$c payments of together " : '') . rand2($sum) . ' came in from ' . $r['who'] . '. What was it for?' : ($c > 1 ? "$c payments, together " : '') . rand2($sum) . ' went to ' . $r['who'] . '. What was it for?'); }
  foreach (q_all("SELECT v.id, v.name, COUNT(*) n, DATE(MAX(t.ask_at)) d FROM bank_tx t JOIN viewers v ON v.id = t.ask_who WHERE t.status = 'ask' AND t.ask_at < ? GROUP BY v.id, v.name", [gmdate('Y-m-d H:i:s', time() - 4 * 86400)]) as $r) $o['wait-' . substr($r['id'], 0, 8) . $r['d']] = "{$r['name']} has not answered {$r['n']} " . ($r['n'] == 1 ? 'payment' : 'payments') . ' yet. Please remind them.';
  $t = new DateTimeImmutable(sa_today()); $last = $t->modify('first day of last month'); if ((int)$t->format('j') >= 3) foreach (q_all("SELECT tail, label FROM bank_accounts WHERE book IN ('lcds','lcgh')") as $a) if (!q_val('SELECT 1 FROM bank_tx WHERE tail = ? AND st_key IS NOT NULL AND happened_at >= ? AND happened_at < ? LIMIT 1', [$a['tail'], $last->format('Y-m-d'), $t->format('Y-m-01')])) $o['statement-' . $a['tail'] . $last->format('Ym')] = 'Please upload the ' . $last->format('F') . ' bank statement (PDF) for ..' . $a['tail'] . ', so nothing is missed.';
  return $o;
}
/** At most one email a day, after 17:00, and only when there is something new to ask. */
function books_help(): string {
  $h = (int)gmdate('G', time() + 7200); $t = sa_today(); if ($h < 17 || site_setting('books_help_day') === $t) return 'not now'; $n = books_needs(); $seen = json_decode(site_setting('books_help_seen', '[]'), true) ?: []; $new = array_diff(array_keys($n), $seen); put_setting('books_help_day', $t); if (!$new) return 'nothing to ask'; put_setting('books_help_seen', json_encode(array_slice(array_values(array_unique(array_merge($seen, array_keys($n)))), -500)));
  $l = []; foreach (array_slice(array_values($n), 0, 12) as $i => $x) $l[(string)($i + 1)] = $x; if (count($n) > 12) $l['And'] = (count($n) - 12) . ' more on the page.'; alert_me('Your accountant needs ' . (count($n) === 1 ? '1 answer' : count($n) . ' answers'), $l, 'books'); if (preg_grep('/^tx-/', $new)) { require_once __DIR__ . '/viewers27.php'; viewers_help(); } return count($n) . ' asked';
}
function books_health(): array {
  $c = q_val("SELECT MAX(started_at) FROM cron_runs WHERE job = 'watch'"); $d = q_val("SELECT MAX(started_at) FROM cron_runs WHERE job = 'daily'"); $s = APP_DIR . '/cache/mail-look'; $ago = fn($v, $m) => $v && strtotime($v . ' UTC') > time() - $m * 60;
  return ['watch' => $ago($c, 30), 'daily' => $ago($d, 1560), 'looked' => is_file($s) ? gmdate('Y-m-d\TH:i:s\Z', filemtime($s)) : null, 'mail' => ($m = q_val('SELECT MAX(last_mail) FROM bank_accounts')) ? iso_from_db($m) : null, 'cmd' => '/usr/local/bin/php ' . APP_DIR . '/cron.php ', 'auto' => (int)q_val("SELECT COUNT(*) FROM bank_tx WHERE auto = 1 AND happened_at >= ?", [substr(sa_today(), 0, 7) . '-01'])];
}

/* ------------------------------------------------------------------ goals ------------------------------------------------------------------ */
function goals_view(): array {
  $s = json_decode(site_setting('goals', ''), true); $s = is_array($s) ? $s : ['goals' => [], 'had' => 0]; $t = new DateTimeImmutable(sa_today()); $m1 = $t->format('Y-m-01');
  $save = fn($from, $to) => (float)q_val("SELECT COALESCE(SUM(IF(direction = 'out', amount, -amount)), 0) FROM bank_tx WHERE status = 'ok' AND book IN ('lcds','lcgh') AND category IN ('Saving for a goal','Back from savings') AND happened_at >= ? AND happened_at < ?", [$from, $to]);
  $all = max(0, (float)$s['had'] + $save('2000-01-01', '2100-01-01')); $o = [];
  // months with sorted payments only, so an empty month does not pull the average down
  $made = []; for ($i = 1; $i <= 3; $i++) { $a = $t->modify("first day of -$i month")->format('Y-m-01'); $b = (new DateTimeImmutable($a))->modify('+1 month')->format('Y-m-d'); if (!q_val("SELECT 1 FROM bank_tx WHERE status = 'ok' AND book IN ('lcds','lcgh') AND happened_at >= ? AND happened_at < ? LIMIT 1", [$a, $b])) continue; $x = ['in' => 0.0, 'cost' => 0.0, 'me' => 0.0]; foreach (q_all("SELECT direction, category, SUM(amount) v FROM bank_tx WHERE status = 'ok' AND book IN ('lcds','lcgh') AND happened_at >= ? AND happened_at < ? GROUP BY 1, 2", [$a, $b]) as $r) { if ($r['direction'] === 'in') { if (in_array($r['category'], ['Client payment', 'Other money in'], true)) $x['in'] += $r['v']; elseif ($r['category'] === 'Refund') $x['cost'] -= $r['v']; } elseif (in_array($r['category'], ['Money to me', 'Money to the other director'], true)) $x['me'] += $r['v']; elseif (!in_array($r['category'], NOT_COST, true)) $x['cost'] += $r['v']; } $made[] = $x + ['saved' => $save($a, $b)]; }
  $n = count($made); $avg = fn($k) => $n ? array_sum(array_column($made, $k)) / $n : 0; $profit = $avg('in') - $avg('cost'); $free = $n ? max(0, $profit - max(0, $profit) * (float)site_setting('tax_pct', '27') / 100 - $avg('me')) : null; $pace = max(0, $avg('saved')); $use = $pace > 0 ? $pace : ($free ?? 0);
  // money marked for one goal goes there, the rest is shared by the parts you chose
  $part = goal_parts($s['goals']); $tag = []; foreach (q_all("SELECT plan_for p, SUM(IF(direction = 'out', amount, -amount)) v FROM bank_tx WHERE status = 'ok' AND book IN ('lcds','lcgh') AND category IN ('Saving for a goal','Back from savings') AND plan_for IS NOT NULL GROUP BY 1") as $r) $tag[$r['p']] = (float)$r['v'];
  $mine = array_map(fn($g) => max(0, min((float)$g['target'], $tag[$g['id']] ?? 0)), $s['goals']); $more = goal_split(max(0, $all - array_sum($mine)), array_map(fn($g, $m) => $g['target'] - $m, $s['goals'], $mine), $part); $have = array_map(fn($a, $b) => $a + $b, $mine, $more);
  $run = $have; $done = []; if ($use > 0) for ($i = 1; $i <= 241; $i++) { $run = array_map(fn($a, $b) => $a + $b, $run, goal_split($use, array_map(fn($g, $h) => $g['target'] - $h, $s['goals'], $run), $part)); foreach ($s['goals'] as $k => $g) if (!isset($done[$k]) && $g['target'] - $run[$k] < 0.01) $done[$k] = $i; if (count($done) === count($run)) break; }
  foreach ($s['goals'] as $k => $g) { $got = $have[$k]; $need = $g['target'] - $got; $mon = $use > 0 ? ($done[$k] ?? 241) : null; $o[] = ['share' => round($part[$k], 1)] + $g + ['got' => round($got, 2), 'need' => round($need, 2), 'months' => $need <= 0 ? 0 : $mon, 'when' => $need > 0 && $mon !== null && $mon <= 240 ? $t->modify('first day of this month')->modify("+$mon months")->format('Y-m') : null]; }
  return ['goals' => $o, 'saved' => round($all, 2), 'had' => (float)$s['had'], 'this_month' => round($save($m1, '2100-01-01'), 2), 'free' => $free === null ? null : round($free, 2), 'pace' => round($pace, 2), 'profit' => round($profit, 2), 'seen' => $n, 'unsorted' => (int)q_val("SELECT COUNT(*) FROM bank_tx WHERE status = 'ask' AND book IN ('lcds','lcgh')"), 'bolt' => array_intersect_key((json_decode(site_setting('bolt_sums', ''), true) ?: []) + BOLT, BOLT), 'wage' => WAGE];
}
function goals_set(array $b): string {
  $num = function ($v, $hi) { $x = str_replace([' ', "\u{00A0}", 'R', ','], ['', '', '', '.'], (string)$v); if (!is_numeric($x) || $x < 0 || $x > $hi) throw new ApiError('Check the numbers.'); return round((float)$x, 2); };
  if ($b['do'] === 'bolt') { $o = []; foreach (BOLT as $k => $d) $o[$k] = $num($b['bolt'][$k] ?? $d, 5000000); if ($o['months'] < 1 || $o['use'] <= 0) throw new ApiError('Check the numbers.'); put_setting('bolt_sums', json_encode($o)); return 'Saved.'; }
  $g = []; foreach (array_slice((array)($b['goals'] ?? []), 0, 8) as $x) { $n = mb_substr(trim((string)($x['name'] ?? '')), 0, 80); if ($n === '') continue; $t = $num($x['target'] ?? 0, 100000000); if ($t <= 0) throw new ApiError("Type how much $n costs."); $sh = $num(($x['share'] ?? '') === '' ? 0 : $x['share'], 100); $g[] = ['id' => preg_match('/^[a-z0-9]{2,12}$/', (string)($x['id'] ?? '')) ? $x['id'] : 'g' . rand_hex(3), 'name' => $n, 'target' => $t] + (isset($x['share']) ? ['share' => $sh] : []); }
  if (!$g) throw new ApiError('Keep at least one goal.'); if (count(array_filter($g, fn($x) => isset($x['share']))) && array_sum(array_column($g, 'share')) <= 0) throw new ApiError('Give at least one goal a part of the savings.'); put_setting('goals', json_encode(['goals' => $g, 'had' => $num($b['had'] ?? 0, 100000000)], JSON_UNESCAPED_UNICODE)); return 'Your goals are saved.';
}
