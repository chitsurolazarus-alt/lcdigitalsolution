<?php
// The WhatsApp booking helper: the customer's page and the business's own page.
require __DIR__ . '/_boot.php';
require_once APP_DIR . '/lib/shops27.php';
api(function () {
  schema_map(); $do = (string)($_GET['do'] ?? '');
  if ($do === 'ics') { bk_ics((string)($_GET['c'] ?? '')); return null; }
  if ($do === 'shop') return bk_public(bk_shop((string)($_GET['b'] ?? '')));
  if ($do === 'free') {
    $s = bk_shop((string)($_GET['b'] ?? '')); $m = q_val('SELECT minutes FROM bk_services WHERE id = ? AND shop_id = ? AND is_on = 1', [(string)($_GET['s'] ?? ''), $s['id']]); if (!$m) throw new ApiError('Please choose what you want to book.');
    return ['days' => (object)($s['is_on'] ? bk_free($s, (int)$m) : [])];
  }
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new ApiError('Method not allowed.', 405);
  require_same_site(); $b = body_json(60_000);
  switch ($do) {
    case 'make': return bk_make($b);
    case 'mine': case 'cancel': case 'move': return bk_change($b, $do);
    case 'move-free': [$r, $s] = bk_by_token((string)($b['token'] ?? '')); return ['days' => (object)bk_free($s, (int)$r['minutes'], null, $r['id'])];
    case 'owner': return bk_owner_page(bk_owner($b));
    case 'owner-set': return bk_owner_set($b);
  }
  throw new ApiError('Unknown action.', 404);
});
