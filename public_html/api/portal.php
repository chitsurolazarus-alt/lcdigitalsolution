<?php
// Private client area.
require __DIR__ . '/_boot.php';
require_once APP_DIR . '/lib/portal.php';
api(function () {
  schema_map();
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new ApiError('Method not allowed.', 405);
  require_same_site();
  $do = (string)($_GET['do'] ?? '');
  if ($do === 'file') return portal_message($_POST, $_FILES['file'] ?? throw new ApiError('Choose a file first.'));
  $b = body_json(20_000);
  switch ($do) {
    case 'code': return portal_code($b);
    case 'login': return portal_login($b);
    case 'home': return portal_home();
    case 'message': return portal_message($b);
    case 'approve': return portal_approve($b);
    case 'logout': portal_cookie('', time() - 3600); return ['ok' => true];
  }
  throw new ApiError('Unknown action.', 404);
});
