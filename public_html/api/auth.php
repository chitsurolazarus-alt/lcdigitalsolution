<?php
require __DIR__ . '/_boot.php';
api(function () {
  $action = $_GET['action'] ?? '';
  if ($action === 'session') { $a = current_admin(); return ['user' => $a]; }
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new ApiError('Method not allowed.', 405);
  require_same_site();
  if ($action === 'login') {
    $b = body_json(10_000);
    $u = login((string)($b['email'] ?? ''), (string)($b['password'] ?? ''));
    return ['user' => $u];
  }
  if ($action === 'logout') { logout(); return ['ok' => true]; }
  if ($action === 'password') {
    $a = require_admin(); $b = body_json(10_000);
    $u = q_one('SELECT * FROM admin_users WHERE id = ?', [$a['id']]);
    if (!$u || !password_verify((string)($b['current'] ?? ''), $u['password_hash'])) throw new ApiError('Current password is wrong.');
    $new = (string)($b['new'] ?? '');
    if (strlen($new) < 12) throw new ApiError('Use at least 12 characters for the new password.');
    q('UPDATE admin_users SET password_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $a['id']]);
    audit($a['email'], 'password_changed', 'admin', $a['id']);
    return ['ok' => true];
  }
  throw new ApiError('Unknown action.', 404);
});
