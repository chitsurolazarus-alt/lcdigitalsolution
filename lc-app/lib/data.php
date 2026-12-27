<?php
// Generic table access used by /api/db.php — the replacement for Supabase's REST API + Row Level Security.
// Every request is checked against POLICY below. Anything not listed is admin-only; some tables are never exposed.
declare(strict_types=1);

require_once __DIR__ . '/billing.php';

const NEVER_EXPOSED = ['admin_users', 'rate_limits', 'storage_objects', 'recurring_invoice_runs', 'portal_codes', 'chat_threads', 'chat_messages', 'push_subs', 'replies', 'bank_accounts', 'bank_rules', 'bank_tx', 'bk_shops', 'bk_services', 'bk_bookings', 'viewers'];
const ADMIN_READ_ONLY = ['cron_runs', 'email_log', 'site_events', 'paystack_events'];

function clip(?string $s, int $max): ?string { return $s === null ? null : mb_substr($s, 0, $max); }
function need(array $v, string $k, int $min, int $max): string {
  $s = trim((string)($v[$k] ?? ''));
  $len = mb_strlen($s);
  if ($len < $min || $len > $max) throw new ApiError("Please check the $k field.", 400);
  return $s;
}

/** Public (not logged-in) access rules. select: forced WHERE fragment. insert: validator returning the cleaned row. */
function public_policy(): array {
  return [
    'portfolios' => ['select' => '`hidden` = 0'],
    'reviews' => [
      'select' => '`approved` = 1',
      'insert' => function (array $v): array {
        $r = (int)($v['rating'] ?? 0);
        if ($r < 1 || $r > 5) throw new ApiError('Rating must be between 1 and 5.');
        return ['name' => need($v, 'name', 1, 120), 'company' => clip(isset($v['company']) ? trim((string)$v['company']) : null, 160),
                'review_text' => need($v, 'review_text', 3, 3000), 'rating' => $r, 'approved' => false];
      },
    ],
    'messages' => [
      'insert' => function (array $v): array {
        $email = need($v, 'email', 3, 200);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new ApiError('Please enter a valid email address.');
        return ['name' => need($v, 'name', 1, 120), 'email' => $email, 'phone' => clip(isset($v['phone']) ? trim((string)$v['phone']) : null, 40),
                'service' => clip(isset($v['service']) ? trim((string)$v['service']) : null, 120), 'message' => need($v, 'message', 1, 5000), 'read' => false];
      },
    ],
    'graphic_design_services' => ['select' => '`is_visible` = 1'],
    'design_quote_requests' => [
      'insert' => function (array $v): array {
        $email = need($v, 'email', 3, 200);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new ApiError('Please enter a valid email address.');
        $svc = $v['services'] ?? [];
        if (!is_array($svc) || count($svc) < 1 || count($svc) > 40) throw new ApiError('Please choose at least one service.');
        $svc = array_values(array_map(fn($s) => mb_substr((string)$s, 0, 120), $svc));
        $details = isset($v['details']) ? (string)$v['details'] : null;
        if ($details !== null && mb_strlen($details) > 3000) throw new ApiError('Details are too long (3000 characters max).');
        $att = isset($v['attachment_url']) ? (string)$v['attachment_url'] : null;
        if ($att !== null && $att !== '' && !preg_match('#^[A-Za-z0-9._/-]{1,200}$#', $att)) $att = null;
        $deadline = !empty($v['deadline']) ? substr((string)$v['deadline'], 0, 10) : null;
        return ['name' => need($v, 'name', 1, 120), 'email' => $email, 'phone' => clip(isset($v['phone']) ? (string)$v['phone'] : null, 40),
                'company' => clip(isset($v['company']) ? (string)$v['company'] : null, 160), 'services' => $svc,
                'budget' => clip(isset($v['budget']) ? (string)$v['budget'] : null, 80), 'deadline' => $deadline,
                'details' => $details, 'attachment_url' => $att ?: null, 'status' => 'new'];
      },
    ],
  ];
}

/* ------------------------------------------------------------------ filter compiler ------------------------------------------------------------------ */
function compile_filter(string $table, array $f, array &$params): string {
  $cols = table_cols($table);
  $col = (string)($f[0] ?? ''); $op = strtolower((string)($f[1] ?? '')); $val = $f[2] ?? null;
  if (!isset($cols[$col])) throw new ApiError("Unknown column $table.$col", 400);
  $neg = false;
  if (str_starts_with($op, 'not.')) { $neg = true; $op = substr($op, 4); }
  $c = qi($col);
  switch ($op) {
    case 'eq': case 'neq': case 'gt': case 'gte': case 'lt': case 'lte':
      $sym = ['eq' => '=', 'neq' => '<>', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='][$op];
      if ($val === null) { $sql = $op === 'neq' ? "$c IS NOT NULL" : "$c IS NULL"; break; }
      $params[] = encode_val($table, $col, $val); $sql = "$c $sym ?"; break;
    case 'in':
      if (is_string($val)) $val = array_map(fn($x) => trim($x, " \"'"), explode(',', trim($val, '()')));
      if (!is_array($val) || !$val) { $sql = '1=0'; break; }
      $ph = [];
      foreach ($val as $x) { $params[] = encode_val($table, $col, $x); $ph[] = '?'; }
      $sql = "$c IN (" . implode(',', $ph) . ')'; break;
    case 'is':
      if ($val === null || $val === 'null') $sql = "$c IS NULL";
      elseif ($val === true || $val === 'true') $sql = "$c = 1";
      elseif ($val === false || $val === 'false') $sql = "$c = 0";
      else throw new ApiError('Bad "is" filter.', 400);
      break;
    case 'like': $params[] = (string)$val; $sql = "$c LIKE ?"; break;
    case 'ilike': $params[] = mb_strtolower((string)$val); $sql = "LOWER($c) LIKE ?"; break;
    default: throw new ApiError("Unsupported filter: $op", 400);
  }
  return $neg ? "NOT ($sql)" : $sql;
}

/** PostgREST-style "or" string, e.g. "contract_id.eq.123,status.is.null" */
function compile_or(string $table, string $expr, array &$params): string {
  $parts = [];
  foreach (preg_split('/,(?![^()]*\))/', $expr) as $p) {
    if (!preg_match('/^([a-z_][a-z0-9_]*)\.((?:not\.)?[a-z]+)\.(.*)$/i', trim($p), $m)) throw new ApiError('Bad "or" filter.', 400);
    $parts[] = compile_filter($table, [$m[1], $m[2], $m[3] === 'null' ? null : $m[3]], $params);
  }
  return '(' . implode(' OR ', $parts) . ')';
}

function compile_where(string $table, array $req, array &$params, ?string $forced = null): string {
  $w = [];
  if ($forced) $w[] = $forced;
  foreach (($req['filters'] ?? []) as $f) $w[] = compile_filter($table, (array)$f, $params);
  foreach (($req['or'] ?? []) as $o) $w[] = compile_or($table, (string)$o, $params);
  return $w ? ' WHERE ' . implode(' AND ', $w) : '';
}

function compile_cols(string $table, $sel): string {
  $sel = trim((string)($sel ?? '*'));
  if ($sel === '' || $sel === '*') return '*';
  $cols = table_cols($table); $out = [];
  foreach (explode(',', $sel) as $c) { $c = trim($c); if ($c === '') continue; if (!isset($cols[$c])) throw new ApiError("Unknown column $table.$c", 400); $out[] = qi($c); }
  return $out ? implode(',', $out) : '*';
}

/* ------------------------------------------------------------------ main entry ------------------------------------------------------------------ */
function handle_db(array $req): array {
  $table = (string)($req['table'] ?? '');
  $action = (string)($req['action'] ?? 'select');
  if (in_array($table, NEVER_EXPOSED, true)) throw new ApiError('Not allowed.', 403);
  table_cols($table); // validates table exists
  $admin = current_admin();
  $pol = public_policy()[$table] ?? [];

  if (!$admin) {
    if ($action === 'select' && isset($pol['select'])) return do_select($table, $req, $pol['select']);
    if ($action === 'insert' && isset($pol['insert'])) {
      if (rate_limited('pub-insert:' . $table . ':' . client_ip(), 8, 600)) throw new ApiError('Too many submissions. Please try again in a few minutes.', 429);
      $rows = isset($req['values'][0]) ? $req['values'] : [$req['values'] ?? []];
      if (count($rows) !== 1) throw new ApiError('One submission at a time, please.');
      $saved = row_insert($table, $pol['insert']((array)$rows[0]));
      if ($table === 'messages' || $table === 'design_quote_requests') {   // every enquiry also lands on the leads board
        require_once __DIR__ . '/site27.php';
        $what = $table === 'messages' ? ($saved['service'] ?: 'Contact form') : 'Design: ' . implode(', ', (array)$saved['services']);
        add_lead(['name' => $saved['name'], 'email' => $saved['email'], 'phone' => $saved['phone'], 'company' => $saved['company'] ?? null, 'source' => $table === 'messages' ? 'Contact form' : 'Design quote', 'interest' => $what, 'notes' => $saved['message'] ?? $saved['details'] ?? null]);
        alert_me('New enquiry from ' . $saved['name'], ['Name' => $saved['name'], 'Phone' => $saved['phone'], 'Email' => $saved['email'], 'About' => $what, 'Message' => $saved['message'] ?? $saved['details'] ?? null], 'leads');
      }
      return ['data' => null];
    }
    throw new ApiError('Please sign in again.', 401);
  }

  if ($action !== 'select' && in_array($table, ADMIN_READ_ONLY, true) && !($table === 'site_events' && $action === 'delete')) throw new ApiError('This table is read-only.', 403);

  switch ($action) {
    case 'select': return do_select($table, $req, null);
    case 'insert': return do_insert($table, $req, $admin);
    case 'upsert': return do_upsert($table, $req, $admin);
    case 'update': return do_update($table, $req, $admin);
    case 'delete': return do_delete($table, $req, $admin);
  }
  throw new ApiError('Unknown action.', 400);
}

function do_select(string $table, array $req, ?string $forced): array {
  $params = [];
  $where = compile_where($table, $req, $params, $forced);
  $count = null;
  if (!empty($req['count'])) { $p2 = $params; $count = (int)q_val('SELECT COUNT(*) FROM ' . qi($table) . $where, $p2); }
  if (!empty($req['head'])) return ['data' => null, 'count' => $count];
  $sql = 'SELECT ' . compile_cols($table, $req['columns'] ?? '*') . ' FROM ' . qi($table) . $where;
  $ord = [];
  foreach (($req['order'] ?? []) as $o) {
    $col = (string)($o[0] ?? ''); if (!isset(table_cols($table)[$col])) throw new ApiError("Unknown column $col", 400);
    $asc = ($o[1] ?? true) !== false; $nullsFirst = $o[2] ?? !$asc; // Postgres default: NULLS LAST for ASC, NULLS FIRST for DESC
    $ord[] = qi($col) . ' IS ' . ($nullsFirst ? 'NOT NULL' : 'NULL') . ', ' . qi($col) . ($asc ? ' ASC' : ' DESC');
  }
  if ($ord) $sql .= ' ORDER BY ' . implode(', ', $ord);
  $limit = isset($req['limit']) ? max(0, min(10000, (int)$req['limit'])) : 5000;
  $offset = max(0, (int)($req['offset'] ?? 0));
  if (!empty($req['single']) || !empty($req['maybeSingle'])) $limit = min($limit, 2);
  $sql .= " LIMIT $limit OFFSET $offset";
  $rows = decode_rows($table, q_all($sql, $params));
  return shape_result($rows, $req, $count);
}

function shape_result(array $rows, array $req, ?int $count = null): array {
  if (!empty($req['single'])) {
    if (count($rows) !== 1) return ['data' => null, 'error' => ['message' => 'JSON object requested, multiple (or no) rows returned', 'code' => 'PGRST116']];
    return ['data' => $rows[0]];
  }
  if (!empty($req['maybeSingle'])) {
    if (count($rows) > 1) return ['data' => null, 'error' => ['message' => 'JSON object requested, multiple rows returned', 'code' => 'PGRST116']];
    return ['data' => $rows[0] ?? null];
  }
  $out = ['data' => $rows];
  if ($count !== null) $out['count'] = $count;
  return $out;
}

function strip_cols(string $table, array $row, $sel): array {
  $sel = trim((string)($sel ?? '*'));
  if ($sel === '' || $sel === '*') return $row;
  $keep = array_flip(array_map('trim', explode(',', $sel)));
  return array_intersect_key($row, $keep);
}

function do_insert(string $table, array $req, array $admin): array {
  $rows = isset($req['values'][0]) || ($req['values'] ?? null) === [] ? $req['values'] : [$req['values'] ?? []];
  $out = [];
  db()->beginTransaction();
  try {
    foreach ($rows as $v) {
      $v = (array)$v;
      $v = before_write($table, $v, null);
      $r = row_insert($table, $v);
      after_write($table, null, $r);
      $out[] = $r;
    }
    db()->commit();
  } catch (Throwable $e) { db()->rollBack(); throw friendly_db_error($e); }
  if (empty($req['returning'])) return ['data' => null];
  return shape_result(array_map(fn($r) => strip_cols($table, $r, $req['columns'] ?? '*'), $out), $req);
}

function do_upsert(string $table, array $req, array $admin): array {
  $rows = isset($req['values'][0]) ? $req['values'] : [$req['values'] ?? []];
  $cols = table_cols($table); $out = [];
  db()->beginTransaction();
  try {
    foreach ($rows as $v) {
      $v = (array)$v;
      if ($table === 'business_settings') $v['id'] = 1;
      $key = $req['onConflict'] ?? 'id';
      if (!isset($cols[$key])) throw new ApiError('Bad onConflict column.', 400);
      $exists = isset($v[$key]) ? q_one('SELECT * FROM ' . qi($table) . ' WHERE ' . qi($key) . ' = ?', [encode_val($table, $key, $v[$key])]) : null;
      if ($exists) {
        $old = decode_row($table, $exists);
        $upd = $v; unset($upd[$key]);
        if ($upd) { $upd = before_write($table, $upd, $old); row_update($table, $upd, [$key => $v[$key]]); }
        $new = decode_row($table, q_one('SELECT * FROM ' . qi($table) . ' WHERE ' . qi($key) . ' = ?', [encode_val($table, $key, $v[$key])]));
        after_write($table, $old, $new); $out[] = $new;
      } else {
        if ($table === 'business_settings' && !isset($v['company_name'])) $v['company_name'] = 'LC GLOBAL HOLDINGS (PTY) LTD';
        $v = before_write($table, $v, null);
        $r = row_insert($table, $v); after_write($table, null, $r); $out[] = $r;
      }
    }
    db()->commit();
  } catch (Throwable $e) { db()->rollBack(); throw friendly_db_error($e); }
  if (empty($req['returning'])) return ['data' => null];
  return shape_result($out, $req);
}

function affected_rows(string $table, array $req): array {
  $params = [];
  $where = compile_where($table, $req, $params);
  if ($where === '') throw new ApiError('Refusing to change every row (no filter given).', 400);
  return decode_rows($table, q_all('SELECT * FROM ' . qi($table) . $where . ' LIMIT 5000', $params));
}

function pk_of(string $table): string { return isset(table_cols($table)['id']) ? 'id' : (($table === 'doc_counters') ? 'kind' : 'id'); }

function do_update(string $table, array $req, array $admin): array {
  $vals = (array)($req['values'] ?? []);
  if (!$vals) throw new ApiError('Nothing to update.', 400);
  $out = [];
  db()->beginTransaction();
  try {
    foreach (affected_rows($table, $req) as $old) {
      $v = before_write($table, $vals, $old);
      row_update($table, $v, [pk_of($table) => $old[pk_of($table)]]);
      $new = decode_row($table, q_one('SELECT * FROM ' . qi($table) . ' WHERE ' . qi(pk_of($table)) . ' = ?', [$old[pk_of($table)]]));
      after_write($table, $old, $new);
      $out[] = $new;
    }
    db()->commit();
  } catch (Throwable $e) { db()->rollBack(); throw friendly_db_error($e); }
  if (empty($req['returning'])) return ['data' => null];
  return shape_result(array_map(fn($r) => strip_cols($table, $r, $req['columns'] ?? '*'), $out), $req);
}

function do_delete(string $table, array $req, array $admin): array {
  $out = [];
  db()->beginTransaction();
  try {
    foreach (affected_rows($table, $req) as $old) {
      q('DELETE FROM ' . qi($table) . ' WHERE ' . qi(pk_of($table)) . ' = ?', [$old[pk_of($table)]]);
      after_write($table, $old, null);
      $out[] = $old;
    }
    db()->commit();
  } catch (Throwable $e) { db()->rollBack(); throw friendly_db_error($e); }
  if (empty($req['returning'])) return ['data' => null];
  return shape_result($out, $req);
}

function friendly_db_error(Throwable $e): Throwable {
  if ($e instanceof ApiError) return $e;
  if ($e instanceof PDOException) {
    $m = $e->getMessage();
    if (str_contains($m, 'Duplicate entry')) return new ApiError('That record already exists (duplicate value).', 409);
    if (str_contains($m, 'cannot be null')) { preg_match("/Column '([^']+)'/", $m, $mm); return new ApiError('Missing required field' . (isset($mm[1]) ? ': ' . $mm[1] : '') . '.', 400); }
    if (str_contains($m, 'Data too long')) return new ApiError('One of the values is too long.', 400);
  }
  return $e;
}

/* ------------------------------------------------------------------ "triggers" ------------------------------------------------------------------ */
// Ports of the Postgres defaults + triggers (token defaults, payments_before_write / payments_after_write, sites.site_id default).
function before_write(string $table, array $v, ?array $old): array {
  if ($old === null) {
    if ($table === 'contracts' && empty($v['token'])) $v['token'] = rand_hex(24);
    if ($table === 'contracts') { $v += ['deliverables' => [], 'payment_schedule' => []]; }
    if ($table === 'invoices' && empty($v['token'])) $v['token'] = rand_hex(18);
    if ($table === 'invoices') { $v += ['items' => [], 'issue_date' => sa_today()]; }
    if ($table === 'sites' && empty($v['site_id'])) $v['site_id'] = substr(str_replace('-', '', uuid4()), 0, 12);
    if ($table === 'payments' && empty($v['paid_at'])) $v['paid_at'] = now_iso();
    if ($table === 'site_scans') { $v += ['sections' => new stdClass(), 'alerts' => []]; }
    if ($table === 'recurring_invoices') { $v += ['items' => []]; }
  }
  if ($table === 'bookings') { $m = array_merge($old ?? [], $v); $v['slot_lock'] = ($m['status'] ?? 'booked') === 'cancelled' ? null : substr((string)($m['call_date'] ?? ''), 0, 10) . ' ' . ($m['call_time'] ?? ''); }
  if ($table === 'payments') {
    $m = array_merge($old ?? [], $v);
    if (empty($m['client_id'])) {
      if (!empty($m['contract_id'])) $v['client_id'] = q_val('SELECT client_id FROM contracts WHERE id = ?', [$m['contract_id']]);
      if (empty($v['client_id']) && !empty($m['invoice_id'])) $v['client_id'] = q_val('SELECT client_id FROM invoices WHERE id = ?', [$m['invoice_id']]);
      if (empty($v['client_id'])) unset($v['client_id']);
    }
    if (empty($m['contract_id']) && !empty($m['invoice_id'])) {
      $cid = q_val('SELECT contract_id FROM invoices WHERE id = ?', [$m['invoice_id']]);
      if ($cid) $v['contract_id'] = $cid;
    }
  }
  return $v;
}

function after_write(string $table, ?array $old, ?array $new): void {
  if ($table !== 'payments') return;
  $cOf = fn($r) => $r ? ($r['contract_id'] ?: q_val('SELECT contract_id FROM invoices WHERE id = ?', [$r['invoice_id'] ?? ''])) : null;
  $a = $cOf($old); $b = $cOf($new);
  if ($a) refresh_contract_payment($a);
  if ($b && $b !== $a) refresh_contract_payment($b);
}
