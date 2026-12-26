<?php
// Catches every reply to your emails: puts the person on the leads board, tells your phone,
// and keeps a list of people who said they would come back to you.
declare(strict_types=1);
require_once __DIR__ . '/inbox.php';
require_once __DIR__ . '/site27.php';
require_once __DIR__ . '/push.php';

/** Creates the table. Runs once, by itself, after the update is deployed. */
function upgrade_replies(): void {
  db()->exec("CREATE TABLE IF NOT EXISTS replies (
    id CHAR(36) PRIMARY KEY, uid INT NULL, message_key CHAR(64) NULL, kind VARCHAR(10) NOT NULL DEFAULT 'client', mood VARCHAR(10) NULL,
    name VARCHAR(160) NOT NULL, email VARCHAR(255) NULL, phone VARCHAR(60) NULL, about VARCHAR(200) NULL, subject VARCHAR(300) NULL, message_id VARCHAR(400) NULL,
    body TEXT NULL, promise VARCHAR(300) NULL, remind_on DATE NULL, lead_id CHAR(36) NULL, made_lead TINYINT(1) NOT NULL DEFAULT 0,
    seen TINYINT(1) NOT NULL DEFAULT 0, done TINYINT(1) NOT NULL DEFAULT 0, got_at DATETIME(6) NULL, created_at DATETIME(6) NULL, updated_at DATETIME(6) NULL,
    UNIQUE KEY replies_key (message_key), KEY replies_open (done, remind_on), KEY replies_email (email)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}
function setting_put(string $k, string $v): void { q('INSERT INTO site_settings (id, value, updated_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)', [$k, $v, now_db()]); }

/* ------------------------------------------------------------------ reading what they wrote ------------------------------------------------------------------ */
/** Only the new words. Your own email underneath, which every reply carries, is cut off. */
function reply_words(string $text, string $html): string {
  if (trim($text) === '') $text = html_to_text((string)preg_replace('#<(blockquote\b|div[^>]+(gmail_quote|divRplyFwdMsg|appendonsend|yahoo_quoted))[\s\S]*#i', '', $html));
  $t = str_replace(["\r\n", "\r", "\u{00A0}", "\u{2019}"], ["\n", "\n", ' ', "'"], $text);
  $cut = preg_split('/^[ \t>*]*(?:(?:On|Op)\s[^\n]{4,200}(?:\n[^\n]{0,200}){0,2}?(?:wrote|geskryf|skryf)\s*:|-{2,}\s*(?:Original|Forwarded)|_{10,}\s*$|\*?From:\*?\s.+|Sent from (?:my|Outlook|Yahoo|Mail)|Get Outlook for)/mi', $t, 2)[0];
  $clean = fn($x) => trim((string)preg_replace('/\n{3,}/', "\n\n", implode("\n", array_filter(explode("\n", $x), fn($l) => !preg_match('/^\s*>/', $l)))));
  $out = $clean($cut); return mb_substr($out !== '' ? $out : $clean($t), 0, 4000);
}
/** stop, promise, no, keen or other, and the sentence that shows it. */
function reply_mood(string $w): array {
  $t = preg_replace('/\s+/', ' ', $w); $said = function (string $re) use ($t): ?string {
    foreach (preg_split('/(?<=[.!?])\s+/', $t) as $s) if (preg_match($re, $s)) return mb_substr(trim($s), 0, 300);
    return preg_match($re, $t, $m) ? mb_substr(trim($m[0]), 0, 300) : null; };
  if ($s = $said('/\b(unsubscribe|remove me|take me off|stop (?:e-?mailing|contacting|sending|messaging)|(?:do not|don\'t|never) (?:contact|e-?mail|message) (?:me|us)|leave me alone)\b/i')) return ['stop', $s];
  $me = "(?:i|we|he|she|they|someone|my \\w+)(?:'ll| will| shall| can|'m going to| am going to|'re going to| are going to)(?: \\w+){0,3}?";
  $promise = '/\b' . $me . ' (?:get back|revert|let you know|let u know|be in (?:touch|contact)|get in (?:touch|contact)|contact you|call you|phone you|ring you|whatsapp you|message you|text you|e-?mail you|come back|reach out|respond|reply|follow up|touch base|think about|think it over|discuss|talk|chat|speak|advise|inform you|give you|look (?:at|into)|consider|confirm|keep (?:it|this|your))\b'
    . '|\b(?:will|shall) (?:revert|get back to you|let you know|be in touch|contact you|advise|keep you (?:posted|updated|in mind)|keep (?:it|this|your \w+) (?:on file|in mind))\b|\brevert(?:ing)? (?:back )?(?:to you|soon|shortly|later)|\bget(?:ting)? back to (?:you|u)\b'
    . '|\b(?:talk|speak|chat)(?: to you| with you)? (?:soon|later|then|tomorrow|next|after|in the)\b|\blet\'?s (?:talk|chat|speak|touch base|discuss|do it) \w+|\blet me (?:think|discuss|check|speak|talk|consult|look|ask|see|confirm)\b|\bgive me (?:some |a (?:few|couple) |a |one |two |three |until |till )(?:more )?(?:time|days?|weeks?|months?|minutes?|hours?|moment|\w+day|jan\w*|feb\w*|mar\w*)|\bneed (?:some )?time\b'
    . '|\b(?:maybe|perhaps) (?:later|next|in|after)\b|\b(?:contact|call|phone|try|e-?mail|message|remind|ask|check with) (?:me|us)(?: again| back)? (?:in|on(?! ?\+?\d{3})|after|next|later|early|from|around|tomorrow)\b|\b(?:after|over) the (?:holidays?|festive|new year|break|break)|\bin the new year\b|\bnot (?:right now|now|at the moment|this (?:month|year))\b'
    . '|\bsal (?:jou|u|julle)? ?(?:laat weet|kontak|bel|terugkom)|\blaat (?:jou|u) weet|\bkom terug na|\bterug na (?:jou|u) kom|\bons (?:sal )?(?:gesels|praat)\b|\bna die (?:vakansie|nuwe ?jaar)/iu';
  $no = '/\b(?:no,? thank|no thanks|not interested|not looking|(?:don\'t|do not|doesn\'t|does not) (?:need|want|require)|already have (?:a|our|one)|have (?:a|our own) (?:website|web ?designer|developer)|not for (?:us|me)|we\'re fine|we are fine|nee dankie|unfortunately|unsuccessful|no (?:vacancies|openings|positions))\b/i';
  $file = '/\b(?:on (?:file|record)|in mind)\b/i'; $p = $said($promise);
  if ($p && !(preg_match($file, $p) && preg_match('/\b(?:unfortunately|unsuccessful|no (?:vacanc|opening|position)|not (?:hiring|recruiting))/i', $t))) return ['promise', $p];
  if ($s = $said($no)) return ['no', $s];
  if ($s = $said('/\b(?:yes|yebo|go ahead|interested|sounds (?:good|great)|please (?:send|do|proceed|design|call)|send (?:me|it|us|the|your)|how much|price|cost|quote|quotation|i\'d (?:like|love)|we\'d (?:like|love)|let\'?s (?:do|go)|ja asseblief)\b/i')) return ['keen', $s];
  return ['other', null];
}
/** The day to go after them: a day or two after the time they named, never on a weekend or in the Christmas week. */
function promise_day(string $said, string $all, string $from): string {
  $d0 = new DateTimeImmutable(substr($from, 0, 10)); $set = fn(string $m) => $d0->modify($m);
  $num = ['a' => 1, 'an' => 1, 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'couple' => 2, 'couple of' => 2, 'few' => 3, 'some' => 3]; $mon = 'jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sep(?:t(?:ember)?)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?';
  $d = null;
  foreach ([$said, $all] as $s) {
    $s = strtolower($s); $year = function (DateTimeImmutable $x) use ($d0) { return $x < $d0 ? $x->modify('+1 year') : $x; };
    if (preg_match("/\\b(\\d{1,2})(?:st|nd|rd|th)?(?: of)? ($mon)\\b/", $s, $m) || (preg_match("/\\b($mon) (\\d{1,2})(?:st|nd|rd|th)?\\b/", $s, $n) && ($m = [0, $n[2], $n[1]]))) { $x = date_create_immutable("$m[1] " . substr($m[2], 0, 3) . ' ' . $d0->format('Y')); if ($x) $d = $year($x)->modify('+1 day'); }
    elseif (preg_match('/\bin (?:about |the next )?(\d{1,2}|an?|one|two|three|four|five|six|couple(?: of)?|a few|a couple(?: of)?|few|some) (day|week|month)s?\b/', $s, $m) || preg_match('/\b(\d{1,2}|an?|one|two|three|four|five|six|couple(?: of)?|a few|a couple(?: of)?|few|some) (day|week|month)s?\b/', $s, $m)) { $k = preg_replace('/^a (?=few|couple)/', '', $m[1]); $d = $set('+' . (is_numeric($k) ? min(60, (int)$k) : ($num[$k] ?? 1)) . " $m[2]"); $d = $d->modify('+1 day'); }
    elseif (preg_match('/\btomorrow\b|\bmore\b(?= )?(?:oggend)/', $s)) $d = $set('+2 days');
    elseif (preg_match('/\bnext week|volgende week\b/', $s)) $d = $set('monday next week')->modify('+4 days');
    elseif (preg_match('/\b(?:this|end of the|end of) week\b/', $s)) $d = $set('next monday');
    elseif (preg_match('/\bnext month|volgende maand\b/', $s)) $d = $set('first day of next month')->modify('+7 days');
    elseif (preg_match('/\bend of (?:the |this )?month|month ?end\b/', $s)) $d = $set('last day of this month')->modify('+1 day');
    elseif (preg_match('/\bnew year|next year|holidays?|festive|vakansie|nuwe ?jaar|christmas|xmas\b/', $s)) $d = new DateTimeImmutable(((int)$d0->format('Y') + ((int)$d0->format('n') > 1 ? 1 : 0)) . '-01-11');
    elseif (preg_match('/\b(monday|tuesday|wednesday|thursday|friday|saturday|sunday)\b/', $s, $m)) $d = $set("next $m[1]")->modify('+1 day');
    elseif (preg_match("/\\b(?:in|by|early|mid|late|from|until|till|end of) (?!may be)($mon)\\b/", $s, $m)) { $x = date_create_immutable('11 ' . substr($m[1], 0, 3) . ' ' . $d0->format('Y')); if ($x) $d = $year($x); }
    if ($d) break;
  }
  $d = $d ?? $set(preg_match('/\b(?:on (?:file|record)|in mind)\b/i', $said) ? '+30 days' : '+4 days'); $md = $d->format('m-d');
  if ($md >= '12-22' || $md <= '01-04') $d = new DateTimeImmutable(((int)$d->format('Y') + ($md >= '12-22' ? 1 : 0)) . '-01-05');
  while ((int)$d->format('N') > 5) $d = $d->modify('+1 day');
  return $d->format('Y-m-d');
}
/** reply, person (a new email from a real person) or skip (bounces, newsletters, automatic answers, your own emails). */
function mail_kind(array $h): string {
  $f = strtolower(mime_addr($h['from'] ?? '')['email']); $sub = mime_h($h['subject'] ?? '');
  $own = array_map('strtolower', array_filter([(string)cfg('mail_from'), (string)cfg('smtp_user'), (string)cfg('alert_email')]));
  if ($f === '' || in_array($f, $own, true) || preg_match('/(mailer-daemon|postmaster|no-?reply|do-?not-?reply|donotreply|bounce|notifications?@|newsletter|@.*(?:zendesk|freshdesk|helpscout)\.)/', $f)) return 'skip';
  if (!in_array(strtolower(trim($h['auto-submitted'] ?? 'no')), ['', 'no'], true) || preg_match('/bulk|junk|list|auto/i', $h['precedence'] ?? '') || isset($h['x-autoreply']) || isset($h['x-autorespond']) || isset($h['list-unsubscribe']) || isset($h['list-id'])) return 'skip';
  if (preg_match('/out of (?:the )?office|automatic reply|auto(?:matic|mated)?[- ]?(?:reply|response)|undeliver|delivery (?:status|failure|has failed)|(?:request|ticket|email|enquiry|message) (?:has been )?received|received your (?:request|e-?mail|message|enquiry)|we\'ve got this|ticket ?#|\[#?\d{4,}\]/i', $sub)) return 'skip';
  return !empty($h['in-reply-to']) || !empty($h['references']) || preg_match('/^\s*(re|aw|antw|sv)\s*:/i', $sub) ? 'reply' : 'person';
}
function reply_auto_text(string $w): bool { return (bool)preg_match('/type your reply above this line|this is an auto|automated (?:message|reply|response|e-?mail)|(?:received your|got your) (?:request|message|e-?mail|application)[\s\S]{0,200}(?:queue|ticket|#\d|business hours|working hours)|i am (?:currently )?(?:out of|away from) (?:the )?office/i', $w); }

/* ------------------------------------------------------------------ looking in the mailbox ------------------------------------------------------------------ */
/** Looks for new emails. Safe to call often: it only looks again after $gap seconds, and two looks never run together. */
function replies_check(int $gap = 0): string {
  $stamp = APP_DIR . '/cache/mail-look'; if ($gap && is_file($stamp) && filemtime($stamp) > time() - $gap) return 'looked a moment ago';
  if (!mail_configured()) return 'email is not set up'; $lock = fopen(APP_DIR . '/cache/mail-look.lock', 'c'); if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return 'already looking';
  @touch($stamp); clearstatcache(); schema_map(); if (session_status() === PHP_SESSION_ACTIVE) session_write_close(); @set_time_limit(150);
  try { $r = replies_look(); promise_nudge(); require_once __DIR__ . '/books29.php'; books_auto(); require_once __DIR__ . '/viewers27.php'; viewers_ask(); plan_tell(); books_week(); tax_nudge(); books_help(); } finally { flock($lock, LOCK_UN); }
  return $r;
}
function replies_look(): string {
  $m = new Imap(); $m->open('INBOX'); $last = (int)site_setting('replies_uid', '-1'); $first = $last < 0; $heads = [];
  $fields = 'BODY.PEEK[HEADER.FIELDS (FROM REPLY-TO SUBJECT DATE MESSAGE-ID IN-REPLY-TO REFERENCES AUTHENTICATION-RESULTS AUTO-SUBMITTED PRECEDENCE X-AUTOREPLY X-AUTORESPOND LIST-ID LIST-UNSUBSCRIBE)]'; $range = ($last + 1) . ':*';
  if ($first) { $ids = []; foreach ($m->cmd('UID SEARCH SINCE ' . gmdate('d-M-Y', time() - 45 * 86400)) as $p) if (preg_match('/^\* SEARCH([ \d]*)/i', $p[0], $x)) $ids = array_merge($ids, array_map('intval', preg_split('/\s+/', trim($x[1]), -1, PREG_SPLIT_NO_EMPTY))); if (!$ids) { $m->close(); return 'inbox is empty'; } sort($ids); $range = implode(',', array_slice($ids, -600)); }
  foreach ($m->cmd("UID FETCH $range (UID FLAGS INTERNALDATE $fields)") as $p) {
    $all = $p[0] . ($p[2] ?? ''); if (!preg_match('/UID (\d+)/', $all, $u) || (int)$u[1] <= $last) continue; preg_match('/INTERNALDATE "([^"]+)"/', $all, $d);
    $heads[(int)$u[1]] = mime_headers($p[1] ?? '') + ['_seen' => stripos($all, '\\Seen') !== false, '_at' => isset($d[1]) && strtotime($d[1]) ? (int)strtotime($d[1]) : time()];
  }
  ksort($heads); $got = []; $plain = []; $bank = []; $left = 80; $top = $last;
  foreach (array_reverse($heads, true) as $uid => $h) if ($first && mail_kind($h) === 'reply' && --$left < 0) $heads[$uid]['_skip'] = true;   // the first look reads the newest 80 replies
  foreach ($heads as $uid => $h) {
    try {
      $f = mime_addr($h['from'] ?? '');
      if (strtolower(trim($f['email'])) === 'incontact@fnb.co.za') { require_once __DIR__ . '/books27.php'; if ($x = books_take($m, $uid, $h)) $bank[] = $x; $k = 'skip'; } else $k = mail_kind($h);
      if ($k !== 'skip' && empty($h['_skip'])) { $r = $k === 'reply' || reply_known($f['email']) ? reply_keep($m, $uid, $h, $first) : null; if ($r) $got[] = $r; elseif ($k === 'person' && !$h['_seen'] && !$first) $plain[] = $f['name'] . ': ' . mime_h($h['subject'] ?? ''); }
    } catch (PDOException $e) { throw $e; } catch (Throwable $e) { log_error($e); }   // one strange email must not block the others
    $top = max($top, $uid); if (!$first) setting_put('replies_uid', (string)$top);
  }
  $m->close(); if ($first) setting_put('replies_uid', (string)max(0, $top));
  if ($bank) books_tell($bank);
  $p = array_filter($got, fn($r) => $r['mood'] === 'promise');
  if ($first) { if ($got) push_me('Your replies are in one place now', count($got) . ' replies found, ' . count($p) . ' said they would come back to you', 'overview', 'replies'); }
  else {
    foreach (array_slice($got, 0, 4) as $r) push_me(match ($r['mood']) { 'promise' => "{$r['name']} will come back to you", 'keen' => "{$r['name']} sounds keen", 'no', 'stop' => "{$r['name']} said no", default => ($r['kind'] === 'job' ? 'Job reply from ' : 'Reply from ') . $r['name'] }, ($r['mood'] === 'promise' ? 'I will remind you on ' . (new DateTimeImmutable($r['remind_on']))->format('j M') . '. ' : '') . mb_substr((string)preg_replace('/\s+/', ' ', $r['promise'] ?? $r['body']), 0, 140), 'overview', 'reply-' . substr($r['id'], 0, 8));
    if ($plain) push_me(count($plain) === 1 ? 'New email' : count($plain) . ' new emails', implode(', ', array_slice($plain, 0, 3)), 'email', 'email');
  }
  return count($got) . ' replies, ' . count($plain) . ' other';
}
function reply_known(string $email): bool { return (bool)q_val("SELECT 1 FROM leads WHERE email = ? AND stage NOT IN ('won','lost') LIMIT 1", [$email]); }

function reply_keep(Imap $m, int $uid, array $h, bool $first): ?array {
  $f = mime_addr($h['from'] ?? ''); $mail = strtolower(trim($f['email'])); if (!filter_var($mail, FILTER_VALIDATE_EMAIL)) return null;
  $key = hash('sha256', ($h['message-id'] ?? '') !== '' ? $h['message-id'] : "$mail|" . ($h['date'] ?? '') . '|' . ($h['subject'] ?? ''));
  if (q_val('SELECT 1 FROM replies WHERE message_key = ?', [$key]) || q_val("SELECT 1 FROM replies WHERE email = ? AND kind = 'ignore' LIMIT 1", [$mail])) return null;
  $o = ['text' => '', 'html' => '', 'files' => []]; foreach ($m->cmd("UID FETCH $uid (BODY.PEEK[]<0.400000>)") as $p) if (isset($p[1])) { mime_walk($p[1], $o); break; }
  $w = reply_words($o['text'], $o['html']); if (reply_auto_text($w)) return null; [$mood, $said] = reply_mood($w);
  $sub = trim((string)preg_replace('/^(?:\s*(?:re|fw|fwd|aw|antw|sv)\s*:\s*)+/i', '', mime_h($h['subject'] ?? '')));
  $about = preg_match('/^A website for (.+)$/i', $sub, $x) || preg_match('/^(.+), can I design something for you/i', $sub, $x) ? trim($x[1]) : '';
  $kind = preg_match('/junior (?:software |web )?dev|internship|relocation enquiry|graduate programme|boot ?camp|vacancy|application:|ernest chitsuro|driver/i', $sub) ? 'job' : 'client';
  $at = gmdate('Y-m-d H:i:s', $h['_at']); $day = gmdate('Y-m-d', $h['_at'] + 7200); $tel = preg_match('/(?:\+27|\b0)[ -]?[6-8]\d[ -]?\d{3}[ -]?\d{4}\b/', $w, $x) && !str_ends_with(preg_replace('/\D/', '', $x[0]), '760950954') ? $x[0] : null;
  $name = $f['name'] === $f['email'] ? ($about ?: strtok($mail, '@')) : trim($f['name'], " '\"");
  $r = ['uid' => $uid, 'message_key' => $key, 'kind' => $kind, 'mood' => $mood, 'name' => mb_substr($name, 0, 160), 'email' => $mail, 'phone' => $tel, 'about' => mb_substr($about, 0, 200) ?: null, 'subject' => mb_substr($sub, 0, 300), 'message_id' => mb_substr(trim($h['message-id'] ?? ''), 0, 400), 'body' => $w,
    'promise' => $mood === 'promise' ? $said : null, 'remind_on' => $mood === 'promise' ? promise_day((string)$said, $w, $day) : null, 'seen' => $first && $h['_at'] < time() - 10 * 86400, 'got_at' => $at];
  $c = q_one('SELECT id, phone FROM clients WHERE email = ? LIMIT 1', [$mail]);
  if ($kind === 'client' && !$c) [$r['lead_id'], $r['made_lead']] = reply_lead($r);
  if ($c) $r['phone'] ??= $c['phone'];
  q('UPDATE replies SET done = 1, updated_at = ? WHERE email = ? AND done = 0', [now_db(), $mail]);   // they wrote again, so what they said before is old
  $s = row_insert('replies', $r); $r['id'] = $s['id']; return $r;
}
/** Puts the person on the leads board, or updates the card they already have. */
function reply_lead(array $r): array {
  $note = substr($r['got_at'], 0, 10) . ' replied by email: ' . mb_substr($r['body'], 0, 1500);
  $l = q_one("SELECT * FROM leads WHERE email = ? AND stage NOT IN ('won','lost') ORDER BY created_at DESC LIMIT 1", [$r['email']]);
  $no = in_array($r['mood'], ['no', 'stop'], true); $day = $r['remind_on'] ?? sa_today();
  if ($l) { row_update('leads', ['notes' => mb_substr(trim(($l['notes'] ?? '') . "\n\n" . $note), 0, 20000), 'phone' => $l['phone'] ?: $r['phone'], 'follow_up' => $no ? null : $day], ['id' => $l['id']]); return [$l['id'], false]; }
  if ($no) return [null, false];   // someone who says no does not need a card
  $s = row_insert('leads', ['name' => $r['name'], 'company' => $r['about'], 'email' => $r['email'], 'phone' => $r['phone'], 'source' => 'Email reply', 'interest' => $r['subject'], 'stage' => 'contacted', 'follow_up' => $day, 'notes' => $note]);
  return [$s['id'], true];
}

/* ------------------------------------------------------------------ people who promised to come back ------------------------------------------------------------------ */
const PROMISED = "FROM replies r LEFT JOIN leads l ON l.id = r.lead_id WHERE r.done = 0 AND r.remind_on IS NOT NULL AND r.kind <> 'ignore' AND (l.id IS NULL OR l.stage NOT IN ('won','lost'))";
function replies_all(): array {
  $c = 'r.id, r.uid, r.kind, r.mood, r.name, r.email, COALESCE(r.phone, l.phone) phone, COALESCE(r.about, l.company) about, r.subject, r.message_id, r.body, r.promise, r.remind_on, r.lead_id, r.made_lead, r.got_at';
  $stamp = APP_DIR . '/cache/mail-look';
  return ['promised' => q_all("SELECT $c " . PROMISED . ' ORDER BY r.remind_on, r.got_at LIMIT 200'),
    'fresh' => q_all("SELECT $c FROM replies r LEFT JOIN leads l ON l.id = r.lead_id WHERE r.seen = 0 AND r.done = 0 AND r.remind_on IS NULL AND r.kind <> 'ignore' ORDER BY FIELD(r.mood, 'keen') DESC, r.got_at DESC LIMIT 60"),
    'looked' => is_file($stamp) ? gmdate('c', filemtime($stamp)) : null, 'today' => sa_today()];
}
function promises_due(): array { return q_all('SELECT r.id, r.name, r.promise, r.remind_on, COALESCE(r.phone, l.phone) phone ' . PROMISED . ' AND r.remind_on <= ? ORDER BY r.remind_on', [sa_today()]); }
/** One notification in the morning when it is time to go after people. Works without the daily job, and stays quiet if that job already told you. */
function promise_nudge(): void {
  $t = sa_today(); if ((int)gmdate('G', time() + 7200) < 8 || site_setting('promise_nudge') === $t) return; setting_put('promise_nudge', $t);
  if (q_val("SELECT 1 FROM cron_runs WHERE job = 'daily' AND status = 'ok' AND started_at > ? LIMIT 1", [gmdate('Y-m-d H:i:s', strtotime("$t 00:00:00 UTC") - 7200)])) return;
  $l = promises_due(); if ($l) push_me(count($l) === 1 ? "Go after {$l[0]['name']} today" : 'Go after ' . count($l) . ' people today', 'They said they would come back to you: ' . implode(', ', array_slice(array_column($l, 'name'), 0, 5)), 'overview', 'promises');
}
function good_day(string $d): string { $x = DateTimeImmutable::createFromFormat('!Y-m-d', $d); if (!$x || $x->format('Y-m-d') !== $d) throw new ApiError('Choose a date.'); return $d; }
function reply_set(array $b): array {
  $r = q_one('SELECT * FROM replies WHERE id = ?', [(string)($b['id'] ?? '')]); if (!$r) throw new ApiError('That person is not on the list any more.', 404);
  $lead = function (array $v) use ($r) { if ($r['lead_id']) row_update('leads', $v, ['id' => $r['lead_id']]); };
  switch ((string)($b['do'] ?? '')) {
    case 'done': row_update('replies', ['done' => true, 'seen' => true], ['id' => $r['id']]); $lead(['follow_up' => null]); break;
    case 'seen': row_update('replies', ['seen' => true], ['id' => $r['id']]); break;
    case 'later': $d = good_day((string)($b['date'] ?? '')); row_update('replies', ['remind_on' => $d, 'promise' => $r['promise'] ?? (mb_substr(trim((string)($b['words'] ?? '')), 0, 300) ?: null), 'done' => false], ['id' => $r['id']]); $lead(['follow_up' => $d]); break;
    case 'ignore': if ($r['made_lead'] && $r['lead_id']) q("DELETE FROM leads WHERE id = ? AND source = 'Email reply'", [$r['lead_id']]); row_update('replies', ['kind' => 'ignore', 'done' => true, 'lead_id' => null], ['id' => $r['id']]); break;
    default: throw new ApiError('Unknown action.');
  }
  return replies_all();
}
/** For a promise made on WhatsApp, on the phone or face to face. */
function promise_add(array $b): array {
  $l = empty($b['lead_id']) ? null : q_one('SELECT * FROM leads WHERE id = ?', [(string)$b['lead_id']]);
  $name = mb_substr(trim((string)($l['name'] ?? $b['name'] ?? '')), 0, 160); if ($name === '') throw new ApiError('Type the name first.');
  $d = good_day((string)($b['date'] ?? '')); $phone = mb_substr(trim((string)($l['phone'] ?? $b['phone'] ?? '')), 0, 60) ?: null; $words = mb_substr(trim((string)($b['words'] ?? '')), 0, 300) ?: null;
  if (!$l) { $l = row_insert('leads', ['name' => $name, 'phone' => $phone, 'source' => 'Added by you', 'interest' => mb_substr(trim((string)($b['about'] ?? '')), 0, 300) ?: null, 'stage' => 'contacted', 'follow_up' => $d]); }
  else row_update('leads', ['follow_up' => $d], ['id' => $l['id']]);
  q('UPDATE replies SET done = 1, updated_at = ? WHERE lead_id = ? AND done = 0', [now_db(), $l['id']]);
  row_insert('replies', ['kind' => 'client', 'mood' => 'promise', 'name' => $name, 'email' => $l['email'] ?? null, 'phone' => $phone, 'about' => $l['company'] ?? null, 'subject' => $l['interest'] ?? null, 'promise' => $words, 'remind_on' => $d, 'lead_id' => $l['id'], 'seen' => true, 'got_at' => now_db()]);
  return replies_all();
}
