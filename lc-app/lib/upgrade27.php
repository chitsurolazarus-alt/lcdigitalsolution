<?php
// Creates the 2027 tables by itself the first time the new version runs, and puts in the starting content.
declare(strict_types=1);

function upgrade_2027(): void {
  $sql = (string)file_get_contents(APP_DIR . '/schema.sql');
  $sql = preg_replace('/^\s*--.*$/m', '', $sql);
  foreach (explode(";\n", $sql . "\n") as $st) { $st = trim($st); if (str_starts_with($st, 'CREATE TABLE')) db()->exec(rtrim($st, ';')); }
  try { db()->exec('ALTER TABLE email_log ADD COLUMN body LONGTEXT NULL'); } catch (PDOException $e) { if (($e->errorInfo[1] ?? 0) !== 1060) throw $e; }
  $now = now_db();
  $app = fn($id, $name, $tag, $desc, $feat, $img, $col, $url, $n) => q('INSERT IGNORE INTO apps (id,name,tagline,description,features,image_url,colour,web_url,status,sort_order,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
    [$id, $name, $tag, $desc, json_encode($feat), $img, $col, $url, 'live', $n, $now, $now]);
  $app('00000000-0000-4000-8000-0000000000a1', 'LaziFit', 'A workout coach in your pocket', 'A home fitness app with a plan for every day.', ['3D trainer that shows each move', 'Counts your reps with the camera', 'Tracks your jogs'], '/img/apps/lazifit.jpg', '#0B8A5B', 'https://lazifit.vercel.app/', 1);
  $app('00000000-0000-4000-8000-0000000000a2', 'Sprint Lab', 'Training for 100, 200 and 400 metres', 'Built for a sprinter who wants to go pro.', ['A program built from your real times', 'Works on your weak points every week', 'Goal times for the season'], '/img/apps/sprintlab.jpg', '#E2432B', 'https://tashinga-sprint-lab.vercel.app/', 2);
  $app('00000000-0000-4000-8000-0000000000a3', 'NJR Golf Lab', 'Golf practice, planned and measured', 'A training app built for a golfer.', ['Swing analysis', 'Accuracy drills and workouts', 'Handicap tracking'], '/img/apps/golflab.jpg', '#1E8E4E', 'https://njr-golf-lab.vercel.app/', 3);
  $vid = fn($id, $t, $d, $f, $n) => q('INSERT IGNORE INTO videos (id,title,description,video_url,poster_url,is_visible,sort_order,created_at,updated_at) VALUES (?,?,?,?,?,1,?,?,?)', [$id, $t, $d, "/video/$f.mp4", "/video/$f.jpg", $n, $now, $now]);
  $vid('00000000-0000-4000-8000-0000000000b4', 'Business cards', 'Both sides designed, printed and cut.', 'made-cards', 1);
  $vid('00000000-0000-4000-8000-0000000000bd', 'Labels and packaging', 'Real labels we designed for Bono Beauty Skin.', 'made-bono', 2);
  $vid('00000000-0000-4000-8000-0000000000b5', 'Websites', 'Real websites we made, on every screen.', 'made-web', 3);
  $vid('00000000-0000-4000-8000-0000000000b6', 'Logos', 'Drawn for you, ready for cups, bags and signs.', 'made-logo', 4);
  $vid('00000000-0000-4000-8000-0000000000b7', 'Posters and flyers', 'For walls, windows, streets and hands.', 'made-poster', 5);
  $vid('00000000-0000-4000-8000-0000000000b8', 'Social media posts', 'One look across everything you post.', 'made-social', 6);
  $vid('00000000-0000-4000-8000-0000000000b1', 'Company profiles', 'From your notes to a profile you can print and send.', 'made-profile', 7);
  $vid('00000000-0000-4000-8000-0000000000b9', 'Apps and systems', 'Your app, and the system behind it.', 'made-app', 8);
  $vid('00000000-0000-4000-8000-0000000000be', 'Website hosting', 'Online, locked and backed up, day and night.', 'made-host', 9);
  $vid('00000000-0000-4000-8000-0000000000ba', 'Getting found', 'People search, and they find you.', 'made-seo', 10);
  $vid('00000000-0000-4000-8000-0000000000bb', 'AI helpers', 'Answers and bookings, even at night.', 'made-ai', 11);
  q('INSERT IGNORE INTO ads (id,title,body,media_url,button_text,button_link,end_date,delay_seconds,active,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,1,?,?)',
    ['00000000-0000-4000-8000-0000000000c1', 'New year, new website', 'Get your business online in 2027. Websites start at R1 500.', '/video/made-web.mp4', 'See my price', '#quote', '2027-01-31', 35, $now, $now]);
  q("INSERT IGNORE INTO site_settings (id, value, updated_at) VALUES ('care_online','0',?),('care_terms',?,?)", [$now, CARE_TERMS, $now]);
}

const CARE_TERMS = "WEBSITE CARE PLAN AGREEMENT

1. The parties
This agreement is between {{company}} (\"we\") and {{client_name}} (\"you\").

2. What you get
You are joining the {{plan}} care plan for the website {{website}}. The plan includes:
{{includes}}

3. Price
The price is R{{amount}} a month. It is paid by card through Paystack. The first payment is taken when you join, and the same amount is taken every month after that until the plan ends.

4. Changes to your website
Monthly change time covers small updates such as text, photos and prices. Unused time does not carry over. New pages and new features are quoted separately, and we only start them after you accept the quote.

5. Price increases
Prices may increase once every 12 months. We tell you at least 30 days before.

6. Missed payments
If a payment fails we will let you know and try again. If the account stays unpaid, we may pause the plan after giving you notice.

7. Ending the plan
You can end the plan at any time by giving 30 days' written notice by email or WhatsApp. When the plan ends, you may ask for a copy of your website files.

8. Your information
We only use your information to run your plan, and we keep it as the Protection of Personal Information Act (POPIA) requires.

9. Law
South African law applies to this agreement.";
