<?php
// Outgoing email through your own cPanel mailbox (SMTP), using PHPMailer.
declare(strict_types=1);

require_once APP_DIR . '/vendor/phpmailer/Exception.php';
require_once APP_DIR . '/vendor/phpmailer/PHPMailer.php';
require_once APP_DIR . '/vendor/phpmailer/SMTP.php';

use PHPMailer\PHPMailer\PHPMailer;

function mail_configured(): bool { return (string)cfg('smtp_pass', '') !== '' && (string)cfg('smtp_user', '') !== ''; }

/**
 * @param string|array $to  one address or a list
 * @param array $opts ['text'=>..., 'cc'=>[], 'bcc'=>[], 'reply_to'=>..., 'attachments'=>[['name'=>..,'data'=>..,'type'=>..]], 'kind'=>..., 'ref_id'=>...]
 * @return array{configured:bool, sent:bool, error:?string}
 */
function send_mail($to, string $subject, string $html, array $opts = []): array {
  schema_map();   // makes sure the tables are up to date
  $list = array_values(array_filter(array_map('trim', is_array($to) ? $to : [$to])));
  $res = ['configured' => mail_configured(), 'sent' => false, 'error' => null];
  if (!$res['configured']) { $res['error'] = 'Email is not set up yet (SMTP password missing in config.php).'; return $res; }
  if (!$list) { $res['error'] = 'No recipient email address.'; return $res; }
  // Outgoing email is capped by the host (600/hour); keep a safety margin.
  if (rate_limited('mail-hour', 400, 3600)) { $res['error'] = 'Hourly email limit reached; will retry later.'; return $res; }
  $m = new PHPMailer(true);
  try {
    $m->isSMTP();
    $m->Host = (string)cfg('smtp_host');
    $m->Port = (int)cfg('smtp_port', 465);
    $sec = (string)cfg('smtp_secure', 'ssl');
    if ($sec === 'none') { $m->SMTPAuth = false; $m->SMTPSecure = ''; $m->SMTPAutoTLS = false; }   // local testing only
    else {
      $m->SMTPAuth = true;
      $m->Username = (string)cfg('smtp_user');
      $m->Password = (string)cfg('smtp_pass');
      $m->SMTPSecure = $sec === 'tls' ? PHPMailer::ENCRYPTION_STARTTLS : PHPMailer::ENCRYPTION_SMTPS;
    }
    $m->Timeout = 20;
    $m->CharSet = 'UTF-8';
    $m->setFrom((string)cfg('mail_from', cfg('smtp_user')), (string)cfg('mail_from_name', 'L.C Digital Solution'));
    foreach ($list as $a) { if (!PHPMailer::validateAddress($a)) throw new RuntimeException("Invalid email address: $a"); $m->addAddress($a); }
    foreach (($opts['cc'] ?? []) as $a) if (PHPMailer::validateAddress($a)) $m->addCC($a);
    foreach (($opts['bcc'] ?? []) as $a) if (PHPMailer::validateAddress($a)) $m->addBCC($a);
    if (!empty($opts['reply_to'])) $m->addReplyTo($opts['reply_to']);
    foreach (($opts['headers'] ?? []) as $k => $v) if ($v !== '') $m->addCustomHeader($k, str_replace(["\r", "\n"], ' ', (string)$v));
    $m->Subject = str_replace(["\r", "\n"], ' ', $subject);
    $m->isHTML(true);
    $m->Body = $html;
    $m->AltBody = $opts['text'] ?? trim(html_entity_decode(strip_tags(preg_replace('#<br\s*/?>|</p>|</li>|</h\d>#i', "\n", $html)), ENT_QUOTES, 'UTF-8'));
    foreach (($opts['attachments'] ?? []) as $at) $m->addStringAttachment($at['data'], $at['name'], PHPMailer::ENCODING_BASE64, $at['type'] ?? 'application/pdf');
    $m->send();
    $res['sent'] = true;
    if (!empty($opts['want_mime'])) $res['mime'] = $m->getSentMIMEMessage();
  } catch (Throwable $e) {
    $res['error'] = mb_substr($m->ErrorInfo ?: $e->getMessage(), 0, 300);
  }
  try {
    q('INSERT INTO email_log (id, created_at, to_email, subject, kind, ref_id, ok, error, body) VALUES (?,?,?,?,?,?,?,?,?)',
      [uuid4(), now_db(), implode(', ', $list), mb_substr($subject, 0, 250), $opts['kind'] ?? null, $opts['ref_id'] ?? null, $res['sent'] ? 1 : 0, $res['error'], isset($opts['log_body']) ? mb_substr((string)$opts['log_body'], 0, 200000) : null]);
  } catch (Throwable $e) { log_error($e); }
  return $res;
}
