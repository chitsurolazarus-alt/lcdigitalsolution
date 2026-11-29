<?php
require __DIR__ . '/_boot.php';
require_once APP_DIR . '/lib/storage.php';
api(function () {
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new ApiError('Method not allowed.', 405);
  require_same_site();
  $action = $_GET['action'] ?? '';
  $admin = current_admin();
  if ($action === 'upload') {
    if (!$admin && rate_limited('upload:' . client_ip(), 6, 600)) throw new ApiError('Too many uploads. Please try again later.', 429);
    $r = storage_upload((string)($_POST['bucket'] ?? ''), (string)($_POST['path'] ?? ''), $_FILES['file'] ?? [], ($_POST['upsert'] ?? '') === 'true', (bool)$admin);
    return ['data' => $r];
  }
  if (!$admin) throw new ApiError('Please sign in again.', 401);
  $b = body_json();
  if ($action === 'remove') return ['data' => storage_remove((string)($b['bucket'] ?? ''), (array)($b['paths'] ?? []))];
  if ($action === 'sign') return ['data' => ['signedUrl' => signed_file_url((string)($b['bucket'] ?? ''), (string)($b['path'] ?? ''), (int)($b['expiresIn'] ?? 3600))]];
  throw new ApiError('Unknown action.', 404);
});
