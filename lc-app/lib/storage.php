<?php
// File storage (replaces Supabase Storage). Public buckets live in public_html/uploads/<bucket>/, private ones in lc-app/storage/private/<bucket>/.
declare(strict_types=1);

function buckets(): array {
  $img = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
  return [
    'portfolio-logos' => ['public' => true, 'max' => 5 * 1048576, 'mime' => $img, 'anon_upload' => false],
    'review-photos'   => ['public' => true, 'max' => 5 * 1048576, 'mime' => $img, 'anon_upload' => false],
    'site-media'      => ['public' => true, 'max' => 64 * 1048576, 'mime' => $img + ['video/mp4' => 'mp4', 'video/webm' => 'webm'], 'anon_upload' => false],
    'client-files'    => ['public' => false, 'max' => 15 * 1048576, 'anon_upload' => false,
                          'mime' => $img + ['application/pdf' => 'pdf', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx', 'application/zip' => 'zip']],
    'slips'           => ['public' => false, 'max' => 12 * 1048576, 'anon_upload' => false, 'mime' => $img + ['application/pdf' => 'pdf']],
    'shared-pdfs'     => ['public' => true, 'max' => 5 * 1048576, 'mime' => ['application/pdf' => 'pdf'], 'anon_upload' => false],
    'design-briefs'   => ['public' => false, 'max' => 10 * 1048576, 'anon_upload' => true,
                          'mime' => $img + ['application/pdf' => 'pdf', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx', 'application/zip' => 'docx']],
  ];
}

function public_root(): string { return dirname(APP_DIR) . '/public_html'; }

function bucket_dir(string $bucket): string {
  $b = buckets()[$bucket] ?? null;
  if (!$b) throw new ApiError('Unknown storage bucket.', 400);
  $dir = $b['public'] ? public_root() . '/uploads/' . $bucket : APP_DIR . '/storage/private/' . $bucket;
  if (!is_dir($dir)) mkdir($dir, 0755, true);
  return $dir;
}

function safe_path(string $p): string {
  $p = ltrim(str_replace('\\', '/', $p), '/');
  if ($p === '' || strlen($p) > 200 || !preg_match('#^[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)*$#', $p) || str_contains($p, '..')) throw new ApiError('Invalid file name.', 400);
  return $p;
}

function storage_upload(string $bucket, string $path, array $file, bool $upsert, bool $isAdmin): array {
  $b = buckets()[$bucket] ?? null;
  if (!$b) throw new ApiError('Unknown storage bucket.', 400);
  if (!$isAdmin && !$b['anon_upload']) throw new ApiError('Please sign in again.', 401);
  if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new ApiError('Upload failed.', 400);
  if ($file['size'] > $b['max']) throw new ApiError('File is too large (max ' . round($b['max'] / 1048576) . ' MB).', 413);
  $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: 'application/octet-stream';
  if (!isset($b['mime'][$mime])) throw new ApiError('That file type is not allowed.', 415);
  $path = safe_path($path);
  $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
  $want = $b['mime'][$mime];
  // the stored extension must match the real content, so the web server serves it with a safe type
  if ($ext !== $want && !($want === 'jpg' && $ext === 'jpeg')) $path = preg_replace('/\.[A-Za-z0-9]+$/', '', $path) . '.' . $want;
  $dest = bucket_dir($bucket) . '/' . $path;
  if (!is_dir(dirname($dest))) mkdir(dirname($dest), 0755, true);
  if (is_file($dest) && !$upsert) throw new ApiError('A file with that name already exists.', 409);
  if (!move_uploaded_file($file['tmp_name'], $dest)) throw new ApiError('Could not save the file.', 500);
  @chmod($dest, 0644);
  q('REPLACE INTO storage_objects (bucket, path, mime, size, created_at) VALUES (?,?,?,?,?)', [$bucket, $path, $mime, (int)$file['size'], now_db()]);
  return ['path' => $path, 'fullPath' => "$bucket/$path"];
}

function storage_remove(string $bucket, array $paths): array {
  $out = [];
  foreach ($paths as $p) {
    $p = safe_path((string)$p);
    $f = bucket_dir($bucket) . '/' . $p;
    if (is_file($f)) @unlink($f);
    q('DELETE FROM storage_objects WHERE bucket = ? AND path = ?', [$bucket, $p]);
    $out[] = ['name' => $p];
  }
  return $out;
}

function signed_file_url(string $bucket, string $path, int $ttl): string {
  $path = safe_path($path);
  $exp = time() + max(60, min($ttl, 7 * 86400));
  $sig = hash_hmac('sha256', "$bucket|$path|$exp", (string)cfg('app_secret'));
  return '/api/file.php?' . http_build_query(['b' => $bucket, 'p' => $path, 'e' => $exp, 's' => $sig]);
}
