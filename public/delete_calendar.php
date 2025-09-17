<?php
require_once 'auth.php';

// delete_calendar.php
header('Content-Type: application/json; charset=utf-8');
date_default_timezone_set('Europe/Berlin');

define('CAL_DIR', __DIR__ . '/calendars');
define('OUT_DIR', __DIR__ . '/exports');

// Helper
function safe($s)
{
  return preg_replace('/[^A-Za-z0-9_\-]/', '', (string)$s);
}
function del($path)
{
  return is_file($path) ? @unlink($path) : false;
}
function glob_delete($pattern)
{
  $deleted = [];
  foreach (glob($pattern) ?: [] as $f) {
    if (@unlink($f)) $deleted[] = basename($f);
  }
  return $deleted;
}

try {
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
  }

  $raw = file_get_contents('php://input');
  $in  = json_decode($raw, true);
  if (!is_array($in)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid JSON']);
    exit;
  }

  $id   = isset($in['id'])   ? safe($in['id'])   : null;
  $name = isset($in['name']) ? safe($in['name']) : null;
  if (!$id && !$name) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Missing id or name']);
    exit;
  }

  $deleted = ['ics' => [], 'configs' => [], 'exports' => []];

  // ICS löschen (nach name bevorzugt, aber lösche beide Varianten wenn vorhanden)
  foreach (array_unique(array_filter([$name, $id])) as $key) {
    $ics = CAL_DIR . "/{$key}.ics";
    if (del($ics)) $deleted['ics'][] = basename($ics);
  }

  // Configs löschen – wir unterstützen beide Orte/Pattern:
  // - __DIR__/config_<id|name>.json (so nutzt es der Exporter)
  // - __DIR__/configs/config_<id|name>.json (falls du einen Unterordner verwenden willst)
  $configPlaces = [__DIR__, __DIR__ . '/configs'];
  foreach ($configPlaces as $base) {
    foreach (array_unique(array_filter([$name, $id])) as $key) {
      $cfg = $base . "/config_{$key}.json";
      if (del($cfg)) $deleted['configs'][] = ltrim(str_replace(__DIR__, '', $cfg), '/');
    }
  }

  // Export-PDFs dieses Kalenders aufräumen (optional)
  foreach (array_unique(array_filter([$name, $id])) as $key) {
    $deleted['exports'] = array_merge($deleted['exports'], glob_delete(OUT_DIR . "/{$key}_*.pdf"));
  }

  // Ergebnis
  if (empty($deleted['ics']) && empty($deleted['configs']) && empty($deleted['exports'])) {
    // nichts gefunden
    echo json_encode(['ok' => false, 'error' => 'Nothing to delete (no matching files)']);
    exit;
  }

  echo json_encode(['ok' => true, 'deleted' => $deleted], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
