<?php
// Paystack → us. Authenticity is proven by the x-paystack-signature HMAC-SHA512 of the raw body.
require __DIR__ . '/_boot.php';
require_once APP_DIR . '/lib/data.php';
require_once APP_DIR . '/lib/paystack.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }
$raw = body_raw();
try {
  if (strlen($raw) > 1_000_000) throw new ApiError('too large', 413);
  json_out(paystack_webhook($raw, (string)($_SERVER['HTTP_X_PAYSTACK_SIGNATURE'] ?? '')));
} catch (ApiError $e) {
  http_response_code($e->status); echo $e->getMessage();
} catch (Throwable $e) {
  log_error($e);
  json_out(['error' => 'handler failed'], 500); // Paystack will retry
}
