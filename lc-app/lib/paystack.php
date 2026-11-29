<?php
// Paystack REST wrapper + ports of the paystack-* edge functions.
declare(strict_types=1);

class PaystackError extends Exception { public int $status; public function __construct(string $m, int $s) { parent::__construct($m); $this->status = $s; } }

function paystack_key(): string { $k = (string)cfg('paystack_secret', ''); if ($k === '') throw new ApiError('Paystack secret key is not set on the server (config.php).', 500); return $k; }
function is_test_key(): bool { return str_starts_with((string)cfg('paystack_secret', ''), 'sk_test_'); }

function paystack(string $path, string $method = 'GET', ?array $body = null) {
  $ch = curl_init('https://api.paystack.co' . $path);
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 30,
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . paystack_key(), 'Content-Type: application/json']]);
  if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_SLASHES));
  $raw = curl_exec($ch);
  $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $err = curl_error($ch);
  curl_close($ch);
  if ($raw === false) throw new PaystackError('Could not reach Paystack: ' . $err, 502);
  $j = json_decode((string)$raw, true) ?: [];
  if ($status >= 400 || ($j['status'] ?? null) === false) throw new PaystackError($j['message'] ?? "Paystack error $status", $status);
  return $j['data'] ?? null;
}
function ps_not_found(Throwable $e): bool { return ($e instanceof PaystackError && $e->status === 404) || preg_match('/not found/i', $e->getMessage()); }

function contract_row(string $where, array $p): ?array { $r = q_one("SELECT * FROM contracts WHERE $where", $p); return $r ? decode_row('contracts', $r) : null; }

/* ---- paystack-init (public; the token is the secret; amount always computed here) ---- */
function fn_paystack_init(array $b): array {
  $kind = (string)($b['kind'] ?? ''); $token = (string)($b['token'] ?? '');
  $cb = (string)($b['callback_url'] ?? '');
  if ($token === '' || !in_array($kind, ['invoice', 'contract'], true)) throw new ApiError('Bad request.', 400);
  // only allow callbacks back to this website
  $site = parse_url((string)cfg('site_url'), PHP_URL_HOST); $cbHost = parse_url($cb, PHP_URL_HOST);
  if ($cb !== '' && $cbHost && strcasecmp(preg_replace('/^www\./', '', $cbHost), preg_replace('/^www\./', '', (string)$site)) !== 0) $cb = '';
  $ref = 'LCD-' . base_convert((string)(int)(microtime(true) * 1000), 10, 36) . '-' . substr(uuid4(), 0, 8);
  if ($kind === 'invoice') {
    $r = q_one("SELECT * FROM invoices WHERE token = ? AND status <> 'draft'", [$token]);
    if (!$r) throw new ApiError('Invoice not found.', 404);
    $i = decode_row('invoices', $r);
    if ($i['payment_method'] !== 'paystack') throw new ApiError('This invoice is payable by EFT.', 400);
    $bal = money2($i['total'] - $i['amount_paid']);
    if ($bal <= 0 || in_array($i['status'], ['paid', 'cancelled'], true)) throw new ApiError('Nothing left to pay on this invoice.', 400);
    if (!$i['client_email']) throw new ApiError('No client email on this invoice.', 400);
    q('UPDATE invoices SET paystack_reference = ? WHERE id = ?', [$ref, $i['id']]);
    $body = ['email' => $i['client_email'], 'amount' => cents($bal), 'currency' => 'ZAR', 'reference' => $ref,
      'metadata' => ['kind' => 'invoice', 'invoice_id' => $i['id'], 'contract_id' => $i['contract_id'], 'client_id' => $i['client_id']]];
  } else {
    $c = contract_row("token = ? AND status = 'signed'", [$token]);
    if (!$c) throw new ApiError('Contract not found or not signed yet.', 404);
    if ($c['payment_method'] !== 'paystack') throw new ApiError('This contract is payable by EFT.', 400);
    if (!$c['client_email']) throw new ApiError('No client email on this contract.', 400);
    if ($c['billing_type'] === 'recurring') {
      if (!$c['paystack_plan_code']) throw new ApiError("Subscription plan isn't ready yet. Please contact your provider.", 409);
      if (in_array($c['subscription_status'], ['active', 'non-renewing'], true)) throw new ApiError('This subscription is already active.', 409);
      $body = ['email' => $c['client_email'], 'amount' => cents($c['recurring_amount']), 'currency' => 'ZAR', 'reference' => $ref, 'plan' => $c['paystack_plan_code'],
        'metadata' => ['kind' => 'subscription', 'contract_id' => $c['id'], 'client_id' => $c['client_id']]];
    } else {
      $already = (float)q_val('SELECT COALESCE(SUM(amount),0) FROM payments WHERE contract_id = ?', [$c['id']]);
      $first = ($c['payment_schedule'] ?? [])[0] ?? null;
      $amt = (float)$c['deposit_amount'] > 0 ? (float)$c['deposit_amount'] : ($first ? (float)$first['amount'] : (float)$c['total_amount']);
      if ($already > 0) $amt = min($amt, max(0, (float)$c['total_amount'] - $already));
      if ($amt <= 0) throw new ApiError('Nothing left to pay on this contract.', 400);
      $body = ['email' => $c['client_email'], 'amount' => cents($amt), 'currency' => 'ZAR', 'reference' => $ref,
        'metadata' => ['kind' => 'contract', 'contract_id' => $c['id'], 'client_id' => $c['client_id']]];
    }
  }
  if ($cb !== '') $body['callback_url'] = $cb;
  $d = paystack('/transaction/initialize', 'POST', $body);
  return ['authorization_url' => $d['authorization_url'], 'reference' => $d['reference']];
}

/* ---- paystack-plan (admin) ---- */
function fn_paystack_plan(array $b): array {
  $c = contract_row('id = ?', [(string)($b['contract_id'] ?? '')]);
  if (!$c) throw new ApiError('Contract not found.', 404);
  if ($c['billing_type'] !== 'recurring' || !$c['billing_interval'] || !((float)$c['recurring_amount'] > 0)) throw new ApiError('Contract is not a recurring Paystack contract.', 400);
  $cents = cents($c['recurring_amount']);
  $name = mb_substr('LC Digital - ' . ($c['service_description'] ?: 'Subscription'), 0, 80);
  $key = "$name|$cents|{$c['billing_interval']}" . (is_test_key() ? '|test' : '');
  $plan = q_val('SELECT plan_code FROM paystack_plans WHERE plan_key = ?', [$key]);
  $reused = (bool)$plan;
  if (!$plan) {
    $p = paystack('/plan', 'POST', ['name' => $name, 'amount' => $cents, 'interval' => $c['billing_interval'], 'currency' => 'ZAR']);
    $plan = $p['plan_code'];
    row_insert('paystack_plans', ['plan_key' => $key, 'plan_code' => $plan, 'name' => $name, 'amount_cents' => $cents, 'interval' => $c['billing_interval']]);
  }
  q('UPDATE contracts SET paystack_plan_code = ? WHERE id = ?', [$plan, $c['id']]);
  return ['plan_code' => $plan, 'reused' => $reused];
}

/* ---- paystack-subscription (admin) ---- */
function fn_paystack_subscription(array $b, string $who): array {
  $c = contract_row('id = ?', [(string)($b['contract_id'] ?? '')]);
  if (!$c) throw new ApiError('Contract not found.', 404);
  $mode = (string)($b['mode'] ?? ''); $reason = isset($b['reason']) ? (string)$b['reason'] : null;
  $disable = fn() => paystack('/subscription/disable', 'POST', ['code' => $c['paystack_subscription_code'], 'token' => $c['paystack_email_token']]);
  if (!$c['paystack_subscription_code']) {
    q("UPDATE contracts SET subscription_status = 'cancelled' WHERE id = ?", [$c['id']]);
    audit($who, 'subscription_cancelled_local', 'contract', $c['id'], null, $reason);
    return ['ok' => true, 'status' => 'cancelled'];
  }
  if ($mode === 'immediate') {
    $disable();
    q("UPDATE contracts SET subscription_status = 'cancelled', cancel_effective_at = ? WHERE id = ?", [now_db(), $c['id']]);
    audit($who, 'subscription_cancelled_immediate', 'contract', $c['id'], null, $reason);
    return ['ok' => true, 'status' => 'cancelled'];
  }
  if ($mode === 'finalize') {
    if (!$c['cancel_effective_at'] || strtotime($c['cancel_effective_at']) > time()) throw new ApiError("Notice period hasn't ended yet.", 400);
    $disable();
    q("UPDATE contracts SET subscription_status = 'cancelled' WHERE id = ?", [$c['id']]);
    audit($who, 'subscription_cancelled_after_notice', 'contract', $c['id'], null, $reason);
    return ['ok' => true, 'status' => 'cancelled'];
  }
  $eff = gmdate('Y-m-d H:i:s', time() + ((int)$c['notice_days'] ?: 30) * 86400);
  q("UPDATE contracts SET subscription_status = 'non-renewing', notice_given_at = ?, cancel_effective_at = ? WHERE id = ?", [now_db(), $eff, $c['id']]);
  audit($who, 'subscription_notice_given', 'contract', $c['id'], ['effective' => iso_from_db($eff . '.000000')], $reason);
  return ['ok' => true, 'status' => 'non-renewing', 'cancel_effective_at' => iso_from_db($eff . '.000000')];
}

/* ---- paystack-sync (admin) ---- */
function fn_paystack_sync(array $b, string $who): array {
  $MAP = ['active' => 'active', 'non-renewing' => 'non-renewing', 'attention' => 'attention', 'cancelled' => 'cancelled', 'complete' => 'completed', 'completed' => 'completed'];
  $id = $b['contract_id'] ?? null;
  $sql = "SELECT * FROM contracts WHERE billing_type = 'recurring' AND payment_method = 'paystack'";
  $rows = $id ? q_all("$sql AND id = ?", [$id]) : q_all("$sql AND subscription_status IS NOT NULL AND subscription_status NOT IN ('cancelled','completed')");
  $RESET = "subscription_status = 'pending', paystack_subscription_code = NULL, paystack_customer_code = NULL, paystack_email_token = NULL, next_payment_date = NULL";
  $mode = is_test_key() ? 'test' : 'live';
  $results = [];
  foreach ($rows as $raw) {
    $c = decode_row('contracts', $raw);
    $r = ['contract_id' => $c['id'], 'number' => $c['contract_number'], 'before' => $c['subscription_status']];
    try {
      $planOk = !$c['paystack_plan_code'];
      if ($c['paystack_plan_code']) { try { paystack('/plan/' . rawurlencode($c['paystack_plan_code'])); $planOk = true; } catch (Throwable $e) { if (ps_not_found($e)) $planOk = false; else throw $e; } }
      $planSql = $planOk ? '' : ', paystack_plan_code = NULL';
      if ($c['paystack_subscription_code']) {
        try {
          $s = paystack('/subscription/' . rawurlencode($c['paystack_subscription_code']));
          $status = $MAP[$s['status'] ?? ''] ?? $c['subscription_status'];
          q("UPDATE contracts SET subscription_status = ?, next_payment_date = ? $planSql WHERE id = ?", [$status, !empty($s['next_payment_date']) ? ts_to_db($s['next_payment_date']) : null, $c['id']]);
          $r['after'] = $status; $r['note'] = $status === $c['subscription_status'] ? 'already in sync' : 'updated from Paystack';
        } catch (Throwable $e) {
          if (!ps_not_found($e)) throw $e;
          q("UPDATE contracts SET $RESET $planSql WHERE id = ?", [$c['id']]);
          audit($who, 'subscription_reset_not_in_paystack', 'contract', $c['id'], ['mode' => $mode, 'old_subscription' => $c['paystack_subscription_code'], 'old_status' => $c['subscription_status']]);
          $r['after'] = 'pending'; $r['note'] = "Not found in Paystack $mode mode - reset to pending";
        }
      } elseif (in_array($c['subscription_status'], ['active', 'attention', 'non-renewing'], true)) {
        q("UPDATE contracts SET $RESET $planSql WHERE id = ?", [$c['id']]);
        audit($who, 'subscription_reset_no_code', 'contract', $c['id'], ['old_status' => $c['subscription_status']]);
        $r['after'] = 'pending'; $r['note'] = 'Marked active but has no Paystack subscription - reset to pending';
      } else {
        if (!$planOk) q('UPDATE contracts SET paystack_plan_code = NULL WHERE id = ?', [$c['id']]);
        $r['after'] = $c['subscription_status']; $r['note'] = $planOk ? 'waiting for first payment' : 'plan was not in Paystack - cleared, recreate it';
      }
    } catch (Throwable $e) { $r['error'] = $e->getMessage(); $r['after'] = $c['subscription_status']; }
    $results[] = $r;
  }
  return ['mode' => $mode, 'checked' => count($results), 'results' => $results];
}

/* ---- paystack-retry (cron or admin; admins get a dry run unless dry:false) ---- */
function fn_paystack_retry(array $b, string $actor): array {
  $RETRY_DAYS = [1, 3, 5, 7, 10, 14]; $MAX_DAYS = 14; $DAY = 86400;
  $dry = $actor === 'cron' ? false : (($b['dry'] ?? true) !== false);
  $run = uuid4(); $mode = is_test_key() ? 'test' : 'live'; $results = [];
  $log = function (?array $c, string $action, array $x = []) use ($run, $dry, $actor, $mode, &$results) {
    row_insert('payment_retry_log', ['run_id' => $run, 'run_at' => now_iso(), 'dry' => $dry, 'subscription_code' => $c['paystack_subscription_code'] ?? null,
      'customer_email' => $c['client_email'] ?? null, 'action' => $action, 'day_count' => $x['day'] ?? null, 'amount_cents' => $x['cents'] ?? null,
      'detail' => array_merge(['contract' => $c['contract_number'] ?? null, 'actor' => $actor, 'mode' => $mode], (array)($x['detail'] ?? []))]);
    $results[] = ['contract' => $c['contract_number'] ?? null, 'client' => $c['client_name'] ?? null, 'action' => $action, 'day' => $x['day'] ?? null,
      'amount' => isset($x['cents']) ? $x['cents'] / 100 : null, 'detail' => $x['detail'] ?? null];
  };
  $rows = q_all("SELECT * FROM contracts WHERE billing_type = 'recurring' AND payment_method = 'paystack' AND subscription_status = 'attention' AND paystack_subscription_code IS NOT NULL");
  foreach ($rows as $raw) {
    $c = decode_row('contracts', $raw);
    try {
      $cents = cents($c['recurring_amount']);
      $fails = q_all("SELECT created_at FROM paystack_events WHERE event = 'invoice.payment_failed' AND subscription_code = ? ORDER BY created_at ASC", [$c['paystack_subscription_code']]);
      $last = q_one('SELECT paid_at, is_test, raw FROM payments WHERE contract_id = ? ORDER BY paid_at DESC LIMIT 1', [$c['id']]);
      $lastPaid = $last ? strtotime($last['paid_at'] . ' UTC') : null;
      $failures = array_values(array_filter($fails, fn($e) => !$lastPaid || strtotime($e['created_at'] . ' UTC') > $lastPaid));
      if (!$failures) { $log($c, 'skipped_no_failure_event', ['cents' => $cents]); continue; }
      $firstFail = strtotime($failures[0]['created_at'] . ' UTC');
      $day = (int)floor((time() - $firstFail) / $DAY);
      $acted = q_all('SELECT action, run_at FROM payment_retry_log WHERE subscription_code = ? AND dry = 0 AND run_at >= ?', [$c['paystack_subscription_code'], gmdate('Y-m-d H:i:s', $firstFail)]);
      $attempts = array_filter($acted, fn($a) => in_array($a['action'], ['retry_charged', 'retry_failed'], true));
      $requestSent = (bool)array_filter($acted, fn($a) => $a['action'] === 'payment_request_sent');
      $startToday = strtotime(gmdate('Y-m-d') . ' 00:00:00 UTC');
      if (array_filter($acted, fn($a) => strtotime($a['run_at'] . ' UTC') >= $startToday && $a['action'] !== 'summary')) { $log($c, 'skipped_already_tried_today', ['day' => $day, 'cents' => $cents]); continue; }
      if ($day < 1) { $log($c, 'skipped_too_early', ['day' => $day, 'cents' => $cents]); continue; }
      if ($day > $MAX_DAYS) {
        if ($requestSent) { $log($c, 'skipped_payment_request_already_sent', ['day' => $day, 'cents' => $cents]); continue; }
        if (!$c['paystack_customer_code']) { $log($c, 'skipped_no_customer_code', ['day' => $day, 'cents' => $cents]); continue; }
        if ($dry) { $log($c, 'payment_request_sent', ['day' => $day, 'cents' => $cents, 'detail' => ['would' => true]]); continue; }
        $due = gmdate('Y-m-d', time() + 7 * $DAY);
        $pr = paystack('/paymentrequest', 'POST', ['customer' => $c['paystack_customer_code'], 'amount' => $cents, 'currency' => 'ZAR', 'due_date' => $due, 'send_notification' => true,
          'description' => trim(($c['service_description'] ?: 'Subscription') . ' - overdue payment (' . ($c['contract_number'] ?? '') . ')')]);
        $log($c, 'payment_request_sent', ['day' => $day, 'cents' => $cents, 'detail' => ['request_code' => $pr['request_code'] ?? null, 'due' => $due]]);
        continue;
      }
      $dueCount = count(array_filter($RETRY_DAYS, fn($d) => $d <= $day));
      if (count($attempts) >= $dueCount) { $log($c, 'skipped_not_due_yet', ['day' => $day, 'cents' => $cents, 'detail' => ['attempts' => count($attempts)]]); continue; }
      $rawPay = $last ? json_decode((string)$last['raw'], true) : null;
      $auth = $rawPay['data']['authorization'] ?? null;
      if (empty($auth['authorization_code']) || ($auth['reusable'] ?? null) === false) { $log($c, 'skipped_no_authorization', ['day' => $day, 'cents' => $cents]); continue; }
      if ($last && (bool)$last['is_test'] !== is_test_key()) { $log($c, 'skipped_mode_mismatch', ['day' => $day, 'cents' => $cents, 'detail' => ['payment_was_test' => (bool)$last['is_test']]]); continue; }
      if (!$c['client_email']) { $log($c, 'skipped_no_email', ['day' => $day, 'cents' => $cents]); continue; }
      if ($dry) { $log($c, 'retry_charged', ['day' => $day, 'cents' => $cents, 'detail' => ['would' => true, 'attempt' => count($attempts) + 1]]); continue; }
      try {
        $ch = paystack('/transaction/charge_authorization', 'POST', ['email' => $c['client_email'], 'amount' => $cents, 'currency' => 'ZAR', 'authorization_code' => $auth['authorization_code'],
          'reference' => 'RTRY-' . base_convert((string)(int)(microtime(true) * 1000), 10, 36) . '-' . substr(uuid4(), 0, 6),
          'metadata' => ['kind' => 'subscription', 'retry' => true, 'contract_id' => $c['id'], 'client_id' => $c['client_id']]]);
        if (($ch['status'] ?? '') === 'success') $log($c, 'retry_charged', ['day' => $day, 'cents' => $cents, 'detail' => ['reference' => $ch['reference'] ?? null]]);
        else $log($c, 'retry_failed', ['day' => $day, 'cents' => $cents, 'detail' => ['status' => $ch['status'] ?? null, 'gateway' => $ch['gateway_response'] ?? null]]);
      } catch (Throwable $e) { $log($c, 'retry_failed', ['day' => $day, 'cents' => $cents, 'detail' => ['error' => $e->getMessage()]]); }
    } catch (Throwable $e) { $log($c, 'retry_failed', ['detail' => ['error' => $e->getMessage()]]); }
  }
  $log(null, 'summary', ['detail' => ['checked' => count($rows), 'dry' => $dry]]);
  return ['run_id' => $run, 'dry' => $dry, 'mode' => $mode, 'checked' => count($rows), 'results' => $results];
}

/* ---- paystack-webhook ---- */
function paystack_webhook(string $raw, string $sig): array {
  if ($sig === '' || !hash_equals(hash_hmac('sha512', $raw, paystack_key()), $sig)) throw new ApiError('bad signature', 401);
  $ev = json_decode($raw, true) ?: [];
  $d = $ev['data'] ?? [];
  $subCode = $d['subscription_code'] ?? ($d['subscription']['subscription_code'] ?? null);
  row_insert('paystack_events', ['event' => (string)($ev['event'] ?? 'unknown'), 'reference' => $d['reference'] ?? null, 'subscription_code' => $subCode,
    'customer_email' => $d['customer']['email'] ?? null, 'payload' => $ev]);
  $test = is_test_key();
  switch ($ev['event'] ?? '') {
    case 'charge.success':
      $m = is_array($d['metadata'] ?? null) ? $d['metadata'] : [];
      $amount = (float)$d['amount'] / 100;
      $contractId = $m['contract_id'] ?? null; $clientId = $m['client_id'] ?? null;
      if (!$contractId && !empty($d['plan']['plan_code']) && !empty($d['customer']['customer_code'])) {
        $c = q_one('SELECT id, client_id FROM contracts WHERE paystack_customer_code = ? AND paystack_plan_code = ? LIMIT 1', [$d['customer']['customer_code'], $d['plan']['plan_code']]);
        $contractId = $c['id'] ?? null; $clientId = $c['client_id'] ?? null;
      }
      // only link to rows that really exist
      if ($contractId && !q_val('SELECT 1 FROM contracts WHERE id = ?', [$contractId])) $contractId = null;
      $invoiceId = !empty($m['invoice_id']) && q_val('SELECT 1 FROM invoices WHERE id = ?', [$m['invoice_id']]) ? $m['invoice_id'] : null;
      if (q_val('SELECT 1 FROM payments WHERE reference = ?', [$d['reference'] ?? ''])) break;
      $receipt = next_doc_number('receipt');
      $v = before_write('payments', ['invoice_id' => $invoiceId, 'contract_id' => $contractId, 'client_id' => $clientId, 'reference' => $d['reference'] ?? null,
        'amount' => $amount, 'currency' => $d['currency'] ?? 'ZAR', 'method' => 'paystack', 'channel' => $d['channel'] ?? null,
        'paid_at' => $d['paid_at'] ?? now_iso(), 'receipt_number' => $receipt, 'raw' => $ev, 'is_test' => $test], null);
      $p = row_insert('payments', $v);
      try {
        $cust = $d['customer'] ?? [];
        $full = trim(($cust['first_name'] ?? '') . ' ' . ($cust['last_name'] ?? '')) ?: null;
        $cid = ensure_client($full, $cust['email'] ?? null, $cust['phone'] ?? null, null, null, null, $clientId);
        if ($cid) {
          q('UPDATE payments SET client_id = ? WHERE reference = ? AND client_id IS NULL', [$cid, $d['reference']]);
          if ($contractId) q('UPDATE contracts SET client_id = ? WHERE id = ? AND client_id IS NULL', [$cid, $contractId]);
          if ($invoiceId) q('UPDATE invoices SET client_id = ? WHERE id = ? AND client_id IS NULL', [$cid, $invoiceId]);
        }
      } catch (Throwable $e) { log_error($e); }
      if ($invoiceId) {
        $inv = q_one('SELECT total, amount_paid FROM invoices WHERE id = ?', [$invoiceId]);
        if ($inv) { $paid = money2((float)$inv['amount_paid'] + $amount); q('UPDATE invoices SET amount_paid = ?, status = ?, updated_at = ? WHERE id = ?', [$paid, $paid >= (float)$inv['total'] ? 'paid' : 'partially_paid', now_db(), $invoiceId]); }
      }
      if ($contractId) q("UPDATE contracts SET subscription_status = 'active', paystack_customer_code = ? WHERE id = ? AND billing_type = 'recurring' AND subscription_status IN ('pending','attention')", [$d['customer']['customer_code'] ?? null, $contractId]);
      after_write('payments', null, $p);
      break;
    case 'subscription.create':
      $c = q_one("SELECT id FROM contracts WHERE paystack_plan_code = ? AND client_email = ? AND subscription_status IN ('pending','attention') ORDER BY signed_at DESC LIMIT 1", [$d['plan']['plan_code'] ?? '', $d['customer']['email'] ?? '']);
      if ($c) q("UPDATE contracts SET paystack_subscription_code = ?, paystack_customer_code = ?, paystack_email_token = ?, subscription_status = 'active', next_payment_date = ? WHERE id = ?",
        [$d['subscription_code'] ?? null, $d['customer']['customer_code'] ?? null, $d['email_token'] ?? null, !empty($d['next_payment_date']) ? ts_to_db($d['next_payment_date']) : null, $c['id']]);
      break;
    case 'invoice.create': case 'invoice.update':
      if ($subCode && !empty($d['next_payment_date'])) q('UPDATE contracts SET next_payment_date = ? WHERE paystack_subscription_code = ?', [ts_to_db($d['next_payment_date']), $subCode]);
      break;
    case 'invoice.payment_failed':
      if ($subCode) {
        q("UPDATE contracts SET subscription_status = 'attention' WHERE paystack_subscription_code = ?", [$subCode]);
        try { require_once __DIR__ . '/alerts.php'; fn_billing_alerts([], 'system'); } catch (Throwable $e) { log_error($e); }
      }
      break;
    case 'subscription.not_renew':
      if ($subCode) q("UPDATE contracts SET subscription_status = 'non-renewing' WHERE paystack_subscription_code = ? AND subscription_status <> 'cancelled'", [$subCode]);
      break;
    case 'subscription.disable':
      if ($subCode) q("UPDATE contracts SET subscription_status = 'cancelled' WHERE paystack_subscription_code = ?", [$subCode]);
      break;
  }
  return ['ok' => true];
}
