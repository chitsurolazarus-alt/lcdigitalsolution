<?php
// Replacement for the Supabase Edge Functions: POST /api/fn.php?name=<function>
require __DIR__ . '/_boot.php';
require_once APP_DIR . '/lib/data.php';
require_once APP_DIR . '/lib/paystack.php';
api(function () {
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new ApiError('Method not allowed.', 405);
  require_same_site();
  $name = (string)($_GET['name'] ?? '');
  $b = body_json($name === 'mail-send' ? 22_000_000 : 2_000_000);   // emails can carry files
  if ($name === 'paystack-init') {
    if (rate_limited('psinit:' . client_ip(), 20, 600)) throw new ApiError('Too many requests. Please wait a few minutes.', 429);
    return fn_paystack_init($b);
  }
  if ($name === 'invoice-pdf-public') {   // the token is the secret
    if (rate_limited('invpdf:' . client_ip(), 30, 600)) throw new ApiError('Too many requests. Please wait a few minutes.', 429);
    require_once APP_DIR . '/lib/invoicing.php';
    $t = (string)($b['token'] ?? '');
    $r = $t === '' ? null : q_one("SELECT * FROM invoices WHERE token = ? AND status <> 'draft'", [$t]);
    if (!$r) throw new ApiError('Invoice not found.', 404);
    $inv = decode_row('invoices', $r);
    return ['pdf_base64' => base64_encode(render_invoice_pdf($inv, settings())), 'filename' => invoice_filename($inv)];
  }
  $who = require_admin()['email'];
  switch ($name) {
    case 'paystack-plan': return fn_paystack_plan($b);
    case 'paystack-subscription': return fn_paystack_subscription($b, $who);
    case 'paystack-sync': return fn_paystack_sync($b, $who);
    case 'paystack-import': return fn_paystack_import($b, $who);
    case 'paystack-retry': return fn_paystack_retry($b, $who);
    case 'billing-alerts': require_once APP_DIR . '/lib/alerts.php'; return fn_billing_alerts($b, $who);
    case 'site-scan': require_once APP_DIR . '/lib/scan.php'; return fn_site_scan($b, $who);
    // ---- 2027 dashboard ----
    case 'today': require_once APP_DIR . '/lib/desk27.php'; schema_map(); return ['items' => today_list(), 'money' => money_summary(), 'ai' => (string)cfg('claude_api_key', '') !== '', 'paystack' => (string)cfg('paystack_secret', '') !== ''];
    case 'plan-load': schema_map(); require_once APP_DIR . '/lib/plan27.php'; return plan_load($b);
    case 'plan-remind': schema_map(); require_once APP_DIR . '/lib/plan27.php'; return plan_remind_set($b);
    case 'ai-write': require_once APP_DIR . '/lib/desk27.php'; return ai_write($b);
    case 'chats': case 'chat-open': case 'chat-reply': case 'chat-bot': case 'chat-delete': case 'push-key': case 'push-on': case 'push-off': case 'push-test':
      schema_map(); require_once APP_DIR . '/lib/chat.php'; return chat_admin($name, $b);
    case 'books': schema_map(); require_once APP_DIR . '/lib/viewers27.php'; after_reply(function () { require_once APP_DIR . '/lib/replies27.php'; replies_check(120); }); return books_page($b);
    case 'books-ask': schema_map(); require_once APP_DIR . '/lib/viewers27.php'; return books_ask($b);
    case 'books-set': schema_map(); require_once APP_DIR . '/lib/viewers27.php'; return books_set($b);
    case 'shops': schema_map(); require_once APP_DIR . '/lib/shops27.php'; bk_demos(); return bk_admin();
    case 'shops-set': schema_map(); require_once APP_DIR . '/lib/shops27.php'; return bk_admin_set($b);
    case 'partner': schema_map(); require_once APP_DIR . '/lib/partner27.php'; return pt_boss();
    case 'partner-set': schema_map(); require_once APP_DIR . '/lib/push.php'; require_once APP_DIR . '/lib/partner27.php'; return pt_boss_set($b);
    case 'replies': schema_map(); require_once APP_DIR . '/lib/replies27.php'; after_reply(fn() => replies_check(120)); return replies_all();
    case 'reply-set': require_once APP_DIR . '/lib/replies27.php'; return reply_set($b);
    case 'promise-add': require_once APP_DIR . '/lib/replies27.php'; return promise_add($b);
    case 'mail-list': require_once APP_DIR . '/lib/inbox.php'; return inbox_list($b);
    case 'mail-read': require_once APP_DIR . '/lib/inbox.php'; return inbox_read($b);
    case 'mail-send': require_once APP_DIR . '/lib/inbox.php'; return inbox_send($b);
    case 'portal-reply':
      require_once APP_DIR . '/lib/site27.php'; require_once APP_DIR . '/lib/mailer.php';
      $c = q_one('SELECT * FROM clients WHERE id = ?', [(string)($b['client_id'] ?? '')]); $t = need($b, 'body', 1, 4000);
      if (!$c) throw new ApiError('Client not found.', 404);
      row_insert('portal_messages', ['client_id' => $c['id'], 'from_client' => false, 'body' => $t, 'is_read' => true]);
      $m = $c['email'] ? send_mail($c['email'], 'New message from L.C Digital Solution', '<div style="font:15px/1.6 Arial,sans-serif;color:#0C1224"><p>Hi ' . h($c['name']) . ',</p><p>' . nl2br(h($t)) . '</p><p><a href="' . h(rtrim((string)cfg('site_url'), '/')) . '/client.html" style="color:#0059E0">Open your client area to reply</a></p></div>', ['kind' => 'portal', 'log_body' => $t]) : ['sent' => false, 'error' => 'This client has no email address.'];
      return ['ok' => true, 'emailed' => $m['sent'], 'email_error' => $m['error']];
    // ---- emailed invoices ----
    case 'send-invoice':
      require_once APP_DIR . '/lib/invoicing.php';
      if (rate_limited('send-invoice', 60, 3600)) throw new ApiError('Too many emails in the last hour. Please wait a bit.', 429);
      return send_invoice_email((string)($b['invoice_id'] ?? ''), $who, isset($b['to']) ? (string)$b['to'] : null);
    case 'recurring-run':
      require_once APP_DIR . '/lib/invoicing.php';
      return run_recurring_invoices($who, ($b['dry'] ?? true) !== false, isset($b['id']) ? (string)$b['id'] : null);
    case 'invoice-pdf':
      require_once APP_DIR . '/lib/invoicing.php';
      $r = q_one('SELECT * FROM invoices WHERE id = ?', [(string)($b['invoice_id'] ?? '')]);
      if (!$r) throw new ApiError('Invoice not found.', 404);
      $inv = decode_row('invoices', $r);
      return ['pdf_base64' => base64_encode(render_invoice_pdf($inv, settings())), 'filename' => invoice_filename($inv)];
    case 'email-status':
      require_once APP_DIR . '/lib/mailer.php';
      $last = q_one("SELECT * FROM cron_runs WHERE job = 'daily' ORDER BY started_at DESC LIMIT 1");
      return ['email_configured' => mail_configured(), 'from' => cfg('mail_from'), 'last_cron' => $last ? ['at' => iso_from_db($last['started_at']), 'status' => $last['status'], 'message' => $last['message']] : null];
    case 'email-test':
      require_once APP_DIR . '/lib/mailer.php';
      $r = send_mail((string)cfg('alert_email', cfg('mail_from')), 'Test email from your L.C website', '<p>Your website can send email from ' . h(cfg('mail_from')) . '. 🎉</p>', ['kind' => 'test']);
      return $r;
  }
  throw new ApiError('Unknown function.', 404);
});
