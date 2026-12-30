<?php
// Ports of the Postgres functions: numbering, client matching, contract payment roll-up, public token lookups, signing.
declare(strict_types=1);

function next_doc_number(string $kind): string {
  $col = ['invoice' => 'invoice_prefix', 'contract' => 'contract_prefix', 'quote' => 'quote_prefix', 'receipt' => 'receipt_prefix'][$kind] ?? null;
  if (!$col) throw new ApiError("Unknown document kind $kind", 400);
  $def = ['invoice' => 'LCD-INV', 'contract' => 'LCD-CON', 'quote' => 'LCD-QUO', 'receipt' => 'LCD-REC'][$kind];
  $prefix = q_val("SELECT `$col` FROM business_settings WHERE id = 1") ?: $def;
  $year = (int)gmdate('Y');
  q('INSERT INTO doc_counters (kind, year, last) VALUES (?, ?, LAST_INSERT_ID(1)) ON DUPLICATE KEY UPDATE last = LAST_INSERT_ID(last + 1)', [$kind, $year]);
  $n = (int)db()->lastInsertId();
  return $prefix . '-' . $year . '-' . str_pad((string)$n, 4, '0', STR_PAD_LEFT);
}

function norm_phone(?string $p): ?string {
  $d = preg_replace('/\D/', '', (string)$p);
  return strlen($d) >= 7 ? substr($d, -9) : null;
}
function nz($s): ?string { $t = trim((string)($s ?? '')); return $t === '' ? null : $t; }

function ensure_client(?string $name, ?string $email, ?string $phone, ?string $company = null, ?string $address = null, ?string $idNo = null, ?string $prefer = null): ?string {
  $vEmail = nz($email) ? strtolower(nz($email)) : null;
  $vPhone = norm_phone($phone);
  $id = null;
  if ($vEmail) $id = q_val("SELECT id FROM clients WHERE LOWER(TRIM(email)) = ? AND anonymised = 0 ORDER BY (status = 'active') DESC, created_at LIMIT 1", [$vEmail]);
  if (!$id && $vPhone) {
    foreach (q_all("SELECT id, phone FROM clients WHERE anonymised = 0 AND phone IS NOT NULL ORDER BY (status = 'active') DESC, created_at") as $c)
      if (norm_phone($c['phone']) === $vPhone) { $id = $c['id']; break; }
  }
  if (!$id && $prefer) $id = q_val('SELECT id FROM clients WHERE id = ? AND anonymised = 0', [$prefer]);
  if ($id) {
    $cur = q_one('SELECT * FROM clients WHERE id = ?', [$id]);
    q("UPDATE clients SET name = ?, email = ?, phone = ?, company = ?, address = ?, id_or_reg_no = ?, status = 'active', archived_at = NULL, archive_reason = NULL, updated_at = ? WHERE id = ?", [
      nz($name) ?? $cur['name'], nz($email) ?? $cur['email'], nz($phone) ?? $cur['phone'], nz($company) ?? $cur['company'],
      nz($address) ?? $cur['address'], nz($idNo) ?? $cur['id_or_reg_no'], now_db(), $id]);
    return $id;
  }
  if (!nz($name) && !$vEmail && !$vPhone) return null;
  $r = row_insert('clients', ['name' => nz($name) ?? ($vEmail ?? 'Unknown client'), 'email' => nz($email), 'phone' => nz($phone),
    'company' => nz($company), 'address' => nz($address), 'id_or_reg_no' => nz($idNo), 'status' => 'active']);
  return $r['id'];
}

function refresh_contract_payment(?string $contractId): void {
  if (!$contractId) return;
  $c = q_one('SELECT * FROM contracts WHERE id = ?', [$contractId]);
  if (!$c) return;
  $agg = q_one('SELECT COALESCE(SUM(p.amount),0) paid, MAX(p.paid_at) last FROM payments p WHERE p.contract_id = ? OR p.invoice_id IN (SELECT i.id FROM invoices i WHERE i.contract_id = ?)', [$contractId, $contractId]);
  $paid = (float)$agg['paid']; $total = (float)($c['total_amount'] ?? 0);
  if ($c['billing_type'] === 'recurring' || $total <= 0) $status = $paid > 0 ? 'paid' : 'unpaid';
  elseif ($paid + 0.005 >= $total) $status = 'paid';
  elseif ($paid > 0) $status = 'partially_paid';
  else $status = 'unpaid';
  $sched = json_decode((string)($c['payment_schedule'] ?? '[]'), true);
  if (is_array($sched) && $sched && array_is_list($sched)) {
    $left = $paid;
    foreach ($sched as &$row) {
      $amt = (float)($row['amount'] ?? 0);
      if ($left + 0.005 >= $amt && $amt > 0) { $row['status'] = 'paid'; $left -= $amt; } else $row['status'] = 'pending';
    }
    unset($row);
    $schedJson = json_encode($sched, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
  } else $schedJson = $c['payment_schedule'];
  q('UPDATE contracts SET amount_paid = ?, payment_status = ?, last_paid_at = ?, payment_schedule = ? WHERE id = ?', [money2($paid), $status, $agg['last'], $schedJson, $contractId]);
}

function bank_block(array $b): array {
  return ['bank_name' => $b['bank_name'], 'bank_account_holder' => $b['bank_account_holder'], 'bank_account_number' => $b['bank_account_number'],
    'bank_account_type' => $b['bank_account_type'], 'bank_branch_name' => $b['bank_branch_name'], 'bank_branch_code' => $b['bank_branch_code'], 'bank_swift_code' => $b['bank_swift_code']];
}
function settings(): array { $b = q_one('SELECT * FROM business_settings WHERE id = 1'); return $b ? decode_row('business_settings', $b) : []; }

function get_contract_public(string $token): ?array {
  if ($token === '' || strlen($token) > 100) return null;
  $row = q_one("SELECT * FROM contracts WHERE token = ? AND status IN ('sent','viewed','signed')", [$token]);
  if (!$row) return null;
  if ($row['status'] === 'sent') {
    q("UPDATE contracts SET status = 'viewed', viewed_at = COALESCE(viewed_at, ?) WHERE id = ?", [now_db(), $row['id']]);
    $row['status'] = 'viewed';
  }
  $c = decode_row('contracts', $row);
  $b = settings();
  $cl = $c['client_id'] ? q_one('SELECT * FROM clients WHERE id = ? AND anonymised = 0', [$c['client_id']]) : null;
  $pick = fn($a, $k) => ($a !== null && $a !== '') ? $a : ($cl[$k] ?? null);
  $keys = ['contract_number', 'status', 'service_type', 'client_name', 'service_description', 'scope', 'deliverables', 'timeline', 'revisions', 'start_date',
    'total_amount', 'deposit_amount', 'deposit_percent', 'contract_body', 'clauses', 'payment_schedule', 'payment_method', 'billing_type', 'billing_interval',
    'recurring_amount', 'notice_days', 'paystack_plan_code', 'created_at', 'signed_name', 'signed_phone', 'signed_email', 'signed_at', 'signed_signature_data',
    'signature_type', 'signed_ip', 'signed_user_agent', 'doc_hash', 'provider_signed_at', 'provider_name', 'provider_title', 'card_from'];
  $out = [];
  foreach ($keys as $k) $out[$k] = $c[$k] ?? null;
  $out['split'] = !empty($c['split']) && is_string($c['split']) ? json_decode($c['split'], true) : null; $out['card_later'] = !empty($c['card_from']) && substr((string)$c['card_from'], 0, 10) > sa_today();   // the first month is paid by EFT
  $out['client_email'] = $pick($c['client_email'], 'email');
  $out['client_phone'] = $pick($c['client_phone'], 'phone');
  $out['client_company'] = $pick($c['client_company'], 'company');
  $out['client_address'] = $pick($c['client_address'], 'address');
  $out['client_id_no'] = $pick($c['client_id_no'], 'id_or_reg_no');
  $out['business'] = [
    'company_name' => $b['company_name'] ?? null, 'registration_no' => $b['registration_no'] ?? null, 'tax_no' => $b['tax_no'] ?? null,
    'company_address' => $b['company_address'] ?? null, 'company_address2' => $b['company_address2'] ?? null, 'company_phone' => $b['company_phone'] ?? null,
    'company_email' => $b['company_email'] ?? null, 'website' => $b['website'] ?? null, 'logo_url' => $b['logo_url'] ?? null,
    'signer_name' => $b['signer_name'] ?? null, 'signer_title' => $b['signer_title'] ?? null, 'signer_place' => $b['signer_place'] ?? null,
    'provider_signature' => $b['provider_signature'] ?? null, 'vat_enabled' => $b['vat_enabled'] ?? false,
    'bank' => ($c['payment_method'] === 'eft' || $out['card_later']) && $b ? bank_block($b) : null,
  ];
  return $out;
}

function sign_contract_v2(array $a): array {
  $token = (string)($a['p_token'] ?? '');
  $name = trim((string)($a['p_name'] ?? ''));
  $sigType = (string)($a['p_sig_type'] ?? '');
  $sig = (string)($a['p_signature'] ?? '');
  if (strlen($sig) > 2_000_000) return ['ok' => false, 'error' => 'signature_too_large'];
  $row = $token !== '' ? q_one('SELECT * FROM contracts WHERE token = ?', [$token]) : null;
  if (!$row || !in_array($row['status'], ['sent', 'viewed'], true) || ($a['p_agree'] ?? null) !== true || $name === '' || !in_array($sigType, ['drawn', 'typed'], true))
    return ['ok' => false];
  $email = nz($a['p_email'] ?? null); $phone = nz($a['p_phone'] ?? null); $addr = nz($a['p_address'] ?? null); $idNo = nz($a['p_id_no'] ?? null); $co = nz($a['p_company'] ?? null);
  if (!$email || !preg_match('/^\S+@\S+\.\S+$/', $email) || !$phone || !$addr || !$idNo) return ['ok' => false, 'error' => 'missing_details'];
  $name = mb_substr($name, 0, 160);
  $nowDb = now_db(); $nowIso = iso_from_db($nowDb);
  $ip = client_ip(); $ua = user_agent();
  $hash = hash('sha256', ($row['contract_number'] ?? '') . '|' . ($row['clauses'] ?? $row['contract_body']) . '|' . ($row['total_amount'] ?? '') . '|' . $name . '|' . $nowIso);
  db()->beginTransaction();
  try {
    $cid = ensure_client($name, $email, $phone, $co, $addr, $idNo, $row['client_id']);
    q("UPDATE contracts SET status = 'signed', signed_name = ?, signed_phone = ?, signed_email = ?, signed_signature_data = ?, signature_type = ?, agreed_to_terms = 1,
         signed_at = ?, signed_ip = ?, signed_user_agent = ?, doc_hash = ?, provider_signed_at = COALESCE(provider_signed_at, ?),
         client_email = ?, client_phone = ?, client_address = ?, client_id_no = ?, client_company = COALESCE(?, client_company), client_id = COALESCE(?, client_id)
       WHERE id = ? AND status IN ('sent','viewed')",
      [$name, $phone, $email, $sig, $sigType, $nowDb, $ip ?: null, $ua, $hash, $nowDb, $email, $phone, $addr, $idNo, $co, $cid, $row['id']]);
    db()->commit();
  } catch (Throwable $e) { db()->rollBack(); throw $e; }
  try {   // tell Lazarus, after the client already has their answer
    require_once APP_DIR . '/lib/push.php'; require_once APP_DIR . '/lib/site27.php';
    after_reply(fn() => alert_me("$name signed the contract", ['Contract' => $row['contract_number'], 'Work' => $row['service_description'], 'Phone' => $phone, 'Email' => $email], 'contracts'));
  } catch (Throwable $e) { log_error($e); }
  return ['ok' => true, 'signed_at' => $nowIso, 'doc_hash' => $hash, 'ip' => $ip ?: null];
}

function verify_contract(string $hash): ?array {
  $r = q_one("SELECT contract_number, status, signed_at, signed_name, doc_hash FROM contracts WHERE doc_hash = ? AND status = 'signed' LIMIT 1", [$hash]);
  return $r ? ['contract_number' => $r['contract_number'], 'status' => $r['status'], 'signed_at' => iso_from_db($r['signed_at']), 'signed_by' => $r['signed_name'], 'doc_hash' => $r['doc_hash']] : null;
}

function get_invoice_public(string $token): ?array {
  if ($token === '' || strlen($token) > 100) return null;
  $row = q_one("SELECT * FROM invoices WHERE token = ? AND status <> 'draft'", [$token]);
  if (!$row) return null;
  $i = decode_row('invoices', $row); $b = settings();
  $keys = ['invoice_number', 'status', 'issue_date', 'due_date', 'client_name', 'client_email', 'client_company', 'client_phone', 'client_address', 'items', 'subtotal',
    'vat_percent', 'vat_amount', 'discount', 'total', 'deposit_amount', 'amount_paid', 'notes', 'payment_method'];
  $out = [];
  foreach ($keys as $k) $out[$k] = $i[$k] ?? null;
  $out['payment_terms'] = $i['payment_terms'] ?? ($b['payment_terms'] ?? null);
  $out['vat_enabled'] = $b['vat_enabled'] ?? false;
  $out['business'] = [
    'company_name' => $b['company_name'] ?? null, 'registration_no' => $b['registration_no'] ?? null, 'tax_no' => $b['tax_no'] ?? null,
    'company_address' => $b['company_address'] ?? null, 'company_address2' => $b['company_address2'] ?? null, 'company_phone' => $b['company_phone'] ?? null,
    'company_email' => $b['company_email'] ?? null, 'website' => $b['website'] ?? null, 'logo_url' => $b['logo_url'] ?? null,
    'invoice_footer_note' => $b['invoice_footer_note'] ?? null,
    'bank' => $i['payment_method'] === 'eft' && $b ? bank_block($b) : null,
  ];
  return $out;
}

/** analytics_summary(site, from, to, bucket) — same JSON shape as the Postgres version. */
function analytics_summary(string $site, string $from, string $to, string $bucket = 'day'): array {
  if (!in_array($bucket, ['day', 'week', 'month'], true)) $bucket = 'day';
  $tz = new DateTimeZone('Africa/Johannesburg');
  $f = new DateTimeImmutable($from); $t = new DateTimeImmutable($to);
  $rows = q_all('SELECT ts, kind, path, src, device, country, click_type, vid FROM site_events WHERE site_id = ? AND ts >= ? AND ts < ?', [$site, ts_to_db($from), ts_to_db($to)]);
  $trunc = function (DateTimeImmutable $d) use ($bucket, $tz): string {
    $d = $d->setTimezone($tz);
    if ($bucket === 'month') return $d->format('Y-m-01');
    if ($bucket === 'week') { $dow = (int)$d->format('N'); return $d->modify('-' . ($dow - 1) . ' days')->format('Y-m-d'); }
    return $d->format('Y-m-d');
  };
  $series = [];
  $cur = new DateTimeImmutable($trunc($f), $tz); $end = new DateTimeImmutable($trunc($t->modify('-1 second')), $tz);
  $step = '+1 ' . $bucket; $guard = 0;
  while ($cur <= $end && $guard++ < 1000) { $series[$cur->format('Y-m-d')] = ['t' => $cur->format('Y-m-d'), 'views' => 0, 'vis' => [], 'clicks' => 0]; $cur = $cur->modify($step); }
  $tot = ['views' => 0, 'vis' => [], 'clicks' => 0]; $pages = []; $sources = []; $devices = []; $clicks = []; $countries = [];
  foreach ($rows as $e) {
    $k = $trunc(new DateTimeImmutable($e['ts'], new DateTimeZone('UTC')));
    if ($e['kind'] === 'pv') {
      $tot['views']++; if ($e['vid']) $tot['vis'][$e['vid']] = 1;
      if (isset($series[$k])) { $series[$k]['views']++; if ($e['vid']) $series[$k]['vis'][$e['vid']] = 1; }
      $p = $e['path'] ?? ''; $pages[$p]['views'] = ($pages[$p]['views'] ?? 0) + 1; if ($e['vid']) $pages[$p]['vis'][$e['vid']] = 1;
      $s = $e['src']; if (($s ?? 'Direct') !== 'Internal') { $sk = $s ?? ''; $sources[$sk]['views'] = ($sources[$sk]['views'] ?? 0) + 1; if ($e['vid']) $sources[$sk]['vis'][$e['vid']] = 1; $sources[$sk]['src'] = $s; }
      $dv = $e['device'] ?: 'desktop'; $devices[$dv] = ($devices[$dv] ?? 0) + 1;
      if ($e['country']) { $countries[$e['country']][$e['vid'] ?? ''] = 1; }
    } elseif ($e['kind'] === 'click') {
      $tot['clicks']++; if (isset($series[$k])) $series[$k]['clicks']++;
      $ct = $e['click_type'] ?? ''; $clicks[$ct] = ($clicks[$ct] ?? 0) + 1;
    }
  }
  $sortDesc = function (array $a, string $key, string $tie) { usort($a, fn($x, $y) => ($y[$key] <=> $x[$key]) ?: strcmp((string)$x[$tie], (string)$y[$tie])); return $a; };
  $pg = []; foreach ($pages as $p => $v) $pg[] = ['path' => $p === '' ? null : $p, 'views' => $v['views'], 'visitors' => count($v['vis'] ?? [])];
  $sr = []; foreach ($sources as $v) $sr[] = ['src' => $v['src'], 'views' => $v['views'], 'visitors' => count($v['vis'] ?? [])];
  $dvs = []; foreach ($devices as $d => $n) $dvs[] = ['device' => $d, 'views' => $n];
  usort($dvs, fn($a, $b) => $b['views'] <=> $a['views']);
  $cl = []; foreach ($clicks as $c => $n) $cl[] = ['type' => $c === '' ? null : $c, 'n' => $n];
  usort($cl, fn($a, $b) => $b['n'] <=> $a['n']);
  $co = []; foreach ($countries as $c => $set) $co[] = ['country' => $c, 'visitors' => count($set)];
  usort($co, fn($a, $b) => $b['visitors'] <=> $a['visitors']);
  return [
    'totals' => ['views' => $tot['views'], 'visitors' => count($tot['vis']), 'clicks' => $tot['clicks']],
    'series' => array_values(array_map(fn($s) => ['t' => $s['t'], 'views' => $s['views'], 'visitors' => count($s['vis']), 'clicks' => $s['clicks']], $series)),
    'pages' => array_slice($sortDesc($pg, 'views', 'path'), 0, 10),
    'sources' => array_slice($sortDesc($sr, 'views', 'src'), 0, 8),
    'devices' => $dvs, 'clicks' => $cl, 'countries' => array_slice($co, 0, 8),
  ];
}

function payments_cron_status(): array {
  $r = q_one("SELECT * FROM cron_runs WHERE job = 'paystack-retry' ORDER BY started_at DESC LIMIT 1");
  $daily = q_one("SELECT * FROM cron_runs WHERE job = 'daily' ORDER BY started_at DESC LIMIT 1");
  $last = $r ?: $daily;
  return ['scheduled' => (bool)$last, 'active' => true, 'schedule' => 'daily 07:00 SAST (cPanel cron)',
    'last_run' => $last ? iso_from_db($last['started_at']) : null, 'last_status' => $last ? ($last['status'] === 'ok' ? 'succeeded' : $last['status']) : null,
    'last_message' => $last ? mb_substr((string)$last['message'], 0, 200) : null];
}
