<?php
// A client opens a social media report with the private link from the email or WhatsApp message.
require __DIR__ . '/_boot.php';
require_once APP_DIR . '/lib/partner27.php';
require_once APP_DIR . '/lib/report27.php';
header('X-Robots-Tag: noindex, nofollow'); header('Cache-Control: private, no-store');
try {
  schema_map(); $t = (string)($_GET['t'] ?? ''); $r = preg_match('/^[a-f0-9]{36}$/', $t) ? q_one('SELECT * FROM partner_reports WHERE token = ?', [$t]) : null;
  if (!$r) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); exit('This report is not here any more. Please ask us for a new link.'); }
  $d = rp_pdf($r); header('Content-Type: application/pdf'); header('Content-Disposition: inline; filename="' . rp_file($r, pt_client($r['client_id'])) . '"'); header('Content-Length: ' . strlen($d)); echo $d;
} catch (Throwable $e) { log_error($e); http_response_code(500); header('Content-Type: text/plain; charset=utf-8'); echo 'The report could not open. Please try again.'; }
