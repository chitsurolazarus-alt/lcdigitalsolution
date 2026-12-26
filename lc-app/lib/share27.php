<?php
// The money plan: after the bills, the tax and the safety money, how much can move to each goal, and how much stays in the bank account.
declare(strict_types=1);

function upgrade_books5(): void { try { db()->exec('ALTER TABLE bank_tx ADD COLUMN plan_for VARCHAR(12) NULL'); } catch (PDOException $e) { if (($e->errorInfo[1] ?? 0) !== 1060) throw $e; } }
function bills_get(): array { $s = json_decode(site_setting('bills', ''), true); return is_array($s) ? $s + ['list' => [], 'safe' => 2] : ['list' => [], 'safe' => 2]; }
/** One bill on each line, like "Internet: 500" or "Domains: 300 a year". */
function bills_set(array $b): string {
  $o = []; foreach (preg_split('/\R/u', (string)($b['bills'] ?? '')) as $l) {
    $l = trim($l); if ($l === '') continue; if (count($o) >= 30) throw new ApiError('30 bills is the most.');
    if (!preg_match('/^(.{1,80}?)\s*:\s*R?\s*([\d\s\x{00A0},.]+?)\s*(?:(?:a|per|every|each|\/)?\s*(month|year)(?:ly)?)?\.?$/iu', $l, $m)) throw new ApiError('Write this line like Internet: 500 (name, two dots, amount): ' . mb_substr($l, 0, 60));
    $n = preg_replace('/[\s\x{00A0}]/u', '', $m[2]); $n = preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $n) ? str_replace(',', '', $n) : str_replace(',', '.', $n); if (!is_numeric($n) || $n <= 0 || $n > 1000000) throw new ApiError('Check the amount on this line: ' . mb_substr($l, 0, 60));
    $o[] = ['name' => trim($m[1]), 'amount' => round((float)$n, 2), 'year' => strtolower($m[3] ?? '') === 'year'];
  }
  if (!$o) throw new ApiError('Type at least one bill.'); $s = str_replace(',', '.', trim((string)($b['safe'] ?? '2'))); if (!is_numeric($s) || $s < 0 || $s > 24) throw new ApiError('Choose 0 to 24 months of safety money.');
  put_setting('bills', json_encode(['list' => $o, 'safe' => (float)$s], JSON_UNESCAPED_UNICODE)); return 'Your bills are saved.';
}
/** Each goal's part of the savings. Without a choice, the first goal gets 70% and the others share the rest. */
function goal_parts(array $goals): array { $n = count($goals); return array_map(fn($g, $i) => isset($g['share']) ? (float)$g['share'] : ($n === 1 ? 100.0 : ($i ? 30 / ($n - 1) : 70.0)), $goals, array_keys($goals)); }
/** Shares an amount over the goals by their parts. What one goal does not need goes to the others. */
function goal_split(float $sum, array $need, array $part): array {
  $o = array_fill(0, count($need), 0.0); $left = $sum;
  for ($r = 0; $r <= count($need) && $left > 0.005; $r++) { $w = 0; foreach ($need as $i => $n) if ($n - $o[$i] > 0.005) $w += $part[$i]; if ($w <= 0) break; $now = $left; foreach ($need as $i => $n) if ($n - $o[$i] > 0.005) { $x = min($n - $o[$i], $now * $part[$i] / $w); $o[$i] += $x; $left -= $x; } }
  return $o;
}
function rand0($n): string { return 'R' . number_format((float)$n, 0, '.', ' '); }

/** What to do with the money now. $month is the month to compare with the months before it. */
function money_plan(?string $month = null): array {
  $B = bills_get(); $bill = 0.0; $year = 0.0; foreach ($B['list'] as $x) if ($x['year']) $year += $x['amount']; else $bill += $x['amount'];
  $t = sa_today(); $m0 = substr($t, 0, 7); $month ??= $m0; $PT = partner_get(); $G = goals_view(); $goals = $G['goals']; $ids = array_column($goals, 'id'); $pct = (float)site_setting('tax_pct', '27') / 100; $M = [];
  foreach (q_all("SELECT DATE_FORMAT(happened_at, '%Y-%m') m, direction d, category c, plan_for p, SUM(amount) v FROM bank_tx WHERE status = 'ok' AND book IN ('lcds','lcgh') GROUP BY 1, 2, 3, 4 ORDER BY 1") as $r) {
    $M[$r['m']] ??= ['owe' => 0.0, 'part' => 0.0, 'in' => 0.0, 'share' => 0.0, 'cost' => 0.0, 'me' => 0.0, 'save' => 0.0, 'keep' => 0.0, 'for' => [], 'did' => []]; $x = &$M[$r['m']]; $v = (float)$r['v']; $p = $r['p'] === 'keep' || ($r['p'] === 'partner' && $PT) || in_array($r['p'], $ids, true) ? $r['p'] : null; $client = in_array($r['c'], ['Client payment', 'Other money in'], true);
    if ($r['c'] === 'Back from savings' && $r['d'] === 'in') { if ($p && $p !== 'keep') $x['did'][$p] = ($x['did'][$p] ?? 0) - $v; else $x['save'] -= $v; }
    elseif ($r['d'] === 'in') { if ($client) $x['in'] += $v; if ($r['c'] === 'Refund') $x['cost'] -= $v; elseif ($p === 'partner') { if ($client) { $o = $v * $PT['part'] / 100; $x['owe'] += $o; $x['share'] += $v - $o; } } elseif ($p === 'keep') $x['keep'] += $v; elseif ($p) $x['for'][$p] = ($x['for'][$p] ?? 0) + $v; elseif ($client) $x['share'] += $v; }
    elseif ($r['c'] === 'Saving for a goal') { if ($p && $p !== 'keep') $x['did'][$p] = ($x['did'][$p] ?? 0) + $v; else $x['save'] += $v; }
    elseif ($r['c'] === 'Partner pay') $x['part'] += $v; elseif (in_array($r['c'], ['Money to me', 'Money to the other director'], true)) $x['me'] += $v; elseif (!in_array($r['c'], NOT_COST, true)) $x['cost'] += $v; unset($x);
  }
  $W = $M; if ($M) $W[$m0] ??= ['owe' => 0.0, 'part' => 0.0, 'in' => 0.0, 'share' => 0.0, 'cost' => 0.0, 'me' => 0.0, 'save' => 0.0, 'keep' => 0.0, 'for' => [], 'did' => []];   // this month's bills still have to be paid, also when nothing happened yet
  // month by month: what was left to share, minus what was already moved. A bad month never pulls the next one down.
  $pool = 0.0; $own = array_fill_keys($ids, 0.0); $kept = 0.0; $owe = 0.0; $early = 0.0;
  foreach ($W as $m => $x) {
    // the partner's part of a client payment waits for the partner. Paying before the client did is caught up here too.
    $owe += $x['owe']; $back = min($early, $owe); $early -= $back; $owe -= $back; $done = min($owe, $x['part']); $owe -= $done; $more = $x['part'] - $done; $early += $more;
    $kept += $x['keep']; $paid = min($kept, max(0, $x['cost'] - $bill)); $kept -= $paid; $cost = $x['cost'] - $paid; if ($m >= $m0) $cost = max($cost, $bill);
    $pool = max(0, $pool + $back - $more + $x['share'] - $cost - max(0, $x['in'] - $x['owe'] - $x['cost']) * $pct - $x['me']); foreach ($x['for'] as $g => $v) $own[$g] += $v;
    foreach ($x['did'] as $g => $v) { $a = min($own[$g], max(0, $v)); $own[$g] -= $a; $pool = max(0, $pool - ($v - $a)); }
    $s = $x['save']; $a = min($pool, max(0, $s)); $pool -= $s < 0 ? $s : $a; $s = max(0, $s) - $a; foreach ($own as $g => $v) { $a = min($v, $s); $own[$g] -= $a; $s -= $a; }
  }
  $tax = tax_view(null, $t)['aside'] + tax_view(null, (new DateTimeImmutable($t))->modify('-1 year')->format('Y-m-d'))['aside']; $tax = max(0, $tax - $owe * $pct); $safe = $bill * $B['safe']; $floor = $safe + $year + $tax + $kept; $hold = $floor + $owe;
  // the account the business really uses: the one with the most payments lately
  $a = q_one("SELECT a.tail, a.label, a.balance, a.balance_at FROM bank_accounts a WHERE a.book IN ('lcds','lcgh') AND a.balance IS NOT NULL ORDER BY (SELECT COUNT(*) FROM bank_tx t WHERE t.tail = a.tail AND t.happened_at > DATE_SUB(?, INTERVAL 120 DAY)) DESC LIMIT 1", [$t]); $bal = null; $sent = array_sum($own);
  if ($a) $bal = (float)$a['balance'] + (float)q_val("SELECT COALESCE(SUM(IF(direction = 'in', amount, -amount)), 0) FROM bank_tx WHERE tail = ? AND DATE(happened_at) > DATE(?)", [$a['tail'], $a['balance_at']]);
  $can = $bal === null ? INF : max(0, $bal - $hold); $ready = $pool + $sent; $need = array_map(fn($g) => (float)$g['need'], $goals); $first = []; $l = min($can, $sent); foreach ($ids as $i => $g) { $first[$i] = min($need[$i], $sent > 0 ? $own[$g] * $l / $sent : 0); }
  $rest = goal_split(min($pool, max(0, $can - array_sum($first))), array_map(fn($n, $f) => $n - $f, $need, $first), goal_parts($goals)); $move = [];
  foreach ($goals as $i => $g) { $v = floor(($first[$i] + $rest[$i] + 0.001) / 10) * 10; if ($v >= 10) $move[] = ['id' => $g['id'], 'name' => $g['name'], 'amount' => $v]; } if (array_sum(array_column($move, 'amount')) < 50) $move = []; $sum = array_sum(array_column($move, 'amount'));
  // this month next to the ones before it
  $x = $M[$month] ?? null; $say = []; $name = fn($m) => (new DateTimeImmutable("$m-01"))->format('F'); $old = []; for ($i = 1; $i <= 3; $i++) { $k = (new DateTimeImmutable("$month-01"))->modify("-$i month")->format('Y-m'); if (isset($M[$k])) $old[$k] = $M[$k]; } $so = $month === $m0 ? ' so far' : '';
  if ($x) {
    $s = $name($month) . $so . ': clients paid ' . rand0($x['in']) . '.'; if ($old) { $k = array_key_first($old); $d = $x['in'] - $old[$k]['in']; $s .= abs($d) < 1 ? ' The same as ' . $name($k) . '.' : ' That is ' . rand0(abs($d)) . ($d > 0 ? ' more' : ' less') . ' than ' . $name($k) . '.'; if (count($old) > 1) $s .= ' A normal month lately is ' . rand0(array_sum(array_column($old, 'in')) / count($old)) . '.'; } $say[] = $s;
    if ($bill > 0) { $d = $x['cost'] - $bill; $say[] = 'Costs' . $so . ' are ' . rand0($x['cost']) . '. ' . ($d > 0.5 ? 'That is ' . rand0($d) . ' more than your normal ' . rand0($bill) . '.' : 'Your normal bills are ' . rand0($bill) . '.'); }
    if ($PT && ($x['owe'] || $x['part'])) $say[] = $PT['name'] . $so . ': their part is ' . rand0($x['owe']) . ', and you paid them ' . rand0($x['part']) . '.';
  } elseif ($M) $say[] = 'No sorted payments in ' . $name($month) . ' yet.';
  $why = null; if (!$move) $why = !$goals ? 'Add your goals first.' : ($bal !== null && $ready >= 50 && $can < $ready ? 'Do not move money now. The bank account must hold ' . rand0($floor) . ' first, and it has ' . rand0($bal - $owe) . ($owe >= 1 ? ' after you pay ' . $PT['name'] : '') . '.' : (array_sum($need) < 1 ? 'You have the money for every goal.' : 'Do not move money now. Nothing is left over after your bills, tax and what you took out.'));
  return ['set' => (bool)$B['list'], 'bills' => $B['list'], 'safe' => $B['safe'], 'month' => $bill, 'year' => $year, 'say' => $say, 'move' => $move, 'sum' => $sum, 'why' => $why, 'must' => round($floor, 2), 'stay' => $bal === null ? null : round($bal - $sum - $owe, 2), 'pay' => $owe >= 1 ? round($owe, 2) : 0, 'partner' => $PT ? ['name' => $PT['name'], 'part' => $PT['part']] : null, 'balance' => $bal === null ? null : round($bal, 2), 'balance_on' => $a ? substr((string)$a['balance_at'], 0, 10) : null, 'tail' => $a['tail'] ?? null,
    'keep' => array_values(array_filter([[($B['safe'] + 0 == 1 ? 'Bills for 1 month' : 'Bills for ' . ($B['safe'] + 0) . ' months'), round($safe, 2)], ['Yearly bills, like domains', $year], ['Tax', round($tax, 2)], ['Money you told me to keep', round($kept, 2)]], fn($k) => $k[1] > 0)), 'unsorted' => $G['unsorted']];
}
/** The same plan in a few plain sentences, for the phone and the emails. */
function plan_words(array $p): array {
  if (!$p['set']) return []; $o = $p['pay'] ? ['Pay ' . rand2($p['pay']) . ' to ' . $p['partner']['name']] : []; $o = array_merge($o, array_map(fn($m) => 'Move ' . rand0($m['amount']) . ' to ' . $m['name'], $p['move'])); if ($p['why']) $o[] = $p['why'];
  $o[] = $p['stay'] !== null && ($p['move'] || $p['pay']) ? 'Keep ' . rand0($p['stay']) . ' in the bank account' : 'Keep at least ' . rand0($p['must']) . ' in the bank account'; if ($p['unsorted']) $o[] = $p['unsorted'] . ($p['unsorted'] === 1 ? ' payment is' : ' payments are') . ' not sorted yet, so this can still change'; return $o;
}
function plan_mark(): string { $r = q_one("SELECT COUNT(*) n, COALESCE(SUM(amount), 0) v FROM bank_tx WHERE status = 'ok' AND direction = 'in' AND book IN ('lcds','lcgh') AND category IN ('Client payment','Other money in')"); return $r['n'] . '|' . $r['v']; }
/** When a client has paid, say where the money must go. At most once a day, between 7:00 and 21:00. */
function plan_tell(): string {
  if (!bills_get()['list']) return 'no bills yet'; $k = plan_mark(); $was = site_setting('plan_mark'); if ($was === '' || $was === null) { put_setting('plan_mark', $k); return 'started'; } if ((int)$k <= (int)$was) return 'no new money'; $h = (int)gmdate('G', time() + 7200); $t = sa_today(); if ($h < 7 || $h > 20 || site_setting('plan_day') === $t) return 'later';
  $p = money_plan(); put_setting('plan_mark', $k); if (!$p['move'] && !$p['pay']) return 'nothing to move'; put_setting('plan_day', $t); $l = ['Money came in' => rand0(max(0, (float)explode('|', $k)[1] - (float)explode('|', $was)[1]))]; foreach (array_merge(plan_words($p), $p['say']) as $w) $l[] = rtrim($w, '.') . '.'; alert_me('Where to put your money', $l, 'books'); return 'told';
}

/** What one payment is for: a goal, "keep" for the bank account, or nothing for the normal plan. */
function plan_for(string $v, string $dir, string $kind): ?string {
  $save = in_array($kind, ['Saving for a goal', 'Back from savings'], true); if ($v === '' || ($dir === 'out' && !$save) || in_array($kind, ['Refund', 'Between my accounts'], true)) return null; if ($v === 'keep') return $save ? null : 'keep'; if ($v === 'partner') return $kind === 'Client payment' && partner_get() ? 'partner' : null;
  $s = json_decode(site_setting('goals', ''), true); return in_array($v, array_column($s['goals'] ?? [], 'id'), true) ? $v : null;
}

/* ------------------------------------------------------------------ a partner who does part of the work ------------------------------------------------------------------ */
/** The partner's name, their part in %, and which client payments are shared with them (name and amount). */
function partner_get(): ?array { $p = json_decode(site_setting('partner', ''), true); return is_array($p) && ($p['name'] ?? '') !== '' ? $p + ['part' => 70, 'pays' => []] : null; }
function partner_put(array $p): void { put_setting('partner', json_encode($p, JSON_UNESCAPED_UNICODE)); }
function partner_set(array $b): string {
  $n = mb_substr(trim((string)($b['name'] ?? '')), 0, 60); if ($n === '') throw new ApiError('Type the name of your partner.'); $x = str_replace([',', '%', ' '], ['.', '', ''], (string)($b['part'] ?? '')); if (!is_numeric($x) || $x <= 0 || $x > 100) throw new ApiError('Their part must be between 1 and 100.');
  $p = partner_get() ?? ['pays' => []]; partner_put(['name' => $n, 'part' => round((float)$x, 2)] + $p); partner_auto(); return $n . ' is saved.';
}
/** Which client is this? The client of the invoice when there is one, or else the name on the bank line. */
function partner_key(array $t): string { $c = $t['payment_id'] ? q_val('SELECT i.client_name FROM payments p JOIN invoices i ON i.id = p.invoice_id WHERE p.id = ?', [$t['payment_id']]) : null; return rule_word((string)($c ?: $t['who'])); }
/** Yes or no for one payment. The next one with the same name and the same amount is then done the same way. */
function partner_mark(string $id, bool $yes): string {
  $p = partner_get(); $t = q_one("SELECT * FROM bank_tx WHERE id = ? AND direction = 'in'", [$id]); if (!$p) throw new ApiError('Add your partner first.'); if (!$t) throw new ApiError('That payment is not there any more.', 404); if ($t['book'] === 'ask') throw new ApiError('First tell me whose account it is.');
  if ($yes && $t['status'] === 'ok' && $t['category'] !== 'Client payment') throw new ApiError('Only a client payment can be shared with a partner.');
  q('UPDATE bank_tx SET plan_for = ?, updated_at = ? WHERE id = ?', [$yes ? 'partner' : null, now_db(), $id]); partner_learn($t, $yes);
  // money that fits an invoice still waits for your answer about the invoice
  $inv = $yes && $t['status'] === 'ask' && tx_matches($t, q_all(OPEN_INV)); if ($yes && $t['status'] === 'ask' && !$t['doubt'] && !$inv) q("UPDATE bank_tx SET category = 'Client payment', status = 'ok' WHERE id = ?", [$id]);
  $o = (float)$t['amount'] * $p['part'] / 100; return $yes ? rand2($o) . ' is for ' . $p['name'] . ', and ' . rand2((float)$t['amount'] - $o) . ' is yours.' . ($inv ? ' Now tap which invoice it paid.' : '') : 'All of this money is yours.';
}
function partner_learn(array $t, bool $yes): void {
  if (!($p = partner_get())) return; $keys = array_filter(array_unique([rule_word($t['who']), partner_key($t)]), fn($k) => mb_strlen($k) > 2); $p['pays'] = array_values(array_filter($p['pays'], fn($x) => !(in_array($x['w'], $keys, true) && abs($x['a'] - $t['amount']) < 0.005)));
  if ($yes) foreach ($keys as $k) $p['pays'][] = ['w' => $k, 'a' => (float)$t['amount']]; $p['pays'] = array_slice($p['pays'], -200); partner_put($p);
}
/** Marks the payments it already knows, and sorts money that went to the partner. */
function partner_auto(): void {
  if (!($p = partner_get())) return; $fold = fn($s) => rule_word(strtr(mb_strtolower($s), ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'á' => 'a', 'à' => 'a', 'ä' => 'a', 'ó' => 'o', 'ö' => 'o', 'í' => 'i', 'ú' => 'u', 'ü' => 'u', 'ç' => 'c'])); $first = explode(' ', $fold($p['name']))[0];
  if (mb_strlen($first) > 2) foreach (q_all("SELECT id, who FROM bank_tx WHERE status = 'ask' AND doubt = 0 AND direction = 'out' AND book IN ('lcds','lcgh') LIMIT 400") as $t) if (in_array($first, explode(' ', $fold($t['who'])), true) && !rule_mixed('out', $t['who']) && !rule_find('out', $t['who'])) { q("UPDATE bank_tx SET category = 'Partner pay', status = 'ok', auto = 1 WHERE id = ?", [$t['id']]); tx_expense($t['id']); }
  if ($p['pays']) foreach (q_all("SELECT * FROM bank_tx WHERE status = 'ok' AND direction = 'in' AND category = 'Client payment' AND plan_for IS NULL AND book IN ('lcds','lcgh') AND amount IN (" . implode(',', array_map(fn($x) => sprintf('%.2f', $x['a']), $p['pays'])) . ") ORDER BY happened_at DESC LIMIT 200") as $t) { $k = [rule_word($t['who']), partner_key($t)]; foreach ($p['pays'] as $x) if (abs($x['a'] - $t['amount']) < 0.005 && in_array($x['w'], $k, true)) { q("UPDATE bank_tx SET plan_for = 'partner' WHERE id = ?", [$t['id']]); break; } }
}
