<?php
// The WhatsApp booking helper. Each client business gets a booking page (/book/its-name) and a private page (/my-bookings) where it runs its bookings.
declare(strict_types=1);
require_once __DIR__ . '/data.php';
require_once __DIR__ . '/site27.php';
require_once __DIR__ . '/push.php';

const BK_COLOURS = ['#0B4FC4', '#0B6B4B', '#8A1F3D', '#5B2A9D', '#A33B0B', '#0A6277', '#1F2937', '#7A4A12'];
const BK_STATUS = ['new', 'confirmed', 'cancelled', 'done', 'missed', 'blocked'];

function upgrade_shops(): void {
  $t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
  db()->exec("CREATE TABLE IF NOT EXISTS bk_shops (id CHAR(36) PRIMARY KEY, slug VARCHAR(60) NOT NULL UNIQUE, token CHAR(40) NOT NULL UNIQUE, name VARCHAR(120) NOT NULL, kind VARCHAR(30) NOT NULL, phone VARCHAR(40) NOT NULL, email VARCHAR(255) NULL, colour VARCHAR(7) NOT NULL DEFAULT '#0B4FC4', area VARCHAR(200) NULL, about VARCHAR(400) NULL,
    hours TEXT NOT NULL, lunch VARCHAR(20) NULL, days_off TEXT NULL, holidays_off TINYINT(1) NOT NULL DEFAULT 1, step INT NOT NULL DEFAULT 30, notice_hours INT NOT NULL DEFAULT 2, days_ahead INT NOT NULL DEFAULT 45, capacity INT NOT NULL DEFAULT 1, cancel_hours INT NOT NULL DEFAULT 12, auto_ok TINYINT(1) NOT NULL DEFAULT 0,
    deposit VARCHAR(10) NOT NULL DEFAULT 'off', deposit_value DECIMAL(10,2) NOT NULL DEFAULT 0, bank VARCHAR(500) NULL, asks TEXT NULL, is_on TINYINT(1) NOT NULL DEFAULT 1, is_demo TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME(6) NULL, updated_at DATETIME(6) NULL)$t");
  db()->exec("CREATE TABLE IF NOT EXISTS bk_services (id CHAR(36) PRIMARY KEY, shop_id CHAR(36) NOT NULL, name VARCHAR(120) NOT NULL, about VARCHAR(200) NULL, minutes INT NOT NULL, price DECIMAL(10,2) NULL, price_from TINYINT(1) NOT NULL DEFAULT 0, sort INT NOT NULL DEFAULT 0, is_on TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME(6) NULL, updated_at DATETIME(6) NULL, KEY bk_services_shop (shop_id, sort))$t");
  db()->exec("CREATE TABLE IF NOT EXISTS bk_bookings (id CHAR(36) PRIMARY KEY, shop_id CHAR(36) NOT NULL, code VARCHAR(8) NOT NULL, token CHAR(40) NOT NULL UNIQUE, service_id CHAR(36) NULL, service VARCHAR(120) NOT NULL, minutes INT NOT NULL, price DECIMAL(10,2) NULL, deposit DECIMAL(10,2) NULL, deposit_paid TINYINT(1) NOT NULL DEFAULT 0, name VARCHAR(120) NOT NULL, phone VARCHAR(40) NULL, book_date DATE NOT NULL, start_min INT NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'new', answers TEXT NULL, reminded TINYINT(1) NOT NULL DEFAULT 0, by_owner TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME(6) NULL, updated_at DATETIME(6) NULL, KEY bk_bookings_day (shop_id, book_date, start_min), KEY bk_bookings_phone (shop_id, phone))$t");
}

/** Ready-made setups. [name, services [name, minutes], questions [label, type, must], capacity, notice hours, step] */
function bk_kinds(): array {
  $addr = ['Your address', 'text', 1]; $note = ['Anything we should know?', 'area', 0]; $short = ['In a few words, what is it about? Please leave out private details.', 'area', 0];
  return [
    'transport' => ['Transport and shuttles', [['Airport transfer', 90], ['Trip in town', 60], ['Long distance trip', 240], ['Day hire with driver', 480]], [['Pick up from', 'text', 1], ['Drop off at', 'text', 1], ['How many people?', 'number', 1], ['Flight number (if there is one)', 'text', 0]], 2, 12, 30],
    'lawyer' => ['Lawyer', [['First meeting', 60], ['Follow-up meeting', 30], ['Sign documents', 30], ['Phone or video call', 30]], [['Is this your first time with us?', 'yesno', 1], $short], 1, 24, 30],
    'accountant' => ['Accountant', [['First meeting', 45], ['Tax return help', 60], ['Company and CIPC help', 45], ['Monthly books meeting', 60]], [['Is it for you or for a company?', 'text', 1], $short], 1, 24, 30],
    'barber' => ['Barber', [['Haircut', 30], ['Haircut and beard', 45], ['Beard trim', 20], ['Kids haircut', 30]], [$note], 1, 1, 15],
    'salon' => ['Hair and nails', [['Wash and blow dry', 60], ['Braids', 240], ['Gel nails', 90], ['Relaxer and treatment', 120]], [$note], 2, 3, 30],
    'spa' => ['Spa and massage', [['Back and neck massage', 30], ['Full body massage', 60], ['Facial', 60], ['Couples massage', 90]], [['How many people?', 'number', 1], $note], 2, 4, 30],
    'cleaning' => ['Cleaning', [['Standard clean', 180], ['Deep clean', 300], ['Move in or move out clean', 360], ['Office clean', 180]], [$addr, ['How many rooms?', 'number', 1], $note], 1, 24, 60],
    'repairs' => ['Plumber, electrician and repairs', [['Come and look (quote)', 60], ['Small repair', 120], ['Half day job', 240]], [$addr, ['What must be fixed?', 'area', 1]], 1, 4, 60],
    'carwash' => ['Car wash', [['Wash and go', 30], ['Wash and vacuum', 60], ['Full valet', 180]], [['Which car?', 'text', 1]], 3, 1, 30],
    'photo' => ['Photographer', [['Portrait shoot', 60], ['Family shoot', 90], ['Event, half day', 240], ['Event, full day', 480]], [['Where is it?', 'text', 1], $note], 1, 48, 60],
    'driving' => ['Driving school', [['One lesson', 60], ['Double lesson', 120], ['Car for the test', 120]], [['Pick up from', 'text', 1], ['Which code? (8, 10 or 14)', 'text', 1]], 1, 12, 60],
    'tutor' => ['Tutor', [['One lesson', 60], ['Double lesson', 120], ['Exam help', 90]], [['Which subject and grade?', 'text', 1]], 1, 12, 30],
    'table' => ['Restaurant table', [['Table', 120], ['Birthday or group table', 180]], [['How many people?', 'number', 1], $note], 10, 2, 30],
    'fitness' => ['Personal trainer', [['Training session', 60], ['Pair session', 60], ['First session', 45]], [$note], 1, 6, 30],
    'pets' => ['Pet grooming', [['Bath and brush', 60], ['Full groom', 120], ['Nail trim', 20]], [['Your pet’s name and breed', 'text', 1], $note], 1, 6, 30],
    'other' => ['Something else', [['Appointment', 60]], [$note], 1, 2, 30],
  ];
}

/* ------------------------------------------------------------------ days and times ------------------------------------------------------------------ */
function bk_hm(int $m): string { return sprintf('%02d:%02d', intdiv($m, 60), $m % 60); }
function bk_min($s): ?int { return preg_match('/^([01]\d|2[0-4]):([0-5]\d)$/', (string)$s, $m) && ($v = $m[1] * 60 + $m[2]) <= 1440 ? $v : null; }
function bk_when(string $d, int $m): string { return (new DateTimeImmutable($d))->format('l j F Y') . ' at ' . bk_hm($m); }
function bk_rand($n): string { return 'R' . str_replace('.00', '', number_format((float)$n, 2, '.', ' ')); }
/** South African public holidays, with Easter, and the Monday after one that falls on a Sunday. */
function bk_holidays(int $y): array {
  static $c = []; if (isset($c[$y])) return $c[$y]; $o = []; foreach (SA_HOLIDAYS as $md) { $d = new DateTimeImmutable("$y-$md"); $o[] = $d->format('Y-m-d'); if ($d->format('w') === '0') $o[] = $d->modify('+1 day')->format('Y-m-d'); }
  $a = $y % 19; $b = intdiv($y, 100); $k = $y % 100; $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30; $l = (32 + 2 * ($b % 4) + 2 * intdiv($k, 4) - $h - $k % 4) % 7; $m = intdiv($a + 11 * $h + 22 * $l, 451); $n = $h + $l - 7 * $m + 114;
  $e = new DateTimeImmutable(sprintf('%d-%02d-%02d', $y, intdiv($n, 31), $n % 31 + 1)); $o[] = $e->modify('-2 days')->format('Y-m-d'); $o[] = $e->modify('+1 day')->format('Y-m-d'); return $c[$y] = array_unique($o);
}
/** Every free start time for a visit of $mins minutes: ['2027-01-04' => [480, 510]]. $skip leaves one booking out, so it can be moved. */
function bk_free(array $shop, int $mins, ?string $only = null, ?string $skip = null): array {
  $tz = new DateTimeZone('Africa/Johannesburg'); $now = new DateTimeImmutable('now', $tz); $first = $now->modify('+' . (int)$shop['notice_hours'] . ' hours'); $today = $now->format('Y-m-d'); $last = $now->modify('+' . (int)$shop['days_ahead'] . ' days')->format('Y-m-d');
  $hours = json_decode($shop['hours'], true) ?: []; $off = array_flip(json_decode((string)$shop['days_off'], true) ?: []); $lunch = $shop['lunch'] ? array_map('intval', explode('-', $shop['lunch'])) : null; $cap = max(1, (int)$shop['capacity']); $busy = [];
  foreach (q_all("SELECT id, book_date, start_min, minutes, status FROM bk_bookings WHERE shop_id = ? AND book_date >= ? AND book_date <= ? AND status <> 'cancelled'", [$shop['id'], $only ?? $today, $only ?? $last]) as $r) if ($r['id'] !== $skip) $busy[$r['book_date']][] = [(int)$r['start_min'], (int)$r['start_min'] + (int)$r['minutes'], $r['status'] === 'blocked' ? $cap : 1];
  $o = []; for ($d = new DateTimeImmutable($only ?? $today); ($s = $d->format('Y-m-d')) <= ($only ?? $last); $d = $d->modify('+1 day')) {
    if ($s < $today || $s > $last || isset($off[$s]) || (!empty($shop['holidays_off']) && in_array($s, bk_holidays((int)$d->format('Y')), true)) || !($w = $hours[$d->format('w')] ?? null)) continue;
    for ($t = (int)$w[0]; $t + $mins <= (int)$w[1]; $t += max(5, (int)$shop['step'])) {
      if ("$s " . bk_hm($t) < $first->format('Y-m-d H:i') || ($lunch && $t < $lunch[1] && $t + $mins > $lunch[0])) continue; $hit = array_filter($busy[$s] ?? [], fn($b) => $b[0] < $t + $mins && $b[1] > $t); $ok = true;
      foreach (array_merge([$t], array_column($hit, 0)) as $p) if ($p >= $t && $p < $t + $mins) { $n = 0; foreach ($hit as $b) if ($b[0] <= $p && $b[1] > $p) $n += $b[2]; if ($n >= $cap) { $ok = false; break; } }
      if ($ok) $o[$s][] = $t;
    }
  }
  return $o;
}
/** Holds the shop still while it looks and writes, so two people can never take the same place. */
function bk_locked(string $shopId, callable $fn) { db()->beginTransaction(); try { q('SELECT id FROM bk_shops WHERE id = ? FOR UPDATE', [$shopId]); $r = $fn(); db()->commit(); return $r; } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; } }

/* ------------------------------------------------------------------ what a customer sees and does ------------------------------------------------------------------ */
function bk_shop(string $slug): array { $s = preg_match('/^[a-z0-9-]{2,60}$/', $slug) ? q_one('SELECT * FROM bk_shops WHERE slug = ?', [$slug]) : null; if (!$s) throw new ApiError('This booking page does not exist. Check the link with the business.', 404); return $s; }
function bk_wa(?string $p): string { $n = preg_replace('/\D/', '', (string)$p); if (str_starts_with($n, '00')) $n = substr($n, 2); if (str_starts_with($n, '0')) $n = '27' . substr($n, 1); return $n; }
function bk_phone(array $b, string $k = 'phone'): string { $p = mb_substr(trim((string)($b[$k] ?? '')), 0, 40); $n = strlen(bk_wa($p)); if ($n < 10 || $n > 15) throw new ApiError('Please type a full WhatsApp number, like 076 123 4567.'); return $p; }
function bk_public(array $s): array {
  return ['slug' => $s['slug'], 'name' => $s['name'], 'kind' => bk_kinds()[$s['kind']][0] ?? '', 'colour' => $s['colour'], 'area' => $s['area'], 'about' => $s['about'], 'on' => (bool)$s['is_on'], 'demo' => (bool)$s['is_demo'], 'wa' => bk_wa($s['phone']), 'asks' => json_decode((string)$s['asks'], true) ?: [], 'cancel_hours' => (int)$s['cancel_hours'],
    'deposit' => $s['deposit'] === 'off' ? null : [$s['deposit'], (float)$s['deposit_value']], 'services' => array_map(fn($x) => ['id' => $x['id'], 'name' => $x['name'], 'about' => $x['about'], 'minutes' => (int)$x['minutes'], 'price' => $x['price'] === null ? null : (float)$x['price'], 'from' => (bool)$x['price_from']], q_all('SELECT * FROM bk_services WHERE shop_id = ? AND is_on = 1 ORDER BY sort, name', [$s['id']]))];
}
function bk_answers(array $shop, $in): array {
  $o = []; foreach (json_decode((string)$shop['asks'], true) ?: [] as $i => [$label, $type, $must]) { $v = is_array($in) && is_scalar($in[$i] ?? null) ? mb_substr(trim((string)$in[$i]), 0, $type === 'area' ? 600 : 200) : ''; if ($v === '' && $must) throw new ApiError('Please answer: ' . $label); if ($v !== '' && $type === 'number' && !preg_match('/^\d{1,4}$/', $v)) throw new ApiError('Please type a number for: ' . $label); if ($v !== '') $o[] = [$label, $v]; } return $o;
}
/** The message the customer sends to the business. */
function bk_text(array $b, array $s): string {
  $l = [($s['is_demo'] ? '(Demo) ' : '') . "Hi {$s['name']}, I booked {$b['service']}.", '', 'Name: ' . $b['name'], 'When: ' . bk_when($b['book_date'], (int)$b['start_min'])]; foreach (json_decode((string)$b['answers'], true) ?: [] as [$k, $v]) $l[] = rtrim(preg_replace('/ \(.*\)$/', '', $k), '?.') . ': ' . $v; if ($b['deposit'] > 0) $l[] = 'Deposit: ' . bk_rand($b['deposit']) . ', I will send the proof here.'; $l[] = 'Booking number: ' . $b['code']; return implode("\n", $l);
}
function bk_mine(array $b, array $s): array {
  $start = new DateTimeImmutable($b['book_date'] . ' 00:00', new DateTimeZone('Africa/Johannesburg')); $start = $start->modify('+' . $b['start_min'] . ' minutes'); $live = in_array($b['status'], ['new', 'confirmed'], true);
  return ['token' => $b['token'], 'code' => $b['code'], 'service' => $b['service'], 'service_id' => $b['service_id'], 'minutes' => (int)$b['minutes'], 'price' => $b['price'] === null ? null : (float)$b['price'], 'name' => $b['name'], 'date' => $b['book_date'], 'time' => bk_hm((int)$b['start_min']), 'when' => bk_when($b['book_date'], (int)$b['start_min']), 'status' => $b['status'], 'past' => $start->getTimestamp() < time(),
    'can_change' => $live && $start->getTimestamp() - time() >= (int)$s['cancel_hours'] * 3600, 'deposit' => $b['deposit'] === null ? null : (float)$b['deposit'], 'deposit_paid' => (bool)$b['deposit_paid'], 'bank' => $b['deposit'] > 0 && $live && !$b['deposit_paid'] ? $s['bank'] : null, 'wa_text' => bk_text($b, $s), 'shop' => bk_public($s)];
}
function bk_by_token(string $t): array { $b = preg_match('/^[a-f0-9]{40}$/', $t) ? q_one("SELECT * FROM bk_bookings WHERE token = ? AND status <> 'blocked'", [$t]) : null; if (!$b) throw new ApiError('I cannot find this booking. Check the link.', 404); return [$b, q_one('SELECT * FROM bk_shops WHERE id = ?', [$b['shop_id']])]; }
function bk_insert(array $s, array $sv, string $d, int $t, array $more): array {
  $code = ''; for ($i = 0; $i < 5; $i++) $code .= '23456789ABCDEFGHJKMNPQRSTUVWXYZ'[random_int(0, 30)]; $price = $sv['price'] ?? null; $dep = $s['deposit'] === 'fixed' ? (float)$s['deposit_value'] : ($s['deposit'] === 'percent' && $price !== null ? round((float)$price * (float)$s['deposit_value'] / 100, 2) : 0);
  $r = row_insert('bk_bookings', $more + ['shop_id' => $s['id'], 'code' => $code, 'token' => rand_hex(20), 'service_id' => $sv['id'] ?? null, 'service' => $sv['name'], 'minutes' => (int)$sv['minutes'], 'price' => $price, 'deposit' => $dep > 0 ? $dep : null, 'book_date' => $d, 'start_min' => $t]); return q_one('SELECT * FROM bk_bookings WHERE id = ?', [$r['id']]);
}
function bk_date($v): string { $d = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$v); if (!$d || $d->format('Y-m-d') !== $v) throw new ApiError('Please pick a day.'); return $v; }
function bk_make(array $b): array {
  if (trim((string)($b['website'] ?? '')) !== '') throw new ApiError('Please try again.');   // a hidden box that only robots fill in
  if (rate_limited(visitor_key('bk'), 10, 3600)) throw new ApiError('That is a lot of bookings. Please WhatsApp the business instead.', 429);
  $s = bk_shop((string)($b['shop'] ?? '')); if (!$s['is_on']) throw new ApiError('This page is not taking bookings right now. Please WhatsApp the business.'); $sv = q_one('SELECT * FROM bk_services WHERE id = ? AND shop_id = ? AND is_on = 1', [(string)($b['service'] ?? ''), $s['id']]); if (!$sv) throw new ApiError('Please choose what you want to book.');
  $name = mb_substr(trim((string)($b['name'] ?? '')), 0, 120); if (mb_strlen($name) < 2) throw new ApiError('Please type your name.'); $phone = bk_phone($b); $d = bk_date($b['date'] ?? ''); $t = bk_min($b['time'] ?? ''); if ($t === null) throw new ApiError('Please pick a time.'); $a = bk_answers($s, $b['answers'] ?? []);
  $r = bk_locked($s['id'], function () use ($s, $sv, $name, $phone, $d, $t, $a) {
    if (!in_array($t, bk_free($s, (int)$sv['minutes'], $d)[$d] ?? [], true)) throw new ApiError('Someone just took that time. Please pick another one.', 409);
    if ((int)q_val("SELECT COUNT(*) FROM bk_bookings WHERE shop_id = ? AND phone = ? AND status IN ('new','confirmed') AND book_date >= ?", [$s['id'], bk_wa($phone), sa_today()]) >= 5) throw new ApiError('This number already has 5 bookings here. Please WhatsApp the business.');
    return bk_insert($s, $sv, $d, $t, ['name' => $name, 'phone' => bk_wa($phone), 'answers' => json_encode($a, JSON_UNESCAPED_UNICODE), 'status' => $s['auto_ok'] ? 'confirmed' : 'new']); });
  bk_tell($s, $r, 'New booking'); return bk_mine($r, $s);
}
function bk_change(array $b, string $do): array {
  if (rate_limited(visitor_key('bkc'), 30, 3600)) throw new ApiError('Please wait a bit, then try again.', 429); [$r, $s] = bk_by_token((string)($b['token'] ?? '')); if ($do === 'mine') return bk_mine($r, $s);
  if (!bk_mine($r, $s)['can_change']) throw new ApiError('It is too late to change this here. Please WhatsApp ' . $s['name'] . '.');
  if ($do === 'cancel') { q("UPDATE bk_bookings SET status = 'cancelled', updated_at = ? WHERE id = ?", [now_db(), $r['id']]); $r['status'] = 'cancelled'; bk_tell($s, $r, 'Booking cancelled'); return bk_mine($r, $s); }
  $d = bk_date($b['date'] ?? ''); $t = bk_min($b['time'] ?? ''); if (!$s['is_on']) throw new ApiError('This page is not taking bookings right now.');
  bk_locked($s['id'], function () use ($s, $r, $d, $t) { if ($t === null || !in_array($t, bk_free($s, (int)$r['minutes'], $d, $r['id'])[$d] ?? [], true)) throw new ApiError('Someone just took that time. Please pick another one.', 409); q('UPDATE bk_bookings SET book_date = ?, start_min = ?, status = ?, reminded = 0, updated_at = ? WHERE id = ?', [$d, $t, $s['auto_ok'] ? 'confirmed' : 'new', now_db(), $r['id']]); });
  $r = q_one('SELECT * FROM bk_bookings WHERE id = ?', [$r['id']]); bk_tell($s, $r, 'Booking moved'); return bk_mine($r, $s);
}
function bk_tell(array $s, array $b, string $what): void {
  if ($s['is_demo'] || !$s['email']) return; $rows = [['What', $b['service']], ['When', bk_when($b['book_date'], (int)$b['start_min'])], ['Name', $b['name']], ['WhatsApp', '+' . $b['phone']]]; foreach (json_decode((string)$b['answers'], true) ?: [] as $a) $rows[] = $a; $rows[] = ['Booking number', $b['code']];
  $html = '<div style="font:16px/1.6 Arial,sans-serif;color:#0C1224"><h2 style="font-size:21px">' . h($what) . '</h2><table cellpadding="0" cellspacing="0">' . implode('', array_map(fn($r) => '<tr><td style="padding:5px 18px 5px 0;color:#55607a;vertical-align:top">' . h($r[0]) . '</td><td style="padding:5px 0"><b>' . nl2br(h($r[1])) . '</b></td></tr>', $rows)) . '</table><p><a href="' . h(bk_owner_link($s)) . '" style="display:inline-block;padding:12px 20px;border-radius:10px;background:' . h($s['colour']) . ';color:#fff;text-decoration:none">Open my bookings</a></p><p style="font-size:13px;color:#55607a">This link opens your bookings without a password. Please do not forward this email.</p></div>';
  after_reply(function () use ($s, $what, $b, $html) { try { require_once APP_DIR . '/lib/mailer.php'; send_mail($s['email'], "$what: {$b['name']}, " . bk_when($b['book_date'], (int)$b['start_min']), $html, ['kind' => 'shop-booking', 'ref_id' => $b['id']]); } catch (Throwable $e) { log_error($e); } });
}
function bk_owner_link(array $s): string { return rtrim((string)cfg('site_url'), '/') . '/my-bookings#k=' . $s['token']; }
function bk_ics(string $token): void {
  [$b, $s] = bk_by_token($token); $z = fn($m) => (new DateTimeImmutable($b['book_date'] . ' 00:00', new DateTimeZone('Africa/Johannesburg')))->modify("+$m minutes")->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z'); $x = fn($t) => str_replace(["\\", "\r", "\n", ',', ';'], ['\\\\', '', '\\n', '\\,', '\\;'], (string)$t);
  header('Content-Type: text/calendar; charset=utf-8'); header('Content-Disposition: inline; filename="booking.ics"'); header('Cache-Control: no-store'); echo implode("\r\n", ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//LC Digital Solution//Bookings//EN', 'METHOD:PUBLISH', 'BEGIN:VEVENT', "UID:{$b['id']}@lcdigitalsolution.co.za", 'DTSTAMP:' . gmdate('Ymd\THis\Z'), 'DTSTART:' . $z((int)$b['start_min']), 'DTEND:' . $z($b['start_min'] + $b['minutes']), 'SUMMARY:' . $x("{$b['service']}, {$s['name']}"), 'LOCATION:' . $x($s['area']), 'DESCRIPTION:' . $x('Booking number ' . $b['code']), 'BEGIN:VALARM', 'TRIGGER:-PT2H', 'ACTION:DISPLAY', 'DESCRIPTION:' . $x($b['service']), 'END:VALARM', 'END:VEVENT', 'END:VCALENDAR', '']);
}

/* ------------------------------------------------------------------ the business's own page ------------------------------------------------------------------ */
function bk_owner(array $b): array { $k = (string)($b['key'] ?? ''); $s = preg_match('/^[a-f0-9]{40}$/', $k) ? q_one('SELECT * FROM bk_shops WHERE token = ?', [$k]) : null; if (!$s) { if (rate_limited(visitor_key('bk-key'), 20, 3600)) throw new ApiError('Too many tries. Please wait an hour.', 429); throw new ApiError('This link does not work any more. Ask L.C Digital Solution for your new link.', 403); } return $s; }
function bk_owner_page(array $s): array {
  $s = q_one('SELECT * FROM bk_shops WHERE id = ?', [$s['id']]); $from = (new DateTimeImmutable(sa_today()))->modify('-31 days')->format('Y-m-d');
  return ['today' => sa_today(), 'link' => rtrim((string)cfg('site_url'), '/') . '/book/' . $s['slug'], 'colours' => BK_COLOURS, 'shop' => ['kind_name' => bk_kinds()[$s['kind']][0] ?? '', 'hours' => json_decode($s['hours'], true), 'days_off' => json_decode((string)$s['days_off'], true) ?: [], 'asks' => json_decode((string)$s['asks'], true) ?: [], 'lunch' => $s['lunch'] ? array_map('intval', explode('-', $s['lunch'])) : null] + array_intersect_key($s, array_flip(['name', 'slug', 'phone', 'email', 'colour', 'area', 'about', 'holidays_off', 'step', 'notice_hours', 'days_ahead', 'capacity', 'cancel_hours', 'auto_ok', 'deposit', 'deposit_value', 'bank', 'is_on', 'is_demo'])),
    'services' => q_all('SELECT id, name, about, minutes, price, price_from, is_on FROM bk_services WHERE shop_id = ? ORDER BY sort, name', [$s['id']]),
    'bookings' => array_map(fn($r) => ['answers' => json_decode((string)$r['answers'], true) ?: [], 'time' => bk_hm((int)$r['start_min']), 'end' => bk_hm(min(1440, $r['start_min'] + $r['minutes'])), 'when' => bk_when($r['book_date'], (int)$r['start_min']), 'manage' => rtrim((string)cfg('site_url'), '/') . '/book/' . $s['slug'] . '#c=' . $r['token']] + array_diff_key($r, ['shop_id' => 1, 'token' => 1]), q_all('SELECT * FROM bk_bookings WHERE shop_id = ? AND book_date >= ? ORDER BY book_date, start_min LIMIT 1500', [$s['id'], $from]))];
}
function bk_owner_set(array $b): array {
  $s = bk_owner($b); $id = $s['id']; $do = (string)($b['do'] ?? ''); $int = fn($k, $lo, $hi) => max($lo, min($hi, (int)($b[$k] ?? $lo))); $say = null; $opt = fn($k, $n) => ($v = mb_substr(trim((string)($b[$k] ?? '')), 0, $n)) === '' ? null : $v;
  $one = function () use ($b, $id) { $r = q_one('SELECT * FROM bk_bookings WHERE id = ? AND shop_id = ?', [(string)($b['id'] ?? ''), $id]); if (!$r) throw new ApiError('That booking is not there any more.', 404); return $r; };
  switch ($do) {
    case 'status': $r = $one(); $to = (string)($b['to'] ?? ''); if (!in_array($to, BK_STATUS, true) || $to === 'blocked') throw new ApiError('Choose what happened.');
      if ($r['status'] === 'blocked') { q('DELETE FROM bk_bookings WHERE id = ?', [$r['id']]); $say = 'That time is open again.'; break; }
      bk_locked($id, function () use ($s, $r, $to) { if ($r['status'] === 'cancelled' && $to !== 'cancelled' && $r['book_date'] >= sa_today()) { $n = array_filter(q_all("SELECT start_min, minutes FROM bk_bookings WHERE shop_id = ? AND book_date = ? AND id <> ? AND status <> 'cancelled'", [$s['id'], $r['book_date'], $r['id']]), fn($x) => $x['start_min'] < $r['start_min'] + $r['minutes'] && $x['start_min'] + $x['minutes'] > $r['start_min']); if (count($n) >= max(1, (int)$s['capacity'])) throw new ApiError('Someone else has that time now.'); } q('UPDATE bk_bookings SET status = ?, updated_at = ? WHERE id = ?', [$to, now_db(), $r['id']]); });
      $say = ['new' => 'Waiting again.', 'confirmed' => 'Confirmed.', 'cancelled' => 'Cancelled. That time is open again.', 'done' => 'Done.', 'missed' => 'Marked as did not come.'][$to]; break;
    case 'paid': $r = $one(); q('UPDATE bk_bookings SET deposit_paid = 1 - deposit_paid, updated_at = ? WHERE id = ?', [now_db(), $r['id']]); $say = $r['deposit_paid'] ? 'Deposit not received.' : 'Deposit received.'; break;
    case 'reminded': $r = $one(); q('UPDATE bk_bookings SET reminded = 1 WHERE id = ?', [$r['id']]); break;
    case 'add': $d = bk_date($b['date'] ?? ''); $t = bk_min($b['time'] ?? ''); if ($t === null || $t >= 1440) throw new ApiError('Please type a time.'); if ($d < sa_today()) throw new ApiError('That day is over.');
      $block = !empty($b['block']); if ($block) { $e = bk_min($b['until'] ?? ''); if ($e === null || $e <= $t) throw new ApiError('The end must be after the start.'); $sv = ['name' => $opt('name', 120) ?? 'Not available', 'minutes' => $e - $t]; $more = ['name' => 'Not available', 'status' => 'blocked', 'by_owner' => true]; }
      else { $sv = q_one('SELECT * FROM bk_services WHERE id = ? AND shop_id = ?', [(string)($b['service'] ?? ''), $id]); if (!$sv) throw new ApiError('Choose what they want.'); $more = ['name' => need($b, 'name', 2, 120), 'phone' => trim((string)($b['phone'] ?? '')) === '' ? null : bk_wa(bk_phone($b)), 'status' => 'confirmed', 'by_owner' => true, 'answers' => json_encode(($n = $opt('note', 600)) ? [['Note', $n]] : [], JSON_UNESCAPED_UNICODE)]; }
      bk_locked($id, function () use ($s, $sv, $d, $t, $more, $block, $b) { $busy = array_filter(q_all("SELECT start_min, minutes FROM bk_bookings WHERE shop_id = ? AND book_date = ? AND status <> 'cancelled'", [$s['id'], $d]), fn($x) => $x['start_min'] < $t + $sv['minutes'] && $x['start_min'] + $x['minutes'] > $t); if ($busy && ($block || count($busy) >= max(1, (int)$s['capacity'])) && empty($b['sure'])) throw new ApiError('You already have a booking at that time.', 409); bk_insert($s, $sv, $d, $t, $more); }); $say = $block ? 'That time is closed.' : 'Booked.'; break;
    case 'details': q('UPDATE bk_shops SET name = ?, phone = ?, email = ?, area = ?, about = ?, colour = ?, updated_at = ? WHERE id = ?', [need($b, 'name', 2, 120), bk_phone($b), ($m = $opt('email', 255)) && !filter_var($m, FILTER_VALIDATE_EMAIL) ? throw new ApiError('Check the email address.') : $m, $opt('area', 200), $opt('about', 400), in_array($b['colour'] ?? '', BK_COLOURS, true) ? $b['colour'] : $s['colour'], now_db(), $id]); $say = 'Saved.'; break;
    case 'hours': $h = []; for ($i = 0; $i < 7; $i++) { $x = $b['hours'][$i] ?? null; if (!is_array($x)) continue; $f = bk_min($x[0] ?? ''); $e = bk_min($x[1] ?? ''); if ($f === null || $e === null || $e <= $f) throw new ApiError('On each open day, the closing time must be after the opening time.'); $h[$i] = [$f, $e]; } if (!$h) throw new ApiError('Open at least one day.');
      $l = null; if (!empty($b['lunch'])) { $f = bk_min($b['lunch'][0] ?? ''); $e = bk_min($b['lunch'][1] ?? ''); if ($f === null || $e === null || $e <= $f) throw new ApiError('Check the lunch times.'); $l = "$f-$e"; } $off = array_values(array_unique(array_filter(array_map('strval', array_slice((array)($b['days_off'] ?? []), 0, 200)), fn($d) => preg_match('/^20\d\d-\d\d-\d\d$/', $d) && $d >= sa_today()))); sort($off);
      q('UPDATE bk_shops SET hours = ?, lunch = ?, days_off = ?, holidays_off = ?, step = ?, notice_hours = ?, days_ahead = ?, capacity = ?, cancel_hours = ?, auto_ok = ?, updated_at = ? WHERE id = ?', [json_encode($h, JSON_FORCE_OBJECT), $l, json_encode($off), !empty($b['holidays_off']) ? 1 : 0, $int('step', 10, 240), $int('notice_hours', 0, 336), $int('days_ahead', 1, 180), $int('capacity', 1, 50), $int('cancel_hours', 0, 336), !empty($b['auto_ok']) ? 1 : 0, now_db(), $id]); $say = 'Saved.'; break;
    case 'service': $name = need($b, 'name', 2, 120); $mins = (int)($b['minutes'] ?? 0); if ($mins < 5 || $mins > 1440) throw new ApiError('How long does it take? Choose between 5 minutes and 24 hours.'); $pr = trim(str_replace([' ', 'R', ','], ['', '', '.'], (string)($b['price'] ?? ''))); if ($pr !== '' && (!is_numeric($pr) || $pr < 0 || $pr > 999999)) throw new ApiError('Check the price.');
      $v = ['name' => $name, 'about' => $opt('about', 200), 'minutes' => $mins, 'price' => $pr === '' ? null : round((float)$pr, 2), 'price_from' => !empty($b['price_from']), 'is_on' => !array_key_exists('is_on', $b) || !empty($b['is_on'])]; $sid = (string)($b['id'] ?? '');
      if ($sid !== '') { if (!q_val('SELECT 1 FROM bk_services WHERE id = ? AND shop_id = ?', [$sid, $id])) throw new ApiError('That one is not there any more.', 404); row_update('bk_services', $v, ['id' => $sid]); } else { if ((int)q_val('SELECT COUNT(*) FROM bk_services WHERE shop_id = ?', [$id]) >= 40) throw new ApiError('40 is the most.'); row_insert('bk_services', $v + ['shop_id' => $id, 'sort' => 1 + (int)q_val('SELECT MAX(sort) FROM bk_services WHERE shop_id = ?', [$id])]); } $say = 'Saved.'; break;
    case 'service-delete': q('DELETE FROM bk_services WHERE id = ? AND shop_id = ?', [(string)($b['id'] ?? ''), $id]); $say = 'Removed. Bookings already made stay.'; break;
    case 'asks': $a = []; foreach (array_slice((array)($b['asks'] ?? []), 0, 8) as $x) { $l = is_array($x) ? mb_substr(trim((string)($x[0] ?? '')), 0, 160) : ''; if ($l !== '') $a[] = [$l, in_array($x[1] ?? '', ['text', 'area', 'number', 'yesno'], true) ? $x[1] : 'text', !empty($x[2]) ? 1 : 0]; } q('UPDATE bk_shops SET asks = ?, updated_at = ? WHERE id = ?', [json_encode($a, JSON_UNESCAPED_UNICODE), now_db(), $id]); $say = 'Saved.'; break;
    case 'deposit': $k = in_array($b['deposit'] ?? '', ['off', 'fixed', 'percent'], true) ? $b['deposit'] : 'off'; $v = round((float)str_replace([' ', 'R', '%', ','], ['', '', '', '.'], (string)($b['value'] ?? 0)), 2); $bank = $opt('bank', 500); if ($k !== 'off' && ($v <= 0 || ($k === 'percent' && $v > 100) || $v > 999999)) throw new ApiError('Type how much the deposit is.'); if ($k !== 'off' && !$bank) throw new ApiError('Type your bank details, so people know where to pay.'); q('UPDATE bk_shops SET deposit = ?, deposit_value = ?, bank = ?, updated_at = ? WHERE id = ?', [$k, $k === 'off' ? 0 : $v, $bank, now_db(), $id]); $say = 'Saved.'; break;
    case 'open': q('UPDATE bk_shops SET is_on = ?, updated_at = ? WHERE id = ?', [!empty($b['on']) ? 1 : 0, now_db(), $id]); $say = !empty($b['on']) ? 'Your page takes bookings again.' : 'Your page is closed. Nobody can book until you open it.'; break;
    default: throw new ApiError('Unknown action.', 404);
  }
  return bk_owner_page($s) + ['say' => $say];
}

/* ------------------------------------------------------------------ Lazarus's dashboard ------------------------------------------------------------------ */
function bk_new_shop(array $v): array {
  $k = bk_kinds(); $kind = isset($k[$v['kind'] ?? '']) ? $v['kind'] : 'other'; $p = $k[$kind]; $base = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', str_replace(["'", '’', '&'], ['', '', ' and '], $v['name'])) ?: 'shop')), '-'); $base = substr(strlen($base) < 2 ? 'shop' : $base, 0, 50); $slug = $base; for ($i = 2; q_val('SELECT 1 FROM bk_shops WHERE slug = ?', [$slug]); $i++) $slug = "$base-$i";
  $days = ['transport' => [300, 1320, 7], 'table' => [660, 1320, 7], 'spa' => [540, 1080, 7], 'lawyer' => [480, 1020, 5], 'accountant' => [480, 1020, 5]][$kind] ?? [480, 1020, 6]; $h = []; for ($i = 0; $i < 7; $i++) if (($i > 0 && $i < 6) || ($i === 6 && $days[2] > 5) || $days[2] === 7) $h[$i] = $i === 6 && $days[2] === 6 ? [480, 840] : [$days[0], $days[1]];
  $s = row_insert('bk_shops', ['slug' => $slug, 'token' => rand_hex(20), 'name' => $v['name'], 'kind' => $kind, 'phone' => $v['phone'], 'email' => $v['email'] ?? null, 'colour' => $v['colour'] ?? BK_COLOURS[0], 'area' => $v['area'] ?? null, 'about' => $v['about'] ?? null, 'hours' => json_encode($h, JSON_FORCE_OBJECT), 'days_off' => '[]', 'asks' => json_encode($p[2], JSON_UNESCAPED_UNICODE), 'capacity' => $p[3], 'notice_hours' => $p[4], 'step' => $p[5], 'holidays_off' => $days[2] < 7, 'is_demo' => !empty($v['demo']), 'auto_ok' => !empty($v['demo'])]);
  foreach ($p[1] as $i => [$n, $m]) row_insert('bk_services', ['shop_id' => $s['id'], 'name' => $n, 'minutes' => $m, 'sort' => $i, 'price' => $v['prices'][$i] ?? null]); return $s;
}
function bk_demos(): void {
  if (q_val('SELECT 1 FROM bk_shops WHERE is_demo = 1 LIMIT 1')) return; $wa = '076 095 0954';
  foreach ([['Example Shuttles', 'transport', 0, 'Airport and long distance trips', [650, 180, 1900, 2400]], ['Example Attorneys', 'lawyer', 6, 'Book a meeting with an attorney', []], ['Example Barber', 'barber', 2, 'Walk out looking sharp', [120, 170, 60, 90]], ['Example Cleaning', 'cleaning', 1, 'Homes and offices, cleaned properly', [450, 950, 1300, 600]], ['Example Day Spa', 'spa', 3, 'An hour just for you', [350, 600, 480, 1100]]] as [$n, $k, $c, $a, $p]) bk_new_shop(['name' => $n, 'kind' => $k, 'phone' => $wa, 'colour' => BK_COLOURS[$c], 'about' => $a, 'area' => 'This is an example, not a real business', 'prices' => $p, 'demo' => true]);
}
function bk_admin(): array {
  $m = substr(sa_today(), 0, 7) . '-01'; $site = rtrim((string)cfg('site_url'), '/');
  return ['kinds' => array_map(fn($k) => $k[0], bk_kinds()), 'colours' => BK_COLOURS, 'shops' => array_map(fn($s) => ['id' => $s['id'], 'name' => $s['name'], 'kind' => bk_kinds()[$s['kind']][0] ?? '', 'phone' => $s['phone'], 'on' => (bool)$s['is_on'], 'demo' => (bool)$s['is_demo'], 'month' => (int)$s['month'], 'coming' => (int)$s['coming'], 'link' => "$site/book/{$s['slug']}", 'owner' => bk_owner_link($s)],
    q_all("SELECT s.*, (SELECT COUNT(*) FROM bk_bookings b WHERE b.shop_id = s.id AND b.status NOT IN ('blocked','cancelled') AND b.created_at >= ?) month, (SELECT COUNT(*) FROM bk_bookings b WHERE b.shop_id = s.id AND b.status IN ('new','confirmed') AND b.book_date >= ?) coming FROM bk_shops s ORDER BY s.is_demo, s.created_at DESC", [$m, sa_today()]))];
}
function bk_admin_set(array $b): array {
  $say = null; $id = (string)($b['id'] ?? ''); $s = $id !== '' ? q_one('SELECT * FROM bk_shops WHERE id = ?', [$id]) : null; if ($id !== '' && !$s) throw new ApiError('That page is not there any more.', 404);
  switch ((string)($b['do'] ?? '')) {
    case 'new': $m = trim((string)($b['email'] ?? '')); if ($m !== '' && !filter_var($m, FILTER_VALIDATE_EMAIL)) throw new ApiError('Check the email address.'); $n = bk_new_shop(['name' => need($b, 'name', 2, 120), 'kind' => (string)($b['kind'] ?? ''), 'phone' => bk_phone($b), 'email' => $m ?: null, 'colour' => in_array($b['colour'] ?? '', BK_COLOURS, true) ? $b['colour'] : BK_COLOURS[0], 'area' => mb_substr(trim((string)($b['area'] ?? '')), 0, 200) ?: null]); $say = 'The booking page is ready.'; return bk_admin() + ['say' => $say, 'made' => $n['id']];
    case 'on': if ($s) q('UPDATE bk_shops SET is_on = 1 - is_on, updated_at = ? WHERE id = ?', [now_db(), $id]); $say = $s['is_on'] ? 'Switched off. Nobody can book there now.' : 'Switched on.'; break;
    case 'rekey': if ($s) q('UPDATE bk_shops SET token = ?, updated_at = ? WHERE id = ?', [rand_hex(20), now_db(), $id]); $say = 'New private link made. The old one stopped working.'; break;
    case 'delete': if ($s) foreach (['bk_bookings' => 'shop_id', 'bk_services' => 'shop_id', 'bk_shops' => 'id'] as $t => $c) q("DELETE FROM $t WHERE $c = ?", [$id]); $say = 'Deleted.'; break;
    default: throw new ApiError('Unknown action.', 404);
  }
  return bk_admin() + ['say' => $say];
}
/** Every morning: each business gets its day by email, examples are cleaned, and bookings older than a year are deleted. */
function bk_daily(): string {
  q('DELETE b FROM bk_bookings b JOIN bk_shops s ON s.id = b.shop_id WHERE s.is_demo = 1 AND b.created_at < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]); q('DELETE FROM bk_bookings WHERE book_date < ?', [(new DateTimeImmutable(sa_today()))->modify('-1 year')->format('Y-m-d')]); $n = 0; require_once __DIR__ . '/mailer.php';
  foreach (q_all("SELECT * FROM bk_shops WHERE is_demo = 0 AND is_on = 1 AND email IS NOT NULL") as $s) { $l = q_all("SELECT * FROM bk_bookings WHERE shop_id = ? AND book_date = ? AND status IN ('new','confirmed') ORDER BY start_min", [$s['id'], sa_today()]); if (!$l) continue;
    $html = '<div style="font:16px/1.6 Arial,sans-serif;color:#0C1224"><h2 style="font-size:21px">Your bookings today</h2>' . implode('', array_map(fn($b) => '<p style="margin:0 0 12px"><b>' . bk_hm((int)$b['start_min']) . '</b> ' . h($b['name']) . ', ' . h($b['service']) . ($b['status'] === 'new' ? ' (not confirmed yet)' : '') . '</p>', $l)) . '<p><a href="' . h(bk_owner_link($s)) . '" style="display:inline-block;padding:12px 20px;border-radius:10px;background:' . h($s['colour']) . ';color:#fff;text-decoration:none">Open my bookings</a></p></div>'; $r = send_mail($s['email'], 'Your bookings today: ' . count($l), $html, ['kind' => 'shop-day']); if ($r['sent']) $n++; }
  return "$n businesses emailed";
}
