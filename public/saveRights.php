<?php

require './auth.php';
require_once './config.php';

$rightsFile = __DIR__ . '/rights.json';


header('Content-Type: application/json; charset=utf-8');
// Wenn du lokal testest oder von einer anderen Domain aufrufst, CORS freischalten:
// header('Access-Control-Allow-Origin: *');

//Parse posted calendarId and rights
$input = json_decode(file_get_contents("php://input"), true);
if (!isset($input['calendarId']) || !isset($input['rights'])) {
  http_response_code(400);
  echo json_encode(['ok' => false, 'error' => 'Ungültige Eingabedaten']);
  exit;
}
$calendarId = $input['calendarId'];
$rights = $input['rights'];

// Lade bestehende Rechteverwaltung
if (file_exists($rightsFile)) {
  $rightsJson = file_get_contents($rightsFile);

  //decrypt data
  $decrypted = openssl_decrypt($rightsJson, 'aes-256-cbc', SECRET_KEY, 0, IV);
  if ($decrypted === false) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Fehler beim Entschlüsseln der Daten']);
    exit;
  }
  $rightsJson = $decrypted;

  $allRights = json_decode($rightsJson, true);
  if ($allRights === null) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Fehler beim Laden der Rechteverwaltung']);
    exit;
  }
} else {
  $allRights = [];
}

$allRights[$calendarId] = $rights;
//encrypt data
$rightsJson = json_encode($allRights);
$encrypted = openssl_encrypt($rightsJson, 'aes-256-cbc', SECRET_KEY, 0, IV);

if ($encrypted === false) {
  http_response_code(500);
  echo json_encode(['ok' => false, 'error' => 'Fehler beim Verschlüsseln der Daten']);
  exit;
}

// Speichere aktualisierte Rechteverwaltung
if (file_put_contents($rightsFile, $encrypted) === false) {
  http_response_code(500);
  echo json_encode(['ok' => false, 'error' => 'Fehler beim Speichern der Rechteverwaltung']);
  exit;
}
echo json_encode(['ok' => true]);