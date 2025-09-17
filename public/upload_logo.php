<?php
require_once 'auth.php';

header('Content-Type: application/json; charset=utf-8');

define('LOGO_DIR', __DIR__ . '/logos');  // ensure this exists & is writable

function fail($msg, $code = 400) {
  http_response_code($code);
  echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
  exit;
}

try {
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail('Only POST allowed', 405);
  }

  if (!isset($_FILES['file'])) {
    fail('No file field "file" found in request');
  }

  $f = $_FILES['file'];
  if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    // Map common upload errors
    $err = $f['error'] ?? UPLOAD_ERR_NO_FILE;
    $map = [
      UPLOAD_ERR_INI_SIZE   => 'File exceeds upload_max_filesize',
      UPLOAD_ERR_FORM_SIZE  => 'File exceeds MAX_FILE_SIZE',
      UPLOAD_ERR_PARTIAL    => 'Partial upload',
      UPLOAD_ERR_NO_FILE    => 'No file uploaded',
      UPLOAD_ERR_NO_TMP_DIR => 'Missing temp dir',
      UPLOAD_ERR_CANT_WRITE => 'Cannot write file',
      UPLOAD_ERR_EXTENSION  => 'PHP extension blocked upload',
    ];
    fail('Upload error: ' . ($map[$err] ?? ('code ' . $err)));
  }

  // Basic size limit (adjust as needed)
  $maxBytes = 5 * 1024 * 1024; // 5 MB
  if (($f['size'] ?? 0) <= 0 || $f['size'] > $maxBytes) {
    fail('Invalid file size');
  }

  // Detect mime & extension safely
  $tmpPath = $f['tmp_name'];
  $finfo = new finfo(FILEINFO_MIME_TYPE);
  $mime = $finfo->file($tmpPath) ?: '';
  // Allow common image types (SVG optional—can be risky if not sanitized)
  $allowed = [
    'image/png'  => 'png',
    'image/jpeg' => 'jpg',
    'image/gif'  => 'gif',
    'image/webp' => 'webp',
    // 'image/svg+xml' => 'svg', // uncomment only if you trust SVG input
  ];
  if (!isset($allowed[$mime])) {
    fail('Unsupported file type: ' . $mime);
  }
  $ext = $allowed[$mime];

  if (!is_dir(LOGO_DIR) && !mkdir(LOGO_DIR, 0775, true)) {
    fail('Cannot create logo directory');
  }

  // Generate a UID name to avoid collisions
  $uid = bin2hex(random_bytes(16));
  $destName = $uid . '.' . $ext;
  $destPath = LOGO_DIR . '/' . $destName;

  if (!move_uploaded_file($tmpPath, $destPath)) {
    fail('move_uploaded_file failed');
  }
  @chmod($destPath, 0644);

  echo json_encode(['ok' => true, 'filename' => $destName], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
  fail($e->getMessage(), 500);
}
