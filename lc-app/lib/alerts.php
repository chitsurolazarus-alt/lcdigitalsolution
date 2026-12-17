<?php
// Missed-payment alerts (port of the billing-alerts edge function). Emails now go out through your own mailbox.
declare(strict_types=1);
require_once __DIR__ . '/mailer.php';

const HEADS_UP_DAYS = 3;

function zar($n): string { return 'R ' . number_format((float)$n, 2, '.', ' '); }
function day_diff(string $a, string $b): int { return (int)round((strtotime(substr($a, 0, 10) . ' UTC') - strtotime(substr($b, 0, 10) . ' UTC')) / 86400); }
function sa_date(?string $iso): ?string { if (!$iso) return null; return (new DateTimeImmutable($iso))->setTimezone(new DateTimeZone('Africa/Johannesburg'))->format('Y-m-d'); }
function long_date(string $d): string { return (new DateTimeImmutable(substr($d, 0, 10)))->format('j F Y'); }
function is_date_str($s): bool { return is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}/', $s) && strtotime(substr($s, 0, 10)) !== false; }

function fn_billing_alerts(array $b, string $actor): array {
  $to = (string)cfg('alert_email', cfg('mail_from'));
  $emailOk = mail_configured();
  if (!empty($b['status'])) return ['email_configured' => $emailOk, 'to' => $to];
  if (!empty($b['test'])) {
    $r = send_mail($to, 'Test: L.C billing alerts are working', '<p>This is a test alert from your L.C Digital Solution billing dashboard.</p>', ['kind' => 'alert_test']);
    return ['email_configured' => $r['configured'], 'sent' => $r['sent'], 'error' => $r['error'], 'to' => $to];
  }
  $today = sa_today(); $found = [];
  $push = function ($kind, $refType, $refId, $due, $c, $amount, $detail) use (&$found) {
    $found[] = ['kind' => $kind, 'ref_type' => $refType, 'ref_id' => $refId, 'due_date' => $due, 'client_id' => $c['client_id'] ?? null, 'client_name' => $c['client_name'] ?? '', 'amount' => $amount, 'detail' => $detail];
  };
  $openInvoiceContracts = [];
  foreach (decode_rows('invoices', q_all("SELECT * FROM invoices WHERE status IN ('sent','partially_paid','overdue')")) as $i) {
    $bal = money2($i['total'] - $i['amount_paid']);
    if ($bal <= 0.005 || !is_date_str($i['due_date'])) continue;
    if ($i['contract_id']) $openInvoiceContracts[$i['contract_id']] = true;
    $d = substr($i['due_date'], 0, 10); $n = day_diff($d, $today);
    $det = ['ref' => $i['invoice_number'], 'phone' => $i['client_phone']];
    if ($n < 0) $push('overdue', 'invoice', $i['id'], $d, $i, $bal, $det);
    elseif ($n === HEADS_UP_DAYS) $push('due_soon', 'invoice', $i['id'], $d, $i, $bal, $det);
  }
  foreach (decode_rows('contracts', q_all("SELECT * FROM contracts WHERE status IN ('signed','imported')")) as $c) {
    if ($c['subscription_status'] === 'attention') { $push('failed', 'subscription', $c['id'], null, $c, (float)$c['recurring_amount'], ['ref' => $c['contract_number'], 'phone' => $c['client_phone'], 'auto' => $c['auto_retry'] ?? true]); continue; }
    if ($c['billing_type'] === 'recurring') {
      if ($c['subscription_status'] === 'active' && $c['next_payment_date']) {
        $d = sa_date($c['next_payment_date']);
        if (day_diff($d, $today) === HEADS_UP_DAYS) $push('due_soon', 'subscription', $c['id'], $d, $c, (float)$c['recurring_amount'], ['ref' => $c['contract_number'], 'phone' => $c['client_phone']]);
      }
      continue;
    }
    if (isset($openInvoiceContracts[$c['id']]) || $c['payment_status'] === 'paid') continue;
    foreach ((is_array($c['payment_schedule']) ? $c['payment_schedule'] : []) as $row) {
      if (($row['status'] ?? '') === 'paid' || !is_date_str($row['due'] ?? null)) continue;
      $d = substr($row['due'], 0, 10); $n = day_diff($d, $today);
      $det = ['ref' => trim(($c['contract_number'] ?? '') . ' ' . ($row['label'] ?? '')), 'phone' => $c['client_phone']];
      $rid = $c['id'] . ':' . ($row['no'] ?? '');
      if ($n < 0) $push('overdue', 'schedule', $rid, $d, $c, (float)$row['amount'], $det);
      elseif ($n === HEADS_UP_DAYS) $push('due_soon', 'schedule', $rid, $d, $c, (float)$row['amount'], $det);
    }
  }
  $fresh = [];
  foreach ($found as $a) {
    $ex = $a['due_date'] ? q_one('SELECT id, created_at FROM billing_alerts WHERE kind=? AND ref_type=? AND ref_id=? AND due_date=?', [$a['kind'], $a['ref_type'], $a['ref_id'], $a['due_date']])
                         : q_one('SELECT id, created_at FROM billing_alerts WHERE kind=? AND ref_type=? AND ref_id=? AND due_date IS NULL', [$a['kind'], $a['ref_type'], $a['ref_id']]);
    if (!$ex) $fresh[] = $a;
    elseif ($a['kind'] === 'failed' && strtotime($ex['created_at'] . ' UTC') < time() - 14 * 86400) { q('DELETE FROM billing_alerts WHERE id = ?', [$ex['id']]); $fresh[] = $a; }
  }
  if (!empty($b['dry'])) return ['dry' => true, 'found' => count($found), 'new' => $fresh, 'email_configured' => $emailOk];
  if (!$fresh) return ['found' => count($found), 'new' => 0, 'email_configured' => $emailOk];
  $ids = [];
  foreach ($fresh as $a) { try { $ids[] = row_insert('billing_alerts', $a)['id']; } catch (PDOException $e) { /* already recorded by a parallel run */ } }
  $groups = ['failed' => [], 'overdue' => [], 'due_soon' => []];
  foreach ($fresh as $a) $groups[$a['kind']][] = $a;
  $line = function ($a) use ($today) {
    $ref = !empty($a['detail']['ref']) ? ' for ' . $a['detail']['ref'] : '';
    if ($a['kind'] === 'failed') return "{$a['client_name']}: " . zar($a['amount']) . " subscription payment$ref FAILED (" . (($a['detail']['auto'] ?? true) ? 'retried automatically every day for 14 days' : 'automatic retries are OFF, open Payments to retry') . ')';
    if ($a['kind'] === 'overdue') return "{$a['client_name']}: " . zar($a['amount']) . "$ref was due " . long_date($a['due_date']) . ' (' . (-day_diff($a['due_date'], $today)) . ' day(s) overdue)';
    return "{$a['client_name']}: " . zar($a['amount']) . "$ref is due " . long_date($a['due_date']);
  };
  $sec = function ($title, $arr) use ($line) { return $arr ? '<h3 style="margin:18px 0 6px">' . h($title) . '</h3><ul>' . implode('', array_map(fn($a) => '<li>' . h($line($a)) . '</li>', $arr)) . '</ul>' : ''; };
  $html = '<div style="font-family:Arial,sans-serif;font-size:14px;color:#111"><p>Hi Lazarus, here is your billing update.</p>'
    . $sec('Renewal payments that failed', $groups['failed']) . $sec('Payments overdue', $groups['overdue']) . $sec('Payments due in ' . HEADS_UP_DAYS . ' days', $groups['due_soon'])
    . '<p style="margin-top:18px">Open your dashboard → Billing to see each client, send a WhatsApp reminder, or view their payment history.</p></div>';
  $n = count($fresh);
  $subject = ($groups['failed'] ? 'Failed renewal' : ($groups['overdue'] ? 'Overdue payment' : 'Payment due soon')) . ": $n billing alert" . ($n === 1 ? '' : 's');
  $r = send_mail($to, $subject, $html, ['kind' => 'billing_alert']);
  if ($ids) {
    $ph = implode(',', array_fill(0, count($ids), '?'));
    if ($r['sent']) q("UPDATE billing_alerts SET emailed_at = ? WHERE id IN ($ph)", array_merge([now_db()], $ids));
    else q("UPDATE billing_alerts SET email_error = ? WHERE id IN ($ph)", array_merge([$r['error'] ?? 'not sent'], $ids));
  }
  return ['found' => count($found), 'new' => $n, 'email_configured' => $r['configured'], 'emailed' => $r['sent'], 'error' => $r['error'], 'actor' => $actor];
}
