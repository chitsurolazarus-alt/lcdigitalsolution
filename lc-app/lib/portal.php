<?php
// Private client area. Clients sign in with a one-time code sent to the email address on their client record. No passwords.
declare(strict_types=1);
require_once APP_DIR . '/lib/site27.php';
require_once APP_DIR . '/lib/storage.php';

const PORTAL_DAYS = 30;
function portal_sign(string $email, int $exp): string { return hash_hmac('sha256', "portal|$email|$exp", (string)cfg('app_secret')); }
function portal_cookie(string $v, int $exp): void { setcookie('lc_client', $v, ['expires' => $exp, 'path' => '/', 'secure' => PHP_SAPI !== 'cli-server', 'httponly' => true, 'samesite' => 'Lax']); }
function portal_clients(string $email): array { return $email === '' ? [] : q_all("SELECT id, name, company FROM clients WHERE LOWER(email) = ? AND status = 'active' AND anonymised = 0", [strtolower($email)]); }
function portal_who(): array {
  $p = explode('|', (string)base64_decode((string)($_COOKIE['lc_client'] ?? ''))); if (count($p) !== 3) throw new ApiError('Please sign in.', 401);
  [$email, $exp, $sig] = $p; if ((int)$exp < time() || !hash_equals(portal_sign($email, (int)$exp), $sig)) throw new ApiError('Please sign in again.', 401);
  $c = portal_clients($email); if (!$c) throw new ApiError('Please sign in again.', 401);
  return ['email' => $email, 'clients' => $c, 'ids' => array_column($c, 'id')];
}
function portal_code(array $b): array {
  $e = strtolower(trim((string)($b['email'] ?? ''))); if (!filter_var($e, FILTER_VALIDATE_EMAIL)) throw new ApiError('Type the email address we have for you.');
  if (rate_limited(visitor_key('pcode'), 8, 3600) || rate_limited('pcode:' . hash('sha256', $e), 4, 3600)) throw new ApiError('Too many tries. Please wait an hour or WhatsApp us.', 429);
  if (portal_clients($e)) {
    $code = (string)random_int(100000, 999999);
    q('REPLACE INTO portal_codes (email, code_hash, tries, expires_at) VALUES (?,?,0,?)', [$e, password_hash($code, PASSWORD_DEFAULT), gmdate('Y-m-d H:i:s', time() + 900)]);
    require_once APP_DIR . '/lib/mailer.php';
    send_mail($e, "Your L.C Digital Solution code: $code", '<div style="font:16px/1.6 Arial,sans-serif;color:#0C1224"><p>Here is your code to open your client area:</p><p style="font-size:34px;font-weight:bold;letter-spacing:6px;color:#0059E0;margin:14px 0">' . $code . '</p><p>It works for 15 minutes. If you did not ask for it, you can ignore this email.</p></div>', ['kind' => 'portal_code']);
  }
  return ['ok' => true];   // the same answer for everyone, so nobody can find out who our clients are
}
function portal_login(array $b): array {
  $e = strtolower(trim((string)($b['email'] ?? ''))); $c = preg_replace('/\D/', '', (string)($b['code'] ?? '')); if (rate_limited(visitor_key('plogin'), 20, 3600)) throw new ApiError('Too many tries. Please wait an hour.', 429);
  $r = q_one('SELECT * FROM portal_codes WHERE email = ?', [$e]); $bad = new ApiError('That code is wrong or too old. Ask for a new one.');
  if (!$r || strtotime($r['expires_at'] . ' UTC') < time() || (int)$r['tries'] >= 5) throw $bad;
  q('UPDATE portal_codes SET tries = tries + 1 WHERE email = ?', [$e]); if (!password_verify($c, $r['code_hash'])) throw $bad;
  q('DELETE FROM portal_codes WHERE email = ?', [$e]); $exp = time() + PORTAL_DAYS * 86400; portal_cookie(base64_encode("$e|$exp|" . portal_sign($e, $exp)), $exp); return ['ok' => true];
}
function portal_home(): array {
  $w = portal_who(); $in = implode(',', array_fill(0, count($w['ids']), '?')); $site = '';
  $inv = array_map(function ($r) { $d = invoice_due($r); return ['number' => $r['invoice_number'], 'date' => $r['issue_date'], 'due_date' => $r['due_date'], 'total' => $d['total'], 'now' => $d['now'], 'balance' => $d['balance'], 'status' => $r['status'], 'link' => '/invoice.html?token=' . $r['token']]; }, decode_rows('invoices', q_all("SELECT * FROM invoices WHERE client_id IN ($in) AND status NOT IN ('draft','cancelled') ORDER BY issue_date DESC LIMIT 60", $w['ids'])));
  $con = array_map(fn($r) => ['number' => $r['contract_number'], 'what' => $r['service_description'], 'status' => $r['status'], 'link' => '/contract-sign.html?token=' . $r['token']], q_all("SELECT contract_number, service_description, status, token FROM contracts WHERE client_id IN ($in) AND status IN ('sent','viewed','signed') ORDER BY created_at DESC LIMIT 30", $w['ids']));
  $pro = array_map(fn($r) => array_intersect_key($r, array_flip(['id', 'title', 'stage', 'percent', 'note', 'preview_url', 'needs_approval', 'approved_at', 'updated_at'])), decode_rows('client_projects', q_all("SELECT * FROM client_projects WHERE client_id IN ($in) AND is_visible = 1 ORDER BY updated_at DESC", $w['ids'])));
  $msg = array_map(fn($r) => ['me' => $r['from_client'], 'body' => $r['body'], 'file' => $r['file_name'], 'url' => $r['file_path'] ? signed_file_url('client-files', $r['file_path'], 3600) : null, 'at' => $r['created_at']], array_reverse(decode_rows('portal_messages', q_all("SELECT * FROM portal_messages WHERE client_id IN ($in) ORDER BY created_at DESC LIMIT 100", $w['ids']))));
  return ['name' => $w['clients'][0]['name'], 'company' => $w['clients'][0]['company'], 'projects' => $pro, 'invoices' => $inv, 'contracts' => $con, 'messages' => $msg];
}
function portal_message(array $b, ?array $file = null): array {
  $w = portal_who(); if (rate_limited('pmsg:' . $w['ids'][0], 40, 3600)) throw new ApiError('Please wait a bit before sending more.', 429);
  $t = clip(trim((string)($b['body'] ?? '')), 4000); $path = null; $name = null;
  if ($file) { $name = mb_substr(preg_replace('#[/\\\\\x00-\x1f]#', '_', (string)$file['name']), 0, 180); $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION)); if (!preg_match('/^[a-z0-9]{2,5}$/', $ext)) $ext = 'bin'; $path = storage_upload('client-files', $w['ids'][0] . '/' . rand_hex(12) . ".$ext", $file, false, true)['path']; }
  if ($t === '' && !$path) throw new ApiError('Type a message or choose a file.');
  row_insert('portal_messages', ['client_id' => $w['ids'][0], 'from_client' => true, 'body' => $t, 'file_path' => $path, 'file_name' => $name]);
  alert_me($w['clients'][0]['name'] . ' sent you a message', ['Message' => $t, 'File' => $name], 'projects'); return ['ok' => true];
}
function portal_approve(array $b): array {
  $w = portal_who(); $r = q_one('SELECT * FROM client_projects WHERE id = ?', [(string)($b['id'] ?? '')]); if (!$r || !in_array($r['client_id'], $w['ids'], true) || !$r['needs_approval']) throw new ApiError('There is nothing to approve.', 404);
  $yes = !empty($b['yes']); $n = clip(trim((string)($b['note'] ?? '')), 2000); if (!$yes && $n === '') throw new ApiError('Tell us what to change.');
  row_update('client_projects', ['needs_approval' => false] + ($yes ? ['approved_at' => now_iso()] : []), ['id' => $r['id']]);
  row_insert('portal_messages', ['client_id' => $r['client_id'], 'from_client' => true, 'body' => $yes ? 'I approve the design for "' . $r['title'] . '".' : 'Please change this on "' . $r['title'] . '": ' . $n]);
  alert_me($w['clients'][0]['name'] . ($yes ? ' approved the design' : ' asked for changes'), ['Project' => $r['title'], 'Changes' => $n], 'projects'); return ['ok' => true];
}
