<?php
// Finds the private app folder (one level above public_html) and loads it.
$__lc = dirname(__DIR__, 2) . '/lc-app/lib/bootstrap.php';
if (!is_file($__lc)) { http_response_code(500); header('Content-Type: application/json'); echo '{"error":"Server not configured."}'; exit; }
require $__lc;
