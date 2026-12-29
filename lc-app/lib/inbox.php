<?php
// Reads your cPanel mailbox (IMAP over SSL) for the dashboard. Nothing is stored: every message is read live from the mail server.
declare(strict_types=1);
require_once APP_DIR . '/lib/mailer.php';

final class Imap {
  private $s; private int $n = 0;
  public function __construct() {
    if (!mail_configured()) throw new ApiError('Email is not set up yet (mailbox password missing in config.php).', 503);
    $host = (string)cfg('imap_host', cfg('smtp_host')); $port = (int)cfg('imap_port', 993);
    $ssl = cfg('imap_secure', 'ssl') !== 'none';   // 'none' is for local testing only
    $ctx = stream_context_create(['ssl' => ['peer_name' => $host, 'SNI_enabled' => true]]);
    $this->s = @stream_socket_client(($ssl ? 'ssl://' : 'tcp://') . "$host:$port", $e, $m, 12, STREAM_CLIENT_CONNECT, $ctx);
    if (!$this->s) throw new ApiError('Could not reach your mailbox. Please try again in a minute.', 502);
    stream_set_timeout($this->s, 25); fgets($this->s);
    $q = fn($x) => '"' . addcslashes(str_replace(["\r", "\n"], '', (string)$x), '"\\') . '"';
    try { $this->cmd('LOGIN ' . $q(cfg('imap_user', cfg('smtp_user'))) . ' ' . $q(cfg('imap_pass', cfg('smtp_pass')))); }
    catch (ApiError $e) { throw new ApiError('Your mailbox did not accept the password in config.php.', 502); }
  }
  /** Sends one command. Returns the untagged replies; literals are kept as separate entries. */
  public function cmd(string $c, ?string $literal = null): array {
    $t = 'A' . ++$this->n; fwrite($this->s, "$t $c\r\n");
    if ($literal !== null) { $l = (string)fgets($this->s); if (!str_starts_with($l, '+')) throw new ApiError('The mail server refused that.', 502); fwrite($this->s, $literal . "\r\n"); }
    $out = [];
    while (($l = fgets($this->s)) !== false) {
      if (str_starts_with($l, "$t ")) { if (!preg_match("/^$t OK/i", $l)) throw new ApiError('The mail server said: ' . trim(substr($l, strlen($t) + 1)), 502); return $out; }
      $parts = [$l];
      while (preg_match('/\{(\d+)\}\r?\n$/', $l, $m)) { $left = (int)$m[1]; $d = ''; while ($left > 0 && ($x = fread($this->s, min($left, 65536))) !== false && $x !== '') { $d .= $x; $left -= strlen($x); } $parts[] = $d; $l = (string)fgets($this->s); $parts[] = $l; }
      $out[] = $parts;
    }
    throw new ApiError('The mail server stopped answering. Please try again.', 502);
  }
  public function open(string $box): int { $n = 0; foreach ($this->cmd('SELECT "' . addcslashes($box, '"\\') . '"') as $p) if (preg_match('/^\* (\d+) EXISTS/i', $p[0], $m)) $n = (int)$m[1]; return $n; }
  public function sentBox(): string {
    $names = [];
    foreach ($this->cmd('LIST "" "*"') as $p) if (preg_match('/^\* LIST \(([^)]*)\) \S+ "?([^"\r\n]+)"?/i', $p[0], $m)) { if (stripos($m[1], '\\Sent') !== false) return $m[2]; $names[] = $m[2]; }
    foreach ($names as $n) if (preg_match('/(^|[.\/])sent( items| messages)?$/i', $n)) return $n;
    return 'INBOX.Sent';
  }
  public function close(): void { @fwrite($this->s, "Z LOGOUT\r\n"); @fclose($this->s); }
}

function mime_h(?string $s): string { $s = trim(preg_replace('/\r?\n\s+/', ' ', (string)$s)); $d = @iconv_mime_decode($s, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8'); return $d === false ? $s : $d; }
function mime_headers(string $raw): array { $h = []; foreach (preg_split('/\r?\n(?![ \t])/', trim($raw)) as $l) { $p = strpos($l, ':'); if ($p) $h[strtolower(substr($l, 0, $p))] ??= trim(substr($l, $p + 1)); } return $h; }
function mime_addr(string $s): array { $s = mime_h($s); return preg_match('/^\s*"?(.*?)"?\s*<([^>]+)>/', $s, $m) ? ['name' => trim($m[1]) ?: $m[2], 'email' => $m[2]] : ['name' => $s, 'email' => trim($s)]; }
function mime_param(string $v, string $k): string {
  if (preg_match('/[;\s]' . $k . "\*=(?:utf-8|iso-8859-1)?''([^;\s]+)/i", $v, $m)) return rawurldecode($m[1]);
  return preg_match('/[;\s]' . $k . '\s*=\s*(?:"([^"]*)"|([^;\s]+))/i', $v, $m) ? mime_h($m[1] !== '' ? $m[1] : ($m[2] ?? '')) : '';
}
/** Walks a message and collects its text, html and files. */
function mime_walk(string $raw, array &$o, int $deep = 0): void {
  $p = preg_split('/\r?\n\r?\n/', $raw, 2); $h = mime_headers($p[0]); $body = $p[1] ?? '';
  $ct = $h['content-type'] ?? 'text/plain'; $type = strtolower(trim(explode(';', $ct)[0]));
  if (str_starts_with($type, 'multipart/') && $deep < 8 && ($b = mime_param($ct, 'boundary')) !== '') {
    $parts = preg_split('/(?:^|\r?\n)--' . preg_quote($b, '/') . '(?:--)?[ \t]*(?:\r?\n|$)/', $body);
    foreach (array_slice($parts, 1) as $x) if (trim($x) !== '') mime_walk($x, $o, $deep + 1);
    return;
  }
  $enc = strtolower(trim($h['content-transfer-encoding'] ?? ''));
  $data = $enc === 'base64' ? (string)base64_decode($body) : ($enc === 'quoted-printable' ? quoted_printable_decode($body) : $body);
  $disp = $h['content-disposition'] ?? ''; $name = mime_param($disp, 'filename') ?: mime_param($ct, 'name');
  if ($name !== '' || stripos($disp, 'attachment') === 0 || !str_starts_with($type, 'text/')) { $o['files'][] = ['name' => preg_replace('#[/\\\\\x00-\x1f]#', '_', $name ?: 'file'), 'type' => $type, 'size' => strlen($data), 'data' => $data]; return; }
  $cs = mime_param($ct, 'charset') ?: 'UTF-8'; $u = @mb_convert_encoding($data, 'UTF-8', $cs) ?: $data;
  $k = $type === 'text/html' ? 'html' : 'text'; $o[$k] = ($o[$k] ?? '') . $u;
}
function html_to_text(string $h): string {
  $h = preg_replace('#<(script|style|head)\b[\s\S]*?</\1>#i', '', $h); $h = preg_replace('#<a\b[^>]*href=["\'](https?://[^"\']+)["\'][^>]*>([\s\S]*?)</a>#i', '$2 ($1)', $h);
  $h = preg_replace('#<br\s*/?>|</(p|div|tr|li|h\d)>#i', "\n", $h); return trim(preg_replace("/[ \t]*\n[ \t]*(?:\n[ \t]*){2,}/", "\n\n", html_entity_decode(strip_tags($h), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
}

function inbox_list(array $b): array {
  $m = new Imap(); $n = $m->open('INBOX'); $page = max(0, (int)($b['page'] ?? 0)); $hi = $n - $page * 25; $rows = [];
  if ($hi > 0) foreach ($m->cmd('FETCH ' . max(1, $hi - 24) . ":$hi (UID FLAGS INTERNALDATE BODY.PEEK[HEADER.FIELDS (FROM SUBJECT DATE)])") as $p) {
    $all = $p[0] . ($p[2] ?? ''); if (!preg_match('/UID (\d+)/', $all, $u)) continue;
    $h = mime_headers($p[1] ?? ''); $f = mime_addr($h['from'] ?? ''); preg_match('/INTERNALDATE "([^"]+)"/', $all, $d);
    $rows[] = ['uid' => (int)$u[1], 'seen' => stripos($all, '\\Seen') !== false, 'from' => $f['name'], 'email' => $f['email'], 'subject' => mime_h($h['subject'] ?? '') ?: '(no subject)', 'date' => isset($d[1]) && strtotime($d[1]) ? gmdate('c', strtotime($d[1])) : null];
  }
  $m->close(); usort($rows, fn($a, $c) => $c['uid'] <=> $a['uid']);
  return ['total' => $n, 'page' => $page, 'more' => $hi > 25, 'messages' => $rows];
}
function inbox_fetch(Imap $m, int $uid): array {
  foreach ($m->cmd("UID FETCH $uid (BODY.PEEK[]<0.20000000>)") as $p) if (isset($p[1])) { $o = ['text' => '', 'html' => '', 'files' => []]; mime_walk($p[1], $o); return [mime_headers(preg_split('/\r?\n\r?\n/', $p[1], 2)[0]), $o]; }
  throw new ApiError('That email is not in the inbox any more.', 404);
}
function inbox_read(array $b): array {
  $uid = (int)($b['uid'] ?? 0); $m = new Imap(); $m->open('INBOX'); [$h, $o] = inbox_fetch($m, $uid);
  if (isset($b['file'])) { $m->close(); $f = $o['files'][(int)$b['file']] ?? null; if (!$f) throw new ApiError('File not found.', 404); return ['name' => $f['name'], 'type' => $f['type'], 'data' => base64_encode($f['data'])]; }
  $m->cmd("UID STORE $uid +FLAGS.SILENT (\\Seen)"); $m->close(); $f = mime_addr($h['reply-to'] ?? $h['from'] ?? '');
  return ['uid' => $uid, 'from' => mime_addr($h['from'] ?? ''), 'reply_to' => $f['email'], 'to' => mime_h($h['to'] ?? ''), 'subject' => mime_h($h['subject'] ?? ''), 'date' => $h['date'] ?? '', 'message_id' => $h['message-id'] ?? '',
    'text' => trim($o['text']) !== '' ? trim($o['text']) : html_to_text($o['html']), 'files' => array_map(fn($x) => ['name' => $x['name'], 'size' => $x['size']], $o['files'])];
}
/** Invoices whose link is in your words (not in the quoted part of a reply): their PDFs go along with the email. */
function inbox_invoices(string $txt): array {
  $own = implode("\n", array_filter(explode("\n", $txt), fn($l) => !str_starts_with(ltrim($l), '>')));
  preg_match_all('/invoice(?:\.html)?\?token=([A-Za-z0-9_-]{8,80})/', $own, $m); $out = [];
  foreach (array_slice(array_unique($m[1]), 0, 5) as $t) if ($r = q_one("SELECT * FROM invoices WHERE token = ? AND status NOT IN ('draft','cancelled')", [$t])) $out[] = decode_row('invoices', $r);
  return $out;
}
function inbox_send(array $b): array {
  if (rate_limited('dash-mail', 60, 3600)) throw new ApiError('60 emails in one hour is the limit. Please wait a bit.', 429);
  $to = array_values(array_filter(array_map('trim', preg_split('/[,;]/', (string)($b['to'] ?? ''))))); $sub = trim((string)($b['subject'] ?? '')); $txt = trim((string)($b['body'] ?? ''));
  if (!$to || count($to) > 10) throw new ApiError('Type 1 to 10 email addresses.'); foreach ($to as $a) if (!filter_var($a, FILTER_VALIDATE_EMAIL)) throw new ApiError("$a is not an email address.");
  if ($sub === '' || $txt === '') throw new ApiError('Type a subject and a message.');
  $s = settings(); $files = []; $size = 0; $invs = inbox_invoices($txt);
  if ($invs) { require_once __DIR__ . '/invoicing.php'; foreach ($invs as $i) { $d = render_invoice_pdf($i, $s); $size += strlen($d); $files[] = ['name' => invoice_filename($i), 'data' => $d, 'type' => 'application/pdf']; } }
  foreach (array_slice((array)($b['files'] ?? []), 0, 8) as $f) { $d = base64_decode((string)($f['data'] ?? ''), true); if ($d === false || $d === '') continue; $size += strlen($d); $files[] = ['name' => preg_replace('#[/\\\\\r\n]#', '_', mb_substr((string)$f['name'], 0, 150)), 'data' => $d, 'type' => preg_match('#^[\w.+-]+/[\w.+-]+$#', (string)($f['type'] ?? '')) ? $f['type'] : 'application/octet-stream']; }
  if ($size > 15 * 1048576) throw new ApiError('The files are too big to email (15 MB at most).', 413);
  $sig = '<table cellpadding="0" cellspacing="0" style="margin-top:26px;border-top:2px solid #0066FF;padding-top:12px;font:14px/1.5 Arial,sans-serif;color:#525C70"><tr><td><b style="color:#0C1224">' . h($s['signer_name'] ?? 'Lazarus Chitsuro') . '</b><br>L.C Digital Solution<br>' . h($s['company_phone'] ?? '076 095 0954') . '<br><a href="https://www.lcdigitalsolution.co.za" style="color:#0059E0">www.lcdigitalsolution.co.za</a></td></tr></table>';
  $id = preg_match('/^<[^<>\s]+>$/', (string)($b['in_reply_to'] ?? '')) ? $b['in_reply_to'] : '';
  $r = send_mail($to, $sub, '<div style="font:15px/1.6 Arial,sans-serif;color:#0C1224">' . nl2br(h($txt)) . '</div>' . $sig, ['kind' => 'manual', 'attachments' => $files, 'want_mime' => true, 'log_body' => $txt, 'headers' => ['In-Reply-To' => $id, 'References' => $id]]);
  if ($r['sent']) foreach ($invs as $i) if (in_array(strtolower((string)$i['client_email']), array_map('strtolower', $to), true)) q('UPDATE invoices SET emailed_at = ?, email_count = email_count + 1, last_email_error = NULL WHERE id = ?', [now_db(), $i['id']]);
  $r['pdfs'] = count($invs);
  if ($r['sent']) try { $m = new Imap(); $box = $m->sentBox(); $mime = $r['mime']; $m->cmd('APPEND "' . addcslashes($box, '"\\') . '" (\\Seen) {' . strlen($mime) . '}', $mime); $m->close(); } catch (Throwable $e) { log_error($e); }   // a copy in your normal Sent folder
  unset($r['mime']); return $r;
}
