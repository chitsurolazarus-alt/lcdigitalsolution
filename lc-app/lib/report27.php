<?php
// Monthly social media reports: type in the numbers of a TikTok, Instagram or Facebook account, add screenshots, and get a PDF for the client.
declare(strict_types=1);
require_once __DIR__ . '/invoicing.php';

function upgrade_reports(): void {
  db()->exec("CREATE TABLE IF NOT EXISTS partner_reports (id CHAR(36) PRIMARY KEY, client_id CHAR(36) NOT NULL, platform VARCHAR(12) NOT NULL, from_date DATE NOT NULL, to_date DATE NOT NULL, numbers TEXT NOT NULL, shots INT NOT NULL DEFAULT 0, token CHAR(36) NOT NULL UNIQUE, emailed_at DATETIME(6) NULL, created_at DATETIME(6) NULL, updated_at DATETIME(6) NULL, KEY prep_client (client_id, platform, to_date)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}
/** What each app calls its numbers. The first one is the big number. [key, name, where to find the views] */
const RP_APPS = [
  'tiktok' => ['TikTok', [['views', 'Post views'], ['profile', 'Profile views'], ['likes', 'Likes'], ['comments', 'Comments'], ['shares', 'Shares'], ['followers', 'New followers']], 'For You'],
  'instagram' => ['Instagram', [['views', 'Views'], ['reach', 'Accounts reached'], ['profile', 'Profile visits'], ['likes', 'Likes'], ['comments', 'Comments'], ['shares', 'Shares'], ['saves', 'Saves'], ['followers', 'New followers']], 'Reels'],
  'facebook' => ['Facebook', [['views', 'Views'], ['reach', 'Reach'], ['profile', 'Page visits'], ['likes', 'Reactions'], ['comments', 'Comments'], ['shares', 'Shares'], ['clicks', 'Link clicks'], ['followers', 'New followers']], 'Reels'],
];
const RP_ACTS = ['likes', 'comments', 'shares', 'saves'];
/** "3.3K", "1 234" and "1,234" all work. Gives the number and how to write it. */
function rp_num(string $s, string $what): ?array {
  $t = strtoupper(preg_replace('/[\s\x{00A0}+]/u', '', $s)); if ($t === '') return null; if (!preg_match('/^(\d[\d.,]*)([KM]?)$/', $t, $m)) throw new ApiError("Check $what. Type it like 158 or 3.3K."); $n = $m[1]; $k = $m[2];
  if (preg_match('/^\d{1,3}([.,]\d{3})+$/', $n) && $k === '') $n = preg_replace('/[.,]/', '', $n); else $n = str_replace(',', '.', $n); if (!is_numeric($n) || ($k === '' && str_contains($n, '.'))) throw new ApiError("Check $what. Type it like 158 or 3.3K.");
  $v = (float)$n * ['' => 1, 'K' => 1000, 'M' => 1000000][$k]; if ($v > 2e9) throw new ApiError("Check $what."); return [round($v), $k ? rtrim(rtrim($n, '0'), '.') . $k : number_format($v, 0, '', ' ')];
}
function rp_write(float $n): string { return number_format($n, 0, '', ' '); }
function rp_period(string $a, string $b): string {
  $x = new DateTimeImmutable($a); $y = new DateTimeImmutable($b); if ($a === $b) return $x->format('j F Y'); if ($x->format('Y-m') === $y->format('Y-m')) return $x->format('j') . ' to ' . $y->format('j F Y'); return $x->format($x->format('Y') === $y->format('Y') ? 'j F' : 'j F Y') . ' to ' . $y->format('j F Y');
}
/** The month most of the report is about, for the title. */
function rp_month(string $a, string $b): string { return (new DateTimeImmutable('@' . intdiv(strtotime("$a UTC") + strtotime("$b UTC"), 2)))->format('F Y'); }
function rp_dir(): string { $d = APP_DIR . '/storage/private/reports'; if (!is_dir($d)) mkdir($d, 0700, true); return $d; }
function rp_link(array $r): string { return rtrim((string)cfg('site_url'), '/') . '/api/report.php?t=' . $r['token']; }
function rp_get(string $id): array { $r = q_one('SELECT * FROM partner_reports WHERE id = ?', [mb_substr($id, 0, 36)]); if (!$r) throw new ApiError('That report is not there any more.', 404); return $r; }
/** What the page shows for one client. */
function rp_list(string $client): array {
  return array_map(fn($r) => ['id' => $r['id'], 'app' => $r['platform'], 'name' => RP_APPS[$r['platform']][0], 'from' => substr($r['from_date'], 0, 10), 'to' => substr($r['to_date'], 0, 10), 'when' => rp_period(substr($r['from_date'], 0, 10), substr($r['to_date'], 0, 10)), 'month' => rp_month(substr($r['from_date'], 0, 10), substr($r['to_date'], 0, 10)), 'd' => json_decode($r['numbers'], true), 'shots' => (int)$r['shots'], 'emailed' => $r['emailed_at'] ? iso_from_db($r['emailed_at']) : null, 'link' => rp_link($r)], q_all('SELECT * FROM partner_reports WHERE client_id = ? ORDER BY to_date DESC, created_at DESC LIMIT 36', [$client]));
}
function rp_apps(): array { return array_map(fn($a) => ['name' => $a[0], 'nums' => $a[1], 'from' => $a[2]], RP_APPS); }

function rp_save(array $c, array $b): string {
  if (rate_limited('ptreport', 60, 86400)) throw new ApiError('That is enough reports for one day.', 429); $o = !empty($b['report']) ? rp_get((string)$b['report']) : null; if ($o && $o['client_id'] !== $c['id']) throw new ApiError('That report is not there any more.', 404);
  $app = (string)($b['app'] ?? ''); if (!isset(RP_APPS[$app])) throw new ApiError('Choose TikTok, Instagram or Facebook.'); $f = pt_date((string)($b['from'] ?? ''), 'the first day'); $t = pt_date((string)($b['to'] ?? ''), 'the last day'); if ($t < $f) throw new ApiError('The last day must be after the first day.'); if ($t > sa_today()) throw new ApiError('The last day is still coming.'); if ((strtotime($t) - strtotime($f)) / 86400 > 370) throw new ApiError('Choose a year at most.');
  $d = ['account' => mb_substr(trim((string)($b['account'] ?? '')), 0, 60), 'n' => [], 'from' => [], 'days' => [], 'note' => mb_substr(trim((string)($b['note'] ?? '')), 0, 900)];
  foreach (RP_APPS[$app][1] as [$k, $l]) if ($n = rp_num((string)($b['n'][$k] ?? ''), $l)) $d['n'][$k] = $n; if (!isset($d['n']['views'])) throw new ApiError('Type the ' . strtolower(RP_APPS[$app][1][0][1]) . '.');
  $sum = 0; foreach (array_slice((array)($b['src'] ?? []), 0, 5) as $s) { $w = mb_substr(trim((string)($s['w'] ?? '')), 0, 40); $p = str_replace([',', '%', ' '], ['.', '', ''], (string)($s['p'] ?? '')); if ($p === '') continue; if ($w === '') throw new ApiError('Say where each part of the views came from.'); if (!is_numeric($p) || $p < 0 || $p > 100) throw new ApiError("Check the % for $w."); $d['from'][] = [$w, round((float)$p, 1)]; $sum += (float)$p; } if ($sum > 100.6) throw new ApiError('Where the views came from adds up to more than 100%.');
  $seen = []; foreach (array_slice((array)($b['days'] ?? []), 0, 6) as $s) { $w = trim((string)($s['d'] ?? '')); $n = rp_num((string)($s['v'] ?? ''), 'the views on the best days'); if (!$n) continue; if ($w === '') throw new ApiError('Choose the date for each best day.'); $w = pt_date($w, 'the date of the best day'); if ($w < $f || $w > $t) throw new ApiError(pt_long($w) . ' is not in this report. It runs from ' . rp_period($f, $t) . '.'); if (isset($seen[$w])) throw new ApiError(pt_long($w) . ' is there twice.'); $seen[$w] = 1; $d['days'][] = [$w, $n[0], $n[1]]; } sort($d['days']);
  $im = []; foreach (array_slice((array)($b['shots'] ?? []), 0, 3) as $s) { $raw = base64_decode(preg_replace('#^data:[^,]*,#', '', (string)$s), true); $z = $raw ? @getimagesizefromstring($raw) : false; if (!$z || !in_array($z[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $z[0] < 100 || $z[1] < 100 || $z[0] * $z[1] > 12e6) throw new ApiError('One of the screenshots could not be read. Try another one.'); $g = @imagecreatefromstring($raw); if (!$g) throw new ApiError('One of the screenshots could not be read. Try another one.'); $im[] = $g; }
  $v = ['client_id' => $c['id'], 'platform' => $app, 'from_date' => $f, 'to_date' => $t, 'numbers' => json_encode($d, JSON_UNESCAPED_UNICODE)]; if ($im) $v['shots'] = count($im);
  if ($o) { row_update('partner_reports', $v + ['emailed_at' => null], ['id' => $o['id']]); $id = $o['id']; } else $id = row_insert('partner_reports', $v + ['token' => rand_hex(18)])['id'];
  foreach ($im as $i => $g) { $w = imagesx($g); $h = imagesy($g); if ($w > 1100) { $g = imagescale($g, 1100); $h = imagesy($g); $w = 1100; } $j = imagecreatetruecolor($w, $h); imagefill($j, 0, 0, imagecolorallocate($j, 255, 255, 255)); imagecopy($j, $g, 0, 0, 0, 0, $w, $h); imagejpeg($j, rp_dir() . "/$id-$i.jpg", 88); }
  return $id;
}
function rp_delete(string $id): void { $r = rp_get($id); foreach (glob(rp_dir() . "/{$r['id']}-*.jpg") ?: [] as $f) @unlink($f); q('DELETE FROM partner_reports WHERE id = ?', [$r['id']]); }

/** A few plain sentences about the numbers. Only what the numbers say. */
function rp_say(array $r, array $d, ?array $old): array {
  $a = RP_APPS[$r['platform']]; $n = $d['n']; $f = substr($r['from_date'], 0, 10); $t = substr($r['to_date'], 0, 10); $v = $n['views'][0]; $ab = fn($x) => preg_match('/[KM]$/', $x[1]) ? 'about ' : ''; $o = [];
  $act = array_sum(array_map(fn($k) => $n[$k][0] ?? 0, RP_ACTS)); $o[] = "Your {$a[0]} posts were seen " . $n['views'][1] . ' times from ' . rp_period($f, $t) . '.' . ($act ? ' People reacted ' . rp_write($act) . ' times.' : '');
  if ($act && $v >= 100) $o[] = 'That is about ' . rtrim(rtrim(number_format($act / $v * 100, 1), '0'), '.') . ' reactions for every 100 views.';
  if ($d['days']) { $x = $d['days']; usort($x, fn($p, $q) => $q[1] <=> $p[1]); $o[] = 'The best day was ' . (new DateTimeImmutable($x[0][0]))->format('j F') . ", with about {$x[0][2]} views."; }
  if ($d['from']) { $x = $d['from']; usort($x, fn($p, $q) => $q[1] <=> $p[1]); if ($x[0][1] >= 50) $o[] = rtrim(rtrim(number_format($x[0][1], 1), '0'), '.') . '% of the views came from ' . ($x[0][0] === 'For You' ? 'the For You page, where TikTok recommends videos to people.' : $x[0][0] . '.'); }
  if ($old && ($p = $old['n']['views'][0] ?? 0) > 0) { $q = ($v - $p) / $p * 100; $o[] = abs($q) < 1 ? 'The views are about the same as in the report before this one.' : 'The views are ' . rp_write(abs($q)) . '% ' . ($q > 0 ? 'higher' : 'lower') . ' than in the report before this one.'; }
  return $o;
}
function rp_pdf(array $r): string {
  $P = InvoicePDF::class; $INK = $P::INK; $BLUE = $P::BLUE; $MUTED = $P::MUTED; $SOFT = $P::SOFT; $W = [255, 255, 255]; $c = pt_client($r['client_id']); $pt = pt_the(); $b = settings(); $a = RP_APPS[$r['platform']]; $d = json_decode($r['numbers'], true); $f = substr($r['from_date'], 0, 10); $t = substr($r['to_date'], 0, 10);
  $x = q_one('SELECT * FROM partner_reports WHERE client_id = ? AND platform = ? AND to_date < ? ORDER BY to_date DESC LIMIT 1', [$c['id'], $r['platform'], $t]); $old = $x && substr($x['from_date'], 0, 10) < $f ? json_decode($x['numbers'], true) : null;
  $pdf = new InvoicePDF(); $pdf->SetTitle(l1("{$a[0]} report, " . rp_month($f, $t))); $pdf->SetAuthor(l1($b['company_name'] ?? 'L.C Digital Solution')); $pdf->footLeft = $a[0] . ' report'; $pdf->footMid = implode('   ', array_filter([$b['website'] ?? null, $b['company_email'] ?? null])); $pdf->AddPage();
  $title = function (string $s, float $need) use ($pdf, $INK) { $pdf->room($need); $y = $pdf->GetY(); $pdf->put(16, $y + 4, $s, 'Archivo', 'B', 13, $INK); $pdf->SetY($y + 9); };
  // top: logo and title
  $lf = logo_file($b['logo_url'] ?? null) ?: logo_file('/assets/lc-global-holdings-logo.jpg'); if ($lf) try { $lf = trimmed_logo($lf); [$iw, $ih] = getimagesize($lf); $pdf->Image($lf, 16, 9, 0, min(27, 66 * $ih / max(1, $iw))); } catch (Throwable $e) { /* bad image: skip */ }
  $pdf->poly([112, 0, 210, 0, 210, 40, 94, 40], $BLUE); $pdf->put(194, 20, "{$a[0]} report", 'ArchivoD', '', 25, $W, 'R', 76); $pdf->put(194, 29.5, rp_month($f, $t), 'Archivo', 'B', 12, $W, 'R');
  // the big number
  $y = 48; $pdf->poly([16, $y, 194, $y, 194, $y + 24, 184, $y + 34, 16, $y + 34], $INK); $pdf->put(24, $y + 10.5, $a[1][0][1], 'Archivo', 'B', 11, $W); $pdf->put(24, $y + 25.5, $d['n']['views'][1], 'ArchivoD', '', 34, $W, 'L', 70);
  $pdf->put(184, $y + 10.5, 'Report for', 'Archivo', '', 10, [200, 210, 224], 'R'); $pdf->put(184, $y + 17.5, $c['company'] ?: $c['name'], 'Archivo', 'B', 13, $W, 'R', 88); $pdf->put(184, $y + 24.5, implode(', ', array_filter([$c['company'] ? $c['name'] : '', $d['account']])), 'Archivo', '', 10, $W, 'R', 88);
  $pdf->SetY($y + 41); $pdf->SetX(15); $pdf->SetFont('Archivo', '', 11); $pdf->ink($INK); $pdf->MultiCell(180, 5.8, l1(implode(' ', rp_say($r, $d, $old))), 0, 'L'); $pdf->Ln(2);
  $pdf->SetX(15); $pdf->SetFont('Archivo', '', 9); $pdf->ink($MUTED); $pdf->MultiCell(180, 5, l1('Prepared' . ($pt ? " by {$pt['name']}, {$pt['business']}," : '') . ' for ' . ($b['company_name'] ?? 'L.C Digital Solution') . ' on ' . pt_long($r['updated_at'] ? iso_from_db($r['updated_at']) : sa_today()) . '.'), 0, 'L'); $pdf->Ln(5);
  // the numbers
  $l = array_values(array_filter($a[1], fn($k) => $k[0] !== 'views' && isset($d['n'][$k[0]]))); $n = count($l);
  if ($n) { $cols = $n <= 5 ? $n : 4; $gap = 4; $w = (178 - $gap * ($cols - 1)) / $cols; $y = $pdf->GetY(); $h = $old ? 29 : 24;
    foreach ($l as $i => [$k, $s]) { $cx = 16 + ($i % $cols) * ($w + $gap); $cy = $y + intdiv($i, $cols) * ($h + $gap); $pdf->SetFillColor(...$SOFT); $pdf->Rect($cx, $cy, $w, $h, 'F'); $pdf->put($cx + 4, $cy + 7.5, $s, 'Archivo', '', 9, $MUTED, 'L', $w - 7); $pdf->put($cx + 4, $cy + 18.5, $d['n'][$k][1], 'ArchivoD', '', 21, $INK, 'L', $w - 7);
      if ($old && isset($old['n'][$k])) $pdf->put($cx + 4, $cy + 25, 'Last time ' . $old['n'][$k][1], 'Archivo', '', 8, $MUTED, 'L', $w - 7); }
    $pdf->SetY($y + (intdiv($n - 1, $cols) + 1) * ($h + $gap) + 5); }
  // how people reacted
  $act = array_values(array_filter($a[1], fn($k) => in_array($k[0], RP_ACTS, true) && isset($d['n'][$k[0]]))); $mx = max(1, ...array_map(fn($k) => $d['n'][$k[0]][0], $act ?: [['views']]));
  if ($act) { $title('How people reacted', 12 + 9 * count($act)); usort($act, fn($p, $q) => $d['n'][$q[0]][0] <=> $d['n'][$p[0]][0]);
    foreach ($act as [$k, $s]) { $y = $pdf->GetY(); $v = $d['n'][$k]; $bw = $v[0] / $mx * 122; $pdf->put(16, $y + 4.6, $s, 'Archivo', '', 10, $INK); if ($v[0] > 0) { $pdf->SetFillColor(...$BLUE); $pdf->Rect(46, $y + .8, max(.8, $bw), 5, 'F'); } $pdf->put(46 + max(.8, $bw) + 3, $y + 4.8, $v[1], 'Archivo', 'B', 10, $INK); $pdf->SetY($y + 8.4); } $pdf->Ln(6); }
  // the best days
  if ($d['days']) { $title('Best days', 56); $y = $pdf->GetY(); $m = max(1, ...array_column($d['days'], 1)); $k = count($d['days']); $base = $y + 36; $step = min(178 / $k, 44); $top = array_search($m, array_column($d['days'], 1));
    foreach ($d['days'] as $i => [$day, $v, $s]) { $bh = max(.8, $v / $m * 28); $cx = 16 + $step * $i; $bw = min(24, $step - 6); $pdf->SetFillColor(...($i === $top ? $BLUE : [159, 196, 246])); $pdf->Rect($cx, $base - $bh, $bw, $bh, 'F'); $pdf->put($cx, $base - $bh - 2, $s, 'Archivo', 'B', 10, $INK); $pdf->put($cx, $base + 5, (new DateTimeImmutable($day))->format('j M'), 'Archivo', '', 9, $MUTED); }
    $pdf->SetDrawColor(...$P::LINE); $pdf->SetLineWidth(.2); $pdf->Line(16, $base, 194, $base); $pdf->put(16, $base + 11, 'Views on each day, read from the graph in the app, so they are close but not exact.', 'Archivo', '', 8.5, $MUTED); $pdf->SetY($base + 18); }
  // where the views came from
  if ($d['from']) { $src = $d['from']; $rest = round(100 - array_sum(array_column($src, 1)), 1); if ($rest >= .1) $src[] = ['Other places', $rest]; $title('Where the views came from', 14 + 7 * count($src)); $y = $pdf->GetY(); $cx = 16; $tone = [$BLUE, $INK, [100, 160, 240], [120, 132, 150], [175, 205, 247], [208, 215, 224]];
    foreach ($src as $i => [$s, $v]) { $bw = $v / max(100, array_sum(array_column($src, 1))) * 178; $pdf->SetFillColor(...$tone[$i]); if ($bw > .7) $pdf->Rect($cx, $y, $bw - .6, 6, 'F'); $cx += $bw; } $y += 12;
    foreach ($src as $i => [$s, $v]) { $pdf->SetFillColor(...$tone[$i]); $pdf->Rect(16, $y - 3, 3.4, 3.4, 'F'); $pdf->put(22, $y, $s, 'Archivo', '', 10, $INK); $pdf->put(90, $y, rtrim(rtrim(number_format($v, 1), '0'), '.') . '%', 'Archivo', 'B', 10, $INK, 'R'); $y += 6.4; } $pdf->SetY($y + 3); }
  if ($d['note'] !== '') { $title('From our team', 30); $pdf->SetX(15); $pdf->SetFont('Archivo', '', 10.5); $pdf->ink($INK); $pdf->MultiCell(180, 5.6, l1($d['note']), 0, 'L'); $pdf->Ln(5); }
  // the screenshots, for reference
  $sh = []; for ($i = 0; $i < (int)$r['shots']; $i++) if (is_file($g = rp_dir() . "/{$r['id']}-$i.jpg")) $sh[] = $g;
  if ($sh) { if ($pdf->GetY() > 118) { $pdf->AddPage(); $pdf->SetY(16); } else $pdf->Ln(6); $sy = $pdf->GetY(); $k = count($sh); $pdf->put(16, $sy + 6, $k > 1 ? "Screenshots from {$a[0]}, for reference" : "Screenshot from {$a[0]}, for reference", 'Archivo', 'B', 13, $INK); $bw = (178 - 6 * ($k - 1)) / $k; $bh = 272 - $sy - 13;
    foreach ($sh as $i => $g) { [$iw, $ih] = getimagesize($g); $z = min($bw / $iw, $bh / $ih); $w = $iw * $z; $h = $ih * $z; $cx = 16 + $i * ($bw + 6) + ($bw - $w) / 2; if ($k === 1) $cx = 16 + (178 - $w) / 2; $pdf->Image($g, $cx, $sy + 13, $w, $h); $pdf->SetDrawColor(...$P::LINE); $pdf->SetLineWidth(.3); $pdf->Rect($cx, $sy + 13, $w, $h); } }
  return $pdf->Output('S');
}
function rp_file(array $r, array $c): string { $s = fn($v) => trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', (string)@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', (string)$v)), '-'); return RP_APPS[$r['platform']][0] . '-report-' . $s($c['company'] ?: $c['name']) . '-' . $s(rp_month(substr($r['from_date'], 0, 10), substr($r['to_date'], 0, 10))) . '.pdf'; }
function rp_send(string $id): string {
  $r = rp_get($id); $c = pt_client($r['client_id']); if (!$c['email']) throw new ApiError('This client has no email address. Send it on WhatsApp.'); if (rate_limited("rpsend:{$r['id']}", 4, 86400)) throw new ApiError('You already emailed this one a few times today.', 429); $a = RP_APPS[$r['platform']][0]; $f = substr($r['from_date'], 0, 10); $t = substr($r['to_date'], 0, 10); $m = rp_month($f, $t); $d = json_decode($r['numbers'], true); $p = pt_the();
  $x = send_mail($c['email'], "Your $a report for $m", pt_wrap('<p>Hi ' . h(pt_first($c['name'])) . ',</p><p>Here is how your ' . h($a) . ' account did from ' . h(rp_period($f, $t)) . '. The full report is attached as a PDF.</p><p>' . h(implode(' ', rp_say($r, $d, null))) . '</p>' . pt_button(rp_link($r), 'Open the report') . '<p>If you have a question about the numbers, just answer this email.</p><p>Kind regards,<br>' . h($p ? "{$p['name']}, {$p['business']}" : 'Lazarus Chitsuro') . '<br>' . h(settings()['company_name'] ?? 'L.C Digital Solution') . '</p>'), ['kind' => 'report', 'ref_id' => $r['id'], 'reply_to' => (string)cfg('mail_from'), 'attachments' => [['name' => rp_file($r, $c), 'data' => rp_pdf($r), 'type' => 'application/pdf']]]);
  if (!$x['sent']) throw new ApiError('The email did not go out. Send it on WhatsApp instead.'); q('UPDATE partner_reports SET emailed_at = ? WHERE id = ?', [now_db(), $r['id']]); return 'Emailed to ' . $c['email'] . ' with the PDF.';
}
/** The same actions for the partner and for Lazarus. */
function rp_do(array $b): string {
  switch ($b['do']) {
    case 'report': $c = pt_client((string)($b['id'] ?? '')); rp_save($c, $b); return 'The report is ready. Open it and check it before you send it.';
    case 'report-mail': return rp_send((string)($b['report'] ?? ''));
    default: rp_delete((string)($b['report'] ?? '')); return 'The report is deleted.';
  }
}
