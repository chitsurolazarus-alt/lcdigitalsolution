<?php
// Paystack REST wrapper + ports of the paystack-* edge functions.
declare(strict_types=1);

require_once __DIR__ . '/paystack_retry.php';   // import + retries

class PaystackError extends Exception { public int $status; public function __construct(string $m, int $s) { parent::__construct($m); $this->status = $s; } }

function paystack_key(): string { $k = (string)cfg('paystack_secret', ''); if ($k === '') throw new ApiError('Paystack secret key is not set on the server (config.php).', 500); return $k; }
function is_test_key(): bool { return str_starts_with((string)cfg('paystack_secret', ''), 'sk_test_'); }

function paystack(string $path, string $method = 'GET', ?array $body = null) {
  $ch = curl_init(cfg('paystack_api', 'https://api.paystack.co') . $path);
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
    $due = invoice_due($i);
    $bal = ($b['pay'] ?? '') === 'full' ? $due['balance'] : $due['now'];   // deposit first, unless the client chose to pay everything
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
    if (!empty($c['card_from']) && substr((string)$c['card_from'], 0, 10) > sa_today()) throw new ApiError('The card payments start on ' . (new DateTimeImmutable(substr((string)$c['card_from'], 0, 10)))->format('j F Y') . '. The first month is paid by EFT.', 409);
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
  schema_map();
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
          $status = sub_status($s) ?? $c['subscription_status']; $failedAt = sub_failed_at($s);
          // Paystack keeps saying "attention" until the next billing date, even after a retry collected the money
          if ($status === 'attention' && $failedAt && q_val('SELECT 1 FROM payments WHERE contract_id = ? AND paid_at > ?', [$c['id'], ts_to_db($failedAt)])) $status = 'active';
          q("UPDATE contracts SET subscription_status = ?, payment_failed_at = ?, next_payment_date = ? $planSql WHERE id = ?", [$status, $failedAt ? ts_to_db($failedAt) : null, !empty($s['next_payment_date']) ? ts_to_db($s['next_payment_date']) : null, $c['id']]);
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

/* ---- paystack-webhook ---- */
function paystack_webhook(string $raw, string $sig): array {
  if ($sig === '' || !hash_equals(hash_hmac('sha512', $raw, paystack_key()), $sig)) throw new ApiError('bad signature', 401);
  schema_map();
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
        $inv = q_one('SELECT total, amount_paid, deposit_amount FROM invoices WHERE id = ?', [$invoiceId]);
        if ($inv) { $paid = money2((float)$inv['amount_paid'] + $amount); q('UPDATE invoices SET amount_paid = ?, status = ?, updated_at = ? WHERE id = ?', [$paid, $paid + 0.005 >= (float)$inv['total'] ? 'paid' : 'partially_paid', now_db(), $invoiceId]);
          // deposit just covered: its due date is done, the balance is now due on completion (until a new date is set)
          if (invoice_due($inv)['is_deposit'] && !invoice_due(['amount_paid' => $paid] + $inv)['is_deposit']) q('UPDATE invoices SET due_date = NULL WHERE id = ?', [$invoiceId]); }
      }
      if ($contractId) q("UPDATE contracts SET subscription_status = 'active', paystack_customer_code = ? WHERE id = ? AND billing_type = 'recurring' AND subscription_status IN ('pending','attention')", [$d['customer']['customer_code'] ?? null, $contractId]);
      after_write('payments', null, $p);
      try {
        require_once APP_DIR . '/lib/push.php'; require_once APP_DIR . '/lib/site27.php';
        $who = $invoiceId ? q_one('SELECT client_name n, invoice_number d, total, amount_paid FROM invoices WHERE id = ?', [$invoiceId]) : ($contractId ? q_one('SELECT client_name n, contract_number d FROM contracts WHERE id = ?', [$contractId]) : null);
        $left = $invoiceId && $who ? money2((float)$who['total'] - (float)$who['amount_paid']) : null; $rand = fn($n) => 'R' . number_format((float)$n, 2, '.', ' ');
        after_reply(fn() => alert_me(($who['n'] ?? ($d['customer']['email'] ?? 'A client')) . ' paid you ' . $rand($amount) . ($test ? ' (test)' : ''), [$who['d'] ?? null, 'Receipt' => $receipt, $left === null ? null : ($left > 0 ? 'Still to pay: ' . $rand($left) : 'Paid in full')], $invoiceId ? 'invoices' : 'payments'));
      } catch (Throwable $e) { log_error($e); }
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
        if (q_val('SELECT 1 FROM contracts WHERE paystack_subscription_code = ?', [$subCode]))
          q("UPDATE contracts SET subscription_status = 'attention', payment_failed_at = ? WHERE paystack_subscription_code = ?", [now_db(), $subCode]);
        else {
          // set up directly in Paystack and never imported: add it so the failure shows up (automatic retries stay off)
          try {
            $i = import_subscription(paystack('/subscription/' . rawurlencode($subCode)), 'webhook');
            q("UPDATE contracts SET subscription_status = 'attention', payment_failed_at = COALESCE(payment_failed_at, ?) WHERE id = ? AND subscription_status = 'active'", [now_db(), $i['contract']['id']]);
          } catch (Throwable $e) { log_error($e); }
        }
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
