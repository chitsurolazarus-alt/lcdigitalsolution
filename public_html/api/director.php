<?php
// The director's page: look at the accountant, and say what your own card payments were for.
require __DIR__ . '/_boot.php';
require_once APP_DIR . '/lib/viewers27.php';
api(function () {
  schema_map();
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new ApiError('Method not allowed.', 405);
  require_same_site(); $b = body_json(10_000);
  switch ((string)($_GET['do'] ?? '')) {
    case 'code': return view_code($b);
    case 'password': return view_password($b);
    case 'login': return view_login($b);
    case 'answer': return view_answer($b);
    case 'home': return view_home($b);
    case 'logout': view_cookie('', time() - 3600); return ['ok' => true];
  }
  throw new ApiError('Unknown action.', 404);
});
