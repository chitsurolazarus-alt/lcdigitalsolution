<?php
// Ads that Lazarus asked for. Each batch is added once; after that he changes or removes them in the dashboard under Ads.
declare(strict_types=1);

function ads_post(): string {
  $wa = fn($t) => 'https://wa.me/27760950954?text=' . rawurlencode($t); $now = now_db(); $n = 0;
  $batches = [
    'ads_batch_newyear' => [
      ['00000000-0000-4000-8000-0000000000c2', 'Is your business ready for 2027?', 'Calendars, diaries, flyers, T-shirts, banners and more.', '/video/ad-newyear-tall.mp4', 'WhatsApp us', $wa('Hi L.C Digital Solution, I saw your New Year ad. I need '), '2026-12-24', '2026-12-31'],
      ['00000000-0000-4000-8000-0000000000c3', 'Back to business', 'T-shirts, banners, flyers, gifts and more for your business.', '/video/ad-january-tall.mp4', 'WhatsApp us', $wa('Hi L.C Digital Solution, I saw your January ad. I need '), '2027-01-04', '2027-01-30'],
    ],
  ];
  foreach ($batches as $key => $ads) {
    if (q_one('SELECT id FROM site_settings WHERE id = ?', [$key])) continue;
    if (q('INSERT IGNORE INTO site_settings (id, value, updated_at) VALUES (?, ?, ?)', [$key, 'done', $now])->rowCount() === 0) continue;
    foreach ($ads as [$id, $title, $body, $media, $btn, $link, $from, $to]) {
      q('INSERT IGNORE INTO ads (id,title,body,media_url,button_text,button_link,start_date,end_date,delay_seconds,active,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,35,1,?,?)', [$id, $title, $body, $media, $btn, $link, $from, $to, $now, $now]); $n++;
    }
  }
  return $n ? "$n added" : 'none';
}
