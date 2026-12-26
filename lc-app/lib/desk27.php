<?php
// Dashboard helpers: today list, money summary, AI writer, morning email.
declare(strict_types=1);
require_once APP_DIR . '/lib/site27.php';

function today_list(): array {
  $t = sa_today(); $soon = (new DateTimeImmutable($t))->modify('+30 days')->format('Y-m-d'); $o = [];
  foreach (q_all("SELECT id, name, phone, call_date, call_time FROM bookings WHERE status = 'booked' AND call_date <= ? ORDER BY call_date, call_time", [$t]) as $r) $o[] = ['kind' => 'bookings', 'id' => $r['id'], 'title' => 'Call ' . $r['name'], 'info' => $r['phone'] . ' at ' . $r['call_time'], 'due' => $r['call_date'], 'phone' => $r['phone']];
  foreach (q_all("SELECT id, name, phone, interest, follow_up FROM leads WHERE stage NOT IN ('won','lost') AND follow_up <= ? AND id NOT IN (SELECT lead_id FROM replies WHERE done = 0 AND remind_on IS NOT NULL AND lead_id IS NOT NULL) ORDER BY follow_up", [$t]) as $r) $o[] = ['kind' => 'leads', 'id' => $r['id'], 'title' => 'Follow up with ' . $r['name'], 'info' => (string)$r['interest'], 'due' => $r['follow_up'], 'phone' => $r['phone']];
  require_once __DIR__ . '/replies27.php';
  foreach (promises_due() as $r) $o[] = ['kind' => 'promises', 'id' => $r['id'], 'title' => 'Go after ' . $r['name'], 'info' => $r['promise'] !== null ? 'They said: ' . $r['promise'] : 'They said they would come back to you', 'due' => $r['remind_on'], 'phone' => $r['phone']];
  require_once __DIR__ . '/books28.php'; if (q_val('SELECT 1 FROM bank_tx LIMIT 1')) foreach (sars_dates($t) as $d) if ($d['date'] <= (new DateTimeImmutable($t))->modify('+14 days')->format('Y-m-d')) $o[] = ['kind' => 'books', 'id' => 'sars', 'title' => 'SARS: ' . $d['what'], 'info' => 'Ask your tax practitioner if this one is for you. The tax folder is on the Accountant page.', 'due' => $d['date']];
  $n = (int)q_val("SELECT COUNT(*) FROM bank_tx WHERE status = 'ask'"); if ($n) $o[] = ['kind' => 'books', 'id' => 'books', 'title' => $n === 1 ? '1 bank payment to sort' : "$n bank payments to sort", 'info' => 'Tell your accountant what it was for', 'due' => $t];
  foreach (q_all('SELECT id, title, notes, due_date FROM reminders WHERE done = 0 AND due_date <= ? ORDER BY due_date', [$t]) as $r) $o[] = ['kind' => 'reminders', 'id' => $r['id'], 'title' => $r['title'], 'info' => (string)$r['notes'], 'due' => $r['due_date']];
  foreach (q_all('SELECT id, domain, renews_on, price FROM domain_renewals WHERE renews_on <= ? ORDER BY renews_on', [$soon]) as $r) $o[] = ['kind' => 'domains', 'id' => $r['id'], 'title' => $r['domain'] . ($r['renews_on'] < $t ? ' was due for renewal' : ' renews soon'), 'info' => $r['price'] !== null ? 'R' . number_format((float)$r['price'], 2, '.', ' ') : '', 'due' => $r['renews_on']];
  foreach (q_all('SELECT m.client_id id, c.name, COUNT(*) n, MAX(m.created_at) d FROM portal_messages m JOIN clients c ON c.id = m.client_id WHERE m.from_client = 1 AND m.is_read = 0 GROUP BY m.client_id, c.name') as $r) $o[] = ['kind' => 'projects', 'id' => $r['id'], 'title' => $r['name'] . ' sent you ' . $r['n'] . ($r['n'] > 1 ? ' messages' : ' message'), 'info' => 'Client area', 'due' => substr($r['d'], 0, 10)];
  return $o;
}
function money_summary(): array {
  $m = substr(sa_today(), 0, 7); $out = [];
  for ($i = 5; $i >= 0; $i--) {
    $k = (new DateTimeImmutable("$m-01"))->modify("-$i months")->format('Y-m');
    $in = (float)q_val("SELECT COALESCE(SUM(amount),0) FROM payments WHERE is_test = 0 AND DATE_FORMAT(DATE_ADD(paid_at, INTERVAL 2 HOUR), '%Y-%m') = ?", [$k]);
    $ex = (float)q_val("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE DATE_FORMAT(spent_on, '%Y-%m') = ?", [$k]);
    $out[] = ['month' => $k, 'in' => $in, 'out' => $ex, 'profit' => round($in - $ex, 2)];
  }
  return $out;
}
function morning_email(): string {
  $l = today_list(); if (!$l) return 'nothing due';
  $last = array_filter($l, fn($x) => $x['kind'] !== 'domains' || in_array((int)((strtotime($x['due']) - strtotime(sa_today())) / 86400), [30, 14, 7, 3, 1, 0], true) || $x['due'] < sa_today());
  if (!$last) return 'nothing due';
  alert_me('Your day: ' . count($last) . (count($last) === 1 ? ' thing' : ' things') . ' to do', array_map(fn($x) => $x['title'] . ($x['info'] !== '' ? "\n" . $x['info'] : '') . ($x['kind'] === 'domains' ? "\nDate: " . $x['due'] : ''), array_values($last)));
  return count($last) . ' sent';
}

function ai_write(array $b): array {
  if (rate_limited('ai-write', 60, 86400)) throw new ApiError('60 drafts a day is the limit.', 429);
  $ask = mb_substr(trim((string)($b['ask'] ?? '')), 0, 6000); if ($ask === '') throw new ApiError('Tell Claude what you need first.');
  $s = settings(); $us = ($s['company_name'] ?? '') ?: 'LC Global Holdings (Pty) Ltd';
  $base = "You write for Lazarus Chitsuro, owner of L.C Digital Solution WebCraft Studios (legal name: $us), a digital agency in Pretoria, South Africa. Use simple, warm, professional South African English. Plain text only: no markdown, no asterisks, no emojis. Return only the finished text, with no introduction or comments. Never invent facts, prices or dates; put [square brackets] where he must fill something in. Today is " . sa_today() . '.';
  $kinds = [
    'contract' => " Write a complete, fair service contract under South African law, ready to be saved as a template. Number the clauses and give each a short heading. Use these placeholders exactly where they belong: {{client_name}}, {{service_description}}, {{total_amount}}, {{deposit_amount}}, {{deposit_percent}} (write R before the two amounts). Cover: parties, the work, what is not included, price and payment, changes, the client's duties, who owns the work, confidentiality and POPIA, ending the agreement, disputes, and South African law. Do not add signature lines, because the website adds them.",
    'email' => ' Write an email. Put the subject on the first line as "Subject: ..." and then a blank line and the message. End without a signature, because one is added.',
    'whatsapp' => ' Write a short WhatsApp message of at most 80 words.',
    'ad' => ' Write an advert for the website pop-up. Exactly three lines: a title of at most 40 characters, one sentence of at most 110 characters, and a button text of at most 20 characters.',
    'quote' => ' Write a clear quote for a client: what is included, the price, how long it takes, how to pay, and the next step.',
    'other' => '',
  ];
  $k = isset($kinds[$b['kind'] ?? '']) ? $b['kind'] : 'other'; $m = [['role' => 'user', 'content' => $ask]];
  if (!empty($b['draft']) && !empty($b['change'])) $m = [['role' => 'user', 'content' => $ask], ['role' => 'assistant', 'content' => mb_substr((string)$b['draft'], 0, 30000)], ['role' => 'user', 'content' => 'Change it like this and return the whole text again: ' . mb_substr((string)$b['change'], 0, 2000)]];
  @set_time_limit(150);
  return ['text' => claude($base . $kinds[$k], $m, ['model' => cfg('claude_write_model', 'claude-sonnet-5-6'), 'max' => 9000, 'effort' => 'low', 'timeout' => 120])];
}
