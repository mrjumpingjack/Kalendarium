<?php
require_once 'auth.php';

header('Content-Type: application/json; charset=utf-8');
define('CFG_DIR', __DIR__ . '/configs');

try {
  $id = isset($_GET['id']) ? preg_replace('/[^a-zA-Z0-9_\-]/', '', $_GET['id']) : null;
  if (!$id)
    throw new Exception('Missing id');

  if (!is_dir(CFG_DIR))
    mkdir(CFG_DIR, 0775, true);
  $file = CFG_DIR . "/config_{$id}.json";

  if (!is_file($file)) {
    echo json_encode(['ok' => true, 'config' => ['extraFields' => []]], JSON_UNESCAPED_UNICODE);
    exit;
  }

  $json = file_get_contents($file);
  $content = json_decode($json, true);


  if (!is_array($content))
    $content = ['exportSettings' => [], 'config' => ['extraFields' => []]];

  echo json_encode(['ok' => true, 'content' => $content], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
  http_response_code(400);
  echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
