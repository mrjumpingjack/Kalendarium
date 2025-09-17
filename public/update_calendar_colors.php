<?php
require_once 'auth.php';

header('Content-Type: application/json; charset=utf-8');

define('CFG_DIR', __DIR__ . '/configs');

function safeId($s) {
  return preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)$s);
}
function normalizeHex($hex) {
  $hex = strtoupper(trim((string)$hex));
  if ($hex[0] !== '#') $hex = '#'.$hex;
  return preg_match('/^#[0-9A-F]{6}$/', $hex) ? $hex : null;
}

try {
  $raw = file_get_contents('php://input');
  if ($raw === false) throw new Exception('No body');
  $body = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

  $id    = isset($body['id'])    ? safeId($body['id'])    : null;
  $color = isset($body['color']) ? normalizeHex($body['color']) : null;
  if (!$id)    throw new Exception('Missing id');
  if (!$color) throw new Exception('Invalid color');

  if (!is_dir(CFG_DIR)) @mkdir(CFG_DIR, 0775, true);
  $file = CFG_DIR . "/config_{$id}.json";

  $config = [
    'exportSettings' => [],
    'config' => ['columns' => []]
  ];
  if (is_file($file)) {
    $json = file_get_contents($file);
    $dec  = json_decode($json, true);
    if (is_array($dec)) $config = array_merge($config, $dec);
  }

  // ensure array
  if (!isset($config['exportSettings']) || !is_array($config['exportSettings'])) {
    $config['exportSettings'] = [];
  }
//   $colors = $config['exportSettings']['Colors'] ?? [];
//   if (!is_array($colors)) 
    
    $colors = [];

  // add if unique
  $upper = array_map('strtoupper', $colors);
  if (!in_array($color, $upper, true)) {
    $colors[] = $color;
    $config['exportSettings']['Colors'] = $colors;

    if (file_put_contents($file, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) === false) {
      throw new Exception('Failed to write config');
    }
  }

  echo json_encode(['ok' => true, 'colors' => $colors], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
  http_response_code(400);
  echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
