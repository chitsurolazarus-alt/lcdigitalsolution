<?php
// Emailed invoices: PDF rendering, sending an invoice by email, and the recurring billing run.
declare(strict_types=1);
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/storage.php';   // public_root()
require_once APP_DIR . '/vendor/fpdf/fpdf.php';

/* ------------------------------------------------------------------ helpers ------------------------------------------------------------------ */
function l1($s): string { // FPDF core fonts are Latin-1
  $s = str_replace(['—', '–', '’', '‘', '“', '”', '•', '…', ' '], ['-', '-', "'", "'", '"', '"', '-', '...', ' '], (string)($s ?? ''));
  $o = @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $s);
  return $o === false ? preg_replace('/[^\x20-\x7E\n]/', '', $s) : $o;
}
function rands($n): string { return 'R ' . number_format((float)$n, 2, '.', ' '); }
function pretty_date(?string $d): string { return $d ? (new DateTimeImmutable(substr($d, 0, 10)))->format('j M Y') : '-'; }
function invoice_link(array $inv): string { return rtrim((string)cfg('site_url'), '/') . '/invoice.html?token=' . rawurlencode((string)$inv['token']); }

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
/** FPDF with the L.C look: Archivo fonts, slanted shapes from the logo, a footer on every page. */
class InvoicePDF extends FPDF {
  public string $footLeft = ''; public string $footMid = '';
  const INK = [11, 20, 32], BLUE = [15, 107, 230], MUTED = [86, 99, 117], SOFT = [240, 243, 247], LINE = [208, 215, 224], GREEN = [14, 124, 74], RED = [190, 38, 38];
  function __construct() {
    parent::__construct('P', 'mm', 'A4');
    $this->AddFont('Archivo', '', 'Archivo-Regular.json'); $this->AddFont('Archivo', 'B', 'Archivo-Bold.json'); $this->AddFont('ArchivoD', '', 'Archivo-Display.json');
    $this->SetMargins(16, 16, 16); $this->SetAutoPageBreak(true, 24); $this->AliasNbPages();
  }
  function ink(array $c): void { $this->SetTextColor(...$c); }
  /** Filled polygon from a flat list of x,y points (mm). */
  function poly(array $p, array $fill): void {
    $this->SetFillColor(...$fill); $s = '';
    for ($i = 0; $i < count($p); $i += 2) $s .= sprintf('%.2F %.2F %s ', $p[$i] * $this->k, ($this->h - $p[$i + 1]) * $this->k, $i ? 'l' : 'm');
    $this->_out($s . 'h f');
  }
  /** One line of text at x,y; shrinks to fit $max mm. */
  function put(float $x, float $y, string $t, string $font, string $style, float $size, array $c, string $align = 'L', float $max = 0): void {
    $t = l1($t); $this->SetFont($font, $style, $size);
    while ($max > 0 && $size > 6 && $this->GetStringWidth($t) > $max) { $size -= 0.5; $this->SetFont($font, $style, $size); }
    $this->ink($c); $w = $this->GetStringWidth($t);
    $this->Text($align === 'R' ? $x - $w : $x, $y, $t);
  }
  /** Moves to a new page when less than $need mm is left. */
  function room(float $need): void { if ($this->GetY() + $need > $this->h - 24) $this->AddPage(); }
  function Header() { if ($this->PageNo() > 1) $this->SetY(18); }
  function Footer() {
    $y = $this->h - 13;
    $this->SetDrawColor(...self::LINE); $this->SetLineWidth(0.2); $this->Line(16, $y - 5, 194, $y - 5);
    $this->put(16, $y, $this->footLeft, 'Archivo', '', 8, self::MUTED);
    $this->SetFont('Archivo', '', 8); $this->put(105 - $this->GetStringWidth(l1($this->footMid)) / 2, $y, $this->footMid, 'Archivo', '', 8, self::MUTED);
    $this->SetFont('Archivo', '', 8); $this->ink(self::MUTED); $this->SetXY(154, $y - 3.4); $this->Cell(40 + 3.6, 5, 'Page ' . $this->PageNo() . ' of {nb}', 0, 0, 'R');
  }
}

function render_invoice_pdf(array $inv, array $b): string {
  $P = InvoicePDF::class; $INK = $P::INK; $BLUE = $P::BLUE; $MUTED = $P::MUTED; $WHITE = [255, 255, 255];
  $due = invoice_due($inv);
  $vat = !empty($b['vat_enabled']);
  $cancelled = ($inv['status'] ?? '') === 'cancelled';
  $paid = !$cancelled && ($due['now'] <= 0 || ($inv['status'] ?? '') === 'paid');
  $late = !$paid && !$cancelled && !empty($inv['due_date']) && substr((string)$inv['due_date'], 0, 10) < sa_today();

  $pdf = new InvoicePDF();
  $pdf->SetTitle(l1('Invoice ' . $inv['invoice_number'])); $pdf->SetAuthor(l1($b['company_name'] ?? 'L.C Digital Solution'));
  $pdf->footLeft = (string)$inv['invoice_number'];
  $pdf->footMid = implode('   ', array_filter([$b['website'] ?? null, $b['company_email'] ?? null]));
  $pdf->AddPage();

  // Top: logo left, slanted blue title block bleeding off the right edge
  $lf = logo_file($b['logo_url'] ?? null) ?: logo_file('/assets/lc-global-holdings-logo.jpg');
  if ($lf) { $lf = trimmed_logo($lf); try { [$iw, $ih] = getimagesize($lf); $h = min(27, 66 * $ih / max(1, $iw)); $pdf->Image($lf, 16, 9, 0, $h); } catch (Throwable $e) { /* bad image: skip */ } }
  $pdf->poly([112, 0, 210, 0, 210, 40, 94, 40], $BLUE);
  $pdf->put(194, 20, $vat ? 'Tax invoice' : 'Invoice', 'ArchivoD', '', 27, $WHITE, 'R');
  $pdf->put(194, 29.5, (string)$inv['invoice_number'], 'Archivo', 'B', 12, $WHITE, 'R', 80);

  // Headline panel: the one amount that matters right now
  $y = 48;
  $pdf->poly([16, $y, 194, $y, 194, $y + 24, 184, $y + 34, 16, $y + 34], $paid ? $P::GREEN : $INK);
  $label = $cancelled ? 'This invoice has been cancelled' : ($paid ? 'Paid in full, thank you' : ($due['is_deposit'] ? 'Deposit due now' : ($due['paid'] > 0 ? 'Balance due' : 'Amount due')));
  $pdf->put(24, $y + 10.5, $label, 'Archivo', 'B', 11, $WHITE);
  $pdf->put(24, $y + 25, rands($paid ? $due['total'] : ($cancelled ? 0 : $due['now'])), 'ArchivoD', '', 32, $WHITE, 'L', 104);
  if (!$paid && !$cancelled) {
    $pdf->put(184, $y + 10.5, $late ? 'Was due' : (!empty($inv['due_date']) ? 'Pay by' : 'Payable'), 'Archivo', '', 10, [200, 210, 224], 'R');
    $pdf->put(184, $y + 18, !empty($inv['due_date']) ? long_date($inv['due_date']) : ($due['paid'] > 0 && $due['deposit'] > 0 ? 'On completion' : 'On receipt'), 'Archivo', 'B', 13, $WHITE, 'R');
  }

  // Billed to / From / Dates
  $y = 94;
  $col = function (float $x, float $w, string $title, array $lines) use ($pdf, $y, $MUTED, $INK) {
    $pdf->put($x, $y, $title, 'Archivo', '', 9, $MUTED); $pdf->SetY($y + 2.2); $first = true;
    foreach (array_filter($lines) as $l) { $pdf->SetX($x - 1); $pdf->SetFont('Archivo', $first ? 'B' : '', $first ? 11 : 9.5); $pdf->ink($INK); $pdf->MultiCell($w, $first ? 5.6 : 4.8, l1($l), 0, 'L'); $first = false; }
    return $pdf->GetY();
  };
  $y1 = $col(16, 62, 'Billed to', [$inv['client_name'], $inv['client_company'] ?? null, $inv['client_address'] ?? null, $inv['client_email'] ?? null, $inv['client_phone'] ?? null]);
  $y2 = $col(82, 66, 'From', [$b['company_name'] ?? null, !empty($b['registration_no']) ? 'Reg. ' . $b['registration_no'] : null, !empty($b['tax_no']) ? 'Tax no. ' . $b['tax_no'] : null,
    $vat && !empty($b['vat_number']) ? 'VAT no. ' . $b['vat_number'] : null, $b['company_address'] ?? null, $b['company_address2'] ?? null, $b['company_email'] ?? null, $b['company_phone'] ?? null]);
  $y3 = $col(156, 39, 'Issued', [long_date($inv['issue_date'])]);
  $pdf->SetY(max($y1, $y2, $y3) + 9);

  // Items
  $head = function () use ($pdf, $MUTED, $INK) {
    $y = $pdf->GetY();
    $pdf->put(16, $y, 'Description', 'Archivo', '', 9, $MUTED); $pdf->put(126, $y, 'Qty', 'Archivo', '', 9, $MUTED, 'R');
    $pdf->put(160, $y, 'Price', 'Archivo', '', 9, $MUTED, 'R'); $pdf->put(194, $y, 'Amount', 'Archivo', '', 9, $MUTED, 'R');
    $pdf->SetDrawColor(...$INK); $pdf->SetLineWidth(0.5); $pdf->Line(16, $y + 2.6, 194, $y + 2.6); $pdf->SetY($y + 5.5);
  };
  $head();
  foreach ((array)($inv['items'] ?? []) as $it) {
    $qty = (float)($it['quantity'] ?? 0); $up = (float)($it['unit_price'] ?? 0);
    $desc = trim((string)($it['description'] ?? '')); if ($desc === '' && !$qty && !$up) continue;
    $pdf->SetFont('Archivo', 'B', 10.5);
    $lines = max(1, (int)ceil($pdf->GetStringWidth(l1($desc)) / 88) + substr_count($desc, "\n"));
    if ($pdf->GetY() + $lines * 5.2 + 6 > 270) { $pdf->AddPage(); $pdf->SetY(22); $head(); $pdf->SetFont('Archivo', 'B', 10.5); }
    $y = $pdf->GetY(); $pdf->SetX(15); $pdf->ink($INK); $pdf->MultiCell(96, 5.2, l1($desc), 0, 'L'); $end = $pdf->GetY();
    $pdf->put(126, $y + 3.8, rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.'), 'Archivo', '', 10.5, $INK, 'R');
    $pdf->put(160, $y + 3.8, rands($up), 'Archivo', '', 10.5, $INK, 'R'); $pdf->put(194, $y + 3.8, rands($qty * $up), 'Archivo', 'B', 10.5, $INK, 'R');
    $pdf->SetDrawColor(...$P::LINE); $pdf->SetLineWidth(0.2); $pdf->Line(16, $end + 2.8, 194, $end + 2.8); $pdf->SetY($end + 6);
  }

  // Totals (right) + payment plan (left)
  $split = $due['deposit'] > 0 && !$cancelled;
  $pdf->room($split ? 50 : 34);
  $y0 = $pdf->GetY() + 4; $y = $y0;
  $line = function (string $k, string $v, bool $big = false, ?array $c = null) use ($pdf, &$y, $INK) {
    $pdf->put(126, $y, $k, 'Archivo', $big ? 'B' : '', $big ? 12 : 10, $c ?? $INK); $pdf->put(194, $y, $v, $big ? 'Archivo' : 'Archivo', 'B', $big ? 13 : 10, $c ?? $INK, 'R'); $y += $big ? 8 : 6.2;
  };
  if ((float)$inv['discount'] > 0 || (float)$inv['vat_amount'] > 0) $line('Subtotal', rands($inv['subtotal']));
  if ((float)$inv['discount'] > 0) $line('Discount', '- ' . rands($inv['discount']));
  if ($vat || (float)$inv['vat_amount'] > 0) $line('VAT (' . rtrim(rtrim(number_format((float)$inv['vat_percent'], 2), '0'), '.') . '%)', rands($inv['vat_amount']));
  if ($y > $y0) $y += 2;
  $line('Total', rands($due['total']), true);
  if ($due['is_deposit']) { $line('Deposit due now', rands($due['now']), false, $BLUE); $line('Balance after deposit', rands($due['later'])); }
  if ($due['paid'] > 0 && !$cancelled) { $line('Paid so far', rands($due['paid']), false, $P::GREEN); if (!$paid) $line('Still to pay', rands($due['balance'])); }
  $right = $y;
  if ($split) {
    $yy = $y0; $w = 92; $frac = min(0.85, max(0.15, $due['deposit'] / $due['total']));
    $pdf->put(16, $yy, 'Payment plan', 'Archivo', 'B', 11, $INK);
    $depPaid = $due['paid'] + 0.005 >= $due['deposit']; $xm = 16 + $w * $frac;
    $pdf->poly([16, $yy + 4, $xm + 1.2, $yy + 4, $xm - 1.8, $yy + 10, 16, $yy + 10], $depPaid ? $P::GREEN : $BLUE);
    $pdf->poly([$xm + 2.4, $yy + 4, 16 + $w, $yy + 4, 16 + $w, $yy + 10, $xm - 0.6, $yy + 10], $paid ? $P::GREEN : [205, 213, 224]);
    $row = function (float $ry, string $k, string $v, string $s, array $c) use ($pdf, $w, $INK, $MUTED) { $pdf->put(16, $ry, $k, 'Archivo', 'B', 10, $INK); $pdf->put(66, $ry, $v, 'Archivo', '', 10, $INK, 'R'); $pdf->put(16 + $w, $ry, $s, 'Archivo', 'B', 9.5, $c, 'R'); };
    $row($yy + 17, 'Deposit', rands($due['deposit']), $depPaid ? 'Paid' : 'Due now', $depPaid ? $P::GREEN : $BLUE);
    $row($yy + 23.5, 'Balance', rands(money2($due['total'] - $due['deposit'])), $paid ? 'Paid' : ($depPaid ? (!empty($inv['due_date']) ? 'By ' . pretty_date($inv['due_date']) : 'On completion') : 'After deposit'), $paid ? $P::GREEN : $MUTED);
    $right = max($right, $yy + 28);
  }
  $pdf->SetY($right + 6);

  // How to pay
  if (!$paid && !$cancelled) {
    if (($inv['payment_method'] ?? 'eft') === 'paystack') {
      $pdf->room(30); $y = $pdf->GetY(); $link = invoice_link($inv);
      $pdf->poly([16, $y, 194, $y, 194, $y + 24, 16, $y + 24], $P::SOFT);
      $pdf->put(24, $y + 10, 'Pay online by card', 'Archivo', 'B', 12, $INK); $pdf->put(24, $y + 16.5, 'Secure payment through Paystack.', 'Archivo', '', 9.5, $MUTED);
      $pdf->poly([140, $y + 6, 188, $y + 6, 184, $y + 18, 140, $y + 18], $BLUE); $pdf->put(147, $y + 13.4, 'Pay ' . rands($due['now']), 'Archivo', 'B', 10.5, $WHITE, 'L', 34);
      $pdf->Link(140, $y + 6, 48, 12, $link); $pdf->SetY($y + 31);
    } elseif (!empty($b['bank_account_number'])) {
      $rows = array_values(array_filter([['Bank', $b['bank_name'] ?? null], ['Account holder', $b['bank_account_holder'] ?? null], ['Account number', $b['bank_account_number'] ?? null],
        ['Account type', $b['bank_account_type'] ?? null], ['Branch', $b['bank_branch_name'] ?? null], ['Branch code', $b['bank_branch_code'] ?? null], ['SWIFT', $b['bank_swift_code'] ?? null]], fn($r) => !empty($r[1])));
      $n = (int)ceil(count($rows) / 2); $H = 18 + $n * 10.5; $pdf->room($H + 6); $y = $pdf->GetY();
      $pdf->poly([16, $y, 194, $y, 194, $y + $H, 16, $y + $H], $P::SOFT);
      $pdf->put(24, $y + 9.5, 'Pay by EFT', 'Archivo', 'B', 12, $INK);
      foreach ($rows as $i => [$k, $v]) { $x = $i < $n ? 24 : 82; $ry = $y + 18 + ($i % $n) * 10.5; $pdf->put($x, $ry, $k, 'Archivo', '', 8.5, $MUTED); $pdf->put($x, $ry + 4.8, (string)$v, 'Archivo', 'B', 10.5, $INK, 'L', 54); }
      $pdf->poly([140, $y, 194, $y, 194, $y + $H, 132, $y + $H], $BLUE);
      $pdf->put(145, $y + 14, 'Use this reference', 'Archivo', '', 9, $WHITE); $pdf->put(145, $y + 21, (string)$inv['invoice_number'], 'Archivo', 'B', 13, $WHITE, 'L', 45);
      $pdf->put(145, $y + 30, 'Amount to pay', 'Archivo', '', 9, $WHITE); $pdf->put(145, $y + 37, rands($due['now']), 'Archivo', 'B', 13, $WHITE, 'L', 45);
      $pdf->SetY($y + $H + 9);
    }
  }

  // Notes and terms
  $terms = effective_terms((string)(($inv['payment_terms'] ?? '') ?: ($b['payment_terms'] ?? '')), $inv['due_date'] ?? null);
  if ($paid || $cancelled || ($due['deposit'] > 0 && empty($inv['due_date']))) $terms = '';   // "pay within 7 days" no longer applies
  foreach (array_filter([['Notes', $inv['notes'] ?? null], ['Terms', $terms]], fn($r) => trim((string)$r[1]) !== '') as [$k, $t]) {
    $pdf->room(16); $y = $pdf->GetY(); $pdf->put(16, $y, $k, 'Archivo', 'B', 9.5, $INK);
    $pdf->SetXY(15, $y + 1.8); $pdf->SetFont('Archivo', '', 9); $pdf->ink($MUTED); $pdf->MultiCell(180, 4.5, l1($t), 0, 'L'); $pdf->SetY($pdf->GetY() + 5);
  }
  if (!empty($b['invoice_footer_note'])) { $pdf->room(8); $pdf->SetX(15); $pdf->SetFont('Archivo', 'B', 9.5); $pdf->ink($INK); $pdf->MultiCell(180, 5, l1($b['invoice_footer_note']), 0, 'L'); }
  return $pdf->Output('S');
}

/** Cuts the empty white border off a logo (and turns near-white into white) so it sits cleanly on the page. Cached. */
function trimmed_logo(string $f): string {
  if (!function_exists('imagecreatefromstring')) return $f;
  $out = APP_DIR . '/cache/logo-' . md5($f . filemtime($f)) . '.png';
  if (is_file($out)) return $out;
  try {
    $src = imagecreatefromstring((string)file_get_contents($f)); if (!$src) return $f;
    $w = imagesx($src); $h = imagesy($src);
    if ($w > 700) { $src = imagescale($src, 700); $w = imagesx($src); $h = imagesy($src); }
    $im = imagecreatetruecolor($w, $h); $white = imagecolorallocate($im, 255, 255, 255); imagefill($im, 0, 0, $white); imagecopy($im, $src, 0, 0, 0, 0, $w, $h);
    $x0 = $w; $y0 = $h; $x1 = $y1 = -1;
    for ($y = 0; $y < $h; $y++) for ($x = 0; $x < $w; $x++) {
      $c = imagecolorat($im, $x, $y);
      if (min($c >> 16 & 255, $c >> 8 & 255, $c & 255) >= 246) { imagesetpixel($im, $x, $y, $white); continue; }
      if ($x < $x0) $x0 = $x; if ($x > $x1) $x1 = $x; if ($y < $y0) $y0 = $y; if ($y > $y1) $y1 = $y;
    }
    if ($x1 <= $x0 || $y1 <= $y0) return $f;
    $crop = imagecrop($im, ['x' => $x0, 'y' => $y0, 'width' => $x1 - $x0 + 1, 'height' => $y1 - $y0 + 1]);
    return $crop && imagepng($crop, $out) ? $out : $f;
  } catch (Throwable $e) { log_error($e); return $f; }
}

function long_date(?string $d): string { return $d ? (new DateTimeImmutable(substr($d, 0, 10)))->format('j F Y') : '-'; }

/** Same rule as effectiveTerms() in billing-common.js: "within 7 days" becomes the invoice's real due date. */
function effective_terms(string $t, ?string $due): string {
  $t = trim($t); if ($t === '' || !$due) return $t;
  $re = '/(?:due\s+)?within\s+\d+\s+(?:calendar\s+|working\s+|business\s+)?days?(?:\s+(?:of|from|after)\s+(?:the\s+)?(?:invoice|issue)\s+date)?/i';
  return (string)preg_replace('/\s{2,}/', ' ', preg_replace_callback($re, fn($m) => (stripos($m[0], 'due') === 0 ? 'due by ' : 'by ') . long_date($due), $t, 1));
}

/** "LCD-INV-2026-0004_Client_2026-12-23.pdf" */
function invoice_filename(array $inv): string {
  $c = fn($v) => trim(substr((string)preg_replace('/[^A-Za-z0-9._-]+/', '-', (string)@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', (string)$v)), 0, 40), '-._');
  return implode('_', array_filter([$c($inv['invoice_number']), $c($inv['client_name']), substr((string)$inv['issue_date'], 0, 10)])) . '.pdf';
}

/* ------------------------------------------------------------------ email ------------------------------------------------------------------ */
function fill_tpl(string $s, array $inv, array $b): string {
  $due = invoice_due($inv);
  $map = ['{{client_name}}' => $inv['client_name'], '{{invoice_number}}' => $inv['invoice_number'], '{{total}}' => rands($inv['total']),
    '{{balance}}' => rands($due['balance']), '{{deposit}}' => rands($due['deposit']), '{{amount_due}}' => rands($due['now']), '{{due_date}}' => due_text($inv), '{{company_name}}' => $b['company_name'] ?? 'L.C Digital Solution',
    '{{month}}' => (new DateTimeImmutable(substr((string)$inv['issue_date'], 0, 10)))->format('F Y')];
  return strtr($s, $map);
}

function due_text(array $inv): string { return !empty($inv['due_date']) ? pretty_date($inv['due_date']) : ((float)($inv['deposit_amount'] ?? 0) > 0 && (float)$inv['amount_paid'] > 0 ? 'On completion' : 'On receipt'); }

function invoice_email(array $inv, array $b): array {
  $subject = fill_tpl((string)($b['invoice_email_subject'] ?: 'Invoice {{invoice_number}} from {{company_name}}'), $inv, $b);
  $std = invoice_due($inv)['is_deposit'] ? "Hi {{client_name}},\n\nPlease find attached invoice {{invoice_number}} for {{total}}.\n\nTo get started, please pay the deposit of {{amount_due}} (due: {{due_date}}). The balance is only due later.\n\nThank you for your business." : null;
  $msg = (string)($b['invoice_email_message'] ?: $std ?: "Hi {{client_name}},\n\nPlease find attached invoice {{invoice_number}} for {{total}}, due on {{due_date}}.\n\nYou can also view and download it online using the button below.\n\nThank you for your business.");
  $msg = fill_tpl($msg, $inv, $b);
  $link = invoice_link($inv);
  $paystack = ($inv['payment_method'] ?? '') === 'paystack';
  $btn = $paystack ? 'View &amp; pay invoice' : 'View invoice';
  $due = invoice_due($inv); $bal = $due['now'];
  $dueLabel = $due['is_deposit'] ? 'Deposit due now' : ($due['paid'] > 0 ? 'Balance due' : 'Amount due');
  $extra = $due['is_deposit'] ? '<tr><td style="color:#64748b">Invoice total</td><td style="text-align:right">' . h(rands($due['total'])) . '</td></tr><tr><td style="color:#64748b">Balance after deposit</td><td style="text-align:right">' . h(rands($due['later'])) . '</td></tr>' : '';
  $bank = '';
  if (!$paystack && !empty($b['bank_account_number'])) {
    $rows = '';
    foreach ([['Bank', $b['bank_name'] ?? ''], ['Account holder', $b['bank_account_holder'] ?? ''], ['Account number', $b['bank_account_number'] ?? ''], ['Branch code', $b['bank_branch_code'] ?? ''], ['Reference', $inv['invoice_number']]] as [$k, $v])
      if ($v) $rows .= '<tr><td style="padding:3px 12px 3px 0;color:#64748b">' . h($k) . '</td><td style="padding:3px 0;font-weight:600">' . h($v) . '</td></tr>';
    $bank = '<p style="margin:18px 0 6px;font-weight:700">EFT payment details</p><table style="font-size:14px;border-collapse:collapse">' . $rows . '</table>';
  }
  $html = '<div style="background:#f1f5f9;padding:24px 12px;font-family:Arial,Helvetica,sans-serif"><div style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:12px;overflow:hidden;border:1px solid #e2e8f0">'
    . '<div style="background:#0F6BE6;color:#fff;padding:18px 24px"><div style="font-size:13px;opacity:.85">' . h($b['company_name'] ?? '') . '</div><div style="font-size:22px;font-weight:700">Invoice ' . h($inv['invoice_number']) . '</div></div>'
    . '<div style="padding:22px 24px;color:#111827;font-size:15px;line-height:1.55">' . nl2br(h($msg))
    . '<table style="width:100%;margin:18px 0;border-collapse:collapse;font-size:14px"><tr><td style="color:#64748b">' . h($dueLabel) . '</td><td style="text-align:right;font-size:20px;font-weight:700">' . h(rands($bal)) . '</td></tr>'
    . '<tr><td style="color:#64748b">Due date</td><td style="text-align:right">' . h(due_text($inv)) . '</td></tr>' . $extra . '</table>'
    . '<p style="text-align:center;margin:22px 0"><a href="' . h($link) . '" style="background:#0F6BE6;color:#fff;text-decoration:none;padding:12px 26px;border-radius:8px;font-weight:700;display:inline-block">' . $btn . '</a></p>'
    . $bank . '</div><div style="padding:14px 24px;background:#f8fafc;color:#64748b;font-size:12px">' . h(implode(' · ', array_filter([$b['company_name'] ?? null, $b['company_phone'] ?? null, $b['company_email'] ?? null, $b['website'] ?? null]))) . '</div></div></div>';
  $text = $msg . "\n\n$dueLabel: " . rands($bal) . ($due['is_deposit'] ? "\nInvoice total: " . rands($due['total']) . "\nBalance after deposit: " . rands($due['later']) : '') . "\nDue date: " . due_text($inv) . "\nView " . ($paystack ? 'and pay ' : '') . "online: $link\n";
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
    'attachments' => [['name' => invoice_filename($inv), 'data' => $pdf, 'type' => 'application/pdf']], 'kind' => 'invoice', 'ref_id' => $inv['id']]);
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
