<?php
// ONE-TIME setup + data import from Supabase. Works only while 'install_token' is set in lc-app/config.php.
// DELETE THIS FILE (and remove install_token from config.php) once the migration is finished.
require __DIR__ . '/_boot.php';
require_once APP_DIR . '/lib/data.php';
require_once APP_DIR . '/lib/storage.php';

api(function () {
  $tok = (string)cfg('install_token', '');
  $given = (string)($_SERVER['HTTP_X_INSTALL_TOKEN'] ?? '');
  if (strlen($tok) < 32 || !hash_equals($tok, $given)) { if (rate_limited('install:' . client_ip(), 5, 3600)) throw new ApiError('Too many attempts.', 429); throw new ApiError('Not found.', 404); }
  @set_time_limit(300);
  $action = $_GET['action'] ?? 'status';

  if ($action === 'schema') {
    $sql = (string)file_get_contents(APP_DIR . '/schema.sql');
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    $n = 0;
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) { db()->exec($stmt); $n++; }
    schema_map(true);
    return ['ok' => true, 'statements' => $n];
  }

  if ($action === 'admin') {
    $b = body_json(10000);
    $email = strtolower(trim((string)($b['email'] ?? ''))); $pw = (string)($b['password'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($pw) < 12) throw new ApiError('Valid email and a 12+ character password are required.');
    if (q_val('SELECT 1 FROM admin_users WHERE email = ?', [$email])) { q('UPDATE admin_users SET password_hash = ? WHERE email = ?', [password_hash($pw, PASSWORD_DEFAULT), $email]); return ['ok' => true, 'updated' => true]; }
    q('INSERT INTO admin_users (id, email, password_hash, created_at) VALUES (?,?,?,?)', [uuid4(), $email, password_hash($pw, PASSWORD_DEFAULT), now_db()]);
    return ['ok' => true, 'created' => true];
  }

  if ($action === 'admin_hash') {
    // carry an existing bcrypt password hash over from Supabase Auth, so the owner keeps the same password
    $b = body_json(10000);
    $email = strtolower(trim((string)($b['email'] ?? ''))); $hash = (string)($b['hash'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/^\$2[aby]\$\d\d\$[.\/A-Za-z0-9]{53}$/', $hash)) throw new ApiError('Bad email or hash.');
    q('INSERT INTO admin_users (id, email, password_hash, created_at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash)', [uuid4(), $email, $hash, now_db()]);
    return ['ok' => true];
  }

  if ($action === 'import') {
    $table = (string)($_GET['table'] ?? '');
    if (in_array($table, NEVER_EXPOSED, true)) throw new ApiError('Not allowed.', 403);
    $cols = table_cols($table);
    $rows = body_json(50_000_000);
    if (isset($rows['rows'])) $rows = $rows['rows'];
    if ($rows && !array_is_list($rows)) $rows = [$rows];
    $n = 0; $skipped = [];
    db()->beginTransaction();
    try {
      foreach ((array)$rows as $r) {
        $names = []; $vals = [];
        foreach ((array)$r as $k => $v) {
          if (!isset($cols[$k])) { $skipped[$k] = true; continue; }
          $names[] = qi($k); $vals[] = encode_val($table, $k, $v);
        }
        if (!$names) continue;
        q('REPLACE INTO ' . qi($table) . ' (' . implode(',', $names) . ') VALUES (' . implode(',', array_fill(0, count($names), '?')) . ')', $vals);
        $n++;
      }
      db()->commit();
    } catch (Throwable $e) { db()->rollBack(); throw $e; }
    return ['ok' => true, 'table' => $table, 'imported' => $n, 'ignored_columns' => array_keys($skipped)];
  }

  if ($action === 'files') {
    // Download the public Supabase Storage files and point the database at the new copies.
    $b = body_json();
    $base = rtrim((string)($b['base'] ?? ''), '/');            // https://<ref>.supabase.co/storage/v1/object/public
    if (!preg_match('#^https://[a-z0-9]+\.supabase\.co/storage/v1/object/public$#', $base)) throw new ApiError('Bad base URL.');
    $done = [];
    foreach ((array)($b['files'] ?? []) as $f) {
      $bucket = (string)($f['bucket'] ?? ''); $name = safe_path((string)($f['name'] ?? ''));
      if (!isset(buckets()[$bucket]) || !buckets()[$bucket]['public']) continue;
      $ch = curl_init($base . '/' . rawurlencode($bucket) . '/' . str_replace('%2F', '/', rawurlencode($name)));
      curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => true]);
      $data = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
      if ($code !== 200 || $data === false) { $done[] = ['name' => $name, 'ok' => false, 'status' => $code]; continue; }
      $tmp = tempnam(sys_get_temp_dir(), 'lc'); file_put_contents($tmp, $data);
      $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
      if (!isset(buckets()[$bucket]['mime'][$mime])) { @unlink($tmp); $done[] = ['name' => $name, 'ok' => false, 'reason' => "type $mime"]; continue; }
      $dest = bucket_dir($bucket) . '/' . $name;
      rename($tmp, $dest); @chmod($dest, 0644);
      q('REPLACE INTO storage_objects (bucket, path, mime, size, created_at) VALUES (?,?,?,?,?)', [$bucket, $name, $mime, strlen($data), now_db()]);
      $done[] = ['name' => $name, 'ok' => true];
    }
    // rewrite stored URLs: https://<ref>.supabase.co/storage/v1/object/public/<bucket>/<file>  →  https://www.../uploads/<bucket>/<file>
    $site = rtrim((string)cfg('site_url'), '/');
    $changed = 0;
    foreach ([['portfolios', 'logo_url'], ['reviews', 'photo_url'], ['business_settings', 'logo_url'], ['graphic_design_services', 'image_url']] as [$t, $c]) {
      $changed += q("UPDATE `$t` SET `$c` = REPLACE(`$c`, ?, ?) WHERE `$c` LIKE ?", [$base . '/', $site . '/uploads/', $base . '/%'])->rowCount();
    }
    return ['ok' => true, 'files' => $done, 'urls_rewritten' => $changed];
  }

  if ($action === 'pull') {
    // Pull every table straight from the old Supabase project (temporary lc_export function, key-locked).
    $SB = 'https://oovmxkjhvufiehgrkmrv.supabase.co/rest/v1/rpc/lc_export';
    $ANON = 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpc3MiOiJzdXBhYmFzZSIsInJlZiI6Im9vdm14a2podnVmaWVoZ3JrbXJ2Iiwicm9sZSI6ImFub24iLCJpYXQiOjE3ODU4MjM4MTgsImV4cCI6MjEwMTM5OTgxOH0.zn-dYrMIN5VyYlTRq0hf3icgfo3WAy0lJ9sIhDQiLXo'; // public anon key (it was in the old site's JavaScript)
    $rpc = function (string $table, int $off, int $lim) use ($SB, $ANON, $tok) {
      $ch = curl_init($SB);
      curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 90,
        CURLOPT_HTTPHEADER => ['apikey: ' . $ANON, 'Authorization: Bearer ' . $ANON, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['p_token' => $tok, 'p_table' => $table, 'p_offset' => $off, 'p_limit' => $lim])]);
      $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
      if ($code !== 200) throw new ApiError("Supabase $table: HTTP $code " . substr((string)$raw, 0, 200), 502);
      return json_decode((string)$raw, true);
    };
    $only = $_GET['table'] ?? null;
    $tables = $only ? [$only] : ['business_settings','doc_counters','clients','contract_templates','contracts','invoices','payments','paystack_events','paystack_plans','payment_retry_log','admin_audit','billing_alerts','portfolios','reviews','messages','graphic_design_services','design_quote_requests','sites','site_events','site_scans'];
    $report = [];
    foreach ($tables as $t) {
      $cols = table_cols($t); $lim = $t === 'contracts' ? 3 : 200; $off = 0; $n = 0;
      while (true) {
        $rows = $rpc($t, $off, $lim);
        if (!$rows) break;
        db()->beginTransaction();
        foreach ($rows as $r) {
          $names = []; $vals = [];
          foreach ($r as $k => $v) { if (!isset($cols[$k])) continue; $names[] = qi($k); $vals[] = encode_val($t, $k, $v); }
          q('REPLACE INTO ' . qi($t) . ' (' . implode(',', $names) . ') VALUES (' . implode(',', array_fill(0, count($names), '?')) . ')', $vals);
          $n++;
        }
        db()->commit();
        if (count($rows) < $lim) break;
        $off += $lim;
      }
      $report[$t] = $n;
    }
    if (!$only) {
      $a = $rpc('__admin', 0, 1);
      if (!empty($a['email']) && preg_match('/^\$2[aby]\$/', (string)$a['hash']))
        q('INSERT INTO admin_users (id, email, password_hash, created_at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash)', [uuid4(), strtolower($a['email']), $a['hash'], now_db()]);
      $report['__admin'] = !empty($a['email']);
      $report['__files'] = $rpc('__files', 0, 1);
    }
    return ['ok' => true, 'imported' => $report];
  }

  if ($action === 'status') {
    $out = [];
    foreach (array_keys(schema_map(true)) as $t) $out[$t] = (int)q_val('SELECT COUNT(*) FROM ' . qi($t));
    return ['ok' => true, 'php' => PHP_VERSION, 'tables' => $out, 'mail' => (string)cfg('smtp_pass', '') !== '', 'paystack' => (string)cfg('paystack_secret', '') !== ''];
  }
  throw new ApiError('Unknown action.', 404);
});
