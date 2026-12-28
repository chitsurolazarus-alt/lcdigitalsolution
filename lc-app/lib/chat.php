<?php
// Live chat. The assistant answers first; as soon as a visitor asks for Lazarus, or Lazarus replies, it goes quiet and the two of them talk.
declare(strict_types=1);
require_once __DIR__ . '/site27.php';
require_once __DIR__ . '/push.php';

function chat_add(string $thread, string $who, string $text): int {
  $now = now_db(); q('INSERT INTO chat_messages (thread_id, who, body, created_at) VALUES (?,?,?,?)', [$thread, $who, $text, $now]); $id = (int)db()->lastInsertId();
  if ($who !== 'note') q('UPDATE chat_threads SET last_text = ?, last_who = ?, last_at = ?, updated_at = ?' . ($who === 'visitor' ? ', unread = unread + 1' : '') . ' WHERE id = ?', [mb_substr($text, 0, 300), $who, $now, $now, $thread]);
  return $id;
}
function chat_after(string $thread, int $after): array {
  return array_map(fn($r) => ['id' => (int)$r['id'], 'who' => $r['who'], 'text' => $r['body'], 'at' => iso_from_db($r['created_at'])], array_reverse(q_all('SELECT * FROM chat_messages WHERE thread_id = ? AND id > ? ORDER BY id DESC LIMIT 200', [$thread, $after])));
}
function chat_mine(array $b, bool $need = true): ?array {
  $t = (string)($b['token'] ?? ''); $r = preg_match('/^[0-9a-f]{48}$/', $t) ? q_one('SELECT * FROM chat_threads WHERE token_hash = ?', [hash('sha256', $t)]) : null;
  if (!$r && $need) throw new ApiError('This chat is closed. Please start a new one.', 404);
  return $r;
}
function chat_label(array $t): string { return $t['name'] ?: ($t['contact'] ?: 'A visitor'); }
function chat_seen(array $t): void { if (!$t['seen_at'] || strtotime($t['seen_at'] . ' UTC') < time() - 8) q('UPDATE chat_threads SET seen_at = ? WHERE id = ?', [now_db(), $t['id']]); }
/** Quiet when Lazarus is looking at this very chat; otherwise his phone and computer make a sound. */
function chat_tell_me(array $t, string $title, string $text): void {
  if ($t['admin_seen_at'] && strtotime($t['admin_seen_at'] . ' UTC') > time() - 8) return;
  push_me($title, $text, 'chat-' . $t['id'], 'chat-' . $t['id']);
}

/* ---- the visitor ---- */
function chat_say(array $b): array {
  $text = clip(trim((string)($b['text'] ?? '')), 1000); if ($text === '') throw new ApiError('Type a message first.');
  if (rate_limited(visitor_key('chat'), 60, 3600)) throw new ApiError('That is a lot of messages. Please WhatsApp us on 076 095 0954.', 429);
  $t = chat_mine($b, false); $token = null;
  if (!$t) {
    if (rate_limited(visitor_key('chatnew'), 6, 3600)) throw new ApiError('Please WhatsApp us on 076 095 0954.', 429);
    $token = rand_hex(24); $id = uuid4(); $now = now_db(); $page = mb_substr((string)preg_replace('/[^\w\-.\/]/', '', (string)($b['page'] ?? '')), 0, 200);
    q('INSERT INTO chat_threads (id, token_hash, page, last_at, seen_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?)', [$id, hash('sha256', $token), $page, $now, $now, $now, $now]);
    $t = q_one('SELECT * FROM chat_threads WHERE id = ?', [$id]);
  }
  chat_seen($t); $mine = chat_add($t['id'], 'visitor', $text);
  chat_tell_me($t, ($token ? 'New chat: ' : '') . chat_label($t), $text);
  // a phone number or email in the chat becomes a lead, so nobody who asks to be contacted is forgotten
  $c = chat_contact_in($text); if ($c) chat_keep($t, null, $c);
  if (!$t['human']) {
    if (preg_match('/\b(talk|speak|chat) (to|with) (lazarus|some ?one|any ?one|a (human|person|real person)|the owner)\b|\breal (human|person)\b/i', $text)) return chat_human(['token' => $token ?? $b['token']], $token, (int)($b['after'] ?? 0));
    $a = chat_answer($t['id']);
    // Lazarus may have answered while the assistant was thinking
    if (!(int)q_val('SELECT human FROM chat_threads WHERE id = ?', [$t['id']])) chat_add($t['id'], 'bot', $a);
  }
  $human = (bool)q_val('SELECT human FROM chat_threads WHERE id = ?', [$t['id']]);
  return ['token' => $token, 'mine' => $mine, 'human' => $human, 'messages' => chat_after($t['id'], (int)($b['after'] ?? 0))];
}
function chat_poll(array $b): array { $t = chat_mine($b); chat_seen($t); return ['human' => (bool)$t['human'], 'contact' => (bool)$t['contact'], 'messages' => chat_after($t['id'], (int)($b['after'] ?? 0))]; }
function chat_human(array $b, ?string $token = null, ?int $after = null): array {
  $t = chat_mine($b);
  if (!$t['human']) {
    q('UPDATE chat_threads SET human = 1 WHERE id = ?', [$t['id']]);
    chat_add($t['id'], 'note', 'We told Lazarus. He answers you right here.' . ($t['contact'] ? '' : ' You can leave your WhatsApp number or email below in case you have to go.'));
    q('UPDATE chat_threads SET unread = GREATEST(unread, 1) WHERE id = ?', [$t['id']]);
    push_me(chat_label($t) . ' wants to talk to you', (string)($t['last_text'] ?? 'Open the chat to answer.'), 'chat-' . $t['id'], 'chat-' . $t['id']);
  }
  return ['token' => $token, 'human' => true, 'contact' => (bool)$t['contact'], 'messages' => chat_after($t['id'], $after ?? (int)($b['after'] ?? 0))];
}
function chat_contact_in(string $s): ?string {
  if (preg_match('/[^\s@<>,;]+@[^\s@<>,;]+\.[a-z]{2,}/i', $s, $m) && filter_var(rtrim($m[0], '.'), FILTER_VALIDATE_EMAIL)) return rtrim($m[0], '.');
  return preg_match('/(?:\+?27|0)[\s-]?\d(?:[\s-]?\d){8}\b/', $s, $m) ? trim($m[0]) : null;
}
function chat_keep(array $t, ?string $name, ?string $contact): void {
  q('UPDATE chat_threads SET name = COALESCE(?, name), contact = COALESCE(?, contact) WHERE id = ?', [$name, $contact, $t['id']]); if (!$contact || $contact === $t['contact']) return;
  $talk = implode("\n", array_map(fn($m) => ['visitor' => 'Visitor: ', 'bot' => 'Assistant: ', 'me' => 'Lazarus: ', 'note' => ''][$m['who']] . $m['text'], chat_after($t['id'], 0)));
  $first = (string)q_val("SELECT body FROM chat_messages WHERE thread_id = ? AND who = 'visitor' ORDER BY id LIMIT 1", [$t['id']]); $mail = str_contains($contact, '@');
  add_lead(['name' => $name ?? $t['name'], ($mail ? 'email' : 'phone') => $contact, 'source' => 'Website chat', 'interest' => mb_substr($first, 0, 200), 'notes' => mb_substr($talk, -8000)]);
  after_reply(fn() => alert_me('New contact from the website chat', ['Name' => $name ?? $t['name'], $mail ? 'Email' : 'Phone' => $contact, 'Chat' => $talk], 'chat-' . $t['id'], false));
}
function chat_details(array $b): array {
  $t = chat_mine($b); $n = clip(trim((string)($b['name'] ?? '')), 120); $c = chat_contact_in((string)($b['contact'] ?? '')); if (!$c) throw new ApiError('Type your WhatsApp number or email address.');
  chat_keep($t, $n !== '' ? $n : null, $c); chat_add($t['id'], 'note', 'Thank you' . ($n !== '' ? ", $n" : '') . '. If you leave, Lazarus will contact you on ' . $c . '.');
  return ['contact' => true, 'human' => (bool)$t['human'], 'messages' => chat_after($t['id'], (int)($b['after'] ?? 0))];
}

function chat_answer(string $thread): string {
  $m = [];
  foreach (array_slice(chat_after($thread, 0), -11) as $x) {
    if ($x['who'] === 'note') continue; $role = $x['who'] === 'visitor' ? 'user' : 'assistant';
    if ($m && end($m)['role'] === $role) $m[count($m) - 1]['content'] .= "\n" . $x['text']; else $m[] = ['role' => $role, 'content' => $x['text']];
  }
  while ($m && $m[0]['role'] !== 'user') array_shift($m); $said = $m ? end($m)['content'] : '';
  if ((string)cfg('claude_api_key', '') !== '' && $m && !rate_limited('chat-all', (int)cfg('claude_daily_chats', 300), 86400)) {
    try { return claude(ASSISTANT . "\nThe chat has a button, Talk to Lazarus. If the visitor wants a person, tell them to tap it.", $m); } catch (Throwable $e) { /* the ready answers below take over */ }
  }
  $q = mb_strtolower($said);
  if (chat_contact_in($said)) return 'Thank you, I gave that to Lazarus. He will contact you. Is there anything else you want him to know?';
  if (preg_match('/care|maint|look after|monthly/', $q)) return 'Our care plans are R299, R599 and R1 199 a month. All of them include your own web address, hosting, backups and security updates. Would you like changes made every month too?';
  if (preg_match('/host|domain/', $q)) return 'Hosting starts at R99 a month for one website, R249 for up to 3, and R499 for up to 10. SSL and backups are included. Which one suits you?';
  if (preg_match('/logo|design|flyer|poster|profile|card|label/', $q)) return 'Yes, we design logos, business cards, labels, flyers, social media posts and company profiles. The price depends on the job. May I have your name and WhatsApp number so Lazarus can send you a quote?';
  if (preg_match('/how long|days|when|how fast/', $q)) return 'A one-page website takes 5 to 7 days, a Growth website 10 to 14 days, and a Premium website 3 to 4 weeks.';
  if (preg_match('/price|cost|how much|cheap|website|quote/', $q)) return 'Websites start at R1 500 for one page. Growth is R5 999 for up to 6 pages, and Premium is R11 999 with your own dashboard. What kind of business is it for?';
  if (preg_match('/^\s*(hi|hello|hey|sawubona|good (morning|afternoon|evening)|mhoro|dumela|molo)\b/', $q)) return 'Hello! What can we help you with: a website, a design, hosting, or something else?';
  return 'I can help with prices, hosting, design and how long things take. To talk to a person, tap Talk to Lazarus.';
}

/* ---- the dashboard ---- */
function chats_list(): array {
  $rows = q_all('SELECT * FROM chat_threads ORDER BY last_at DESC LIMIT 200');
  return ['unread' => count(array_filter($rows, fn($r) => $r['unread'] > 0)), 'chats' => array_map(fn($r) => ['id' => $r['id'], 'name' => chat_label($r), 'contact' => $r['contact'], 'human' => (bool)$r['human'], 'unread' => (int)$r['unread'], 'text' => $r['last_text'], 'who' => $r['last_who'], 'at' => iso_from_db($r['last_at']), 'here' => $r['seen_at'] && strtotime($r['seen_at'] . ' UTC') > time() - 45], $rows)];
}
function chat_one(array $b): array { $t = q_one('SELECT * FROM chat_threads WHERE id = ?', [(string)($b['id'] ?? '')]); if (!$t) throw new ApiError('That chat is no longer here.', 404); return $t; }
function chat_open(array $b): array {
  $t = chat_one($b); if (empty($b['quiet'])) q('UPDATE chat_threads SET unread = 0, admin_seen_at = ? WHERE id = ?', [now_db(), $t['id']]);
  return ['id' => $t['id'], 'name' => chat_label($t), 'contact' => $t['contact'], 'page' => $t['page'], 'human' => (bool)$t['human'], 'here' => $t['seen_at'] && strtotime($t['seen_at'] . ' UTC') > time() - 45, 'messages' => chat_after($t['id'], (int)($b['after'] ?? 0))];
}
function chat_reply(array $b): array {
  $t = chat_one($b); $text = need($b, 'text', 1, 4000); $away = !$t['seen_at'] || strtotime($t['seen_at'] . ' UTC') < time() - 25;
  q('UPDATE chat_threads SET human = 1, unread = 0 WHERE id = ?', [$t['id']]); chat_add($t['id'], 'me', $text); $how = 'They are on the website and see it now.';
  if ($away) {
    $subs = q_all('SELECT * FROM push_subs WHERE thread_id = ?', [$t['id']]); $got = push_send($subs, ['title' => 'Lazarus from L.C Digital Solution', 'body' => $text, 'url' => '/?chat=open', 'tag' => 'chat']); $mail = $t['contact'] && str_contains($t['contact'], '@'); $sent = false;
    if ($mail) { require_once __DIR__ . '/mailer.php'; $sent = send_mail($t['contact'], 'Lazarus answered your message', '<div style="font:15px/1.6 Arial,sans-serif;color:#0C1224"><p>Hi' . ($t['name'] ? ' ' . h($t['name']) : '') . ',</p><p>' . nl2br(h($text)) . '</p><p>You can answer this email, or continue the chat on <a href="' . h(rtrim((string)cfg('site_url'), '/')) . '/?chat=open" style="color:#0059E0">our website</a>.</p><p>Lazarus<br>L.C Digital Solution</p></div>', ['kind' => 'chat', 'log_body' => $text])['sent']; }
    $how = $sent ? 'They left the website, so it was also emailed to them.' : ($got ? 'They left the website. Their phone or computer got a notification.' : 'They left the website. They see it when they come back' . ($t['contact'] && !$mail ? ', so you may want to WhatsApp them too.' : '.'));
  }
  return ['how' => $how, 'messages' => chat_after($t['id'], (int)($b['after'] ?? 0))];
}
function chat_admin(string $do, array $b): array {
  switch ($do) {
    case 'chats': return chats_list();
    case 'chat-open': return chat_open($b);
    case 'chat-reply': return chat_reply($b);
    case 'chat-bot': $t = chat_one($b); q('UPDATE chat_threads SET human = ? WHERE id = ?', [empty($b['on']) ? 1 : 0, $t['id']]); return ['human' => empty($b['on'])];
    case 'chat-delete': $t = chat_one($b); foreach (['chat_messages WHERE thread_id', 'push_subs WHERE thread_id', 'chat_threads WHERE id'] as $w) q("DELETE FROM $w = ?", [$t['id']]); return ['ok' => true];
    case 'push-key': return ['key' => push_key()['public'], 'devices' => (int)q_val('SELECT COUNT(*) FROM push_subs WHERE thread_id IS NULL'), 'timer' => q_val("SELECT value FROM site_settings WHERE id = 'watch_at'")];
    case 'push-on': push_save((array)($b['sub'] ?? []), null, (string)($b['label'] ?? '')); return ['ok' => true];
    case 'push-off': q('DELETE FROM push_subs WHERE endpoint_hash = ? AND thread_id IS NULL', [hash('sha256', (string)($b['endpoint'] ?? ''))]); return ['ok' => true];
    case 'push-test': if (!empty($b['later'])) { after_reply(function () { @set_time_limit(60); sleep(20); push_send(q_all('SELECT * FROM push_subs WHERE thread_id IS NULL'), ['title' => 'It works while the app is closed', 'body' => 'This is how you hear about new clients.', 'url' => '/dashboard.html#overview', 'tag' => 'test-later', 'admin' => true]); }); return ['ok' => true]; }
      return ['sent' => push_send(q_all('SELECT * FROM push_subs WHERE thread_id IS NULL'), ['title' => 'Notifications work', 'body' => 'This is how a new message will sound.', 'url' => '/dashboard.html#chat', 'tag' => 'test', 'admin' => true])];
  }
  throw new ApiError('Unknown action.', 404);
}
/** New emails since the last look. The cron job calls this; the dashboard and the website also look, so it works without that job. */
function mail_watch(): string { require_once __DIR__ . '/replies27.php'; $new = !q_val("SELECT 1 FROM site_settings WHERE id = 'watch_at'"); setting_put('watch_at', gmdate('c'));
  if ($new) { require_once __DIR__ . '/push.php'; require_once __DIR__ . '/site27.php'; alert_me('Your website now checks for news by itself', ['What it does' => 'It looks for new emails and bank payments every 5 minutes, even when nobody has the website open.'], 'chat'); }
  return replies_check(); }
