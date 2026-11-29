<?php
// Serves a private file (design briefs) only with a valid, unexpired signature from storage.php?action=sign.
require __DIR__ . '/_boot.php';
require_once APP_DIR . '/lib/storage.php';
try {
  $b = (string)($_GET['b'] ?? ''); $p = safe_path((string)($_GET['p'] ?? '')); $e = (int)($_GET['e'] ?? 0); $s = (string)($_GET['s'] ?? '');
  $ok = $e >= time() && hash_equals(hash_hmac('sha256', "$b|$p|$e", (string)cfg('app_secret')), $s);
  $f = $ok ? bucket_dir($b) . '/' . $p : '';
  if (!$ok || !is_file($f)) { http_response_code(404); echo 'Not found'; exit; }
  $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f) ?: 'application/octet-stream';
  header('Content-Type: ' . $mime);
  header('Content-Length: ' . filesize($f));
  header('Content-Disposition: attachment; filename="' . basename($p) . '"');
  header('X-Content-Type-Options: nosniff');
  header('Cache-Control: private, no-store');
  readfile($f);
} catch (Throwable $ex) { http_response_code(404); echo 'Not found'; }
