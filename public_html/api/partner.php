<?php
// The partner's own page: shared clients, their payments, contracts and invoices.
require __DIR__ . '/_boot.php';
require_once APP_DIR . '/lib/push.php';
require_once APP_DIR . '/lib/partner27.php';
api(function () {
  schema_map();
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new ApiError('Method not allowed.', 405);
  require_same_site(); $b = body_json(($_GET['do'] ?? '') === 'set' && !empty($_COOKIE['lc_partner']) ? 2_000_000 : 60_000);   // a report can carry screenshots
  switch ((string)($_GET['do'] ?? '')) {
    case 'code': return pt_code($b);
    case 'password': return pt_password($b);
    case 'login': return pt_login($b);
    case 'home': return pt_view(pt_who(), false);
    case 'set': return pt_do($b);
    case 'logout': pt_cookie('', time() - 3600); return ['ok' => true];
  }
  throw new ApiError('Unknown action.', 404);
});
