<?php
// The accountant, step 1: reads the bank's own emails, writes down every payment, and learns how to sort them.
declare(strict_types=1);
require_once __DIR__ . '/inbox.php';
require_once __DIR__ . '/site27.php';
require_once __DIR__ . '/push.php';

const BOOKS = ['lcds' => 'L.C Digital Solution', 'lcgh' => 'LC Global Holdings'];
const OUT_KINDS = ['Hosting', 'Software', 'Transport', 'Data', 'Equipment', 'Freelancers', 'Marketing', 'Meals', 'Bank fees', 'Tax', 'Other', 'Money to me', 'Between my accounts'];
const IN_KINDS = ['Client payment', 'Money I put in', 'Refund', 'Loan', 'Other money in', 'Between my accounts'];
const NOT_COST = ['Money to me', 'Between my accounts', 'Tax'];   // money that leaves the bank but is not a business expense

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
  foreach (['Hosting' => 'domains?\.?co|domains|afrihost|xneelo|hetzner|godaddy|namecheap|hostinger|vercel|supabase|cpanel|1-?grid', 'Software' => 'claude|anthropic|openai|chatgpt|google|apple|canva|github|microsoft|adobe|figma|cloudflare|envato|elevenlabs|zoom', 'Data' => 'vodacom|mtn|telkom|cell ?c|\brain\b|airtime|data bundle|bundles',
    'Transport' => 'bolt|uber|indrive|shell|engen|\bbp\b|sasol|astron|total ?energies|caltex|gautrain|flysafair|airlink|lift air|parking|tolls?', 'Meals' => 'mrd|mr d|kfc|nandos|steers|mcdonald|debonairs|pnp|pick n pay|checkers|woolworths|shoprite|spar|restaurant|cafe|coffee|fresh x', 'Equipment' => 'takealot|amazon|incredible|evetech|istore|hifi|computer',
    'Marketing' => 'facebook|\bmeta\b|facebk|tiktok|linkedin|instagram|print|vistaprint|signs?', 'Tax' => '\bsars\b', 'Bank fees' => 'service fee|bank charge|monthly fee|\bfnb\b|commission', 'Money to me' => 'lazarus|chitsuro|cash'] as $k => $re) if (preg_match("/$re/u", $w)) return $k;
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
  $dir = $x['dir'] === 'move' ? 'out' : $x['dir']; $doubt = !empty($x['doubt']); $rule = $x['dir'] === 'move' ? 'Between my accounts' : ($doubt ? null : rule_find($dir, $x['who']));
  $r = row_insert('bank_tx', ['line_key' => $key, 'tail' => $x['tail'], 'book' => $a['book'], 'direction' => $dir, 'amount' => $x['amount'], 'who' => $x['who'], 'how' => $x['how'] ?: null, 'happened_at' => sa_stamp($x['at']), 'guess' => $rule ?? kind_guess($x['dir'], $x['who'], $x['how']), 'line' => $x['line'], 'doubt' => $doubt]);
  if ($rule && $a['book'] !== 'ask') { q("UPDATE bank_tx SET category = ?, status = 'ok' WHERE id = ?", [$rule, $r['id']]); tx_expense($r['id']); $r['status'] = 'ok'; }
  return $r + ['new_account' => !empty($a['new'])];
}
/** The bank's own clock time is kept as it is, so a payment at 00:30 stays on the right day. */
function sa_stamp(string $at): string { return str_replace(' ', 'T', $at) . 'Z'; }
function rule_find(string $dir, string $who): ?string { $w = rule_word($who); return $w === '' ? null : (q_val('SELECT category FROM bank_rules WHERE direction = ? AND word = ?', [$dir, $w]) ?: null); }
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
  if (!$l) return; $ask = array_filter($l, fn($r) => $r['status'] !== 'ok');
  if (count($l) === 1) { $r = $l[0]; push_me(rand2($r['amount']) . ($r['direction'] === 'in' ? ' came in' : ' went out'), $r['who'] . ($r['new_account'] ? '. New account: tell me whose it is.' : ($ask ? '. Tap to sort it.' : '. Sorted as ' . $r['guess'] . '.')), 'books', 'books'); return; }
  $sum = fn($d) => array_sum(array_map(fn($r) => $r['direction'] === $d ? (float)$r['amount'] : 0, $l)); push_me(count($l) . ' payments written down', rand2($sum('in')) . ' in, ' . rand2($sum('out')) . ' out' . ($ask ? '. ' . count($ask) . ' to sort.' : '.'), 'books', 'books');
}

/* ------------------------------------------------------------------ the Accountant page ------------------------------------------------------------------ */
function books_page(array $b): array {
  $book = isset(BOOKS[$b['book'] ?? '']) ? $b['book'] : 'lcds'; $m = preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', (string)($b['month'] ?? '')) ? $b['month'] : substr(sa_today(), 0, 7);
  $c = 'id, tail, book, direction, amount, who, how, happened_at, category, guess, status, doubt, note, made_expense, line_key IS NULL typed'; $in = [$book, "$m-01", (new DateTimeImmutable("$m-01"))->modify('+1 month')->format('Y-m-d')];
  $by = q_all("SELECT direction, category, SUM(amount) total, COUNT(*) n FROM bank_tx WHERE book = ? AND happened_at >= ? AND happened_at < ? AND status = 'ok' GROUP BY direction, category ORDER BY total DESC", $in); $s = ['in' => 0.0, 'client' => 0.0, 'cost' => 0.0, 'me' => 0.0, 'tax' => 0.0];
  foreach ($by as $r) { $v = (float)$r['total']; if ($r['category'] === 'Between my accounts') continue; if ($r['direction'] === 'in') { $s['in'] += $v; if (in_array($r['category'], ['Client payment', 'Other money in'], true)) $s['client'] += $v; if ($r['category'] === 'Refund') $s['cost'] -= $v; } elseif ($r['category'] === 'Money to me') $s['me'] += $v; elseif ($r['category'] === 'Tax') $s['tax'] += $v; else $s['cost'] += $v; }
  return ['book' => $book, 'month' => $m, 'today' => sa_today(), 'books' => BOOKS, 'out_kinds' => OUT_KINDS, 'in_kinds' => IN_KINDS, 'sum' => $s + ['made' => round($s['client'] - $s['cost'], 2)], 'by' => $by,
    'accounts' => q_all('SELECT id, tail, label, book, balance, balance_at, last_mail FROM bank_accounts ORDER BY created_at'),
    'ask' => q_all("SELECT $c FROM bank_tx WHERE status = 'ask' AND book IN (?, 'ask') ORDER BY happened_at DESC LIMIT 200", [$book]), 'other_ask' => (int)q_val("SELECT COUNT(*) FROM bank_tx WHERE status = 'ask' AND book NOT IN (?, 'ask')", [$book]),
    'list' => q_all("SELECT $c FROM bank_tx WHERE book = ? AND happened_at >= ? AND happened_at < ? AND status = 'ok' ORDER BY happened_at DESC LIMIT 500", $in), 'inbox' => (string)cfg('mail_from', cfg('smtp_user', ''))];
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
      if ($t['book'] === 'ask') throw new ApiError('First tell me whose account it is.'); $same = 0; $w = rule_word($t['who']);
      row_update('bank_tx', ['category' => $k, 'status' => 'ok', 'doubt' => false, 'note' => array_key_exists('note', $b) ? ($txt('note', 300) ?: null) : $t['note']], ['id' => $t['id']]); tx_expense($t['id']);
      if (!empty($b['always']) && $w !== '') { q('INSERT INTO bank_rules (id, direction, word, category, created_at, updated_at) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE category = VALUES(category), updated_at = VALUES(updated_at)', [uuid4(), $t['direction'], $w, $k, now_db(), now_db()]);
        foreach (q_all("SELECT id, who FROM bank_tx WHERE status = 'ask' AND doubt = 0 AND direction = ? AND book IN ('lcds','lcgh')", [$t['direction']]) as $o) if (rule_word($o['who']) === $w) { q("UPDATE bank_tx SET category = ?, status = 'ok' WHERE id = ?", [$k, $o['id']]); tx_expense($o['id']); $same++; } }
      $say = 'Sorted as ' . $k . '.' . ($same ? " $same more like it sorted too." : ''); break;
    case 'add':   // cash, or a small payment the bank did not email about
      $dir = $txt('direction', 4) === 'in' ? 'in' : 'out'; $k = $txt('category', 40); $amt = (float)str_replace([' ', ','], ['', '.'], $txt('amount', 20)); $d = DateTimeImmutable::createFromFormat('!Y-m-d', $txt('date', 10)); $who = $txt('who', 160);
      if ($who === '') throw new ApiError('Type who or what it was.'); if ($amt <= 0 || $amt > 99999999) throw new ApiError('Type the amount.'); if (!$d || $d->format('Y-m-d') > sa_today()) throw new ApiError('Choose the day it happened.'); if (!in_array($k, $dir === 'in' ? IN_KINDS : OUT_KINDS, true)) throw new ApiError('Choose what it was for.');
      $r = row_insert('bank_tx', ['book' => isset(BOOKS[$b['book'] ?? '']) ? $b['book'] : 'lcds', 'direction' => $dir, 'amount' => round($amt, 2), 'who' => $who, 'how' => 'Typed in', 'happened_at' => sa_stamp($d->format('Y-m-d') . ' 12:00:00'), 'category' => $k, 'status' => 'ok', 'note' => $txt('note', 300) ?: null]); tx_expense($r['id']); $b['month'] = $d->format('Y-m'); $say = 'Written down.'; break;
    case 'remove':
      $t = q_one('SELECT * FROM bank_tx WHERE id = ? AND line_key IS NULL', [$txt('id', 36)]); if (!$t) throw new ApiError('Payments from the bank stay in the book. Change what it was for instead.'); q("UPDATE bank_tx SET status = 'ask' WHERE id = ?", [$t['id']]); tx_expense($t['id']); q('DELETE FROM bank_tx WHERE id = ?', [$t['id']]); $say = 'Deleted.'; break;
    default: throw new ApiError('Unknown action.');
  }
  return books_page($b) + ['say' => $say];
}
