<?php
require_once 'auth.php';

header('Content-Type: application/json; charset=utf-8');
define('CFG_DIR', __DIR__ . '/configs');

try {
  $raw = file_get_contents('php://input');
  if ($raw === false)
    throw new Exception('No body');
  $body = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

  $exportSettings = isset($body['exportSettings']) ? $body['exportSettings'] : null;
  $cfg = isset($body['config']) ? $body['config'] : null;

  if (!$exportSettings)
    throw new Exception('Missing exportSettings');
  if (!is_array($cfg))
    throw new Exception('Invalid config');


  if (!is_dir(CFG_DIR))
    mkdir(CFG_DIR, 0775, true);

  $file = CFG_DIR . "/config_{$exportSettings['ID']}.json";

  $content = [
    'exportSettings' => $exportSettings,
    'config' => $cfg
  ];

  file_put_contents($file, json_encode($content, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

  echo json_encode(['ok' => true, 'file' => "configs/config_{$exportSettings['ID']}.json"], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
  http_response_code(400);
  echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
