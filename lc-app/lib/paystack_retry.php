<?php
// Paystack subscriptions: importing ones that were created directly in Paystack, and retrying failed payments.
// Rule for every charge here: ask Paystack first whether the money has already come in. If that can't be answered, don't charge.
declare(strict_types=1);

const RETRY_MAX_DAYS = 14;          // automatic: once a day, days 1-14 after the first failure
const RETRY_MANUAL_PER_DAY = 3;     // "Retry now" presses per client per day

/* ------------------------------------------------------------------ reading Paystack ------------------------------------------------------------------ */
function sub_status(array $s): ?string {
  $map = ['active' => 'active', 'non-renewing' => 'non-renewing', 'attention' => 'attention', 'cancelled' => 'cancelled', 'complete' => 'completed', 'completed' => 'completed'];
  $st = $map[$s['status'] ?? ''] ?? null;
  // Paystack can still say "active" for a moment after a failed charge
  $inv = $s['most_recent_invoice'] ?? null;
  if ($st === 'active' && is_array($inv) && ($inv['status'] ?? '') === 'failed' && empty($inv['paid'])) return 'attention';
  return $st;
}

/** When did the current failure happen? ISO string or null. */
function sub_failed_at(array $s): ?string {
  if (!in_array(sub_status($s), ['attention', 'non-renewing'], true)) return null;
  $past = fn($v) => is_string($v) && $v !== '' && ($t = strtotime($v)) !== false && $t <= time() ? gmdate('Y-m-d\TH:i:s\Z', $t) : null;
  $inv = $s['most_recent_invoice'] ?? null;
  if (is_array($inv) && ($inv['status'] ?? '') === 'failed') {
    // period_start is the billing date; the invoice itself is created up to 3 days earlier
    foreach (['period_start', 'created_at', 'createdAt'] as $k) if ($d = $past($inv[$k] ?? null)) return $d;
  }
  if (sub_status($s) !== 'attention') return null;
  $step = ['hourly' => '-1 hour', 'daily' => '-1 day', 'weekly' => '-7 days', 'monthly' => '-1 month', 'quarterly' => '-3 months', 'biannually' => '-6 months', 'annually' => '-1 year'][$s['plan']['interval'] ?? ''] ?? null;
  if ($step && !empty($s['next_payment_date']) && strtotime((string)$s['next_payment_date'])) return $past(gmdate('c', strtotime($step, strtotime((string)$s['next_payment_date']))));
  return null;
}
function sub_fail_reason(array $s): ?string { $i = $s['most_recent_invoice'] ?? null; return is_array($i) && ($i['status'] ?? '') === 'failed' ? nz($i['description'] ?? null) : null; }

function tx_meta(array $tx): array { $m = $tx['metadata'] ?? null; if (is_string($m)) $m = json_decode($m, true); return is_array($m) ? $m : []; }

/** Successful transactions for one customer, newest first. $customer is Paystack's numeric id. */
function customer_successes(int $customer, ?string $from = null): array {
  $list = paystack('/transaction?' . http_build_query(array_filter(['customer' => $customer, 'status' => 'success', 'perPage' => 100, 'from' => $from])));
  if (!is_array($list)) throw new PaystackError('Paystack did not return the payment list.', 502);
  return array_values(array_filter($list, fn($t) => ($t['status'] ?? '') === 'success'));
}

/** Save (or link) a successful Paystack transaction against a contract. Returns true if it now counts for that contract. */
function adopt_transaction(array $c, array $tx, bool $receipt): bool {
  $ref = (string)($tx['reference'] ?? '');
  if ($ref === '') return false;
  $try = function () use ($c, $ref): ?bool {
    $ex = q_one('SELECT id, contract_id, invoice_id FROM payments WHERE reference = ?', [$ref]);
    if (!$ex) return null;
    if ($ex['contract_id'] === $c['id']) return true;
    if ($ex['invoice_id'] || ($ex['contract_id'] && q_val('SELECT 1 FROM contracts WHERE id = ?', [$ex['contract_id']]))) return false;
    q('UPDATE payments SET contract_id = ?, client_id = COALESCE(client_id, ?) WHERE id = ?', [$c['id'], $c['client_id'], $ex['id']]);
    refresh_contract_payment($c['id']);
    return true;
  };
  $r = $try();
  if ($r !== null) return $r;
  $v = before_write('payments', ['contract_id' => $c['id'], 'client_id' => $c['client_id'], 'reference' => $ref, 'amount' => (float)$tx['amount'] / 100,
    'currency' => $tx['currency'] ?? 'ZAR', 'method' => 'paystack', 'channel' => $tx['channel'] ?? null, 'paid_at' => $tx['paid_at'] ?? ($tx['paidAt'] ?? ($tx['transaction_date'] ?? now_iso())),
    'receipt_number' => $receipt ? next_doc_number('receipt') : null, 'raw' => ['data' => $tx], 'is_test' => is_test_key()], null);
  try { $p = row_insert('payments', $v); after_write('payments', null, $p); return true; }
  catch (PDOException $e) { $r = $try(); if ($r === null) throw $e; return $r; }   // the webhook saved it at the same moment
}

/* ------------------------------------------------------------------ import ------------------------------------------------------------------ */
/** Adds one Paystack subscription to the dashboard. Charges nobody. New ones start with automatic retries OFF. */
function import_subscription(array $s, string $who): array {
  $code = (string)$s['subscription_code']; $plan = is_array($s['plan'] ?? null) ? $s['plan'] : []; $cust = is_array($s['customer'] ?? null) ? $s['customer'] : [];
  $lock = 'lc_import_' . md5($code);
  if ((int)q_val('SELECT GET_LOCK(?, 10)', [$lock]) !== 1) throw new ApiError('Already importing this subscription.', 409);
  try {
    $email = nz($cust['email'] ?? null);
    $name = trim(($cust['first_name'] ?? '') . ' ' . ($cust['last_name'] ?? '')) ?: ($email ?? 'Paystack client');
    $live = ['paystack_subscription_code' => $code, 'paystack_customer_code' => $cust['customer_code'] ?? null, 'paystack_email_token' => $s['email_token'] ?? null,
      'paystack_plan_code' => $plan['plan_code'] ?? null, 'subscription_status' => sub_status($s), 'next_payment_date' => $s['next_payment_date'] ?? null, 'payment_failed_at' => sub_failed_at($s)];
    if ($ex = q_one('SELECT * FROM contracts WHERE paystack_subscription_code = ?', [$code])) return ['contract' => decode_row('contracts', $ex), 'action' => 'already'];
    // a contract signed on the website that never got its subscription code
    $ex = $email && $live['paystack_plan_code'] ? q_one("SELECT * FROM contracts WHERE status = 'signed' AND billing_type = 'recurring' AND payment_method = 'paystack' AND paystack_subscription_code IS NULL
      AND paystack_plan_code = ? AND LOWER(client_email) = ? ORDER BY signed_at DESC LIMIT 1", [$live['paystack_plan_code'], strtolower($email)]) : null;
    if ($ex) {
      row_update('contracts', $live, ['id' => $ex['id']]);
      $id = $ex['id']; $action = 'linked';
    } else {
      // match an existing client without changing any of their details
      $cid = $email ? q_val("SELECT id FROM clients WHERE LOWER(TRIM(email)) = ? AND anonymised = 0 ORDER BY (status = 'active') DESC, created_at LIMIT 1", [strtolower($email)]) : null;
      if (!$cid && ($ph = norm_phone($cust['phone'] ?? null)))
        foreach (q_all('SELECT id, phone FROM clients WHERE anonymised = 0 AND phone IS NOT NULL') as $k) if (norm_phone($k['phone']) === $ph) { $cid = $k['id']; break; }
      if ($cid) { $k = q_one('SELECT name, phone, company FROM clients WHERE id = ?', [$cid]); $name = $k['name'] ?: $name; }
      else { $k = null; $cid = ensure_client($name, $email, $cust['phone'] ?? null); }
      $row = row_insert('contracts', before_write('contracts', $live + ['contract_number' => $code, 'client_id' => $cid, 'client_name' => $name, 'client_email' => $email,
        'client_phone' => nz($cust['phone'] ?? null) ?? ($k['phone'] ?? null), 'client_company' => $k['company'] ?? null, 'service_description' => $plan['name'] ?? 'Paystack subscription',
        'start_date' => isset($s['createdAt']) ? substr((string)$s['createdAt'], 0, 10) : null, 'recurring_amount' => (float)($s['amount'] ?? $plan['amount'] ?? 0) / 100,
        'contract_body' => 'Imported from Paystack. This subscription was set up directly in Paystack, so there is no signed contract for it on this website.',
        'status' => 'imported', 'source' => 'paystack_import', 'auto_retry' => false, 'payment_method' => 'paystack', 'billing_type' => 'recurring', 'billing_interval' => $plan['interval'] ?? 'monthly'], null));
      $id = $row['id']; $action = 'imported';
    }
    audit($who, 'subscription_' . $action, 'contract', $id, ['subscription' => $code]);
    $c = contract_row('id = ?', [$id]); $note = null;
    // past payments on this plan, so "last paid" is right
    try {
      if (!empty($cust['id'])) foreach (customer_successes((int)$cust['id']) as $tx) {
        $pc = is_array($tx['plan'] ?? null) ? ($tx['plan']['plan_code'] ?? null) : ($tx['plan'] ?? null);
        $po = is_array($tx['plan_object'] ?? null) ? ($tx['plan_object']['plan_code'] ?? null) : null;
        if ($live['paystack_plan_code'] && in_array($live['paystack_plan_code'], [$pc, $po], true)) adopt_transaction($c, $tx, false);
      }
    } catch (Throwable $e) { log_error($e); $note = "Past payments couldn't be loaded."; }
    return ['contract' => contract_row('id = ?', [$id]), 'action' => $action, 'note' => $note];
  } finally { q('SELECT RELEASE_LOCK(?)', [$lock]); }
}

function fn_paystack_import(array $b, string $who): array {
  schema_map(); @set_time_limit(300);
  $dry = ($b['dry'] ?? true) !== false;
  $only = is_array($b['codes'] ?? null) ? array_map('strval', $b['codes']) : null;
  if (!$dry && !$only) throw new ApiError('Choose at least one subscription to import.');
  $out = [];
  for ($page = 1; $page <= 20; $page++) {
    $list = paystack("/subscription?perPage=100&page=$page");
    foreach ((array)$list as $s) {
      $code = (string)($s['subscription_code'] ?? '');
      if ($code === '' || isset($out[$code]) || ($only !== null && !in_array($code, $only, true))) continue;
      if (!in_array(sub_status($s), ['active', 'attention', 'non-renewing'], true)) continue;
      $cust = is_array($s['customer'] ?? null) ? $s['customer'] : [];
      $r = ['code' => $code, 'client' => trim(($cust['first_name'] ?? '') . ' ' . ($cust['last_name'] ?? '')) ?: ($cust['email'] ?? '—'), 'email' => $cust['email'] ?? null,
        'plan' => $s['plan']['name'] ?? null, 'amount' => (float)($s['amount'] ?? 0) / 100, 'interval' => $s['plan']['interval'] ?? null, 'status' => sub_status($s),
        'on_dashboard' => (bool)q_val('SELECT 1 FROM contracts WHERE paystack_subscription_code = ?', [$code])];
      if (!$dry) try {
        $i = import_subscription(paystack('/subscription/' . rawurlencode($code)), $who);
        $r['action'] = $i['action']; $r['note'] = $i['note'] ?? null; $r['status'] = $i['contract']['subscription_status'];
      } catch (Throwable $e) { log_error($e); $r['error'] = $e instanceof ApiError || $e instanceof PaystackError ? $e->getMessage() : 'Could not be saved (see error log).'; }
      $out[$code] = $r;
    }
    if (count((array)$list) < 100) break;
  }
  return ['dry' => $dry, 'mode' => is_test_key() ? 'test' : 'live', 'results' => array_values($out)];
}

/* ------------------------------------------------------------------ retry ------------------------------------------------------------------ */
/** First failure of the current unpaid billing period (unix time), or null. */
function contract_failure_start(array $c): ?int {
  $last = q_val('SELECT MAX(paid_at) FROM payments WHERE contract_id = ?', [$c['id']]);
  $paid = $last ? strtotime($last . ' UTC') : 0;
  $t = array_map(fn($r) => strtotime($r['created_at'] . ' UTC'), q_all("SELECT created_at FROM paystack_events WHERE event = 'invoice.payment_failed' AND subscription_code = ?", [$c['paystack_subscription_code']]));
  if (!empty($c['payment_failed_at'])) $t[] = strtotime($c['payment_failed_at']);
  $t = array_filter($t, fn($x) => $x && $x > $paid); sort($t);
  $start = null;
  foreach ($t as $x) if ($start === null || $x - $start > RETRY_MAX_DAYS * 86400) $start = $x;   // a later billing period failed too: count from that one
  return $start;
}

/** @return array{0:string,1:array} action + extras */
function retry_contract(array $c, bool $dry, bool $manual): array {
  $DAY = 86400; $x = ['cents' => cents($c['recurring_amount'])];
  try { $s = paystack('/subscription/' . rawurlencode($c['paystack_subscription_code'])); }
  catch (Throwable $e) { if (ps_not_found($e)) return ['skipped_not_found_in_paystack', $x]; throw $e; }
  $st = sub_status($s);
  if (in_array($st, ['cancelled', 'completed'], true)) {
    if (!$dry) q('UPDATE contracts SET subscription_status = ? WHERE id = ?', [$st, $c['id']]);
    return ['skipped_subscription_' . $st, $x];
  }
  if ($st === 'active') {
    if (!$dry) q("UPDATE contracts SET subscription_status = 'active', next_payment_date = ? WHERE id = ?", [!empty($s['next_payment_date']) ? ts_to_db($s['next_payment_date']) : null, $c['id']]);
    return ['recovered', $x + ['detail' => ['via' => 'Paystack says this subscription is paid up']]];
  }
  if ($f = sub_failed_at($s)) $c['payment_failed_at'] ??= $f;
  $first = contract_failure_start($c);
  if ($first === null) return ['skipped_no_failure_found', $x];
  $day = (int)floor((time() - $first) / $DAY); $x['day'] = $day;

  $acted = q_all("SELECT action, run_at, detail FROM payment_retry_log WHERE subscription_code = ? AND dry = 0 AND run_at >= ? ORDER BY run_at DESC", [$c['paystack_subscription_code'], gmdate('Y-m-d H:i:s', $first)]);
  $attempts = array_values(array_filter($acted, fn($a) => in_array($a['action'], ['retry_charged', 'retry_failed', 'retry_pending'], true)));
  $today = strtotime(gmdate('Y-m-d') . ' 00:00:00 UTC');
  $triedToday = count(array_filter($attempts, fn($a) => strtotime($a['run_at'] . ' UTC') >= $today));

  // ---- has it been paid already? ----
  $cust = is_array($s['customer'] ?? null) ? $s['customer'] : [];
  $custId = (int)($cust['id'] ?? (is_numeric($s['customer'] ?? null) ? $s['customer'] : 0));
  if (!$custId) return ['skipped_could_not_check_payments', $x];
  $recovered = function (array $tx) use ($c, $dry, $x) {
    if (!$dry) { if (!adopt_transaction($c, $tx, true)) return null; q("UPDATE contracts SET subscription_status = 'active' WHERE id = ?", [$c['id']]); }
    return ['recovered', $x + ['detail' => ['reference' => $tx['reference'] ?? null, 'via' => 'already paid']]];
  };
  $lastRef = null;
  foreach ($attempts as $a) { $lastRef = json_decode((string)$a['detail'], true)['reference'] ?? null; if ($lastRef) break; }
  if ($lastRef) {
    try { $v = paystack('/transaction/verify/' . rawurlencode($lastRef)); } catch (Throwable $e) { if (!ps_not_found($e)) throw $e; $v = null; }
    $vs = $v['status'] ?? null;
    if ($vs === 'success' && ($r = $recovered($v))) return $r;
    if ($v && !in_array($vs, ['failed', 'abandoned', 'reversed'], true)) return ['skipped_last_attempt_still_processing', $x];
  }
  foreach (customer_successes($custId, gmdate('Y-m-d\TH:i:s.000\Z', $first)) as $tx) {
    if ((int)$tx['amount'] !== $x['cents'] || ($tx['currency'] ?? 'ZAR') !== 'ZAR' || in_array(tx_meta($tx)['kind'] ?? '', ['invoice', 'contract'], true)) continue;
    $when = strtotime((string)($tx['paid_at'] ?? ($tx['paidAt'] ?? '')));
    if ($when && $when < $first) continue;
    $used = q_one('SELECT contract_id, invoice_id FROM payments WHERE reference = ?', [$tx['reference'] ?? '']);
    if ($used && ($used['invoice_id'] || ($used['contract_id'] && $used['contract_id'] !== $c['id']))) continue;   // it paid for something else
    if ($r = $recovered($tx)) return $r;
  }

  // ---- is a retry due? ----
  if ($manual) { if ($triedToday >= RETRY_MANUAL_PER_DAY) return ['skipped_daily_limit_reached', $x]; }
  else {
    if ($triedToday) return ['skipped_already_tried_today', $x];
    if ($day < 1) return ['skipped_too_early', $x];
    if ($day > RETRY_MAX_DAYS) {
      if (array_filter($acted, fn($a) => $a['action'] === 'payment_request_sent')) return ['skipped_payment_request_already_sent', $x];
      $cc = $cust['customer_code'] ?? $c['paystack_customer_code'];
      if (!$cc) return ['skipped_no_customer_code', $x];
      if ($dry) return ['payment_request_sent', $x + ['detail' => ['would' => true]]];
      $due = gmdate('Y-m-d', time() + 7 * $DAY);
      $pr = paystack('/paymentrequest', 'POST', ['customer' => $cc, 'amount' => $x['cents'], 'currency' => 'ZAR', 'due_date' => $due, 'send_notification' => true,
        'description' => trim(($c['service_description'] ?: 'Subscription') . ' - overdue payment (' . ($c['contract_number'] ?? '') . ')')]);
      return ['payment_request_sent', $x + ['detail' => ['request_code' => $pr['request_code'] ?? null, 'due' => $due]]];
    }
  }

  // ---- saved card: the one on the subscription, else the one used for the last payment ----
  $email = $cust['email'] ?? $c['client_email'];
  $auth = is_array($s['authorization'] ?? null) ? $s['authorization'] : null;
  if (empty($auth['authorization_code'])) {
    $lp = q_one('SELECT raw FROM payments WHERE contract_id = ? AND is_test = ? ORDER BY paid_at DESC LIMIT 1', [$c['id'], is_test_key() ? 1 : 0]);
    $auth = $lp ? (json_decode((string)$lp['raw'], true)['data']['authorization'] ?? null) : null;
  }
  if (empty($auth['authorization_code']) || ($auth['reusable'] ?? null) === false) return ['skipped_no_saved_card', $x];
  if (!$email) return ['skipped_no_email', $x];
  if ($x['cents'] <= 0) return ['skipped_no_amount', $x];
  $card = !empty($auth['last4']) ? trim(($auth['brand'] ?? $auth['card_type'] ?? 'card') . ' ending ' . $auth['last4']) : null;
  if ($dry) return ['retry_charged', $x + ['detail' => ['would' => true, 'attempt' => count($attempts) + 1, 'card' => $card]]];

  ignore_user_abort(true);
  $ref = 'RTRY-' . base_convert((string)(int)(microtime(true) * 1000), 10, 36) . '-' . substr(uuid4(), 0, 6);
  $d = ['reference' => $ref, 'card' => $card, 'manual' => $manual];
  try {
    $ch = paystack('/transaction/charge_authorization', 'POST', ['email' => $email, 'amount' => $x['cents'], 'currency' => 'ZAR', 'authorization_code' => $auth['authorization_code'], 'reference' => $ref,
      'metadata' => ['kind' => 'subscription', 'retry' => true, 'contract_id' => $c['id'], 'client_id' => $c['client_id']]]);
  } catch (PaystackError $e) {
    // no answer (timeout / Paystack down) is NOT a decline: check the reference before the next try
    $unknown = $e->status >= 500;
    return [$unknown ? 'retry_pending' : 'retry_failed', $x + ['detail' => $d + ['error' => $e->getMessage()]]];
  }
  $cs = $ch['status'] ?? null;
  if ($cs === 'success') {
    try { adopt_transaction($c, $ch, true); } catch (Throwable $e) { log_error($e); }    // the webhook will save it too
    q("UPDATE contracts SET subscription_status = 'active' WHERE id = ?", [$c['id']]);
    return ['retry_charged', $x + ['detail' => $d]];
  }
  return [in_array($cs, ['failed', 'abandoned', 'reversed'], true) ? 'retry_failed' : 'retry_pending', $x + ['detail' => $d + ['status' => $cs, 'gateway' => $ch['gateway_response'] ?? null]]];
}

/* paystack-retry: cron → every client with automatic retries on. Admin → same (dry unless dry:false), or one client with contract_id. */
function fn_paystack_retry(array $b, string $actor): array {
  schema_map(); if ($actor === 'cron') @set_time_limit(0); else @set_time_limit(300);
  $dry = $actor === 'cron' ? false : (($b['dry'] ?? true) !== false);
  $one = isset($b['contract_id']) ? (string)$b['contract_id'] : null;
  $run = uuid4(); $mode = is_test_key() ? 'test' : 'live'; $results = [];
  $log = function (?array $c, string $action, array $x = []) use ($run, $dry, $actor, $mode, &$results) {
    row_insert('payment_retry_log', ['run_id' => $run, 'run_at' => now_iso(), 'dry' => $dry, 'subscription_code' => $c['paystack_subscription_code'] ?? null,
      'customer_email' => $c['client_email'] ?? null, 'action' => $action, 'day_count' => $x['day'] ?? null, 'amount_cents' => $x['cents'] ?? null,
      'detail' => array_merge(['contract' => $c['contract_number'] ?? null, 'actor' => $actor, 'mode' => $mode], (array)($x['detail'] ?? []))]);
    $results[] = ['contract' => $c['contract_number'] ?? null, 'client' => $c['client_name'] ?? null, 'action' => $action, 'day' => $x['day'] ?? null,
      'amount' => isset($x['cents']) ? $x['cents'] / 100 : null, 'detail' => $x['detail'] ?? null];
  };
  $sql = "SELECT * FROM contracts WHERE billing_type = 'recurring' AND payment_method = 'paystack' AND subscription_status = 'attention' AND paystack_subscription_code IS NOT NULL AND status <> 'cancelled'";
  $rows = $one !== null ? q_all("$sql AND id = ?", [$one]) : q_all("$sql AND auto_retry = 1");
  if ($one !== null && !$rows) throw new ApiError('This client has no failed subscription payment right now.', 409);
  foreach ($rows as $raw) {
    $lock = 'lc_retry_' . $raw['id'];
    if ((int)q_val('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) { $log($raw, 'skipped_already_running'); continue; }
    try {
      $fresh = contract_row("id = ? AND subscription_status = 'attention'", [$raw['id']]);   // may have been paid while we waited
      if (!$fresh) { $log($raw, 'recovered'); continue; }
      [$action, $x] = retry_contract($fresh, $dry, $one !== null);
      $log($fresh, $action, $x);
    } catch (Throwable $e) { log_error($e); $log($raw, 'skipped_error', ['detail' => ['error' => $e->getMessage()]]); }
    finally { q('SELECT RELEASE_LOCK(?)', [$lock]); }
  }
  if ($one === null) $log(null, 'summary', ['detail' => ['checked' => count($rows), 'dry' => $dry]]);
  return ['run_id' => $run, 'dry' => $dry, 'mode' => $mode, 'checked' => count($rows), 'results' => $results];
}
