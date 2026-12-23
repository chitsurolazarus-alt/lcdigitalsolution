<?php
// Site Health scanner (PHP port of _shared/scan.ts). Pure logic: run_scan(url) -> result array.
//  - only public http(s) pages; private / internal addresses refused (SSRF guard, IP pinned per request), ports 80/443 only
//  - robots.txt respected (token "lcsitehealth"); bounded: homepage + 50 links + 30 images, short timeouts, 1.5 MB cap
declare(strict_types=1);

const SCAN_UA = 'Mozilla/5.0 (compatible; LCSiteHealth/1.0; +https://www.lcdigitalsolution.co.za)';
const SCAN_BOT = 'lcsitehealth';
const SCAN_MAX_LINKS = 50, SCAN_MAX_IMAGES = 30, SCAN_PAGE_CAP = 1500000;

function priv_v4(string $ip): bool {
  $p = array_map('intval', explode('.', $ip)); if (count($p) !== 4) return true;
  [$a, $b] = $p;
  return $a === 10 || $a === 127 || $a === 0 || ($a === 169 && $b === 254) || ($a === 172 && $b >= 16 && $b <= 31) || ($a === 192 && $b === 168) || ($a === 100 && $b >= 64 && $b <= 127) || ($a === 192 && $b === 0) || $a >= 224;
}
function priv_v6(string $ip): bool { $s = strtolower($ip); return $s === '::1' || $s === '::' || str_starts_with($s, 'fe80') || str_starts_with($s, 'fc') || str_starts_with($s, 'fd') || str_starts_with($s, '::ffff:') || str_starts_with($s, 'ff'); }

/** Validates the URL is public; returns [normalisedUrl, host, pinnedIp]. */
function assert_public(string $raw): array {
  $raw = trim($raw);
  if (!preg_match('#^https?://#i', $raw)) $raw = 'https://' . $raw;
  $u = parse_url($raw);
  if (!$u || empty($u['host'])) throw new ApiError("That doesn't look like a valid web address.");
  $scheme = strtolower($u['scheme'] ?? '');
  if (!in_array($scheme, ['http', 'https'], true)) throw new ApiError('Only http and https addresses can be scanned.');
  if (!empty($u['user']) || !empty($u['pass'])) throw new ApiError("Addresses with a username or password aren't allowed.");
  if (!empty($u['port']) && !in_array((int)$u['port'], [80, 443], true)) throw new ApiError('Only standard web ports (80 / 443) can be scanned.');
  $host = strtolower(trim($u['host'], '[]'));
  $isV4 = (bool)filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4); $isV6 = (bool)filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6);
  if (!str_contains($host, '.') && !$isV6) throw new ApiError('Please enter a full website address, like example.co.za.');
  if (preg_match('/(^|\.)(localhost|local|internal|lan|home|corp|invalid)$/', $host)) throw new ApiError("That address isn't a public website.");
  if ($isV4 ? priv_v4($host) : ($isV6 ? priv_v6($host) : false)) throw new ApiError("That address isn't a public website.");
  $ip = $host;
  if (!$isV4 && !$isV6) {
    $ips = [];
    foreach ((@dns_get_record($host, DNS_A) ?: []) as $r) $ips[] = $r['ip'];
    foreach ((@dns_get_record($host, DNS_AAAA) ?: []) as $r) $ips[] = $r['ipv6'];
    if (!$ips) { $g = gethostbyname($host); if ($g !== $host) $ips[] = $g; }
    if (!$ips) throw new ApiError("That website address doesn't exist (no DNS record found).");
    foreach ($ips as $x) if (str_contains($x, ':') ? priv_v6($x) : priv_v4($x)) throw new ApiError("That address isn't a public website.");
    $ip = $ips[0];
    foreach ($ips as $x) if (!str_contains($x, ':')) { $ip = $x; break; }
  }
  $path = ($u['path'] ?? '/') ?: '/';
  $norm = $scheme . '://' . $host . (!empty($u['port']) ? ':' . $u['port'] : '') . $path . (isset($u['query']) ? '?' . $u['query'] : '');
  return [$norm, $host, $ip];
}

function url_resolve(string $rel, string $base): string {
  if (preg_match('#^https?://#i', $rel)) return $rel;
  $b = parse_url($base); $root = $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
  if (str_starts_with($rel, '//')) return $b['scheme'] . ':' . $rel;
  if (str_starts_with($rel, '/')) return $root . $rel;
  if (str_starts_with($rel, '?')) return $root . ($b['path'] ?? '/') . $rel;
  $dir = preg_replace('#/[^/]*$#', '/', $b['path'] ?? '/');
  $p = $dir . $rel; $out = [];
  foreach (explode('/', $p) as $seg) { if ($seg === '..') array_pop($out); elseif ($seg !== '.') $out[] = $seg; }
  return $root . implode('/', $out);
}

/** Builds a curl handle pinned to a vetted IP (no DNS rebinding). */
function scan_curl(string $url, string $method, int $timeoutMs, bool $body) {
  [$norm, $host, $ip] = assert_public($url);
  $port = parse_url($norm, PHP_URL_PORT) ?: (str_starts_with($norm, 'https') ? 443 : 80);
  $ch = curl_init($norm);
  $buf = '';
  curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_NOBODY => $method === 'HEAD', CURLOPT_FOLLOWLOCATION => false, CURLOPT_HEADER => false,
    CURLOPT_TIMEOUT_MS => $timeoutMs, CURLOPT_CONNECTTIMEOUT_MS => min($timeoutMs, 6000), CURLOPT_USERAGENT => SCAN_UA,
    CURLOPT_HTTPHEADER => ['Accept: text/html,*/*;q=0.8', 'Accept-Language: en'], CURLOPT_RESOLVE => ["$host:$port:" . (str_contains($ip, ':') ? "[$ip]" : $ip)],
    CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_ENCODING => '', CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2]);
  return [$ch, $norm];
}

/** Fetch with manual redirects (each hop re-checked), timeout, body cap. */
function scan_get(string $url, array $o = []): array {
  $t0 = microtime(true); $hops = []; $cur = $url; $method = $o['method'] ?? 'GET';
  try {
    for ($i = 0; $i <= ($o['maxHops'] ?? 5); $i++) {
      [$ch, $cur] = scan_curl($cur, $method, $o['timeout'] ?? 10000, !empty($o['body']));
      $headers = []; $body = '';
      curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($c, $line) use (&$headers) { $p = strpos($line, ':'); if ($p !== false) $headers[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1)); elseif (preg_match('#^HTTP/#', $line)) $headers = []; return strlen($line); });
      curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($c, $data) use (&$body, $o) { if (empty($o['body'])) return -1; $body .= $data; return strlen($body) > SCAN_PAGE_CAP ? -1 : strlen($data); });
      curl_exec($ch);
      $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $errno = curl_errno($ch); $err = curl_error($ch);
      curl_close($ch);
      if ($status === 0 && $errno && $errno !== CURLE_WRITE_ERROR) {
        return ['ok' => false, 'status' => 0, 'ms' => (int)((microtime(true) - $t0) * 1000), 'finalUrl' => $cur, 'headers' => [], 'body' => '', 'hops' => $hops,
          'error' => $errno === CURLE_OPERATION_TIMEDOUT ? 'Timed out' : ($errno === 60 || $errno === 51 || $errno === 35 ? 'SSL certificate problem: ' . $err : $err)];
      }
      $hops[] = ['url' => $cur, 'status' => $status];
      $loc = $headers['location'] ?? '';
      if ($status >= 300 && $status < 400 && $loc && empty($o['noFollow'])) { $cur = url_resolve($loc, $cur); continue; }
      return ['ok' => $status > 0 && $status < 400, 'status' => $status, 'ms' => (int)((microtime(true) - $t0) * 1000), 'finalUrl' => $cur, 'headers' => $headers, 'body' => substr($body, 0, SCAN_PAGE_CAP), 'hops' => $hops];
    }
    return ['ok' => false, 'status' => 0, 'ms' => (int)((microtime(true) - $t0) * 1000), 'finalUrl' => $cur, 'headers' => [], 'body' => '', 'hops' => $hops, 'error' => 'Too many redirects'];
  } catch (Throwable $e) {
    return ['ok' => false, 'status' => 0, 'ms' => (int)((microtime(true) - $t0) * 1000), 'finalUrl' => $cur, 'headers' => [], 'body' => '', 'hops' => $hops, 'error' => $e->getMessage()];
  }
}

/* ---- robots.txt ---- */
function parse_robots(string $txt): array {
  $groups = []; $sitemaps = []; $cur = null; $lastAgent = false;
  foreach (preg_split('/\r?\n/', $txt) as $raw) {
    $line = trim(preg_replace('/#.*/', '', $raw)); if ($line === '') continue;
    $i = strpos($line, ':'); if ($i === false) continue;
    $k = strtolower(trim(substr($line, 0, $i))); $v = trim(substr($line, $i + 1));
    if ($k === 'user-agent') { if ($cur === null || !$lastAgent) { $groups[] = ['agents' => [], 'rules' => []]; $cur = count($groups) - 1; } $groups[$cur]['agents'][] = strtolower($v); $lastAgent = true; continue; }
    $lastAgent = false;
    if ($k === 'sitemap') $sitemaps[] = $v;
    elseif (($k === 'allow' || $k === 'disallow') && $cur !== null) $groups[$cur]['rules'][] = ['allow' => $k === 'allow', 'path' => $v];
  }
  $mine = array_filter($groups, fn($g) => (bool)array_filter($g['agents'], fn($a) => ($a !== '*' && $a !== '' && str_contains(SCAN_BOT, preg_replace('#/.*#', '', $a))) || $a === SCAN_BOT));
  $use = $mine ?: array_filter($groups, fn($g) => in_array('*', $g['agents'], true));
  $rules = []; foreach ($use as $g) $rules = array_merge($rules, $g['rules']);
  return ['rules' => $rules, 'sitemaps' => $sitemaps, 'found' => true];
}
function robots_allows(array $r, string $path): bool {
  $best = null;
  foreach ($r['rules'] as $rule) {
    if ($rule['path'] === '') continue;
    $re = '#^' . str_replace(['\*', '\$'], ['.*', '$'], preg_quote($rule['path'], '#')) . '#';
    if (substr($rule['path'], -1) !== '$') $re = rtrim($re, '#') . '#';
    $len = strlen($rule['path']);
    if (@preg_match($re, $path) && (!$best || $len > $best['len'] || ($len === $best['len'] && $rule['allow']))) $best = ['allow' => $rule['allow'], 'len' => $len];
  }
  return $best ? $best['allow'] : true;
}
function get_robots(string $origin): array {
  static $cache = [];
  if (!isset($cache[$origin])) {
    $r = scan_get($origin . '/robots.txt', ['body' => true, 'timeout' => 6000, 'maxHops' => 3]);
    $cache[$origin] = (!$r['ok'] || preg_match('/<html/i', substr($r['body'], 0, 300))) ? ['rules' => [], 'sitemaps' => [], 'found' => false] : parse_robots($r['body']);
  }
  return $cache[$origin];
}
function scan_allowed(string $url): bool {
  $u = parse_url($url); if (!$u || empty($u['host'])) return false;
  $origin = $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
  try { return robots_allows(get_robots($origin), ($u['path'] ?? '/') . (isset($u['query']) ? '?' . $u['query'] : '')); } catch (Throwable $e) { return false; }
}

/* ---- SSL (PHP can read the certificate directly) ---- */
function ssl_info(string $host): array {
  try { [, , $ip] = assert_public('https://' . $host . '/'); } catch (Throwable $e) { return ['error' => $e->getMessage()]; }
  $ctx = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false, 'SNI_enabled' => true, 'peer_name' => $host]]);
  $target = str_contains($ip, ':') ? "[$ip]" : $ip;
  $s = @stream_socket_client("ssl://$target:443", $errno, $errstr, 8, STREAM_CLIENT_CONNECT, $ctx);
  if (!$s) return ['error' => $errstr ?: 'TLS connection failed'];
  $p = stream_context_get_params($s); fclose($s);
  $cert = $p['options']['ssl']['peer_certificate'] ?? null;
  $info = $cert ? openssl_x509_parse($cert) : null;
  if (!$info || empty($info['validTo_time_t'])) return ['error' => "Couldn't read the certificate expiry date"];
  $to = (int)$info['validTo_time_t'];
  return ['validTo' => gmdate('Y-m-d\TH:i:s.000\Z', $to), 'issuer' => $info['issuer']['O'] ?? ($info['issuer']['CN'] ?? null), 'daysLeft' => (int)floor(($to - time()) / 86400)];
}

/* ---- HTML helpers ---- */
function hdec(string $s): string { return trim(html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8')); }
function hstrip(string $s): string { return hdec(preg_replace('/\s+/', ' ', preg_replace('/<[^>]+>/', ' ', preg_replace('#<script[\s\S]*?</script>|<style[\s\S]*?</style>#i', '', $s)))); }
function hattr(string $tag, string $name): ?string {
  if (!preg_match('/\s' . preg_quote($name, '/') . '\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $m)) return null;
  $q = $m[1][0] ?? '';
  return hdec($q === '"' ? ($m[2] ?? '') : ($q === "'" ? ($m[3] ?? '') : ($m[4] ?? '')));
}
function meta_content(string $html, string $key, string $val): ?string {
  preg_match_all('/<meta\b[^>]*>/i', $html, $mm);
  foreach ($mm[0] as $t) if (strtolower(hattr($t, $key) ?? '') === $val) { $c = hattr($t, 'content'); if ($c !== null) return $c; }
  return null;
}

/* ---- PageSpeed Insights (both strategies in parallel) ---- */
const FIX_PLAIN = [
  'render-blocking-resources' => 'Some files load before the page can show. Ask your developer to defer non-critical CSS/JavaScript.',
  'unused-javascript' => 'The page downloads code it never uses. Removing or splitting it makes the site load faster.',
  'unused-css-rules' => "There is CSS that isn't used on this page. Trimming it speeds up the first view.",
  'uses-optimized-images' => 'Images are bigger than they need to be. Compress them (WebP/AVIF) to load faster.',
  'modern-image-formats' => 'Switch images to modern formats like WebP — the same look at a fraction of the size.',
  'uses-responsive-images' => 'Phones are downloading desktop-sized images. Serve smaller versions to small screens.',
  'offscreen-images' => 'Images far down the page load immediately. Lazy-load them so the top of the page appears faster.',
  'unminified-javascript' => "JavaScript isn't compressed. Minifying it reduces download time.",
  'unminified-css' => "CSS isn't compressed. Minifying it reduces download time.",
  'uses-text-compression' => "Text files aren't compressed. Turn on gzip/Brotli on the server.",
  'server-response-time' => 'The server is slow to respond. Better hosting or caching will help most.',
  'uses-long-cache-ttl' => "Files aren't cached by the browser. Setting cache headers makes repeat visits much faster.",
  'total-byte-weight' => "The page is very heavy. Compress images and remove what isn't needed.",
  'dom-size' => 'The page has a very large structure, which slows phones down. Simplify the layout.',
  'largest-contentful-paint' => 'The main content takes long to appear. Optimise the biggest image/heading at the top.',
  'cumulative-layout-shift' => 'Things jump around while the page loads. Reserve space for images and ads.',
  'total-blocking-time' => 'The page freezes briefly while loading because of heavy JavaScript.',
  'font-display' => 'Text stays invisible while fonts load. Use font-display: swap.',
  'redirects' => 'Visitors are bounced through extra redirects before the page loads. Link straight to the final address.',
];
function clean_md(?string $s): string { return trim(str_replace('`', '', preg_replace('/\[([^\]]+)\]\([^)]+\)/', '$1', (string)$s))); }

function psi_parse(string $strategy, ?array $j, int $status, string $err): array {
  if ($err !== '' || !$j) return ['ok' => false, 'strategy' => $strategy, 'error' => $err ?: 'PageSpeed failed'];
  if ($status >= 400) return ['ok' => false, 'strategy' => $strategy, 'error' => $j['error']['message'] ?? "PageSpeed returned $status"];
  $lh = $j['lighthouseResult'] ?? []; $cats = $lh['categories'] ?? []; $au = $lh['audits'] ?? [];
  $sc = fn($k) => isset($cats[$k]['score']) ? (int)round($cats[$k]['score'] * 100) : null;
  $num = fn($id) => $au[$id]['numericValue'] ?? null;
  $field = $j['loadingExperience']['metrics'] ?? [];
  $rate = fn($v, $g, $w) => $v === null ? null : ($v <= $g ? 'good' : ($v <= $w ? 'warn' : 'bad'));
  $inp = $field['INTERACTION_TO_NEXT_PAINT'] ?? null;
  $cwv = [
    'lcp' => ['ms' => $num('largest-contentful-paint'), 'shown' => $au['largest-contentful-paint']['displayValue'] ?? null, 'rating' => $rate($num('largest-contentful-paint'), 2500, 4000)],
    'cls' => ['value' => $num('cumulative-layout-shift'), 'shown' => $au['cumulative-layout-shift']['displayValue'] ?? null, 'rating' => $rate($num('cumulative-layout-shift'), 0.1, 0.25)],
    'tbt' => ['ms' => $num('total-blocking-time'), 'shown' => $au['total-blocking-time']['displayValue'] ?? null, 'rating' => $rate($num('total-blocking-time'), 200, 600)],
    'fcp' => ['ms' => $num('first-contentful-paint'), 'shown' => $au['first-contentful-paint']['displayValue'] ?? null],
    'inp' => $inp ? ['ms' => $inp['percentile'] ?? null, 'rating' => ['FAST' => 'good', 'AVERAGE' => 'warn', 'SLOW' => 'bad'][$inp['category'] ?? ''] ?? null] : null,
  ];
  $wt = []; foreach (($cats['performance']['auditRefs'] ?? []) as $r) $wt[$r['id']] = $r['weight'];
  $fixes = [];
  foreach ($au as $a) {
    $opp = ($a['details']['type'] ?? '') === 'opportunity' && ($a['details']['overallSavingsMs'] ?? 0) > 100;
    $fail = isset($a['score']) && $a['score'] !== null && $a['score'] < 0.9 && !in_array($a['scoreDisplayMode'] ?? '', ['informative', 'notApplicable'], true) && isset($wt[$a['id'] ?? '']);
    if (!$opp && !$fail) continue;
    $id = $a['id'];
    $fixes[$id] = ['id' => $id, 'title' => clean_md($a['title'] ?? ''), 'shown' => $a['displayValue'] ?? '', 'savingsMs' => (int)round($a['details']['overallSavingsMs'] ?? 0), 'weight' => $wt[$id] ?? 0,
      'plain' => FIX_PLAIN[$id] ?? (explode('. ', clean_md($a['description'] ?? ''))[0] . '.')];
  }
  $fixes = array_values($fixes);
  usort($fixes, fn($a, $b) => ($b['savingsMs'] <=> $a['savingsMs']) ?: ($b['weight'] <=> $a['weight']));
  return ['ok' => true, 'strategy' => $strategy, 'scores' => ['performance' => $sc('performance'), 'accessibility' => $sc('accessibility'), 'bestPractices' => $sc('best-practices'), 'seo' => $sc('seo')],
    'cwv' => $cwv, 'fixes' => array_slice($fixes, 0, 5), 'fieldData' => !empty($j['loadingExperience']['metrics'])];
}

/** Starts both PSI requests on a curl_multi handle; call psi_finish() later. */
function psi_start(string $url, ?string $key): array {
  $mh = curl_multi_init(); $hs = [];
  foreach (['mobile', 'desktop'] as $s) {
    $q = 'url=' . rawurlencode($url) . '&strategy=' . $s . '&category=performance&category=accessibility&category=best-practices&category=seo' . ($key ? '&key=' . rawurlencode($key) : '');
    $ch = curl_init('https://www.googleapis.com/pagespeedonline/v5/runPagespeed?' . $q);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 85]);
    curl_multi_add_handle($mh, $ch); $hs[$s] = $ch;
  }
  $running = 0; curl_multi_exec($mh, $running);
  return [$mh, $hs];
}
function psi_pump(array $p): void { $running = 0; curl_multi_exec($p[0], $running); }
function psi_finish(array $p): array {
  [$mh, $hs] = $p; $running = 0;
  do { $st = curl_multi_exec($mh, $running); if ($running) curl_multi_select($mh, 1.0); } while ($running && $st === CURLM_OK);
  $out = [];
  foreach ($hs as $s => $ch) {
    $err = curl_error($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $body = curl_multi_getcontent($ch);
    if (curl_errno($ch) === CURLE_OPERATION_TIMEDOUT) $err = 'PageSpeed took too long';
    $out[$s] = psi_parse($s, json_decode((string)$body, true), $code, $err);
    curl_multi_remove_handle($mh, $ch); curl_close($ch);
  }
  curl_multi_close($mh);
  return $out;
}

/** Parallel HEAD/GET probes for link & image checks (8 at a time). */
function probe_many(array $urls, ?array $psi = null, float $stopAt = INF): array {
  $out = [];
  foreach (array_chunk($urls, 8) as $chunk) {
    foreach ($chunk as $u) {
      if (microtime(true) > $stopAt) return $out;   // quick checks stop on time
      if ($psi) psi_pump($psi);
      if (!scan_allowed($u)) { $out[] = ['url' => $u, 'status' => -1, 'note' => 'blocked by robots.txt']; continue; }
      $r = scan_get($u, ['method' => 'HEAD', 'timeout' => 8000, 'maxHops' => 4]);
      if (!$r['ok'] && in_array($r['status'], [405, 403, 501, 0], true)) $r = scan_get($u, ['method' => 'GET', 'timeout' => 8000, 'maxHops' => 4]);
      $out[] = ['url' => $u, 'status' => $r['status'], 'error' => $r['error'] ?? null];
    }
  }
  return $out;
}

function run_scan(string $input, array $opts = []): array {
  @set_time_limit(240);
  $maxL = $opts['maxLinks'] ?? SCAN_MAX_LINKS; $stopAt = isset($opts['seconds']) ? microtime(true) + $opts['seconds'] : INF;
  [$startUrl, $host] = assert_public($input);
  $sp = parse_url($startUrl); $origin = $sp['scheme'] . '://' . $sp['host'] . (isset($sp['port']) ? ':' . $sp['port'] : '');
  $checks = []; $add = function (array $c) use (&$checks) { $checks[] = $c + ['fix' => null]; };
  $result = ['url' => $startUrl, 'host' => $host, 'scannedAt' => gmdate('Y-m-d\TH:i:s.000\Z'), 'blockedByRobots' => false];
  $psi = empty($opts['skipPsi']) ? psi_start($startUrl, $opts['psiKey'] ?? null) : null;

  $httpsStart = 'https://' . $host . (($sp['path'] ?? '/') === '/' ? '/' : $sp['path']);
  $robotsOk = scan_allowed($httpsStart);
  $result['blockedByRobots'] = !$robotsOk;
  $page = $robotsOk ? scan_get($httpsStart, ['body' => true, 'timeout' => 12000]) : scan_get($httpsStart, ['method' => 'HEAD', 'timeout' => 12000]);
  if ($psi) psi_pump($psi);
  $httpTry = scan_get('http://' . $host . '/', ['method' => 'HEAD', 'timeout' => 8000, 'noFollow' => true]);
  $reachable = $page['ok'];
  $result['uptime'] = ['ok' => $reachable, 'status' => $page['status'], 'ms' => $page['ms'], 'finalUrl' => $page['finalUrl'], 'redirects' => max(0, count($page['hops']) - 1), 'error' => $page['error'] ?? null];
  $add(['id' => 'uptime', 'section' => 'reliability', 'label' => 'Website is online', 'weight' => 3, 'status' => $reachable ? 'good' : 'bad',
    'detail' => $reachable ? "Responded with HTTP {$page['status']}." : (!empty($page['error']) ? "Couldn't reach the site ({$page['error']})." : "The site answered with an error (HTTP {$page['status']})."),
    'fix' => $reachable ? null : "Your website isn't loading for visitors. Check that hosting and the domain are active and not expired."]);
  $ms = $page['ms'];
  $add(['id' => 'speed', 'section' => 'reliability', 'label' => 'Server response time', 'weight' => 2, 'status' => !$reachable ? 'bad' : ($ms < 800 ? 'good' : ($ms < 2000 ? 'warn' : 'bad')),
    'detail' => $reachable ? "The page responded in $ms ms." : 'No response.', 'fix' => $ms >= 800 ? 'The server is slow to answer. Faster hosting, caching or a CDN usually fixes this.' : null]);
  $loc = $httpTry['headers']['location'] ?? '';
  $toHttps = ($httpTry['status'] >= 300 && $httpTry['status'] < 400) ? (bool)preg_match('#^https://#i', $loc) : ($httpTry['status'] === 0 ? null : false);
  $result['https'] = ['redirectsToHttps' => $toHttps, 'httpStatus' => $httpTry['status']];
  $add(['id' => 'https-redirect', 'section' => 'security', 'label' => 'HTTP redirects to HTTPS', 'weight' => 2, 'status' => $toHttps === true ? 'good' : ($toHttps === null ? 'warn' : 'bad'),
    'detail' => $toHttps === true ? 'Visitors who type http:// are sent to the secure version.' : ($toHttps === null ? "Couldn't test the http:// version." : "The insecure http:// version doesn't redirect to https://."),
    'fix' => $toHttps === true ? null : 'Set up a redirect so every http:// visit is sent to https:// (a one-click setting on most hosts).']);

  $ssl = ssl_info($host);
  $certProblem = !$reachable && preg_match('/certificate|SSL|TLS|CERT/i', $page['error'] ?? '');
  $result['ssl'] = $ssl + ['valid' => (!$certProblem && $reachable) ? true : ($certProblem ? false : null)];
  $dl = $ssl['daysLeft'] ?? null;
  $sslStatus = $certProblem ? 'bad' : ($dl === null ? ($reachable ? 'warn' : 'bad') : ($dl < 14 ? 'bad' : ($dl < 30 ? 'warn' : 'good')));
  $add(['id' => 'ssl', 'section' => 'security', 'label' => 'SSL certificate', 'weight' => 4, 'status' => $sslStatus,
    'detail' => $certProblem ? "The certificate isn't valid ({$page['error']})." : ($dl !== null ? ($dl < 0 ? 'The certificate expired ' . (-$dl) . ' days ago.' : 'Valid until ' . substr($ssl['validTo'], 0, 10) . " ($dl days left)" . (!empty($ssl['issuer']) ? ', issued by ' . $ssl['issuer'] : '') . '.') : "The site loads securely, but the expiry date couldn't be read."),
    'fix' => $sslStatus === 'good' ? null : ($dl !== null && $dl >= 0 ? 'The certificate expires soon. Renew it (most hosts do this automatically — check auto-renew is on).' : "Visitors will see a 'Not secure' warning. Install or renew the SSL certificate right away.")]);

  $H = $page['headers']; $csp = $H['content-security-policy'] ?? '';
  $defs = [
    ['hsts', 'Strict-Transport-Security (HSTS)', !empty($H['strict-transport-security']), 'Tells browsers to always use HTTPS for this site.', 'Add the Strict-Transport-Security header (e.g. max-age=31536000).'],
    ['csp', 'Content-Security-Policy', $csp !== '', 'Limits what scripts and content may run on the page, blocking many attacks.', 'Add a Content-Security-Policy header. Start simple and tighten over time.'],
    ['xfo', 'Clickjacking protection (X-Frame-Options)', !empty($H['x-frame-options']) || stripos($csp, 'frame-ancestors') !== false, 'Stops other sites from embedding yours in a hidden frame.', 'Add X-Frame-Options: SAMEORIGIN (or a frame-ancestors rule).'],
    ['xcto', 'X-Content-Type-Options', strtolower($H['x-content-type-options'] ?? '') === 'nosniff', 'Stops browsers guessing file types, which can be abused.', 'Add X-Content-Type-Options: nosniff.'],
    ['referrer', 'Referrer-Policy', !empty($H['referrer-policy']), 'Controls how much of your page address is shared with other sites.', 'Add Referrer-Policy: strict-origin-when-cross-origin.'],
    ['permissions', 'Permissions-Policy', !empty($H['permissions-policy']), 'Limits access to camera, microphone and location.', "Add a Permissions-Policy header turning off features you don't use."],
  ];
  $result['securityHeaders'] = [];
  foreach ($defs as [$id, $label, $ok, $why, $fix]) {
    $result['securityHeaders'][$id] = $ok;
    $add(['id' => "hdr-$id", 'section' => 'security', 'label' => $label, 'weight' => in_array($id, ['hsts', 'csp'], true) ? 1.5 : 0.8, 'status' => !$reachable ? 'warn' : ($ok ? 'good' : 'warn'),
      'detail' => !$reachable ? "Couldn't check." : ($ok ? "Present. $why" : "Missing. $why"), 'fix' => ($ok || !$reachable) ? null : $fix]);
  }

  $html = $page['body'] ?? '';
  $sm = null;
  if (preg_match('/<script[^>]*a\.js[^>]*data-site\s*=\s*["\']([a-z0-9]+)["\']/i', $html, $m) || preg_match('/<script[^>]*data-site\s*=\s*["\']([a-z0-9]+)["\'][^>]*a\.js/i', $html, $m)) $sm = $m[1];
  $result['snippet'] = ['found' => (bool)$sm, 'siteId' => $sm];
  if (!$robotsOk) {
    $add(['id' => 'robots-block', 'section' => 'seo', 'label' => 'Automated checks allowed by robots.txt', 'weight' => 1, 'status' => 'warn', 'detail' => "This site's robots.txt asks automated tools not to read the homepage, so content checks were skipped.", 'fix' => 'If you want a full health check, allow our checker in robots.txt (user-agent: LCSiteHealth).']);
  } elseif ($reachable && $html !== '') {
    $title = preg_match('#<title[^>]*>([\s\S]*?)</title>#i', $html, $m) ? trim(preg_replace('/\s+/', ' ', hdec($m[1]))) : '';
    $desc = meta_content($html, 'name', 'description') ?? '';
    preg_match_all('#<h1\b[^>]*>([\s\S]*?)</h1>#i', $html, $hm); $h1s = array_values(array_filter(array_map('hstrip', $hm[1])));
    preg_match_all('/<img\b[^>]*>/i', $html, $im); $imgs = $im[0];
    $noAlt = count(array_filter($imgs, fn($t) => hattr($t, 'alt') === null));
    $og = ['title' => meta_content($html, 'property', 'og:title') !== null, 'description' => meta_content($html, 'property', 'og:description') !== null, 'image' => meta_content($html, 'property', 'og:image') !== null];
    $viewport = meta_content($html, 'name', 'viewport') !== null;
    preg_match_all('/<link\b[^>]*>/i', $html, $lm); $canonical = (bool)array_filter($lm[0], fn($t) => strtolower(hattr($t, 'rel') ?? '') === 'canonical');
    $lang = (bool)preg_match('/<html[^>]*\slang\s*=/i', $html);
    $noindex = stripos(meta_content($html, 'name', 'robots') ?? '', 'noindex') !== false;
    $robots = get_robots($origin);
    $sitemap = count($robots['sitemaps']) > 0; $sitemapUrl = $robots['sitemaps'][0] ?? '';
    if (!$sitemap) { $s = scan_get($origin . '/sitemap.xml', ['body' => true, 'timeout' => 6000, 'maxHops' => 2]); $sitemap = $s['ok'] && preg_match('/<urlset|<sitemapindex/i', substr($s['body'], 0, 2000)); $sitemapUrl = $sitemap ? "$origin/sitemap.xml" : ''; }
    $tl = mb_strlen($title); $dlen = mb_strlen($desc);
    $result['seo'] = ['title' => $title, 'titleLength' => $tl, 'description' => $desc, 'descriptionLength' => $dlen, 'h1Count' => count($h1s), 'h1' => $h1s[0] ?? '', 'images' => count($imgs), 'imagesWithoutAlt' => $noAlt,
      'og' => $og, 'viewport' => $viewport, 'canonical' => $canonical, 'lang' => $lang, 'noindex' => $noindex, 'robotsTxt' => $robots['found'], 'sitemap' => (bool)$sitemap, 'sitemapUrl' => $sitemapUrl];
    $add(['id' => 'title', 'section' => 'seo', 'label' => 'Page title', 'weight' => 2, 'status' => !$title ? 'bad' : ($tl >= 25 && $tl <= 65 ? 'good' : 'warn'), 'detail' => !$title ? 'No page title found.' : '"' . mb_substr($title, 0, 70) . "\" ($tl characters).",
      'fix' => !$title ? "Add a clear page title — it's the headline people see in Google." : ($tl < 25 ? 'The title is very short. Aim for 30–60 characters including your main service and town.' : ($tl > 65 ? 'The title is long and will be cut off in Google. Keep it under about 60 characters.' : null))]);
    $add(['id' => 'description', 'section' => 'seo', 'label' => 'Meta description', 'weight' => 2, 'status' => !$desc ? 'bad' : ($dlen >= 70 && $dlen <= 170 ? 'good' : 'warn'), 'detail' => !$desc ? 'No meta description found.' : "$dlen characters.",
      'fix' => !$desc ? "Add a meta description (about 120–155 characters) — it's the text under your link in Google, and it wins clicks." : ($dlen < 70 ? 'The description is short. Use about 120–155 characters to sell the page.' : ($dlen > 170 ? 'The description is too long and will be cut off. Keep it under about 155 characters.' : null))]);
    $n1 = count($h1s);
    $add(['id' => 'h1', 'section' => 'seo', 'label' => 'Main heading (H1)', 'weight' => 1.5, 'status' => $n1 === 1 ? 'good' : ($n1 === 0 ? 'bad' : 'warn'), 'detail' => $n1 === 1 ? '"' . mb_substr($h1s[0], 0, 70) . '"' : ($n1 === 0 ? 'No H1 heading found.' : "$n1 H1 headings found."),
      'fix' => $n1 === 1 ? null : ($n1 === 0 ? 'Add one main heading (H1) that says what the page is about.' : 'Use just one H1 per page; make the other headings H2/H3.')]);
    $ni = count($imgs); $altStatus = ($ni === 0 || $noAlt === 0) ? 'good' : ($noAlt / $ni <= 0.2 ? 'warn' : 'bad');
    $add(['id' => 'alt', 'section' => 'seo', 'label' => 'Image descriptions (alt text)', 'weight' => 1.5, 'status' => $altStatus, 'detail' => $ni === 0 ? 'No images on the homepage.' : ($noAlt === 0 ? "All $ni images have alt text." : "$noAlt of $ni images have no alt text."),
      'fix' => $altStatus === 'good' ? null : 'Give every meaningful image a short description (alt text). It helps Google, and visitors using screen readers.']);
    $ogN = (int)$og['title'] + (int)$og['description'] + (int)$og['image'];
    $add(['id' => 'og', 'section' => 'seo', 'label' => 'Social sharing preview (Open Graph)', 'weight' => 1, 'status' => $ogN === 3 ? 'good' : ($ogN > 0 ? 'warn' : 'bad'),
      'detail' => $ogN === 3 ? 'Title, description and image are set.' : 'Missing: ' . implode(', ', array_keys(array_filter($og, fn($v) => !$v))) . '.', 'fix' => $ogN === 3 ? null : 'Add Open Graph tags (og:title, og:description, og:image) so links look good when shared on WhatsApp and Facebook.']);
    $add(['id' => 'viewport', 'section' => 'seo', 'label' => 'Mobile-friendly setup', 'weight' => 1.5, 'status' => $viewport ? 'good' : 'bad', 'detail' => $viewport ? 'The page is set up for phone screens.' : 'No mobile viewport tag found.', 'fix' => $viewport ? null : 'Add <meta name="viewport" content="width=device-width, initial-scale=1"> so the site displays properly on phones.']);
    $add(['id' => 'indexable', 'section' => 'seo', 'label' => 'Allowed to appear in Google', 'weight' => 2, 'status' => $noindex ? 'bad' : 'good', 'detail' => $noindex ? 'The page tells Google NOT to list it (noindex).' : 'No block on search engines found.', 'fix' => $noindex ? "Remove the 'noindex' tag, or this site will never appear in Google." : null]);
    $add(['id' => 'robots-txt', 'section' => 'seo', 'label' => 'robots.txt file', 'weight' => 0.8, 'status' => $robots['found'] ? 'good' : 'warn', 'detail' => $robots['found'] ? 'Found.' : 'No robots.txt file found.', 'fix' => $robots['found'] ? null : 'Add a simple robots.txt file that points search engines to your sitemap.']);
    $add(['id' => 'sitemap', 'section' => 'seo', 'label' => 'sitemap.xml', 'weight' => 1, 'status' => $sitemap ? 'good' : 'warn', 'detail' => $sitemap ? "Found at $sitemapUrl." : 'No sitemap found.', 'fix' => $sitemap ? null : 'Add a sitemap.xml so Google can find all your pages quickly.']);
    $add(['id' => 'lang', 'section' => 'seo', 'label' => 'Page language declared', 'weight' => 0.5, 'status' => $lang ? 'good' : 'warn', 'detail' => $lang ? 'Language is declared.' : 'No lang attribute on the page.', 'fix' => $lang ? null : 'Add lang="en" to the <html> tag.']);

    $base = $page['finalUrl']; $baseHost = parse_url($base, PHP_URL_HOST);
    preg_match_all('/<a\b[^>]*>/i', $html, $am); $links = [];
    foreach ($am[0] as $t) {
      $href = hattr($t, 'href'); if (!$href || preg_match('/^(#|mailto:|tel:|javascript:|sms:|whatsapp:)/i', $href)) continue;
      $u = preg_replace('/#.*$/', '', url_resolve($href, $base));
      if (!preg_match('#^https?://#i', $u) || str_starts_with((string)parse_url($u, PHP_URL_PATH), '/cdn-cgi/')) continue;
      $links[$u] = parse_url($u, PHP_URL_HOST) === $baseHost;
    }
    uksort($links, fn($a, $b) => (int)$links[$b] <=> (int)$links[$a]);
    $all = array_keys($links); $toCheck = array_slice($all, 0, $maxL);
    $imgUrls = [];
    foreach ($imgs as $t) { $s = hattr($t, 'src') ?: (hattr($t, 'data-src') ?: ''); if ($s && !str_starts_with($s, 'data:')) { $u = url_resolve($s, $base); if (preg_match('#^https?:#', $u)) $imgUrls[$u] = 1; } }
    $imgUrls = array_slice(array_keys($imgUrls), 0, $opts['maxImages'] ?? SCAN_MAX_IMAGES);
    $lres = probe_many($toCheck, $psi, $stopAt); $ires = probe_many($imgUrls, $psi, $stopAt + 4);
    $soft = [401, 403, 405, 429, 999, -1];
    $broken = fn($r) => ($r['status'] === 0 || $r['status'] >= 400) && !in_array($r['status'], $soft, true);
    $bL = array_values(array_filter($lres, $broken)); $bI = array_values(array_filter($ires, $broken));
    $result['links'] = ['total' => count($all), 'checked' => count($toCheck), 'truncated' => count($all) > $maxL, 'broken' => array_map(fn($r) => ['url' => $r['url'], 'status' => $r['status'], 'error' => $r['error'] ?? null], $bL)];
    $result['images'] = ['checked' => count($imgUrls), 'missing' => array_map(fn($r) => ['url' => $r['url'], 'status' => $r['status'], 'error' => $r['error'] ?? null], $bI)];
    $short = fn($u) => mb_substr(preg_replace('#^https?://#', '', $u), 0, 50);
    $nc = count($lres); $nb = count($bL);
    $add(['id' => 'links', 'section' => 'reliability', 'label' => 'Broken links', 'weight' => 2, 'status' => $nb === 0 ? 'good' : ($nb <= 2 ? 'warn' : 'bad'),
      'detail' => $nb === 0 ? "Checked $nc link" . ($nc === 1 ? '' : 's') . ' on the homepage' . (count($all) > $maxL ? ' (first ' . $maxL . ' of ' . count($all) . ')' : '') . ' — none broken.'
        : "$nb broken link" . ($nb === 1 ? '' : 's') . ': ' . implode('; ', array_map(fn($r) => $short($r['url']) . ' (' . ($r['status'] ?: ($r['error'] ?? 'failed')) . ')', array_slice($bL, 0, 3))) . '.',
      'fix' => $nb === 0 ? null : 'Fix or remove the broken links — they frustrate visitors and Google notices.']);
    $ni2 = count($ires); $nbi = count($bI);
    $add(['id' => 'images', 'section' => 'reliability', 'label' => 'Missing images', 'weight' => 1.5, 'status' => $nbi === 0 ? 'good' : 'bad',
      'detail' => $nbi === 0 ? "Checked $ni2 image" . ($ni2 === 1 ? '' : 's') . ' — all load.' : "$nbi image" . ($nbi === 1 ? '' : 's') . ' fail to load: ' . implode('; ', array_map(fn($r) => $short($r['url']), array_slice($bI, 0, 3))) . '.',
      'fix' => $nbi === 0 ? null : "Some pictures aren't loading (blank boxes for visitors). Re-upload them or correct the file names."]);
  }

  $ps = $psi ? psi_finish($psi) : ['mobile' => null, 'desktop' => null];
  $pm = $ps['mobile']; $pd = $ps['desktop'];
  $result['psi'] = ['mobile' => $pm, 'desktop' => $pd];
  foreach (['mobile' => $pm, 'desktop' => $pd] as $name => $p) {
    if (!$p || empty($p['ok'])) continue;
    foreach ([['performance', 'Speed', 'performance'], ['accessibility', 'Accessibility', 'accessibility'], ['bestPractices', 'Best practices', 'accessibility'], ['seo', 'Google SEO score', 'seo']] as [$k, $label, $section]) {
      $v = $p['scores'][$k] ?? null; if ($v === null) continue;
      $add(['id' => "psi-$name-$k", 'section' => $section, 'label' => "$label ($name)", 'weight' => 0, 'status' => $v >= 90 ? 'good' : ($v >= 50 ? 'warn' : 'bad'), 'detail' => "Google rates this $v/100 on $name.",
        'fix' => $v >= 90 ? null : ($k === 'performance' ? "See the 'Top speed fixes' below." : ($k === 'accessibility' ? 'Improve colour contrast, labels and image descriptions so everyone can use the site.' : ($k === 'seo' ? 'Fix the SEO items in the list above.' : 'Update outdated libraries and fix console errors.')))]);
    }
  }
  $pts = fn($s) => $s === 'good' ? 1 : ($s === 'warn' ? 0.5 : 0);
  $own = function ($sec) use (&$checks, $pts) { $c = array_filter($checks, fn($x) => $x['section'] === $sec && $x['weight'] > 0); $w = array_sum(array_column($c, 'weight')); if (!$w) return null; $s = 0; foreach ($c as $x) $s += $pts($x['status']) * $x['weight']; return (int)round($s / $w * 100); };
  $blend = fn($m, $d) => ($m !== null && $d !== null) ? (int)round($m * 0.6 + $d * 0.4) : ($m ?? $d);
  $pS = fn($k) => $blend(!empty($pm['ok']) ? $pm['scores'][$k] : null, !empty($pd['ok']) ? $pd['scores'][$k] : null);
  $seoOwn = $own('seo'); $seoPsi = $pS('seo');
  $a = $pS('accessibility'); $bp = $pS('bestPractices');
  $sections = ['performance' => $pS('performance'), 'seo' => ($seoOwn !== null && $seoPsi !== null) ? (int)round($seoOwn * 0.6 + $seoPsi * 0.4) : ($seoOwn ?? $seoPsi),
    'security' => $own('security'), 'reliability' => $reachable ? $own('reliability') : 0, 'accessibility' => ($a !== null && $bp !== null) ? (int)round(($a + $bp) / 2) : ($a ?? $bp)];
  $W = ['performance' => 0.25, 'reliability' => 0.2, 'seo' => 0.2, 'security' => 0.2, 'accessibility' => 0.15];
  $tw = 0; $tp = 0; foreach ($sections as $k => $v) if ($v !== null) { $tw += $W[$k]; $tp += $v * $W[$k]; }
  $overall = $tw ? (int)round($tp / $tw) : 0;
  $rank = ['bad' => 0, 'warn' => 1, 'good' => 2];
  $fx = array_values(array_filter($checks, fn($c) => $c['fix'] && $c['status'] !== 'good'));
  usort($fx, fn($x, $y) => ($rank[$x['status']] <=> $rank[$y['status']]) ?: ($y['weight'] <=> $x['weight']));
  $result['checks'] = array_map(fn($c) => array_filter($c, fn($v) => $v !== null), $checks);
  $result['sections'] = $sections; $result['overall'] = ($reachable || $tw) ? $overall : 0;
  $result['fixes'] = array_map(fn($c) => ['id' => $c['id'], 'section' => $c['section'], 'status' => $c['status'], 'label' => $c['label'], 'fix' => $c['fix']], $fx);
  $result['partial'] = !empty($opts['skipPsi']) || empty($pm['ok']) || empty($pd['ok']);
  $result['psiErrors'] = array_values(array_map(fn($p) => $p['strategy'] . ': ' . $p['error'], array_filter([$pm, $pd], fn($p) => $p && empty($p['ok']))));
  return $result;
}

/** Port of the site-scan edge function: rate limits, alerts, saves the scan. */
function fn_site_scan(array $b, string $actor): array {
  $PER_HOUR = 15; $GLOBAL = 60;
  require_once __DIR__ . '/mailer.php';
  if (!empty($b['status'])) return ['pagespeed_key_set' => (string)cfg('pagespeed_api_key', '') !== '', 'email_configured' => mail_configured()];
  $weekly = $actor === 'cron' && ($b['trigger'] ?? '') === 'weekly';
  $url = mb_substr(trim((string)($b['url'] ?? '')), 0, 500);
  if ($url === '') throw new ApiError('Enter a website address to scan.', 400);
  if (!$weekly) {
    $since = gmdate('Y-m-d H:i:s', time() - 3600);
    if ((int)q_val("SELECT COUNT(*) FROM site_scans WHERE scanned_by = ? AND `trigger` = 'manual' AND created_at >= ?", [$actor, $since]) >= $PER_HOUR) throw new ApiError("Scan limit reached ($PER_HOUR per hour). Please try again later.", 429);
    if ((int)q_val("SELECT COUNT(*) FROM site_scans WHERE `trigger` = 'manual' AND created_at >= ?", [$since]) >= $GLOBAL) throw new ApiError('Too many scans right now. Please try again in a little while.', 429);
  }
  try { $result = run_scan($url, ['psiKey' => cfg('pagespeed_api_key') ?: null]); }
  catch (ApiError $e) {
    if ($weekly && stripos($e->getMessage(), 'no DNS record') !== false) {
      $h = strtolower((string)(parse_url(preg_match('#^https?://#i', $url) ? $url : "https://$url", PHP_URL_HOST) ?: $url));
      $fix = "Check that the domain hasn't expired and that its DNS records are still set up.";
      $result = ['url' => $url, 'host' => $h, 'scannedAt' => gmdate('c'), 'overall' => 0, 'sections' => ['reliability' => 0], 'partial' => true, 'blockedByRobots' => false,
        'uptime' => ['ok' => false, 'status' => 0, 'ms' => null, 'error' => "The domain name doesn't resolve (DNS)."], 'ssl' => ['valid' => null], 'snippet' => ['found' => false], 'psi' => new stdClass(), 'psiErrors' => [],
        'checks' => [['id' => 'uptime', 'section' => 'reliability', 'label' => 'Website is online', 'weight' => 3, 'status' => 'bad', 'detail' => "The domain name doesn't resolve, so the website can't be reached.", 'fix' => $fix]],
        'fixes' => [['id' => 'uptime', 'section' => 'reliability', 'status' => 'bad', 'label' => 'Website is online', 'fix' => $fix]]];
    } else throw $e;
  }
  $host = $result['host'];
  $bare = fn($x) => preg_replace('/^www\./', '', strtolower((string)$x));
  $siteId = !empty($b['site_id']) ? mb_substr((string)$b['site_id'], 0, 32) : null;
  if (!$siteId) foreach (q_all('SELECT site_id, url FROM sites') as $s) { $sh = $s['url'] ? parse_url(preg_match('#^https?://#i', $s['url']) ? $s['url'] : 'https://' . $s['url'], PHP_URL_HOST) : null; if ($sh && $bare($sh) === $bare($host)) { $siteId = $s['site_id']; break; } }
  $prev = q_one('SELECT overall, `partial` FROM site_scans WHERE host = ? ORDER BY created_at DESC LIMIT 1', [$host]);
  $alerts = [];
  if (empty($result['uptime']['ok'])) $alerts[] = ['kind' => 'down', 'text' => "$host is not loading" . (!empty($result['uptime']['error']) ? ' (' . $result['uptime']['error'] . ')' : ' (HTTP ' . ($result['uptime']['status'] ?? 0) . ')') . '.'];
  $dl = $result['ssl']['daysLeft'] ?? null;
  if (($result['ssl']['valid'] ?? null) === false) $alerts[] = ['kind' => 'ssl', 'text' => "$host has an invalid SSL certificate."];
  elseif ($dl !== null && $dl < 14) $alerts[] = ['kind' => 'ssl', 'text' => $dl < 0 ? "$host's SSL certificate expired " . (-$dl) . ' days ago.' : "$host's SSL certificate expires in $dl day" . ($dl === 1 ? '' : 's') . '.'];
  if ($prev && (bool)$prev['partial'] === (bool)$result['partial'] && (int)$prev['overall'] - (int)$result['overall'] >= 10) $alerts[] = ['kind' => 'drop', 'text' => "$host's health score dropped from {$prev['overall']} to {$result['overall']}."];
  $row = row_insert('site_scans', ['url' => $result['url'], 'host' => $host, 'site_id' => $siteId, 'overall' => (int)$result['overall'], 'sections' => $result['sections'], 'result' => $result, 'alerts' => $alerts,
    'partial' => (bool)$result['partial'], 'trigger' => $weekly ? 'weekly' : 'manual', 'scanned_by' => $actor]);
  $emailed = null;
  if ($weekly && $alerts) {
    $emailed = send_mail((string)cfg('alert_email'), "Site alert: $host", '<div style="font-family:Arial,sans-serif;font-size:14px"><p>Hi Lazarus, your weekly site check found something:</p><ul>'
      . implode('', array_map(fn($a) => '<li>' . h($a['text']) . '</li>', $alerts)) . '</ul><p>Open Dashboard &rarr; Site Health to see the full report.</p></div>', ['kind' => 'site_alert']);
  }
  return ['id' => $row['id'], 'created_at' => $row['created_at'], 'site_id' => $siteId, 'alerts' => $alerts, 'emailed' => $emailed] + $result;
}
