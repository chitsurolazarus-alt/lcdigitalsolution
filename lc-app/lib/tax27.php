<?php
// Tells Lazarus when to start each tax job, what to prepare, and when it is late. Dates follow SARS and CIPC rules for the answers he gave about each business.
declare(strict_types=1);
require_once __DIR__ . '/books28.php';
require_once __DIR__ . '/shops27.php';   // public holidays

function put_setting(string $k, string $v): void { q('INSERT INTO site_settings (id, value, updated_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)', [$k, $v, now_db()]); }
/** One company, LC Global Holdings. L.C Digital Solution is a part of it, so there is one set of returns. From the CIPC disclosure certificate and the SARS registration notice: registered, month the year ends, first tax year with provisional tax. */
const TAX_COMPANY = ['name' => 'LC Global Holdings', 'born' => '2026-05-27', 'end' => 2, 'prov' => 2028];
function tax_setup(): array { $a = json_decode(site_setting('tax_setup', '{}'), true); return (is_array($a) ? $a : []) + TAX_COMPANY; }
function open_day(DateTimeImmutable $d): string { while ((int)$d->format('N') > 5 || in_array($d->format('Y-m-d'), bk_holidays((int)$d->format('Y')), true)) $d = $d->modify('-1 day'); return $d->format('Y-m-d'); }
function month_end(int $y, int $m): DateTimeImmutable { return (new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m)))->modify('last day of this month'); }
/** Each job: key, what, start, due (null when SARS still has to say), why, steps. */
function tax_jobs(string $t): array {
  $s = tax_setup(); $born = $s['born']; $E = (int)$s['end']; $o = []; $y0 = (int)substr($t, 0, 4); $nice = fn(string $d) => long_date($d);
  $sort = 'On this page, sort every payment and add the slips.'; $efile = 'Log in to eFiling on sars.gov.za.';
  for ($y = $y0 - 1; $y <= $y0 + 2; $y++) {
    $end = month_end($y, $E); $begin = $end->modify('first day of this month')->modify('-11 months'); $e = $end->format('Y-m-d'); if ($e < $born) continue; $half = $begin->modify('+5 months')->modify('last day of this month'); $yr = 'the year that ends ' . $nice($e);
    if ($y >= (int)$s['prov'] && $half->format('Y-m-d') > $born) $o[] = ['key' => "p1-$y", 'what' => 'Provisional tax, first payment', 'start' => $half->modify('-30 days')->format('Y-m-d'), 'due' => open_day($half), 'why' => "For $yr.", 'steps' => [$sort, 'Work out what you think you will make in the whole year.', $efile . ' Open the IRP6 return, period 1.', 'Type your estimate, send it, and pay half of the tax for the year.', 'Even if you made nothing, still send it with zeros.']];
    if ($y >= (int)$s['prov']) $o[] = ['key' => "p2-$y", 'what' => 'Provisional tax, second payment', 'start' => $end->modify('-45 days')->format('Y-m-d'), 'due' => open_day($end), 'why' => "For $yr.", 'steps' => [$sort, 'Use your real numbers up to now, and add what you still expect before the year ends.', $efile . ' Open the IRP6 return, period 2.', 'Take off what you paid in the first payment, then send it and pay the rest.', 'Guess carefully. If you say much less than you really made, SARS can add a penalty.']];
    $o[] = ['key' => "it-$y", 'what' => 'Company tax return (ITR14)', 'start' => month_end($y, $E)->modify('first day of this month')->modify('+9 months')->format('Y-m-d'), 'due' => open_day($end->modify('first day of this month')->modify('+12 months')->modify('last day of this month')), 'why' => "For $yr.", 'steps' => [$sort, 'Download the tax folder on this page.', 'Ask an accountant to make the financial statements for the year. This takes the longest, so do it first.', $efile . ' Open the ITR14 return.', 'Send it with the financial statements. Keep every slip for 5 years.']];
  }
  foreach ([$y0 - 1, $y0, $y0 + 1] as $y) { $a = DateTimeImmutable::createFromFormat('!Y-m-d', $y . substr($born, 4)) ?: new DateTimeImmutable($born); if ($a->format('Y-m-d') <= $born) continue; $d = $a; for ($n = 0; $n < 30;) { $d = $d->modify('+1 day'); if ((int)$d->format('N') < 6 && !in_array($d->format('Y-m-d'), bk_holidays((int)$d->format('Y')), true)) $n++; }
    $o[] = ['key' => "cipc-$y", 'what' => 'CIPC annual return', 'start' => $a->format('Y-m-d'), 'due' => $d->format('Y-m-d'), 'why' => 'This one goes to CIPC, not SARS. It keeps the company registered.', 'steps' => ['Log in to eservices.cipc.co.za.', 'First check that the beneficial ownership (who owns the company) is filed and right. CIPC does not take the annual return without it.', 'File the annual return and pay the fee. The fee depends on how much the company made.', 'Save the certificate.']]; }
  $done = json_decode(site_setting('tax_done', '{}'), true) ?: []; $old = (new DateTimeImmutable($t))->modify('-60 days')->format('Y-m-d');
  $o = array_values(array_filter($o, fn($j) => $j['due'] >= $old));
  foreach ($o as &$j) { $j['done'] = $done[$j['key']] ?? null; $j['now'] = !$j['done'] && $j['start'] <= $t; $j['late'] = !$j['done'] && $j['due'] && $j['due'] < $t; } unset($j);
  usort($o, fn($a, $b) => [$b['now'], $a['due'] ?? $a['start']] <=> [$a['now'], $b['due'] ?? $b['start']]); return $o;
}
function tax_plan(): array { $t = sa_today(); $j = tax_jobs($t); $open = array_values(array_filter($j, fn($x) => !$x['done'])); return ['setup' => tax_setup(), 'jobs' => array_slice($open, 0, 4), 'done' => array_slice(array_values(array_filter($j, fn($x) => $x['done'])), 0, 3)]; }
/** For the Today list: everything he should be busy with now. */
function tax_today(string $t): array { $o = []; foreach (tax_jobs($t) as $j) if ($j['now']) $o[] = ['kind' => 'books', 'id' => $j['key'], 'title' => ($j['late'] ? 'Late: ' : '') . $j['what'], 'info' => $j['due'] ? ($j['late'] ? 'The last day was ' : 'Start now. The last day is ') . long_date($j['due']) . '.' : 'Start now. Check the last day on sars.gov.za.', 'due' => $j['late'] ? $j['due'] : $t, 'go' => 'See the steps']; return $o; }
/** One message when it is time to start, one 14 days before the end, one 3 days before, and one when it is late. */
function tax_nudge(): string {
  if ((int)gmdate('G', time() + 7200) < 8) return 'too early'; $t = sa_today(); $sent = json_decode(site_setting('tax_sent', '{}'), true) ?: []; $n = 0;
  foreach (tax_jobs($t) as $j) {
    if (!$j['now']) continue; $left = $j['due'] ? (int)round((strtotime($j['due']) - strtotime($t)) / 86400) : null; $step = $left === null || $left > 14 ? 1 : ($left < 0 ? 4 : ($left <= 3 ? 3 : 2)); if (($sent[$j['key']] ?? 0) >= $step) continue; $sent[$j['key']] = $step; put_setting('tax_sent', json_encode(array_slice($sent, -80, null, true)));
    $l = ['For' => tax_setup()['name']]; if ($j['due']) $l['Last day'] = long_date($j['due']) . ($left > 0 ? " ($left " . ($left === 1 ? 'day' : 'days') . ' left)' : ($left === 0 ? ' (today)' : '')); foreach ($j['steps'] as $i => $x) $l['Step ' . ($i + 1)] = $x; alert_me([1 => 'Time to start: ', 2 => 'Do this soon: ', 3 => 'Almost the last day: ', 4 => 'This is late: '][$step] . $j['what'], $l, 'books'); require_once __DIR__ . '/viewers27.php'; viewers_tax([1 => 'Time to start: ', 2 => 'Do this soon: ', 3 => 'Almost the last day: ', 4 => 'This is late: '][$step] . $j['what'], $l); $n++;
  }
  return "$n sent";
}
function tax_set(array $b): string {
  if ($b['do'] === 'tax-done') { $k = (string)($b['key'] ?? ''); if (!preg_match('/^(p1|p2|it|cipc)-20\d\d$/', $k)) throw new ApiError('That one is not there any more.'); $d = json_decode(site_setting('tax_done', '{}'), true) ?: []; if (isset($d[$k])) unset($d[$k]); else $d[$k] = sa_today(); put_setting('tax_done', json_encode((object)$d)); return isset($d[$k]) ? 'Well done. It is off your list.' : 'It is back on your list.'; }
  $born = DateTimeImmutable::createFromFormat('!Y-m-d', (string)($b['born'] ?? '')); if (!$born || $born->format('Y-m-d') !== $b['born'] || $b['born'] > sa_today() || $b['born'] < '1990-01-01') throw new ApiError('Choose the day the company was registered. It is on the CIPC certificate.'); $pv = (int)($b['prov'] ?? 0); if ($pv < 2000 || $pv > 2100) throw new ApiError('Type the first tax year, like 2028.');
  put_setting('tax_setup', json_encode(['born' => $b['born'], 'end' => max(1, min(12, (int)($b['end'] ?? 2))), 'prov' => $pv])); return 'Saved. Your tax dates are ready.';
}
