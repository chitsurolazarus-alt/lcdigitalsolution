<?php
// Privacy-friendly analytics collector, called by /a.js on your client websites (navigator.sendBeacon).
// IP + user-agent are used only in memory to build a one-way daily visitor hash; nothing personal is stored.
require __DIR__ . '/_boot.php';
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: content-type');
$done = function () { http_response_code(204); exit; };
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') $done();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }
try {
  $raw = body_raw();
  if (strlen($raw) > 1024) $done();
  $ua = user_agent();
  $BOT = '/bot|crawl|spider|slurp|archive|facebookexternalhit|headless|phantom|puppeteer|playwright|selenium|lighthouse|pagespeed|gtmetrix|pingdom|uptime|monitor|curl|wget|python|java\/|libwww|go-http|node-fetch|axios|scrapy|httpclient|preview|checker|validator|scanner|semrush|ahrefs|mj12|dataprovider|bytespider/i';
  if (strlen($ua) < 20 || preg_match($BOT, $ua)) $done();
  $purpose = strtolower((string)($_SERVER['HTTP_SEC_PURPOSE'] ?? $_SERVER['HTTP_PURPOSE'] ?? ''));
  if (str_contains($purpose, 'prefetch') || str_contains($purpose, 'prerender')) $done();
  $b = json_decode($raw, true); if (!is_array($b)) $done();
  $site = substr((string)($b['s'] ?? ''), 0, 32);
  $kind = ($b['k'] ?? '') === 'p' ? 'pv' : (($b['k'] ?? '') === 'c' ? 'click' : '');
  if ($site === '' || $kind === '' || !preg_match('/^[A-Za-z0-9]+$/', $site)) $done();
  $day = sa_today();
  $vid = substr(hash('sha256', cfg('app_secret') . "|$day|$site|" . client_ip() . "|$ua"), 0, 16);
  if (rate_limited("trk:$vid", 40, 60)) $done();
  if (rate_limited('dk:' . substr(hash('sha256', "$vid|$kind|" . ($b['p'] ?? '') . '|' . ($b['c'] ?? '')), 0, 24), 1, 2)) $done();
  if (!q_val('SELECT 1 FROM sites WHERE site_id = ? AND active = 1', [$site])) $done();
  $path = strtok((string)($b['p'] ?? '/'), '?#') ?: '/'; $path = substr($path, 0, 200);
  if ($path[0] !== '/') $path = '/' . $path;
  $path = preg_replace('#/index\.html?$#i', '/', $path) ?: '/';
  $country = strtoupper((string)($_SERVER['HTTP_CF_IPCOUNTRY'] ?? ''));
  $country = (preg_match('/^[A-Z]{2}$/', $country) && $country !== 'XX' && $country !== 'T1' && is_cloudflare_ip($_SERVER['REMOTE_ADDR'] ?? '')) ? $country : null;
  $device = function (int $w) use ($ua) {
    if (preg_match('/ipad|tablet/i', $ua)) return 'tablet';
    if ($w > 0) return $w < 768 ? 'mobile' : ($w < 1100 ? 'tablet' : 'desktop');
    return preg_match('/mobi|iphone|android/i', $ua) ? 'mobile' : 'desktop';
  };
  $row = ['site_id' => $site, 'ts' => now_iso(), 'kind' => $kind, 'path' => $path, 'country' => $country];
  if ($kind === 'pv') {
    $SEARCH = ['google' => 'Google', 'bing' => 'Bing', 'duckduckgo' => 'DuckDuckGo', 'yahoo' => 'Yahoo', 'ecosia' => 'Ecosia', 'baidu' => 'Baidu', 'yandex' => 'Yandex', 'brave' => 'Brave Search'];
    $SOCIAL = ['facebook' => 'Facebook', 'instagram' => 'Instagram', 'linkedin' => 'LinkedIn', 'lnkd' => 'LinkedIn', 'twitter' => 'X / Twitter', 'tiktok' => 'TikTok', 'youtube' => 'YouTube', 'whatsapp' => 'WhatsApp', 'pinterest' => 'Pinterest', 'reddit' => 'Reddit', 'telegram' => 'Telegram'];
    $r = (string)($b['r'] ?? ''); $u = (string)($b['u'] ?? '');
    $find = fn($k) => $SEARCH[$k] ?? ($SOCIAL[$k] ?? '');
    if ($r === '~') $src = 'Internal';
    else {
      $utm = substr(preg_replace('/[^a-z0-9 ._-]/', '', strtolower($u)), 0, 30);
      $host = substr(preg_replace('/[^a-z0-9.-]/', '', preg_replace('/^www\./', '', strtolower($r))), 0, 60);
      $src = '';
      if ($utm !== '') $src = $find($utm) ?: $utm;
      elseif ($host === 't.co' || $host === 'x.com') $src = 'X / Twitter';
      else { foreach (explode('.', $host) as $part) if (strlen($part) > 2 && ($n = $find($part))) { $src = $n; break; } if ($src === '') $src = $host ?: 'Direct'; }
    }
    $row += ['src' => $src, 'device' => $device((int)($b['w'] ?? 0)), 'vid' => $vid];
  } else {
    $c = (string)($b['c'] ?? '');
    if (!in_array($c, ['whatsapp', 'call', 'quote', 'email', 'book'], true)) $done();
    $row += ['click_type' => $c, 'device' => $device(0)];
  }
  row_insert('site_events', $row);
} catch (Throwable $e) { log_error($e); }
$done();
