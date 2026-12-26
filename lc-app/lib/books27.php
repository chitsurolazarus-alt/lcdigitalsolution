<?php
// The accountant, step 1: reads the bank's own emails, writes down every payment, and learns how to sort them.
declare(strict_types=1);
require_once __DIR__ . '/inbox.php';
require_once __DIR__ . '/site27.php';
require_once __DIR__ . '/push.php';

const BOOKS = ['lcds' => 'L.C Digital Solution', 'lcgh' => 'LC Global Holdings'];
const OUT_KINDS = ['Hosting', 'Software', 'Transport', 'Data', 'Equipment', 'Freelancers', 'Partner pay', 'Marketing', 'Meals', 'Bank fees', 'Tax', 'Driver pay', 'Fuel', 'Car costs', 'Other', 'Money to me', 'Money to the other director', 'Saving for a goal', 'Between my accounts'];
const IN_KINDS = ['Client payment', 'Money I put in', 'Refund', 'Loan', 'Other money in', 'Back from savings', 'Between my accounts'];
const NOT_COST = ['Money to me', 'Money to the other director', 'Between my accounts', 'Tax', 'Saving for a goal'];   // money that leaves the bank but is not a business expense

function upgrade_books(): void {
  $e = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
  db()->exec("CREATE TABLE IF NOT EXISTS bank_accounts (id CHAR(36) PRIMARY KEY, tail VARCHAR(20) NOT NULL UNIQUE, label VARCHAR(80) NULL, book VARCHAR(10) NOT NULL DEFAULT 'ask', balance DECIMAL(14,2) NULL, balance_at DATETIME(6) NULL, last_mail DATETIME(6) NULL, created_at DATETIME(6) NULL, updated_at DATETIME(6) NULL)$e");
  db()->exec("CREATE TABLE IF NOT EXISTS bank_rules (id CHAR(36) PRIMARY KEY, direction VARCHAR(4) NOT NULL, word VARCHAR(120) NOT NULL, category VARCHAR(40) NOT NULL, created_at DATETIME(6) NULL, updated_at DATETIME(6) NULL, UNIQUE KEY bank_rules_word (direction, word))$e");
  db()->exec("CREATE TABLE IF NOT EXISTS bank_tx (id CHAR(36) PRIMARY KEY, line_key CHAR(64) NULL UNIQUE, tail VARCHAR(20) NULL, book VARCHAR(10) NOT NULL DEFAULT 'ask', direction VARCHAR(4) NOT NULL, amount DECIMAL(14,2) NOT NULL, who VARCHAR(160) NOT NULL, how VARCHAR(60) NULL, happened_at DATETIME NOT NULL COMMENT 'South African time',
    category VARCHAR(40) NULL, guess VARCHAR(40) NULL, status VARCHAR(6) NOT NULL DEFAULT 'ask', doubt TINYINT(1) NOT NULL DEFAULT 0, note VARCHAR(300) NULL, expense_id CHAR(36) NULL, made_expense TINYINT(1) NOT NULL DEFAULT 0, line VARCHAR(400) NULL, created_at DATETIME(6) NULL, updated_at DATETIME(6) NULL, KEY bank_tx_when (book, happened_at), KEY bank_tx_open (status))$e");
}

/* ------------------------------------------------------------------ reading one FNB message ------------------------------------------------------------------ */
/** Example with made-up numbers: "FNB:-) R100.00 reserved for purchase @ Some Shop from Cheque Account..000000 using card..0000. Avail R50. 1Jan 12:00" */
function fnb_parse(string $text, int $mailTime): ?array {
  $t = trim((string)preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $text)));
  if (!preg_match('/FNB ?:-\) ?(.*?\d{1,2} ?[A-Z][a-z]{2} \d{2}:\d{2})/u', $t, $m)) return null; $s = trim($m[1]);
  if (!preg_match('/^R ?((?:\d{1,3}(?:[ ,]\d{3})+|\d+)(?:\.\d{2})?) (.*)$/u', $s, $a)) return null; $amount = (float)str_replace([' ', ','], '', $a[1]); $r = $a[2];
  if ($amount <= 0 || preg_match('/\b(declined|unsuccessful|not successful|insufficient|failed|cancelled)\b/i', $r)) return null;
  preg_match('/(\d{1,2}) ?([A-Z][a-z]{2}) (\d{2}:\d{2})$/', $s, $d); $sa = new DateTimeImmutable('@' . ($mailTime + 7200)); $w = date_create_immutable("$d[1] $d[2] " . $sa->format('Y') . " $d[3]"); if (!$w) return null;
  if ($w->getTimestamp() > $mailTime + 7200 + 2 * 86400) $w = $w->modify('-1 year');   // an email from December read in January
  $avail = preg_match('/Avail R ?(-?[\d ,]+(?:\.\d{2})?)/', $r, $x) ? (float)str_replace([' ', ','], '', $x[1]) : null; $ref = preg_match('/Ref\. ?(.+?)\. \d{1,2} ?[A-Z][a-z]{2} \d{2}:\d{2}$/u', $r, $x) ? trim($x[1]) : ''; $ch = preg_match('/@ ([^.]+?)(?:\.| from | using |$)/u', $r, $x) ? trim($x[1]) : '';
  $acc = '([\p{L}][\p{L}\p{N} \/&\'-]*?) ?\.\. ?(\d{3,})';
  if (preg_match("/^t\/fer from $acc to $acc/iu", $r, $x)) return ['dir' => 'move', 'tail' => $x[2], 'label' => $x[1], 'to' => $x[4], 'to_label' => $x[3], 'who' => 'To ' . $x[3] . ' ..' . $x[4], 'how' => $ch, 'amount' => $amount, 'avail' => $avail, 'at' => $w->format('Y-m-d H:i:s'), 'line' => $s];
  if (preg_match('/reserved for purchase|purchase/i', $r)) { $dir = 'out'; $who = preg_match('/@ (.+?) from /u', $r, $x) ? preg_replace('/^[A-Za-z0-9]{2,4}\*/', '', $x[1]) : 'Card purchase'; $how = 'Card'; preg_match("/from $acc/iu", $r, $x); }
  elseif (preg_match("/^(?:paid|deposited|refunded|reversed|transferred|sent|credited)?.{0,30}?\bto $acc/iu", $r, $x) && !preg_match('/\bfrom .+\.\.\d/i', $r)) { $dir = 'in'; $who = $ref ?: 'Money in'; $how = $ch; }
  elseif (preg_match("/from $acc/iu", $r, $x)) { $dir = 'out'; $cash = preg_match('/withdrawn/i', $r); $who = $cash ? 'Cash from the ATM' : ($ref ?: ($ch ?: 'Money out')); $how = $cash ? 'Cash' : $ch; }
  else return null;
  if (empty($x[2])) return null; if (preg_match('/\b(reversed|refund)/i', $r)) $dir = 'in';
  return ['dir' => $dir, 'tail' => $x[2], 'label' => trim($x[1]), 'who' => mb_strtoupper(mb_substr(trim((string)$who), 0, 1)) . mb_substr(trim((string)$who), 1, 159), 'how' => mb_substr((string)$how, 0, 60), 'amount' => $amount, 'avail' => $avail, 'at' => $w->format('Y-m-d H:i:s'), 'line' => mb_substr($s, 0, 400)];
}
/** A first guess from the name. It is only a suggestion until you say yes. */
function kind_guess(string $dir, string $who, string $how): ?string {
  if ($dir === 'move') return 'Between my accounts'; $w = strtolower("$who $how");
  if ($dir === 'in') return preg_match('/lazarus|chitsuro/', $w) ? 'Money I put in' : (preg_match('/refund|revers/', $w) ? 'Refund' : 'Client payment');
  if (preg_match('/\binvest|\bsavings?\b|notice account|money maximi/u', $w)) return 'Saving for a goal';
  foreach (['Hosting' => 'domains?\.?co|domains|afrihost|xneelo|hetzner|godaddy|namecheap|hostinger|vercel|supabase|cpanel|1-?grid', 'Software' => 'claude|anthropic|openai|chatgpt|google|apple|canva|github|microsoft|adobe|figma|cloudflare|envato|elevenlabs|zoom', 'Data' => 'vodacom|mtn|telkom|cell ?c|\brain\b|airtime|data bundle|bundles',
    'Transport' => 'bolt|uber|indrive|shell|engen|\bbp\b|sasol|astron|total ?energies|caltex|gautrain|flysafair|airlink|lift air|parking|tolls?', 'Meals' => 'mrd|mr d|kfc|nandos|steers|mcdonald|debonairs|pnp|pick n pay|checkers|woolworths|shoprite|spar|restaurant|cafe|coffee|fresh x', 'Equipment' => 'takealot|amazon|incredible|evetech|istore|hifi|computer',
    'Marketing' => 'facebook|\bmeta\b|facebk|tiktok|linkedin|instagram|print|vistaprint|signs?', 'Tax' => '\bsars\b', 'Bank fees' => 'service fee|#[^#]*\bfees?\b|\bfooi|declined|bank charge|monthly fee|\bfnb\b|commission', 'Money to me' => 'lazarus|chitsuro|cash'] as $k => $re) if (preg_match("/$re/u", $w)) return $k;
  return null;
}
/** The part of a name that stays the same every time, so one answer works for the next payment too. */
function rule_word(string $who): string { $w = strtolower(trim((string)preg_replace('/\s+/', ' ', preg_replace('/[^\p{L}\s]+/u', ' ', $who)))); $w = preg_replace('/ (cpt|cap|joh|jhb|pta|pre|tsh|cla|sou|dbn|za)$/', '', $w); return mb_substr($w, 0, 120); }

/* ------------------------------------------------------------------ writing it down ------------------------------------------------------------------ */
/** Called by the mailbox reader for every email from FNB. Returns the payment, or null when there is nothing to write down. */
function books_take(Imap $m, int $uid, array $h): ?array {
  $o = ['text' => '', 'html' => '', 'files' => []]; foreach ($m->cmd("UID FETCH $uid (BODY.PEEK[]<0.200000>)") as $p) if (isset($p[1])) { mime_walk($p[1], $o); break; }
  $body = trim($o['text']) !== '' ? $o['text'] : html_to_text($o['html']); $x = fnb_parse($body, $h['_at']) ?? fnb_parse(mime_h($h['subject'] ?? ''), $h['_at']);
  if (!$x) return null; $x['doubt'] = (bool)preg_match('/dkim=(fail|permerror)/i', $h['authentication-results'] ?? ''); return books_add($x);
}
function books_add(array $x): ?array {
  $a = q_one('SELECT * FROM bank_accounts WHERE tail = ?', [$x['tail']]);
  if (!$a) { $a = row_insert('bank_accounts', ['tail' => $x['tail'], 'label' => mb_substr($x['label'], 0, 80), 'book' => 'ask']); $a['new'] = true; }
  q('UPDATE bank_accounts SET last_mail = ? WHERE tail = ?', [now_db(), $x['tail']]);
  if ($a['book'] === 'personal') return null;   // your own money is never written down
  if ($x['avail'] !== null && (empty($a['balance_at']) || strcmp(substr((string)$a['balance_at'], 0, 19), $x['at']) <= 0)) q('UPDATE bank_accounts SET balance = ?, balance_at = ? WHERE tail = ?', [$x['avail'], $x['at'], $x['tail']]);
  $key = hash('sha256', $x['tail'] . '|' . $x['dir'] . '|' . $x['amount'] . '|' . $x['at'] . '|' . mb_strtolower($x['who']) . '|' . ($x['avail'] ?? '')); if (q_val('SELECT 1 FROM bank_tx WHERE line_key = ?', [$key])) return null;
  // a statement you uploaded may already have this one: mark it as the same payment instead of writing it twice
  if (isset(schema_map()['bank_tx']['st_key']) && $x['dir'] !== 'move' && ($s = q_val("SELECT id FROM bank_tx WHERE tail = ? AND direction = ? AND amount = ? AND line_key IS NULL AND st_key IS NOT NULL AND ABS(DATEDIFF(happened_at, ?)) <= 4 LIMIT 1", [$x['tail'], $x['dir'], $x['amount'], substr($x['at'], 0, 10)]))) { q('UPDATE bank_tx SET line_key = ? WHERE id = ?', [$key, $s]); return null; }
  $dir = $x['dir'] === 'move' ? 'out' : $x['dir']; $doubt = !empty($x['doubt']); $rule = $x['dir'] === 'move' ? 'Between my accounts' : ($doubt ? null : rule_find($dir, $x['who']));
  $r = row_insert('bank_tx', ['line_key' => $key, 'tail' => $x['tail'], 'book' => $a['book'], 'direction' => $dir, 'amount' => $x['amount'], 'who' => $x['who'], 'how' => $x['how'] ?: null, 'happened_at' => sa_stamp($x['at']), 'guess' => $rule ?? kind_guess($x['dir'], $x['who'], $x['how']), 'line' => $x['line'], 'doubt' => $doubt]);
  if ($rule && $a['book'] !== 'ask') { q("UPDATE bank_tx SET category = ?, status = 'ok' WHERE id = ?", [$rule, $r['id']]); tx_expense($r['id']); $r['status'] = 'ok'; }
  return $r + ['new_account' => !empty($a['new'])];
}
/** The bank's own clock time is kept as it is, so a payment at 00:30 stays on the right day. */
function sa_stamp(string $at): string { return str_replace(' ', 'T', $at) . 'Z'; }
function rule_find(string $dir, string $who): ?string {
  $w = rule_word($who); $k = $w === '' ? null : (q_val('SELECT category FROM bank_rules WHERE direction = ? AND word = ? AND category <> \'?\'', [$dir, $w]) ?: null);
  // more than one person uses the card, so cash is always asked
  return $k && str_starts_with($k, 'Money to') && preg_match('/\b(cash|atm|withdraw\w*)\b/i', $who) && q_val('SELECT 1 FROM viewers LIMIT 1') ? null : $k;
}
/* ------------------------------------------------------------------ client payments and invoices ------------------------------------------------------------------ */
/** Step 2 needs to remember which payment on which invoice the money became. */
function upgrade_books2(): void {
  foreach (['payment_id CHAR(36) NULL', 'made_payment TINYINT(1) NOT NULL DEFAULT 0', 'old_due DATE NULL', 'old_status VARCHAR(20) NULL'] as $c) try { db()->exec("ALTER TABLE bank_tx ADD COLUMN $c"); } catch (PDOException $e) { if (($e->errorInfo[1] ?? 0) !== 1060) throw $e; }
}
const OPEN_INV = "SELECT id, invoice_number, client_id, client_name, client_company, client_phone, client_email, total, amount_paid, deposit_amount, due_date, status, is_test, contract_id FROM invoices WHERE is_test = 0 AND status NOT IN ('draft','paid','cancelled') AND total - amount_paid > 0.005";
function name_words(string $s): array { return array_values(array_diff(array_filter(explode(' ', rule_word($s)), fn($w) => mb_strlen($w) > 2), ['the', 'and', 'pty', 'ltd', 'inv', 'invoice', 'payment', 'deposit', 'website', 'trading', 'enterprise', 'enterprises', 'services', 'solutions', 'projects', 'project', 'group', 'construction', 'transport', 'logistics', 'holdings', 'company', 'digital', 'for', 'from'])); }
/** Which invoice could this money be for? Best first. Only suggestions: you confirm. */
function tx_matches(array $t, array $open): array {
  if ($t['direction'] !== 'in' || preg_match('/paystack/i', $t['who'])) return []; $a = money2($t['amount']); $w = name_words($t['who']); $digits = preg_replace('/\D/', '', $t['who']); $o = [];
  $day = substr($t['happened_at'], 0, 10);
  foreach (q_all("SELECT p.id, i.id invoice_id, i.invoice_number, i.client_name FROM payments p JOIN invoices i ON i.id = p.invoice_id WHERE p.is_test = 0 AND p.method <> 'paystack' AND p.amount = ? AND ABS(DATEDIFF(DATE_ADD(p.paid_at, INTERVAL 2 HOUR), ?)) <= 4 AND NOT EXISTS (SELECT 1 FROM bank_tx b WHERE b.payment_id = p.id) LIMIT 3", [$a, $day]) as $p) $o[] = ['invoice_id' => $p['invoice_id'], 'payment_id' => $p['id'], 'number' => $p['invoice_number'], 'client' => $p['client_name'], 'why' => 'You already recorded this payment', 'score' => 9];
  foreach ($open as $i) {
    $d = invoice_due($i); if ($a > $d['balance'] + 0.005) continue; $s = 0; $n = preg_replace('/\D/', '', $i['invoice_number']); $tail = ltrim(preg_match('/(\d+)\D*$/', $i['invoice_number'], $x) ? $x[1] : '', '0');
    if (($n !== '' && strlen($n) > 3 && str_contains($digits, $n)) || ($tail !== '' && preg_match('/\binv(?:oice)?\W*0*' . $tail . '\b/i', $t['who'])) || ($tail !== '' && strlen($tail) > 2 && preg_match('/(?<!\d)0*' . $tail . '(?!\d)/', $t['who']))) $s += 6;
    $hit = array_intersect($w, array_merge(name_words($i['client_name']), name_words((string)$i['client_company']))); if ($hit) $s += 4;
    if (abs($a - $d['now']) < 0.005 || abs($a - $d['balance']) < 0.005) $s += 3; if ($s < 3) continue;
    $o[] = ['invoice_id' => $i['id'], 'payment_id' => null, 'number' => $i['invoice_number'], 'client' => $i['client_name'], 'why' => abs($a - $d['balance']) < 0.005 ? 'Pays it in full' : ($d['is_deposit'] && abs($a - $d['now']) < 0.005 ? 'The exact deposit' : 'R' . number_format($d['balance'] - $a, 2, '.', ' ') . ' will still be owed'), 'score' => $s];
  }
  usort($o, fn($x, $y) => $y['score'] <=> $x['score']); return array_slice($o, 0, 3);
}
/** The one place where bank money becomes a payment on an invoice. */
function tx_pay(array $t, string $invoiceId, ?string $paymentId): string {
  require_once __DIR__ . '/data.php'; require_once __DIR__ . '/billing.php'; $contract = null; $receipt = null;
  if ($t['direction'] !== 'in') throw new ApiError('Only money that came in can pay an invoice.'); if ($t['book'] === 'ask') throw new ApiError('First tell me whose account it is.');
  if (!$paymentId) $receipt = next_doc_number('receipt');
  db()->beginTransaction();
  try {
    $t = q_one('SELECT * FROM bank_tx WHERE id = ? FOR UPDATE', [$t['id']]); if (!$t) throw new ApiError('That payment is not there any more.', 404); if ($t['payment_id'] && q_val('SELECT 1 FROM payments WHERE id = ?', [$t['payment_id']])) throw new ApiError('This money is already on an invoice.');
    $i = q_one('SELECT * FROM invoices WHERE id = ? FOR UPDATE', [$invoiceId]); if (!$i || $i['is_test']) throw new ApiError('That invoice is not there any more.', 404); $a = money2($t['amount']); $made = !$paymentId;
    if ($paymentId) { $p = q_one('SELECT * FROM payments WHERE id = ? AND invoice_id = ?', [$paymentId, $invoiceId]); if (!$p || abs((float)$p['amount'] - $a) > 0.005 || q_val('SELECT 1 FROM bank_tx WHERE payment_id = ?', [$paymentId])) throw new ApiError('That recorded payment does not match this money.'); }
    else {
      $d = invoice_due($i); if (in_array($i['status'], ['draft', 'paid', 'cancelled'], true)) throw new ApiError('That invoice is not waiting for money.'); if ($a > $d['balance'] + 0.005) throw new ApiError('That is more than the R' . number_format($d['balance'], 2, '.', ' ') . ' still owed on this invoice.');
      $p = row_insert('payments', before_write('payments', ['invoice_id' => $i['id'], 'client_id' => $i['client_id'], 'amount' => $a, 'method' => 'eft', 'reference' => 'BANK-' . strtoupper(substr($t['id'], 0, 8)), 'paid_at' => substr($t['happened_at'], 0, 10) . 'T12:00:00+02:00', 'receipt_number' => $receipt], null)); $paymentId = $p['id'];
      $paid = money2((float)$i['amount_paid'] + $a); $full = $paid + 0.005 >= (float)$i['total']; $due = !$full && $d['is_deposit'] && !invoice_due(['amount_paid' => $paid] + $i)['is_deposit'] ? null : $i['due_date'];
      q('UPDATE invoices SET amount_paid = ?, status = ?, due_date = ?, updated_at = ? WHERE id = ?', [$paid, $full ? 'paid' : 'partially_paid', $due, now_db(), $i['id']]);
    }
    q("UPDATE bank_tx SET payment_id = ?, made_payment = ?, old_due = ?, old_status = ?, category = 'Client payment', status = 'ok', doubt = 0, updated_at = ? WHERE id = ?", [$paymentId, (int)$made, $i['due_date'], $i['status'], now_db(), $t['id']]); db()->commit();
  } catch (Throwable $e) { db()->rollBack(); throw $e; }
  after_write('payments', null, q_one('SELECT * FROM payments WHERE id = ?', [$paymentId]));
  $n = q_one('SELECT invoice_number, total - amount_paid owed FROM invoices WHERE id = ?', [$invoiceId]); return $n['invoice_number'] . ((float)$n['owed'] > 0.005 ? ': R' . number_format((float)$n['owed'], 2, '.', ' ') . ' still owed.' : ' is paid in full.');
}
/** Takes the money off the invoice again and puts the invoice back the way it was. */
function tx_unpay(string $txId): void {
  require_once __DIR__ . '/data.php'; require_once __DIR__ . '/billing.php'; $old = null; db()->beginTransaction();
  try {
    $t = q_one('SELECT * FROM bank_tx WHERE id = ? FOR UPDATE', [$txId]);
    if ($t && $t['payment_id']) {
      if ($t['made_payment'] && ($p = q_one('SELECT * FROM payments WHERE id = ?', [$t['payment_id']]))) {
        $i = q_one('SELECT * FROM invoices WHERE id = ? FOR UPDATE', [$p['invoice_id']]); q('DELETE FROM payments WHERE id = ?', [$p['id']]); $old = $p;
        if ($i) { $paid = max(0, money2((float)$i['amount_paid'] - (float)$p['amount'])); q('UPDATE invoices SET amount_paid = ?, status = ?, due_date = COALESCE(due_date, ?), updated_at = ? WHERE id = ?', [$paid, $i['status'] === 'cancelled' ? 'cancelled' : ($paid > 0 ? 'partially_paid' : (in_array($t['old_status'], ['sent', 'overdue', 'viewed'], true) ? $t['old_status'] : 'sent')), $t['old_due'], now_db(), $i['id']]); }
      }
      q('UPDATE bank_tx SET payment_id = NULL, made_payment = 0, old_due = NULL, old_status = NULL WHERE id = ?', [$txId]);
    }
    db()->commit();
  } catch (Throwable $e) { db()->rollBack(); throw $e; }
  if ($old) after_write('payments', $old, null);
}
/** Keeps your Expenses page in step: a sorted business cost shows there, and disappears again if you change your mind. */
function tx_expense(string $id): void {
  $t = q_one('SELECT * FROM bank_tx WHERE id = ?', [$id]); if (!$t) return;
  $cost = $t['book'] === 'lcds' && $t['direction'] === 'out' && $t['status'] === 'ok' && !in_array($t['category'], NOT_COST, true);
  if (!$cost) { if ($t['expense_id']) { if ($t['made_expense']) q('DELETE FROM expenses WHERE id = ?', [$t['expense_id']]); q('UPDATE bank_tx SET expense_id = NULL, made_expense = 0 WHERE id = ?', [$id]); } return; }
  $day = substr($t['happened_at'], 0, 10); $v = ['spent_on' => $day, 'description' => mb_substr($t['who'] . ($t['note'] ? ' - ' . $t['note'] : ''), 0, 250), 'category' => $t['category'], 'amount' => $t['amount']];
  if ($t['expense_id'] && q_val('SELECT 1 FROM expenses WHERE id = ?', [$t['expense_id']])) { if ($t['made_expense']) row_update('expenses', $v, ['id' => $t['expense_id']]); return; }
  // you may have typed this one in yourself already: use that one instead of counting it twice
  $e = q_val('SELECT e.id FROM expenses e WHERE e.amount = ? AND ABS(DATEDIFF(e.spent_on, ?)) <= 3 AND NOT EXISTS (SELECT 1 FROM bank_tx b WHERE b.expense_id = e.id) ORDER BY ABS(DATEDIFF(e.spent_on, ?)) LIMIT 1', [$t['amount'], $day, $day]);
  $made = !$e; if ($made) $e = row_insert('expenses', $v)['id'];
  q('UPDATE bank_tx SET expense_id = ?, made_expense = ? WHERE id = ?', [$e, (int)$made, $id]);
}
function rand2($n): string { return 'R' . number_format((float)$n, 2, '.', ' '); }
/** One message on your phone for everything that just came in. */
function books_tell(array $l): void {
  // quiet unless something looks wrong: everything it is unsure of goes into one email at the end of the day
  foreach ($l as $r) if ($r['doubt']) { push_me('Check this one', rand2($r['amount']) . ', ' . $r['who'] . '. I could not confirm that FNB sent it.', 'books', 'books'); return; }
  foreach ($l as $r) if ($r['new_account']) { push_me('A new bank account', 'Tell your accountant whose it is.', 'books', 'books'); return; }
}

/* ------------------------------------------------------------------ the Accountant page ------------------------------------------------------------------ */
function books_page(array $b): array {
  books_tidy(); books_auto();
  $book = isset(BOOKS[$b['book'] ?? '']) ? $b['book'] : 'lcds'; $m = preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', (string)($b['month'] ?? '')) ? $b['month'] : substr(sa_today(), 0, 7);
  $c = 'id, tail, book, direction, amount, who, how, happened_at, category, guess, status, doubt, note, plan_for, ask_who, ask_at, slip, made_expense, auto, (line_key IS NULL AND st_key IS NULL) typed, (SELECT CONCAT_WS(\'|\', i.invoice_number, i.client_name, COALESCE(i.client_phone, \'\'), COALESCE(i.client_email, \'\'), i.total - i.amount_paid) FROM payments p JOIN invoices i ON i.id = p.invoice_id WHERE p.id = bank_tx.payment_id) paid_for'; $in = [$book, "$m-01", (new DateTimeImmutable("$m-01"))->modify('+1 month')->format('Y-m-d')];
  $by = q_all("SELECT direction, category, SUM(amount) total, COUNT(*) n FROM bank_tx WHERE book = ? AND happened_at >= ? AND happened_at < ? AND status = 'ok' GROUP BY direction, category ORDER BY total DESC", $in); $s = ['in' => 0.0, 'client' => 0.0, 'cost' => 0.0, 'me' => 0.0, 'other' => 0.0, 'tax' => 0.0];
  foreach ($by as $r) { $v = (float)$r['total']; if (in_array($r['category'], ['Between my accounts', 'Saving for a goal', 'Back from savings'], true)) continue; if ($r['direction'] === 'in') { $s['in'] += $v; if (in_array($r['category'], ['Client payment', 'Other money in'], true)) $s['client'] += $v; if ($r['category'] === 'Refund') $s['cost'] -= $v; } elseif ($r['category'] === 'Money to me') $s['me'] += $v; elseif ($r['category'] === 'Money to the other director') $s['other'] += $v; elseif ($r['category'] === 'Tax') $s['tax'] += $v; else $s['cost'] += $v; }
  $plan = money_plan($m); if ($plan['set']) put_setting('plan_mark', plan_mark());   // you are looking at the plan now, so no message about it
  $open = q_all(OPEN_INV . ' ORDER BY created_at DESC LIMIT 300'); $match = function (array $l) use ($open) { foreach ($l as &$r) $r['match'] = $r['direction'] === 'in' && !$r['paid_for'] && ($r['status'] === 'ask' || $r['category'] === 'Client payment') ? tx_matches($r, $open) : []; return $l; };
  return ['open' => array_map(fn($i) => ['id' => $i['id'], 'number' => $i['invoice_number'], 'client' => $i['client_name'], 'balance' => invoice_due($i)['balance']], $open), 'book' => $book, 'month' => $m, 'today' => sa_today(), 'books' => BOOKS, 'out_kinds' => OUT_KINDS, 'in_kinds' => IN_KINDS, 'sum' => $s + ['made' => round($s['client'] - $s['cost'], 2)], 'by' => $by,
    'accounts' => q_all('SELECT id, tail, label, book, balance, balance_at, last_mail FROM bank_accounts ORDER BY created_at'),
    'ask' => $match(q_all("SELECT $c FROM bank_tx WHERE status = 'ask' AND book IN (?, 'ask') ORDER BY happened_at DESC LIMIT 200", [$book])), 'other_ask' => (int)q_val("SELECT COUNT(*) FROM bank_tx WHERE status = 'ask' AND book NOT IN (?, 'ask')", [$book]),
    'list' => $match(q_all("SELECT $c FROM bank_tx WHERE book = ? AND happened_at >= ? AND happened_at < ? AND status = 'ok' ORDER BY happened_at DESC LIMIT 500", $in)), 'ai' => (string)cfg('claude_api_key', '') !== '', 'warn' => books_warnings($book), 'tax' => tax_view(null, $m . '-15'), 'plan' => tax_plan(), 'health' => books_health(), 'goals' => goals_view(), 'money' => $plan, 'viewers' => viewers_list(), 'inbox' => (string)cfg('mail_from', cfg('smtp_user', ''))];
}
function books_set(array $b): array {
  $say = null; $txt = fn($k, $n) => mb_substr(trim((string)($b[$k] ?? '')), 0, $n);
  switch ((string)($b['do'] ?? '')) {
    case 'account':   // whose account is it?
      $a = q_one('SELECT * FROM bank_accounts WHERE id = ?', [$txt('id', 36)]); $to = $txt('to', 10); if (!$a || !(isset(BOOKS[$to]) || $to === 'personal')) throw new ApiError('Choose whose account it is.');
      q('UPDATE bank_accounts SET book = ?, updated_at = ? WHERE id = ?', [$to, now_db(), $a['id']]);
      if ($to === 'personal') { foreach (q_all('SELECT id FROM bank_tx WHERE tail = ?', [$a['tail']]) as $t) { q("UPDATE bank_tx SET book = 'personal' WHERE id = ?", [$t['id']]); tx_expense($t['id']); } q('DELETE FROM bank_tx WHERE tail = ?', [$a['tail']]); q('UPDATE bank_accounts SET balance = NULL, balance_at = NULL WHERE id = ?', [$a['id']]); }
      else { q('UPDATE bank_tx SET book = ? WHERE tail = ?', [$to, $a['tail']]); foreach (q_all('SELECT id, direction, who, status, doubt, category, guess FROM bank_tx WHERE tail = ?', [$a['tail']]) as $t) { $k = $t['guess'] === 'Between my accounts' ? $t['guess'] : ($t['doubt'] ? null : rule_find($t['direction'], $t['who'])); if ($t['status'] === 'ask' && $k) q("UPDATE bank_tx SET category = ?, status = 'ok' WHERE id = ?", [$k, $t['id']]); tx_expense($t['id']); } $b['book'] = $to; }
      break;
    case 'sort':
      $t = q_one('SELECT * FROM bank_tx WHERE id = ?', [$txt('id', 36)]); $k = $txt('category', 40); if (!$t) throw new ApiError('That payment is not there any more.', 404); if (!in_array($k, $t['direction'] === 'in' ? IN_KINDS : OUT_KINDS, true)) throw new ApiError('Choose what it was for.');
      if ($t['book'] === 'ask') throw new ApiError('First tell me whose account it is.'); $same = 0; $w = rule_word($t['who']); if ($t['payment_id'] && $k !== 'Client payment') tx_unpay($t['id']);
      row_update('bank_tx', ['category' => $k, 'status' => 'ok', 'doubt' => false, 'auto' => false, 'note' => array_key_exists('note', $b) ? ($txt('note', 300) ?: null) : $t['note'], 'plan_for' => array_key_exists('plan_for', $b) ? plan_for($txt('plan_for', 12), $t['direction'], $k) : $t['plan_for']], ['id' => $t['id']]); tx_expense($t['id']); if (array_key_exists('plan_for', $b) && $t['direction'] === 'in' && ($t['plan_for'] === 'partner') !== ($txt('plan_for', 12) === 'partner')) partner_learn($t, $txt('plan_for', 12) === 'partner' && $k === 'Client payment');
      foreach (array_slice(array_diff(array_filter((array)($b['ids'] ?? []), 'is_string'), [$t['id']]), 0, 200) as $i) if (($o = q_one("SELECT id, who FROM bank_tx WHERE id = ? AND status = 'ask' AND doubt = 0 AND direction = ? AND book = ?", [mb_substr($i, 0, 36), $t['direction'], $t['book']])) && rule_word($o['who']) === $w) { q("UPDATE bank_tx SET category = ?, status = 'ok', plan_for = ? WHERE id = ?", [$k, plan_for($txt('plan_for', 12), $t['direction'], $k), $o['id']]); tx_expense($o['id']); $same++; }
      if (empty($b['always']) && !empty($b['learn'])) books_learn($t, $k);
      if (!empty($b['always']) && $w !== '') { q('INSERT INTO bank_rules (id, direction, word, category, created_at, updated_at) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE category = VALUES(category), updated_at = VALUES(updated_at)', [uuid4(), $t['direction'], $w, $k, now_db(), now_db()]);
        foreach (q_all("SELECT id, who FROM bank_tx WHERE status = 'ask' AND doubt = 0 AND direction = ? AND book IN ('lcds','lcgh')", [$t['direction']]) as $o) if (rule_word($o['who']) === $w) { q("UPDATE bank_tx SET category = ?, status = 'ok' WHERE id = ?", [$k, $o['id']]); tx_expense($o['id']); $same++; } }
      $say = 'Sorted as ' . $k . '.' . ($same ? " $same more like it sorted too." : ''); break;
    case 'pay': $t = q_one('SELECT * FROM bank_tx WHERE id = ?', [$txt('id', 36)]); if (!$t) throw new ApiError('That payment is not there any more.', 404); $say = tx_pay($t, $txt('invoice_id', 36), $txt('payment_id', 36) ?: null); break;
    case 'statement': if (strlen((string)($b['csv'] ?? '')) > 1800000) throw new ApiError('That file is too big. Send one month at a time.'); $r = statement_take((string)($b['csv'] ?? ''), $txt('account', 36)); if ($r['book']) $b['book'] = $r['book']; $b['month'] = $r['month']; $say = $r['say']; books_auto(); if ($w = plan_words(money_plan())) $say .= ' ' . implode('. ', array_map(fn($x) => rtrim($x, '.'), $w)) . '.'; break;
    case 'slip': slip_set($txt('id', 36), $txt('path', 300)); $say = $txt('path', 300) !== '' ? 'Slip saved.' : 'Slip removed.'; break;
    case 'hide': $h = json_decode(site_setting('books_seen', '[]'), true) ?: []; $h[] = $txt('key', 60); $v = json_encode(array_values(array_slice(array_unique($h), -200))); q('INSERT INTO site_settings (id, value, updated_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)', ['books_seen', $v, now_db()]); break;
    case 'ask-who': $say = ask_who($b); break;
    case 'viewer-save': case 'viewer-invite': case 'viewer-remove': $say = viewers_set($b); break;
    case 'bills': $say = bills_set($b); break;
    case 'partner': $say = partner_set($b); break;
    case 'partner-mark': $say = partner_mark($txt('id', 36), !empty($b['yes'])); break;
    case 'goals': case 'bolt': $say = goals_set($b); break;
    case 'tax-setup': case 'tax-done': $say = tax_set($b); break;
    case 'pct': $p = (float)str_replace(',', '.', $txt('pct', 8)); if ($p < 0 || $p > 60) throw new ApiError('Choose a number from 0 to 60.'); q('INSERT INTO site_settings (id, value, updated_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)', ['tax_pct', (string)$p, now_db()]); break;
    case 'folder': return ['url' => tax_folder((preg_match('/^20\d\d-\d\d$/', (string)($b['month'] ?? '')) ? $b['month'] : substr(sa_today(), 0, 7)) . '-15')];
    case 'week': $say = books_week(true) === 'sent' ? 'Sent to your phone and email.' : 'There are no payments to report yet.'; break;
    case 'unpay': tx_unpay($txt('id', 36)); $say = 'Taken off the invoice.'; break;
    case 'add':   // cash, or a small payment the bank did not email about
      $dir = $txt('direction', 4) === 'in' ? 'in' : 'out'; $k = $txt('category', 40); $amt = (float)str_replace([' ', ','], ['', '.'], $txt('amount', 20)); $d = DateTimeImmutable::createFromFormat('!Y-m-d', $txt('date', 10)); $who = $txt('who', 160);
      if ($who === '') throw new ApiError('Type who or what it was.'); if ($amt <= 0 || $amt > 99999999) throw new ApiError('Type the amount.'); if (!$d || $d->format('Y-m-d') > sa_today()) throw new ApiError('Choose the day it happened.'); if (!in_array($k, $dir === 'in' ? IN_KINDS : OUT_KINDS, true)) throw new ApiError('Choose what it was for.');
      $r = row_insert('bank_tx', ['book' => isset(BOOKS[$b['book'] ?? '']) ? $b['book'] : 'lcds', 'direction' => $dir, 'amount' => round($amt, 2), 'who' => $who, 'how' => 'Typed in', 'happened_at' => sa_stamp($d->format('Y-m-d') . ' 12:00:00'), 'category' => $k, 'status' => 'ok', 'note' => $txt('note', 300) ?: null, 'plan_for' => plan_for($txt('plan_for', 12), $dir, $k)]); tx_expense($r['id']); $b['month'] = $d->format('Y-m'); if ($txt('slip', 300) !== '') slip_set($r['id'], $txt('slip', 300)); $say = 'Written down.'; break;
    case 'remove':
      $t = q_one('SELECT * FROM bank_tx WHERE id = ? AND line_key IS NULL AND st_key IS NULL', [$txt('id', 36)]); if (!$t) throw new ApiError('Payments from the bank stay in the book. Change what it was for instead.'); q("UPDATE bank_tx SET status = 'ask' WHERE id = ?", [$t['id']]); tx_expense($t['id']); tx_unpay($t['id']); q('DELETE FROM bank_tx WHERE id = ?', [$t['id']]); if ($t['slip']) storage_remove('slips', [$t['slip']]); $say = 'Deleted.'; break;
    default: throw new ApiError('Unknown action.');
  }
  return books_page($b) + ['say' => $say];
}
