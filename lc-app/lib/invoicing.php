<?php
// Emailed invoices: PDF rendering, sending an invoice by email, and the recurring billing run.
declare(strict_types=1);
require_once __DIR__ . '/mailer.php';
require_once APP_DIR . '/vendor/fpdf/fpdf.php';

/* ------------------------------------------------------------------ helpers ------------------------------------------------------------------ */
function l1($s): string { // FPDF core fonts are Latin-1
  $s = str_replace(['—', '–', '’', '‘', '“', '”', '•', '…', ' '], ['-', '-', "'", "'", '"', '"', '-', '...', ' '], (string)($s ?? ''));
  $o = @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $s);
  return $o === false ? preg_replace('/[^\x20-\x7E\n]/', '', $s) : $o;
}
function rands($n): string { return 'R ' . number_format((float)$n, 2, '.', ' '); }
function pretty_date(?string $d): string { return $d ? (new DateTimeImmutable(substr($d, 0, 10)))->format('j M Y') : '-'; }
function invoice_link(array $inv): string { return rtrim((string)cfg('site_url'), '/') . '/invoice.html?t=' . rawurlencode((string)$inv['token']); }

/** Returns a local image file path for the business logo if it lives on this server (FPDF needs a file). */
function logo_file(?string $url): ?string {
  if (!$url) return null;
  $root = public_root();
  $path = parse_url($url, PHP_URL_PATH) ?: $url;
  $f = realpath($root . '/' . ltrim($path, '/'));
  if (!$f || !str_starts_with($f, realpath($root)) || !is_file($f)) return null;
  $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
  return in_array($ext, ['jpg', 'jpeg', 'png'], true) ? $f : null;
}

/* ------------------------------------------------------------------ PDF ------------------------------------------------------------------ */
function render_invoice_pdf(array $inv, array $b): string {
  require_once __DIR__ . '/storage.php';
  $pdf = new FPDF('P', 'mm', 'A4');
  $pdf->SetMargins(16, 16, 16);
  $pdf->SetAutoPageBreak(true, 18);
  $pdf->AddPage();
  $W = 178; $blue = [37, 99, 235]; $ink = [17, 24, 39]; $muted = [100, 116, 139];

  $top = 16;
  if ($lf = logo_file($b['logo_url'] ?? null)) { try { $pdf->Image($lf, 16, $top, 0, 22); } catch (Throwable $e) { /* bad image: skip */ } }
  $pdf->SetXY(100, $top);
  $pdf->SetFont('Helvetica', 'B', 22); $pdf->SetTextColor(...$blue);
  $pdf->Cell(94, 9, 'INVOICE', 0, 2, 'R');
  $pdf->SetFont('Helvetica', '', 10); $pdf->SetTextColor(...$ink);
  $pdf->Cell(94, 5.5, l1($inv['invoice_number']), 0, 2, 'R');
  $pdf->SetTextColor(...$muted);
  $pdf->Cell(94, 5, l1('Issued: ' . pretty_date($inv['issue_date'])), 0, 2, 'R');
  if ($inv['due_date']) $pdf->Cell(94, 5, l1('Due: ' . pretty_date($inv['due_date'])), 0, 2, 'R');

  // From / Bill to
  $y = max($pdf->GetY(), $top + 26) + 6;
  $from = array_filter([$b['company_name'] ?? null, !empty($b['registration_no']) ? 'Reg: ' . $b['registration_no'] : null, !empty($b['tax_no']) ? 'Tax no: ' . $b['tax_no'] : null,
    !empty($b['vat_enabled']) && !empty($b['vat_number']) ? 'VAT: ' . $b['vat_number'] : null,
    $b['company_address'] ?? null, $b['company_address2'] ?? null, $b['company_phone'] ?? null, $b['company_email'] ?? null, $b['website'] ?? null]);
  $to = array_filter([$inv['client_name'], $inv['client_company'] ?? null, $inv['client_address'] ?? null, $inv['client_email'] ?? null, $inv['client_phone'] ?? null]);
  $col = function (float $x, string $title, array $lines) use ($pdf, $y, $muted, $ink) {
    $pdf->SetXY($x, $y); $pdf->SetFont('Helvetica', 'B', 8.5); $pdf->SetTextColor(...$muted); $pdf->Cell(86, 5, $title, 0, 2);
    $first = true;
    foreach ($lines as $l) { $pdf->SetX($x); $pdf->SetFont('Helvetica', $first ? 'B' : '', $first ? 10.5 : 9.5); $pdf->SetTextColor(...$ink); $pdf->MultiCell(86, 4.8, l1($l), 0, 'L'); $first = false; }
    return $pdf->GetY();
  };
  $y1 = $col(16, 'FROM', $from); $y2 = $col(108, 'BILL TO', $to);
  $pdf->SetY(max($y1, $y2) + 7);

  // Items
  $pdf->SetFillColor(...$blue); $pdf->SetTextColor(255, 255, 255); $pdf->SetFont('Helvetica', 'B', 9.5);
  $pdf->Cell(98, 8, '  Description', 0, 0, 'L', true); $pdf->Cell(18, 8, 'Qty', 0, 0, 'C', true); $pdf->Cell(31, 8, 'Unit price', 0, 0, 'R', true); $pdf->Cell(31, 8, 'Amount  ', 0, 1, 'R', true);
  $pdf->SetTextColor(...$ink); $pdf->SetFont('Helvetica', '', 9.5);
  $i = 0;
  foreach ((array)($inv['items'] ?? []) as $it) {
    $qty = (float)($it['quantity'] ?? 0); $up = (float)($it['unit_price'] ?? 0);
    $desc = trim((string)($it['description'] ?? '')); if ($desc === '' && !$qty && !$up) continue;
    $fill = $i++ % 2 === 1; $pdf->SetFillColor(243, 246, 252);
    $x = $pdf->GetX(); $yy = $pdf->GetY();
    $pdf->MultiCell(98, 6.5, l1('  ' . $desc), 0, 'L', $fill);
    $h = $pdf->GetY() - $yy; $pdf->SetXY($x + 98, $yy);
    $pdf->Cell(18, $h, rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.'), 0, 0, 'C', $fill);
    $pdf->Cell(31, $h, l1(rands($up)), 0, 0, 'R', $fill); $pdf->Cell(31, $h, l1(rands($qty * $up)) . '  ', 0, 1, 'R', $fill);
  }
  $pdf->Ln(3);
  $line = function (string $label, $val, bool $bold = false) use ($pdf) {
    $pdf->SetFont('Helvetica', $bold ? 'B' : '', $bold ? 11 : 9.5); $pdf->Cell(116, 6.5, ''); $pdf->Cell(31, 6.5, l1($label), 0, 0, 'R'); $pdf->Cell(31, 6.5, l1(rands($val)) . '  ', 0, 1, 'R');
  };
  $line('Subtotal', $inv['subtotal']);
  if ((float)$inv['discount'] > 0) $line('Discount', -(float)$inv['discount']);
  if (!empty($b['vat_enabled']) || (float)$inv['vat_amount'] > 0) $line('VAT (' . rtrim(rtrim(number_format((float)$inv['vat_percent'], 2), '0'), '.') . '%)', $inv['vat_amount']);
  $line('Total', $inv['total'], true);
  if ((float)$inv['amount_paid'] > 0) { $line('Paid', $inv['amount_paid']); $line('Balance due', money2($inv['total'] - $inv['amount_paid']), true); }

  // Payment details
  $pdf->Ln(5);
  $pdf->SetFont('Helvetica', 'B', 10); $pdf->SetTextColor(...$blue); $pdf->Cell($W, 6, 'How to pay', 0, 1);
  $pdf->SetFont('Helvetica', '', 9.5); $pdf->SetTextColor(...$ink);
  if (($inv['payment_method'] ?? 'eft') === 'paystack') {
    $pdf->MultiCell($W, 5, l1('Pay securely online by card: ' . invoice_link($inv)));
  } else {
    foreach ([['Bank', $b['bank_name'] ?? null], ['Account holder', $b['bank_account_holder'] ?? null], ['Account number', $b['bank_account_number'] ?? null],
              ['Account type', $b['bank_account_type'] ?? null], ['Branch', $b['bank_branch_name'] ?? null], ['Branch code', $b['bank_branch_code'] ?? null],
              ['Reference', $inv['invoice_number']]] as [$k, $v]) {
      if (!$v) continue;
      $pdf->SetFont('Helvetica', 'B', 9.5); $pdf->Cell(36, 5.3, l1($k)); $pdf->SetFont('Helvetica', '', 9.5); $pdf->Cell($W - 36, 5.3, l1($v), 0, 1);
    }
  }
  $terms = $inv['payment_terms'] ?: ($b['payment_terms'] ?? null);
  foreach (array_filter([$inv['notes'] ?? null, $terms]) as $t) { $pdf->Ln(2); $pdf->SetTextColor(...$muted); $pdf->MultiCell($W, 4.8, l1($t)); }
  if (!empty($b['invoice_footer_note'])) { $pdf->Ln(4); $pdf->SetFont('Helvetica', 'I', 9.5); $pdf->SetTextColor(...$muted); $pdf->MultiCell($W, 5, l1($b['invoice_footer_note']), 0, 'C'); }
  return $pdf->Output('S');
}

/* ------------------------------------------------------------------ email ------------------------------------------------------------------ */
function fill_tpl(string $s, array $inv, array $b): string {
  $map = ['{{client_name}}' => $inv['client_name'], '{{invoice_number}}' => $inv['invoice_number'], '{{total}}' => rands($inv['total']),
    '{{balance}}' => rands(money2($inv['total'] - $inv['amount_paid'])), '{{due_date}}' => pretty_date($inv['due_date']), '{{company_name}}' => $b['company_name'] ?? 'L.C Digital Solution',
    '{{month}}' => (new DateTimeImmutable(substr((string)$inv['issue_date'], 0, 10)))->format('F Y')];
  return strtr($s, $map);
}

function invoice_email(array $inv, array $b): array {
  $subject = fill_tpl((string)($b['invoice_email_subject'] ?: 'Invoice {{invoice_number}} from {{company_name}}'), $inv, $b);
  $msg = (string)($b['invoice_email_message'] ?: "Hi {{client_name}},\n\nPlease find attached invoice {{invoice_number}} for {{total}}, due on {{due_date}}.\n\nYou can also view and download it online using the button below.\n\nThank you for your business.");
  $msg = fill_tpl($msg, $inv, $b);
  $link = invoice_link($inv);
  $paystack = ($inv['payment_method'] ?? '') === 'paystack';
  $btn = $paystack ? 'View &amp; pay invoice' : 'View invoice';
  $bal = money2($inv['total'] - $inv['amount_paid']);
  $bank = '';
  if (!$paystack && !empty($b['bank_account_number'])) {
    $rows = '';
    foreach ([['Bank', $b['bank_name'] ?? ''], ['Account holder', $b['bank_account_holder'] ?? ''], ['Account number', $b['bank_account_number'] ?? ''], ['Branch code', $b['bank_branch_code'] ?? ''], ['Reference', $inv['invoice_number']]] as [$k, $v])
      if ($v) $rows .= '<tr><td style="padding:3px 12px 3px 0;color:#64748b">' . h($k) . '</td><td style="padding:3px 0;font-weight:600">' . h($v) . '</td></tr>';
    $bank = '<p style="margin:18px 0 6px;font-weight:700">EFT payment details</p><table style="font-size:14px;border-collapse:collapse">' . $rows . '</table>';
  }
  $html = '<div style="background:#f1f5f9;padding:24px 12px;font-family:Arial,Helvetica,sans-serif"><div style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:12px;overflow:hidden;border:1px solid #e2e8f0">'
    . '<div style="background:#2563eb;color:#fff;padding:18px 24px"><div style="font-size:13px;opacity:.85">' . h($b['company_name'] ?? '') . '</div><div style="font-size:22px;font-weight:700">Invoice ' . h($inv['invoice_number']) . '</div></div>'
    . '<div style="padding:22px 24px;color:#111827;font-size:15px;line-height:1.55">' . nl2br(h($msg))
    . '<table style="width:100%;margin:18px 0;border-collapse:collapse;font-size:14px"><tr><td style="color:#64748b">Amount due</td><td style="text-align:right;font-size:20px;font-weight:700">' . h(rands($bal)) . '</td></tr>'
    . '<tr><td style="color:#64748b">Due date</td><td style="text-align:right">' . h(pretty_date($inv['due_date'])) . '</td></tr></table>'
    . '<p style="text-align:center;margin:22px 0"><a href="' . h($link) . '" style="background:#2563eb;color:#fff;text-decoration:none;padding:12px 26px;border-radius:8px;font-weight:700;display:inline-block">' . $btn . '</a></p>'
    . $bank . '</div><div style="padding:14px 24px;background:#f8fafc;color:#64748b;font-size:12px">' . h(implode(' · ', array_filter([$b['company_name'] ?? null, $b['company_phone'] ?? null, $b['company_email'] ?? null, $b['website'] ?? null]))) . '</div></div></div>';
  $text = $msg . "\n\nAmount due: " . rands($bal) . "\nDue date: " . pretty_date($inv['due_date']) . "\nView " . ($paystack ? 'and pay ' : '') . "online: $link\n";
  return [$subject, $html, $text];
}

/** Email one invoice to its client (PDF attached). Draft invoices become "sent". */
function send_invoice_email(string $invoiceId, string $actor, ?string $toOverride = null): array {
  $row = q_one('SELECT * FROM invoices WHERE id = ?', [$invoiceId]);
  if (!$row) throw new ApiError('Invoice not found.', 404);
  $inv = decode_row('invoices', $row);
  if ($inv['status'] === 'cancelled') throw new ApiError('This invoice is cancelled.', 400);
  $to = $toOverride ? array_map('trim', explode(',', $toOverride)) : [$inv['client_email']];
  $to = array_values(array_filter($to));
  if (!$to) throw new ApiError("This invoice has no client email address. Add one first.", 400);
  if ($inv['status'] === 'draft') { q("UPDATE invoices SET status = 'sent', updated_at = ? WHERE id = ?", [now_db(), $inv['id']]); $inv['status'] = 'sent'; }
  $b = settings();
  $cc = [];
  if (!empty($inv['recurring_id'])) { $cce = q_val('SELECT cc_emails FROM recurring_invoices WHERE id = ?', [$inv['recurring_id']]); if ($cce) $cc = array_filter(array_map('trim', explode(',', (string)$cce))); }
  [$subject, $html, $text] = invoice_email($inv, $b);
  $pdf = render_invoice_pdf($inv, $b);
  $bcc = !empty($b['invoice_bcc_self']) ? [(string)cfg('mail_from')] : [];
  $r = send_mail($to, $subject, $html, ['text' => $text, 'cc' => $cc, 'bcc' => $bcc, 'reply_to' => $b['company_email'] ?? cfg('mail_from'),
    'attachments' => [['name' => preg_replace('/[^A-Za-z0-9._-]/', '_', $inv['invoice_number']) . '.pdf', 'data' => $pdf, 'type' => 'application/pdf']], 'kind' => 'invoice', 'ref_id' => $inv['id']]);
  if ($r['sent']) q('UPDATE invoices SET emailed_at = ?, email_count = email_count + 1, last_email_error = NULL WHERE id = ?', [now_db(), $inv['id']]);
  else q('UPDATE invoices SET last_email_error = ? WHERE id = ?', [$r['error'], $inv['id']]);
  audit($actor, $r['sent'] ? 'invoice_emailed' : 'invoice_email_failed', 'invoice', $inv['id'], ['to' => $to, 'error' => $r['error']]);
  return ['sent' => $r['sent'], 'configured' => $r['configured'], 'error' => $r['error'], 'to' => $to, 'invoice_number' => $inv['invoice_number']];
}

/* ------------------------------------------------------------------ recurring ------------------------------------------------------------------ */
function interval_months(string $i): int { return ['monthly' => 1, 'quarterly' => 3, 'annually' => 12][$i] ?? 1; }

/** Next date after $from, $months later, on $day (clamped to the month's last day). */
function next_bill_date(string $from, int $months, int $day): string {
  $d = new DateTimeImmutable(substr($from, 0, 10));
  $first = $d->modify('first day of this month')->modify("+$months months");
  $last = (int)$first->format('t');
  return $first->setDate((int)$first->format('Y'), (int)$first->format('m'), min(max(1, $day), $last))->format('Y-m-d');
}
/** First run date on/after $from for a given bill day. */
function first_bill_date(string $from, int $day): string {
  $d = new DateTimeImmutable(substr($from, 0, 10));
  $last = (int)$d->format('t');
  $cand = $d->setDate((int)$d->format('Y'), (int)$d->format('m'), min(max(1, $day), $last));
  return $cand >= $d ? $cand->format('Y-m-d') : next_bill_date($d->format('Y-m-d'), 1, $day);
}

function period_label(string $runDate, string $interval): string {
  $d = new DateTimeImmutable($runDate);
  if ($interval === 'annually') return $d->format('Y') . '/' . $d->modify('+1 year')->format('y');
  if ($interval === 'quarterly') return $d->format('M') . '–' . $d->modify('+2 months')->format('M Y');
  return $d->format('F Y');
}

/** Creates (and emails) the invoice for one profile's current period. Returns a result row. */
function run_recurring_profile(array $p, string $actor, bool $send = true, bool $dry = false): array {
  $runDate = substr($p['next_run_date'], 0, 10);
  $res = ['profile' => $p['id'], 'client' => $p['client_name'], 'period' => $runDate];
  if ($dry) return $res + ['action' => 'would_invoice', 'amount' => (float)$p['amount']];
  $b = settings();
  db()->beginTransaction();
  try {
    // lock the profile row so two runs can't bill the same period
    $lock = q_one('SELECT next_run_date FROM recurring_invoices WHERE id = ? FOR UPDATE', [$p['id']]);
    if (!$lock || substr($lock['next_run_date'], 0, 10) !== $runDate) { db()->rollBack(); return $res + ['action' => 'skipped_already_done']; }
    if (q_val('SELECT 1 FROM recurring_invoice_runs WHERE recurring_id = ? AND period_date = ?', [$p['id'], $runDate])) {
      q('UPDATE recurring_invoices SET next_run_date = ? WHERE id = ?', [next_bill_date($runDate, interval_months($p['billing_interval']), (int)$p['bill_day']), $p['id']]);
      db()->commit(); return $res + ['action' => 'skipped_already_done'];
    }
    $label = period_label($runDate, $p['billing_interval']);
    $items = array_map(function ($it) use ($label) {
      $it['description'] = str_replace('{{period}}', $label, (string)($it['description'] ?? ''));
      return $it;
    }, (array)$p['items']);
    if (!$items) $items = [['description' => 'Services – ' . $label, 'quantity' => 1, 'unit_price' => (float)$p['amount']]];
    $sub = 0.0; foreach ($items as $it) $sub += (float)($it['quantity'] ?? 1) * (float)($it['unit_price'] ?? 0);
    $vatOn = !empty($b['vat_enabled']); $vatPct = $vatOn ? (float)($b['vat_percent'] ?? 15) : 0.0;
    $vat = money2($sub * $vatPct / 100);
    $dueDays = $p['due_days'] !== null ? (int)$p['due_days'] : (int)($b['invoice_due_days'] ?? 7);
    $issue = $runDate < sa_today() ? sa_today() : $runDate;
    $inv = row_insert('invoices', [
      'invoice_number' => next_doc_number('invoice'), 'client_id' => $p['client_id'], 'contract_id' => $p['contract_id'], 'recurring_id' => $p['id'],
      'client_name' => $p['client_name'], 'client_email' => $p['client_email'], 'client_phone' => $p['client_phone'], 'client_company' => $p['client_company'],
      'client_address' => $p['client_address'], 'issue_date' => $issue, 'due_date' => (new DateTimeImmutable($issue))->modify("+$dueDays days")->format('Y-m-d'),
      'items' => $items, 'subtotal' => money2($sub), 'vat_percent' => $vatPct, 'vat_amount' => $vat, 'discount' => 0, 'total' => money2($sub + $vat),
      'payment_method' => $p['payment_method'], 'source' => 'recurring', 'status' => 'sent', 'is_test' => (bool)$p['is_test'],
      'notes' => $p['notes'] ?: ('Billing period: ' . $label), 'token' => rand_hex(18),
    ]);
    q('INSERT INTO recurring_invoice_runs (recurring_id, period_date, invoice_id, created_at) VALUES (?,?,?,?)', [$p['id'], $runDate, $inv['id'], now_db()]);
    $next = next_bill_date($runDate, interval_months($p['billing_interval']), (int)$p['bill_day']);
    $stillActive = !$p['end_date'] || $next <= substr($p['end_date'], 0, 10);
    q('UPDATE recurring_invoices SET next_run_date = ?, last_run_at = ?, last_invoice_id = ?, last_error = NULL, active = ?, updated_at = ? WHERE id = ?',
      [$next, now_db(), $inv['id'], $stillActive ? 1 : 0, now_db(), $p['id']]);
    db()->commit();
  } catch (Throwable $e) { db()->rollBack(); q('UPDATE recurring_invoices SET last_error = ? WHERE id = ?', [mb_substr($e->getMessage(), 0, 300), $p['id']]); throw $e; }
  $res += ['action' => 'invoiced', 'invoice_id' => $inv['id'], 'invoice_number' => $inv['invoice_number'], 'amount' => $inv['total'], 'next_run_date' => $next];
  if ($send) {
    $m = send_invoice_email($inv['id'], $actor);
    $res['emailed'] = $m['sent']; $res['email_error'] = $m['error'];
    if (!$m['sent']) q('UPDATE recurring_invoices SET last_error = ? WHERE id = ?', ['Invoice created but email failed: ' . $m['error'], $p['id']]);
  }
  return $res;
}

/** Daily job: bill every active profile whose date has come. Emails that failed earlier are retried (max 3 tries). */
function run_recurring_invoices(string $actor, bool $dry = false, ?string $onlyId = null): array {
  $today = sa_today();
  $sql = 'SELECT * FROM recurring_invoices WHERE active = 1 AND next_run_date <= ? AND (end_date IS NULL OR next_run_date <= end_date)';
  $params = [$today];
  if ($onlyId) { $sql = 'SELECT * FROM recurring_invoices WHERE id = ? AND active = 1'; $params = [$onlyId]; }
  $out = [];
  foreach (decode_rows('recurring_invoices', q_all($sql . ' ORDER BY next_run_date', $params)) as $p) {
    try {
      // catch up at most 3 missed periods in one run (e.g. if cron was off), oldest first
      for ($n = 0; $n < 3; $n++) {
        $r = run_recurring_profile($p, $actor, true, $dry);
        $out[] = $r;
        if ($dry || $onlyId || ($r['action'] ?? '') !== 'invoiced' || ($r['next_run_date'] ?? '9999') > $today) break;
        $p = decode_row('recurring_invoices', q_one('SELECT * FROM recurring_invoices WHERE id = ?', [$p['id']]));
        if (!$p['active']) break;
      }
    } catch (Throwable $e) { log_error($e); $out[] = ['profile' => $p['id'], 'client' => $p['client_name'], 'action' => 'error', 'error' => $e->getMessage()]; }
  }
  if (!$dry) {
    // retry invoices whose email failed in the last 3 days
    foreach (q_all("SELECT i.id FROM invoices i WHERE i.source = 'recurring' AND i.emailed_at IS NULL AND i.last_email_error IS NOT NULL AND i.created_at > ? AND i.status NOT IN ('paid','cancelled') AND (SELECT COUNT(*) FROM email_log e WHERE e.ref_id = i.id) < 3", [gmdate('Y-m-d H:i:s', time() - 3 * 86400)]) as $r) {
      $m = send_invoice_email($r['id'], $actor); $out[] = ['invoice_id' => $r['id'], 'action' => 'email_retry', 'emailed' => $m['sent'], 'email_error' => $m['error']];
    }
  }
  return ['today' => $today, 'dry' => $dry, 'results' => $out, 'email_configured' => mail_configured()];
}
