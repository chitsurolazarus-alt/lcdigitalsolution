<?php
// Phone and computer notifications (Web Push, RFC 8291 and 8292). No outside service or library is needed.
declare(strict_types=1);

function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function b64u_dec(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/'), false); }
function ec_raw($key): string { $d = openssl_pkey_get_details($key)['ec']; return "\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT); }

/** This website's own notification key. It is made once and kept outside public_html. */
function push_key(): array {
  static $k = null; if ($k) return $k;
  $f = APP_DIR . '/storage/push-key.json';
  $k = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
  if (!is_array($k) || empty($k['pem'])) {
    $lock = fopen(APP_DIR . '/cache/push-key.lock', 'c'); if ($lock) flock($lock, LOCK_EX);
    clearstatcache(); $k = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    if (!is_array($k) || empty($k['pem'])) {
      $p = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
      if (!$p || !openssl_pkey_export($p, $pem)) throw new RuntimeException('Could not make the notification key.');
      $k = ['pem' => $pem, 'public' => b64u(ec_raw($p))];
      if (file_put_contents("$f.tmp", json_encode($k)) === false || !chmod("$f.tmp", 0600) || !rename("$f.tmp", $f)) throw new RuntimeException('Could not save the notification key.');
    }
    if ($lock) fclose($lock);
  }
  return $k;
}

/** Only the real notification services of Apple, Google, Mozilla and Microsoft are ever called. */
function push_host_ok(string $url): bool {
  $u = parse_url($url); $h = strtolower($u['host'] ?? '');
  if (($u['scheme'] ?? '') !== 'https' || $h === '' || isset($u['user']) || isset($u['port'])) return false;
  if ($h === 'fcm.googleapis.com' || in_array($h, (array)cfg('push_extra_hosts', []), true)) return true;
  foreach (['.push.apple.com', '.push.services.mozilla.com', '.notify.windows.com'] as $e) if (str_ends_with($h, $e)) return true;
  return false;
}

function push_save(array $s, ?string $thread, string $label = ''): void {
  $e = (string)($s['endpoint'] ?? ''); $p = (string)($s['keys']['p256dh'] ?? ''); $a = (string)($s['keys']['auth'] ?? '');
  if (strlen($e) > 1000 || !push_host_ok($e) || strlen(b64u_dec($p)) !== 65 || strlen(b64u_dec($a)) !== 16) throw new ApiError('This device did not give a notification address we can use.');
  $h = hash('sha256', $e); $old = q_one('SELECT thread_id FROM push_subs WHERE endpoint_hash = ?', [$h]);
  if ($thread !== null && $old && $old['thread_id'] === null) return;   // your own phone stays yours, even if you test the visitor chat on it
  if ($thread !== null && (int)q_val('SELECT COUNT(*) FROM push_subs WHERE thread_id = ?', [$thread]) >= 4) return;
  q('INSERT INTO push_subs (id, thread_id, endpoint, endpoint_hash, p256dh, auth, label, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?)
     ON DUPLICATE KEY UPDATE thread_id = VALUES(thread_id), p256dh = VALUES(p256dh), auth = VALUES(auth), label = VALUES(label), updated_at = VALUES(updated_at)', [uuid4(), $thread, $e, $h, $p, $a, mb_substr($label, 0, 120), now_db(), now_db()]);
}

/** Locks the message so only that one device can read it. */
function push_encrypt(string $text, string $p256dh, string $auth): string {
  $ua = b64u_dec($p256dh); $me = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]); $mine = ec_raw($me); $salt = random_bytes(16);
  $peer = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $ua), 64, "\n") . "-----END PUBLIC KEY-----\n";
  $secret = openssl_pkey_derive($peer, $me, 32); if ($secret === false) throw new RuntimeException('Bad notification key from the device.');
  $ikm = hash_hkdf('sha256', $secret, 32, "WebPush: info\0" . $ua . $mine, b64u_dec($auth));
  $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt); $iv = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
  $ct = openssl_encrypt($text . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $iv, $tag);
  return $salt . pack('N', 4096) . chr(65) . $mine . $ct . $tag;
}
function push_jwt(string $endpoint): string {
  $u = parse_url($endpoint); $k = push_key();
  $b = b64u('{"typ":"JWT","alg":"ES256"}') . '.' . b64u((string)json_encode(['aud' => 'https://' . $u['host'], 'exp' => time() + 43200, 'sub' => 'mailto:' . cfg('alert_email', cfg('mail_from'))], JSON_UNESCAPED_SLASHES));
  openssl_sign($b, $der, $k['pem'], OPENSSL_ALGO_SHA256);
  $o = 3; $l = ord($der[$o]); $r = substr($der, $o + 1, $l); $o += $l + 2; $s = substr($der, $o + 1, ord($der[$o]));
  return $b . '.' . b64u(str_pad(ltrim($r, "\0"), 32, "\0", STR_PAD_LEFT) . str_pad(ltrim($s, "\0"), 32, "\0", STR_PAD_LEFT));
}

/** Sends one notification to a list of devices at the same time. Devices that are gone are forgotten. Returns how many accepted it. */
function push_send(array $subs, array $n): int {
  if (!$subs) return 0;
  $n['body'] = mb_strimwidth(trim(preg_replace('/\s+/u', ' ', (string)($n['body'] ?? ''))), 0, 180, '...', 'UTF-8'); $text = (string)json_encode($n, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
  $mh = curl_multi_init(); $H = []; $ok = 0; $key = push_key();
  foreach ($subs as $s) {
    if (!push_host_ok($s['endpoint'])) continue;
    try { $body = push_encrypt($text, $s['p256dh'], $s['auth']); $jwt = push_jwt($s['endpoint']); } catch (Throwable $e) { log_error($e); continue; }
    $c = curl_init($s['endpoint']);
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_POSTFIELDS => $body,
      CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'TTL: 86400', 'Urgency: high', 'Authorization: vapid t=' . $jwt . ', k=' . $key['public'], 'Expect:']]);
    curl_multi_add_handle($mh, $c); $H[] = [$c, $s];
  }
  do { $st = curl_multi_exec($mh, $run); if ($run) curl_multi_select($mh, 1); } while ($run && $st === CURLM_OK);
  foreach ($H as [$c, $s]) {
    $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    if ($code >= 200 && $code < 300) $ok++;
    elseif ($code === 404 || $code === 410) q('DELETE FROM push_subs WHERE id = ?', [$s['id']]);
    else log_error(new RuntimeException('Notification not accepted by ' . parse_url($s['endpoint'], PHP_URL_HOST) . ": $code " . mb_substr((string)curl_multi_getcontent($c), 0, 200) . curl_error($c)));
    curl_multi_remove_handle($mh, $c); curl_close($c);
  }
  curl_multi_close($mh); return $ok;
}

/** Runs after the visitor already has the answer, so notifications and emails never slow the website down. */
function after_reply(callable $f): void {
  if (!isset($GLOBALS['LC_AFTER'])) {
    $GLOBALS['LC_AFTER'] = [];
    register_shutdown_function(function () {
      ignore_user_abort(true);
      if (function_exists('fastcgi_finish_request')) fastcgi_finish_request(); elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
      for ($i = 0; $i < count($GLOBALS['LC_AFTER']); $i++) try { $GLOBALS['LC_AFTER'][$i](); } catch (Throwable $e) { log_error($e); }
    });
  }
  $GLOBALS['LC_AFTER'][] = $f;
}

/** Tells Lazarus on every device where he switched notifications on. $where is the part of the dashboard to open. */
function push_me(string $title, string $body, string $where = 'overview', string $tag = ''): void {
  after_reply(function () use ($title, $body, $where, $tag) {
    $n = (int)q_val('SELECT COALESCE(SUM(unread > 0), 0) FROM chat_threads');
    push_send(q_all('SELECT * FROM push_subs WHERE thread_id IS NULL'), ['title' => $title, 'body' => $body, 'url' => '/dashboard.html#' . $where, 'tag' => $tag ?: $where, 'admin' => true, 'count' => $n]);
  });
}
