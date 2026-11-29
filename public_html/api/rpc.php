<?php
require __DIR__ . '/_boot.php';
require_once APP_DIR . '/lib/data.php';
api(function () {
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new ApiError('Method not allowed.', 405);
  require_same_site();
  $b = body_json(3_000_000);
  $fn = (string)($b['fn'] ?? ''); $a = (array)($b['args'] ?? []);
  $s = fn($k) => isset($a[$k]) && $a[$k] !== null ? (string)$a[$k] : null;
  switch ($fn) {
    // ---- public (the token is the secret) ----
    case 'get_contract_public':
      if (rate_limited('tok:' . client_ip(), 60, 600)) throw new ApiError('Too many requests.', 429);
      return ['data' => get_contract_public((string)$s('p_token'))];
    case 'get_invoice_public':
      if (rate_limited('tok:' . client_ip(), 60, 600)) throw new ApiError('Too many requests.', 429);
      return ['data' => get_invoice_public((string)$s('p_token'))];
    case 'sign_contract_v2':
      if (rate_limited('sign:' . client_ip(), 10, 600)) throw new ApiError('Too many attempts. Please wait a few minutes.', 429);
      return ['data' => sign_contract_v2($a)];
    case 'verify_contract':
      return ['data' => verify_contract((string)$s('p_hash'))];
  }
  // ---- admin only ----
  require_admin();
  switch ($fn) {
    case 'next_doc_number': return ['data' => next_doc_number((string)$s('p_kind'))];
    case 'ensure_client': return ['data' => ensure_client($s('p_name'), $s('p_email'), $s('p_phone'), $s('p_company'), $s('p_address'), $s('p_id_no'), $s('p_prefer'))];
    case 'refresh_contract_payment': refresh_contract_payment($s('p_contract')); return ['data' => null];
    case 'analytics_summary': return ['data' => analytics_summary((string)$s('p_site'), (string)$s('p_from'), (string)$s('p_to'), (string)($s('p_bucket') ?? 'day'))];
    case 'payments_cron_status': return ['data' => payments_cron_status()];
  }
  throw new ApiError('Unknown function.', 404);
});
