<?php
// Shared bootstrap for every API endpoint and cron job.
declare(strict_types=1);

define('APP_DIR', dirname(__DIR__));

$GLOBALS['LC_CONFIG'] = (function () {
  $f = APP_DIR . '/config.php';
  if (!is_file($f)) { http_response_code(500); header('Content-Type: application/json'); echo '{"error":"Server not configured (config.php missing)."}'; exit; }
  return require $f;
})();

function cfg(string $k, $default = null) { return $GLOBALS['LC_CONFIG'][$k] ?? $default; }

date_default_timezone_set('UTC');
ini_set('display_errors', '0');
error_reporting(E_ALL);
set_error_handler(function ($sev, $msg, $file, $line) {
  if (!(error_reporting() & $sev)) return false;
  throw new ErrorException($msg, 0, $sev, $file, $line);
});

/* ------------------------------------------------------------------ errors ------------------------------------------------------------------ */
class ApiError extends Exception {
  public int $status;
  public function __construct(string $msg, int $status = 400) { parent::__construct($msg); $this->status = $status; }
}

function log_error(Throwable $e): void {
  $line = '[' . gmdate('c') . '] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
  @file_put_contents(APP_DIR . '/cache/error.log', $line, FILE_APPEND | LOCK_EX);
}

/* ------------------------------------------------------------------ db ------------------------------------------------------------------ */
function db(): PDO {
  static $pdo = null;
  if ($pdo) return $pdo;
  $pdo = new PDO(
    'mysql:host=' . cfg('db_host', 'localhost') . ';dbname=' . cfg('db_name') . ';charset=utf8mb4',
    cfg('db_user'), cfg('db_pass'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_STRINGIFY_FETCHES => false]
  );
  $pdo->exec("SET time_zone = '+00:00'");
  return $pdo;
}

function q(string $sql, array $params = []): PDOStatement {
  $st = db()->prepare($sql);
  $st->execute($params);
  return $st;
}
function q_all(string $sql, array $p = []): array { return q($sql, $p)->fetchAll(); }
function q_one(string $sql, array $p = []): ?array { $r = q($sql, $p)->fetch(); return $r === false ? null : $r; }
function q_val(string $sql, array $p = []) { $r = q($sql, $p)->fetchColumn(); return $r === false ? null : $r; }

/* ------------------------------------------------------------------ ids & time ------------------------------------------------------------------ */
function uuid4(): string {
  $b = random_bytes(16);
  $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
  $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
  return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}
function rand_hex(int $bytes): string { return bin2hex(random_bytes($bytes)); }
function now_db(): string { return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u'); }
function now_iso(): string { return iso_from_db(now_db()); }
function iso_from_db(?string $v): ?string {
  if ($v === null || $v === '') return null;
  $d = DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $v, new DateTimeZone('UTC')) ?: new DateTimeImmutable($v, new DateTimeZone('UTC'));
  return $d->format('Y-m-d\TH:i:s.uP');
}
/** Accepts ISO strings ("2026-11-11T10:00:00Z", "+02:00", dates) and returns a UTC DATETIME string for MySQL. */
function ts_to_db($v): ?string {
  if ($v === null || $v === '') return null;
  try { $d = new DateTimeImmutable((string)$v, new DateTimeZone('UTC')); }
  catch (Throwable $e) { throw new ApiError('Invalid date/time value.'); }
  return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
}
function sa_today(): string { return (new DateTimeImmutable('now', new DateTimeZone(cfg('timezone', 'Africa/Johannesburg'))))->format('Y-m-d'); }

/* ------------------------------------------------------------------ http ------------------------------------------------------------------ */
function json_out($data, int $status = 200): void {
  http_response_code($status);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
}
function body_raw(): string { static $raw = null; if ($raw === null) $raw = (string)file_get_contents('php://input'); return $raw; }
function body_json(int $max = 2_000_000): array {
  $raw = body_raw();
  if (strlen($raw) > $max) throw new ApiError('Request too large.', 413);
  if ($raw === '') return [];
  $j = json_decode($raw, true);
  if (!is_array($j)) throw new ApiError('Invalid JSON body.');
  return $j;
}
function client_ip(): string {
  // Behind Cloudflare the real visitor IP is in CF-Connecting-IP; only trust it if the request really came via Cloudflare.
  $remote = $_SERVER['REMOTE_ADDR'] ?? '';
  if (!empty($_SERVER['HTTP_CF_CONNECTING_IP']) && is_cloudflare_ip($remote)) return (string)$_SERVER['HTTP_CF_CONNECTING_IP'];
  return $remote;
}
function is_cloudflare_ip(string $ip): bool {
  $ranges = ['173.245.48.0/20','103.21.244.0/22','103.22.200.0/22','103.31.4.0/22','141.101.64.0/18','108.162.192.0/18','190.93.240.0/20','188.114.96.0/20','197.234.240.0/22','198.41.128.0/17','162.158.0.0/15','104.16.0.0/13','104.24.0.0/14','172.64.0.0/13','131.0.72.0/22'];
  if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return str_starts_with($ip, '2400:cb00') || str_starts_with($ip, '2606:4700') || str_starts_with($ip, '2803:f800') || str_starts_with($ip, '2405:b500') || str_starts_with($ip, '2405:8100') || str_starts_with($ip, '2a06:98c0') || str_starts_with($ip, '2c0f:f248');
  $n = ip2long($ip);
  foreach ($ranges as $r) { [$net, $bits] = explode('/', $r); $mask = -1 << (32 - (int)$bits); if (($n & $mask) === (ip2long($net) & $mask)) return true; }
  return false;
}
function user_agent(): string { return substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 400); }

/** Same-site API requests must carry X-LC-Request (custom header → browsers can't forge it cross-site without CORS, which we never grant). */
function require_same_site(): void {
  if (($_SERVER['HTTP_X_LC_REQUEST'] ?? '') !== '1') throw new ApiError('Bad request.', 403);
  $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
  if ($origin !== '') {
    $host = parse_url($origin, PHP_URL_HOST) ?: '';
    $mine = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $mine = preg_replace('/:\d+$/', '', $mine);
    if (strtolower($host) !== $mine) throw new ApiError('Bad origin.', 403);
  }
}

/** Run an endpoint with uniform error handling. */
function api(callable $fn): void {
  header('X-Content-Type-Options: nosniff');
  header('Referrer-Policy: strict-origin-when-cross-origin');
  try {
    $out = $fn();
    if ($out !== null) json_out($out);
  } catch (ApiError $e) {
    json_out(['error' => $e->getMessage()], $e->status);
  } catch (Throwable $e) {
    log_error($e);
    json_out(['error' => 'Something went wrong on the server.'], 500);
  }
}

/* ------------------------------------------------------------------ rate limiting ------------------------------------------------------------------ */
/** Returns true if the bucket is over its limit. Fixed window. */
function rate_limited(string $bucket, int $limit, int $windowSec): bool {
  $now = now_db();
  $row = q_one('SELECT hits, window_start FROM rate_limits WHERE bucket = ?', [$bucket]);
  if (!$row || strtotime($row['window_start'] . ' UTC') < time() - $windowSec) {
    q('INSERT INTO rate_limits (bucket, hits, window_start) VALUES (?, 1, ?) ON DUPLICATE KEY UPDATE hits = 1, window_start = VALUES(window_start)', [$bucket, $now]);
    return false;
  }
  q('UPDATE rate_limits SET hits = hits + 1 WHERE bucket = ?', [$bucket]);
  return ((int)$row['hits'] + 1) > $limit;
}

/* ------------------------------------------------------------------ misc ------------------------------------------------------------------ */
function long_date(?string $d): string { return $d ? (new DateTimeImmutable(substr($d, 0, 10)))->format('j F Y') : '-'; }
function money2($n): float { return round((float)$n + 0.0, 2); }
/**
 * What the client must pay on an invoice right now. The ONE rule used by the PDF, email, client page, Paystack and alerts
 * (invoiceDue() in js/billing-common.js mirrors it). A deposit counts only when it is less than the total.
 */
function invoice_due(array $i): array {
  $total = money2($i['total'] ?? 0); $paid = money2($i['amount_paid'] ?? 0); $dep = money2($i['deposit_amount'] ?? 0);
  if ($dep <= 0 || $dep >= $total) $dep = 0.0;
  $bal = max(0.0, money2($total - $paid));
  $isDep = $dep > 0 && $paid + 0.005 < $dep;
  $now = $isDep ? money2($dep - $paid) : $bal;
  return ['total' => $total, 'paid' => $paid, 'deposit' => $dep, 'balance' => $bal, 'is_deposit' => $isDep, 'now' => $now, 'later' => money2($bal - $now)];
}
function cents($n): int { return (int)round((float)$n * 100); }
function audit(string $actor, string $action, string $type, string $id, $detail = null, ?string $reason = null): void {
  q('INSERT INTO admin_audit (id, actor, action, target_type, target_id, reason, detail, created_at) VALUES (?,?,?,?,?,?,?,?)',
    [uuid4(), $actor, $action, $type, $id, $reason, $detail === null ? null : json_encode($detail, JSON_UNESCAPED_SLASHES), now_db()]);
}
function h($s): string { return htmlspecialchars((string)($s ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/auth.php';
