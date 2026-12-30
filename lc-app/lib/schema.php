<?php
// Column type map, read from INFORMATION_SCHEMA and cached. Used to convert between JSON (API) and MySQL values.
declare(strict_types=1);

/** @return array<string, array<string,string>>  table => [column => type] where type ∈ uuid,text,int,num,bool,json,array,ts,date */
function schema_map(bool $refresh = false): array {
  $m = schema_map_raw($refresh);
  if (isset($m['contracts']) && !isset($m['contracts']['payment_failed_at']) && !db()->inTransaction()) { upgrade_contracts_table(); $m = schema_map_raw(true); }
  if ($m && !isset($m['push_subs']) && !db()->inTransaction()) { require_once __DIR__ . '/upgrade27.php'; upgrade_2027(); $m = schema_map_raw(true); }
  if ($m && !isset($m['plan_items']) && !db()->inTransaction()) { require_once __DIR__ . '/plan27.php'; upgrade_plan(); $m = schema_map_raw(true); }
  if ($m && !isset($m['replies']) && !db()->inTransaction()) { require_once __DIR__ . '/replies27.php'; upgrade_replies(); $m = schema_map_raw(true); }
  if ($m && !isset($m['bank_tx']) && !db()->inTransaction()) { require_once __DIR__ . '/books27.php'; upgrade_books(); $m = schema_map_raw(true); }
  if ($m && !isset($m['bank_tx']['payment_id']) && isset($m['bank_tx']) && !db()->inTransaction()) { require_once __DIR__ . '/books27.php'; upgrade_books2(); $m = schema_map_raw(true); }
  if ($m && isset($m['bank_tx']) && !isset($m['bank_tx']['slip']) && !db()->inTransaction()) { require_once __DIR__ . '/books28.php'; upgrade_books3(); $m = schema_map_raw(true); }
  if ($m && !isset($m['bk_bookings']) && !db()->inTransaction()) { require_once __DIR__ . '/shops27.php'; upgrade_shops(); $m = schema_map_raw(true); }
  if ($m && isset($m['bank_tx']) && !isset($m['bank_tx']['auto']) && !db()->inTransaction()) { require_once __DIR__ . '/books29.php'; upgrade_books4(); $m = schema_map_raw(true); }
  if ($m && isset($m['bank_tx']) && !isset($m['bank_tx']['plan_for']) && !db()->inTransaction()) { require_once __DIR__ . '/share27.php'; upgrade_books5(); $m = schema_map_raw(true); }
  if ($m && !isset($m['viewers']) && !db()->inTransaction()) { require_once __DIR__ . '/viewers27.php'; upgrade_viewers(); $m = schema_map_raw(true); }
  if ($m && isset($m['bank_tx']) && !isset($m['bank_tx']['ask_who']) && !db()->inTransaction()) { require_once __DIR__ . '/viewers27.php'; upgrade_viewers2(); $m = schema_map_raw(true); }
  if ($m && isset($m['portfolios']) && !isset($m['portfolios']['is_sample']) && !db()->inTransaction()) { require_once __DIR__ . '/work27.php'; upgrade_work(); $m = schema_map_raw(true); }
  if ($m && isset($m['portfolios']['is_sample']) && !isset($m['portfolios']['batch']) && !db()->inTransaction()) { require_once __DIR__ . '/work27.php'; upgrade_work2(); $m = schema_map_raw(true); }
  if ($m && isset($m['portfolios']['batch']) && !isset($m['portfolios']['hidden']) && !db()->inTransaction()) { require_once __DIR__ . '/work27.php'; upgrade_work3(); $m = schema_map_raw(true); }
  if ($m && isset($m['bank_tx']) && !isset($m['partners']) && !db()->inTransaction()) { require_once __DIR__ . '/partner27.php'; upgrade_partner(); $m = schema_map_raw(true); }
  if ($m && isset($m['partner_clients']) && !isset($m['partner_clients']['pay_by']) && !db()->inTransaction()) { require_once __DIR__ . '/partner27.php'; upgrade_partner2(); $m = schema_map_raw(true); }
  if ($m && isset($m['partner_clients']) && !isset($m['partner_clients']['split_on']) && !db()->inTransaction()) { require_once __DIR__ . '/partner27.php'; upgrade_partner3(); $m = schema_map_raw(true); }
  if ($m && isset($m['partner_clients']) && !isset($m['partner_reports']) && !db()->inTransaction()) { require_once __DIR__ . '/report27.php'; upgrade_reports(); $m = schema_map_raw(true); }
  return $m;
}

/** Adds the columns for imported Paystack subscriptions. Runs once, by itself, after the update is deployed. */
function upgrade_contracts_table(): void {
  foreach (['source VARCHAR(30) NULL', 'auto_retry TINYINT(1) NOT NULL DEFAULT 1', 'payment_failed_at DATETIME(6) NULL'] as $col) {
    try { db()->exec("ALTER TABLE contracts ADD COLUMN $col"); }
    catch (PDOException $e) { if (($e->errorInfo[1] ?? 0) !== 1060) throw $e; }   // 1060 = already there
  }
}

function schema_map_raw(bool $refresh): array {
  static $map = null;
  if ($map !== null && !$refresh) return $map;
  $cache = APP_DIR . '/cache/schema.json';
  if (!$refresh && is_file($cache) && filemtime($cache) > time() - 3600) {
    $map = json_decode((string)file_get_contents($cache), true);
    if (is_array($map)) return $map;
  }
  $rows = q_all('SELECT TABLE_NAME t, COLUMN_NAME c, DATA_TYPE d, COLUMN_TYPE ct, COLUMN_COMMENT cm FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION');
  $map = [];
  foreach ($rows as $r) {
    $d = strtolower($r['d']); $ct = strtolower($r['ct']); $cm = strtolower(trim($r['cm']));
    $type = 'text';
    if ($cm === 'json') $type = 'json';
    elseif ($cm === 'array') $type = 'array';
    elseif ($ct === 'tinyint(1)') $type = 'bool';
    elseif (in_array($d, ['int', 'bigint', 'smallint', 'mediumint', 'tinyint'], true)) $type = 'int';
    elseif (in_array($d, ['decimal', 'float', 'double'], true)) $type = 'num';
    elseif ($d === 'datetime' || $d === 'timestamp') $type = 'ts';
    elseif ($d === 'date') $type = 'date';
    $map[$r['t']][$r['c']] = $type;
  }
  @file_put_contents($cache, json_encode($map), LOCK_EX);
  return $map;
}

function table_cols(string $table): array {
  $m = schema_map();
  if (!isset($m[$table])) throw new ApiError("Unknown table: $table", 400);
  return $m[$table];
}

/** MySQL row → API (JSON-friendly) row */
function decode_row(string $table, array $row): array {
  $cols = table_cols($table);
  foreach ($row as $k => $v) {
    $t = $cols[$k] ?? 'text';
    if ($v === null) continue;
    switch ($t) {
      case 'bool': $row[$k] = (bool)(int)$v; break;
      case 'int': $row[$k] = (int)$v; break;
      case 'num': $row[$k] = (float)$v; break;
      case 'json': case 'array': $d = json_decode((string)$v, true); $row[$k] = ($d === null && $v !== 'null') ? $v : $d; break;
      case 'ts': $row[$k] = iso_from_db((string)$v); break;
      case 'date': $row[$k] = substr((string)$v, 0, 10); break;
    }
  }
  return $row;
}
function decode_rows(string $table, array $rows): array { return array_map(fn($r) => decode_row($table, $r), $rows); }

/** API value → MySQL value for one column */
function encode_val(string $table, string $col, $v) {
  $t = table_cols($table)[$col] ?? null;
  if ($t === null) throw new ApiError("Unknown column $table.$col", 400);
  if ($v === null) return null;
  switch ($t) {
    case 'bool': return ($v === true || $v === 1 || $v === '1' || $v === 'true') ? 1 : 0;
    case 'int': if (!is_numeric($v)) throw new ApiError("$col must be a number."); return (int)$v;
    case 'num': if ($v === '') return null; if (!is_numeric($v)) throw new ApiError("$col must be a number."); return (string)$v;
    case 'json': case 'array': return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    case 'ts': return ts_to_db($v);
    case 'date': if ($v === '') return null; $s = substr((string)$v, 0, 10); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) throw new ApiError("$col must be a date."); return $s;
    default: return is_scalar($v) ? (string)$v : json_encode($v);
  }
}

function qi(string $ident): string {
  if (!preg_match('/^[a-z_][a-z0-9_]*$/i', $ident)) throw new ApiError('Bad identifier.', 400);
  return '`' . $ident . '`';
}

/** Insert one row; fills id / created_at / updated_at defaults. Returns the decoded stored row. */
function row_insert(string $table, array $vals): array {
  $cols = table_cols($table);
  if (isset($cols['id']) && $cols['id'] === 'text' && empty($vals['id'])) $vals['id'] = uuid4();
  if (isset($cols['created_at']) && !array_key_exists('created_at', $vals)) $vals['created_at'] = now_iso();
  if (isset($cols['updated_at']) && !array_key_exists('updated_at', $vals)) $vals['updated_at'] = now_iso();
  $names = []; $ph = []; $params = [];
  foreach ($vals as $k => $v) { if (!isset($cols[$k])) throw new ApiError("Unknown column $table.$k", 400); $names[] = qi($k); $ph[] = '?'; $params[] = encode_val($table, $k, $v); }
  q('INSERT INTO ' . qi($table) . ' (' . implode(',', $names) . ') VALUES (' . implode(',', $ph) . ')', $params);
  $id = $vals['id'] ?? db()->lastInsertId();
  $key = isset($cols['id']) ? 'id' : array_key_first($vals);
  $r = q_one('SELECT * FROM ' . qi($table) . ' WHERE ' . qi($key) . ' = ?', [$key === 'id' ? $id : $vals[$key]]);
  return $r ? decode_row($table, $r) : $vals;
}

/** Update rows matching simple equality conditions. */
function row_update(string $table, array $vals, array $where): int {
  $cols = table_cols($table);
  if (isset($cols['updated_at']) && !array_key_exists('updated_at', $vals)) $vals['updated_at'] = now_iso();
  $set = []; $params = [];
  foreach ($vals as $k => $v) { $set[] = qi($k) . ' = ?'; $params[] = encode_val($table, $k, $v); }
  $w = [];
  foreach ($where as $k => $v) { if ($v === null) $w[] = qi($k) . ' IS NULL'; else { $w[] = qi($k) . ' = ?'; $params[] = encode_val($table, $k, $v); } }
  if (!$w) throw new ApiError('Refusing to update without conditions.', 400);
  return q('UPDATE ' . qi($table) . ' SET ' . implode(', ', $set) . ' WHERE ' . implode(' AND ', $w), $params)->rowCount();
}
