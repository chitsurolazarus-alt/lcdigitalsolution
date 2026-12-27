<?php
// Adds the first graphic design and AI projects, and Gmoney's website, to the portfolio. Runs once. After that everything is changed in the dashboard.
declare(strict_types=1);

function upgrade_work(): void {
  try { db()->exec('ALTER TABLE portfolios ADD COLUMN is_sample TINYINT(1) NOT NULL DEFAULT 0'); } catch (PDOException $e) { if (($e->errorInfo[1] ?? 0) === 1060) return; throw $e; }
  schema_map_raw(true); $z = 'Zuvalo Coffee (example brand)'; $first = (int)(q_val('SELECT MIN(sort_order) FROM portfolios') ?? 0) - 1; $n = (int)(q_val('SELECT MAX(sort_order) FROM portfolios') ?? 0); $g = 'graphic-design'; $a = 'ai-automation'; $made = 'We made this brand up to show you our work.';
  $l = [
    ['gmoney', 'Barber and nail salon website', 'Gmoney International Barber', 'web-development', 'A website for one of the busiest barbershops in Hatfield, Pretoria. Clients can look through the haircuts, nails and hair styles, find the shop, and send a booking on WhatsApp.', ['HTML', 'CSS', 'JavaScript'], 0, 'https://gmoney.pages.dev'],
    ['bono-packaging', 'Labels and packaging for a skincare range', 'Bono Beauty Skin', $g, 'Labels for the lotion, body oil, body scrub and soap, all in one style so the products look like one family on the shelf.', ['Labels', 'Packaging'], 0],
    ['lc-cards', 'Our own business cards', 'L.C Digital Solution', $g, 'Black cards with a metallic logo, blue edges and a QR code that opens our website.', ['Business cards', 'Print'], 0],
    ['zuvalo-brand', 'Logo and packaging for a coffee shop', $z, $g, "The logo, the colours, the coffee bag and the takeaway cup. $made", ['Logo', 'Packaging'], 1],
    ['zuvalo-signs', 'Shop sign, van and brand guide', $z, $g, "A lit shop sign, a branded delivery van, and a guide that keeps every design looking the same. $made", ['Signage', 'Vehicle branding', 'Brand guide'], 1],
    ['zuvalo-profile', 'Company profile, tender document and business plan', $z, $g, "Documents that help a business look ready for bigger work. $made", ['Company profile', 'Tender document', 'Business plan'], 1],
    ['zuvalo-stationery', 'Letterheads, invoices and CVs', $z, $g, "A matching letterhead, envelope, invoice and quote, and clean CVs. $made", ['Stationery', 'Invoices', 'CVs'], 1],
    ['zuvalo-posters', 'Posters, banners and flyers', $z, $g, "Street posters, roll-up banners for events, and flyers to hand out. $made", ['Posters', 'Banners', 'Flyers'], 1],
    ['zuvalo-print', 'T-shirts, mugs, diaries and calendars', $z, $g, "Things your staff wear and your clients keep on the desk all year. $made", ['Clothing', 'Gifts', 'Calendars'], 1],
    ['zuvalo-social', 'Social media posts, packaging and a handbook', $z, $g, "A social media page where every post matches, a full set of packaging, and a printed training book. $made", ['Social media', 'Packaging', 'Books'], 1],
    ['ai-booking', 'Bookings taken on WhatsApp', $z, $a, 'Clients choose a day and a time, and the booking goes straight into the diary, even at night when the shop is closed. This is an example with made-up names.', ['WhatsApp', 'Bookings', 'Automation'], 1],
    ['ai-bookkeeper', 'A bookkeeper that never sleeps', $z, $a, 'It reads the bank statement, sorts every payment, shows the profit and says how much to keep for tax. It asks only when it is not sure. We use our own version of it in our business. The names and amounts here are made up.', ['AI', 'Bookkeeping', 'Reports'], 1],
    ['ai-website', 'A website that answers questions', $z, $a, 'A chat assistant on the website that knows your services, answers visitors day and night, and passes serious buyers to you. This is an example with a made-up shop.', ['AI assistant', 'Website chat'], 1],
    ['ai-followups', 'Quotes, invoices and reminders that send themselves', $z, $a, 'The quote, the friendly reminder, the invoice and the receipt all go out on time without anyone typing. This is an example with made-up names and amounts.', ['Email', 'Invoices', 'Automation'], 1],
  ];
  foreach ($l as $i => $x) row_insert('portfolios', ['id' => uuid4(), 'title' => $x[1], 'client' => $x[2], 'category' => $x[3], 'description' => $x[4], 'technologies' => $x[5], 'is_sample' => (bool)$x[6], 'project_url' => $x[7] ?? '', 'logo_url' => "img/work/{$x[0]}.jpg", 'featured' => false, 'sort_order' => $i ? $n + $i : $first]);
  // the old address of this client is offline, so the card opens the first website we made for them
  q("UPDATE portfolios SET project_url = 'https://chitsurolazarus-alt.github.io/luutravels-logistics/' WHERE project_url LIKE '%luutravels.co.za%'");
}

/** QT Training's website, right after the first one in the list. Runs once. */
function upgrade_work2(): void {
  try { db()->exec('ALTER TABLE portfolios ADD COLUMN batch INT NOT NULL DEFAULT 0'); } catch (PDOException $e) { if (($e->errorInfo[1] ?? 0) === 1060) return; throw $e; }
  schema_map_raw(true);
  if (!q_val("SELECT 1 FROM portfolios WHERE project_url LIKE '%qttraining%'")) row_insert('portfolios', ['id' => uuid4(), 'title' => 'Training company website', 'client' => 'QT Training', 'category' => 'web-development', 'technologies' => ['HTML', 'CSS', 'JavaScript', 'PHP'],
    'description' => 'A website for a training company in Tzaneen, Limpopo. It shows the accredited courses, workshops, news, events and vacancies, and the team updates it themselves from their own dashboard.', 'project_url' => 'https://qttraining.co.za', 'logo_url' => 'img/work/qt-training.jpg', 'featured' => false, 'sort_order' => (int)q_val('SELECT MIN(sort_order) FROM portfolios'), 'batch' => 2]);
}

/** Projects can be hidden from visitors without deleting them. Lazarus asked for one to be hidden. Runs once. */
function upgrade_work3(): void {
  try { db()->exec('ALTER TABLE portfolios ADD COLUMN hidden TINYINT(1) NOT NULL DEFAULT 0'); } catch (PDOException $e) { if (($e->errorInfo[1] ?? 0) !== 1060) throw $e; }
  q("UPDATE portfolios SET hidden = 1 WHERE project_url LIKE '%luutravels%' OR client LIKE 'Luu%'");
}
