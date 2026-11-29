<?php
require __DIR__ . '/_boot.php';
require_once APP_DIR . '/lib/data.php';
api(function () {
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new ApiError('Method not allowed.', 405);
  require_same_site();
  return handle_db(body_json());
});
