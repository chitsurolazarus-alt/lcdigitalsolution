<?php
// Admin authentication: PHP session in an HttpOnly, Secure, SameSite=Lax cookie.
// Passwords are stored with password_hash (bcrypt/argon2). There is no public sign-up.
declare(strict_types=1);

function session_start_secure(): void {
  if (session_status() === PHP_SESSION_ACTIVE) return;
  $https = (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') || PHP_SAPI === 'cli-server';
  $dir = APP_DIR . '/cache/sessions';
  if (!is_dir($dir)) @mkdir($dir, 0700, true);
  if (is_dir($dir) && is_writable($dir)) session_save_path($dir);
  ini_set('session.use_strict_mode', '1');
  ini_set('session.use_only_cookies', '1');
  ini_set('session.gc_maxlifetime', '43200');
  session_name('lc_admin');
  session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https && PHP_SAPI !== 'cli-server', 'httponly' => true, 'samesite' => 'Lax']);
  session_start();
}

const SESSION_IDLE = 4 * 3600;      // log out after 4 hours idle
const SESSION_MAX = 24 * 3600;      // and always after 24 hours

/** Returns the logged-in admin ['id','email'] or null. */
function current_admin(): ?array {
  if (empty($_COOKIE['lc_admin'])) return null;
  session_start_secure();
  $a = $_SESSION['admin'] ?? null;
  if (!$a) return null;
  $now = time();
  if ($now - ($a['last'] ?? 0) > SESSION_IDLE || $now - ($a['since'] ?? 0) > SESSION_MAX || ($a['ua'] ?? '') !== hash('sha256', user_agent())) {
    logout(); return null;
  }
  if ($now - ($a['last'] ?? 0) > 60) { $_SESSION['admin']['last'] = $now; }
  session_write_close();
  return ['id' => $a['id'], 'email' => $a['email']];
}

function require_admin(): array {
  $a = current_admin();
  if (!$a) throw new ApiError('Not authorised.', 401);
  return $a;
}

function login(string $email, string $password): array {
  $email = strtolower(trim($email));
  $ip = client_ip();
  if (rate_limited('login-ip:' . $ip, 10, 900) || rate_limited('login-email:' . $email, 8, 900))
    throw new ApiError('Too many sign-in attempts. Please wait 15 minutes and try again.', 429);
  $u = q_one('SELECT * FROM admin_users WHERE email = ?', [$email]);
  // verify against a dummy hash when the user doesn't exist so timing doesn't reveal valid emails
  $hash = $u['password_hash'] ?? '$2y$10$HxHY6ulR6RDHjTSOCJDHN.n6cKOjHITRsp2VVrrjcqcnhglICwXjK';
  $ok = password_verify($password, $hash) && $u;
  if (!$ok) throw new ApiError('Invalid email or password.', 400);
  if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) q('UPDATE admin_users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $u['id']]);
  q('UPDATE admin_users SET last_login_at = ? WHERE id = ?', [now_db(), $u['id']]);
  q('DELETE FROM rate_limits WHERE bucket = ?', ['login-email:' . $email]);
  session_start_secure();
  session_regenerate_id(true);
  $_SESSION['admin'] = ['id' => $u['id'], 'email' => $u['email'], 'since' => time(), 'last' => time(), 'ua' => hash('sha256', user_agent())];
  session_write_close();
  return ['id' => $u['id'], 'email' => $u['email']];
}

function logout(): void {
  session_start_secure();
  $_SESSION = [];
  $p = session_get_cookie_params();
  setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Lax']);
  session_destroy();
}
