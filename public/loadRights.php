<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/config.php';

const RIGHTS_FILE = __DIR__ . '/rights.json';
const CIPHER = 'aes-256-cbc';

/**
 * Lädt und entschlüsselt die komplette Rechteverwaltung.
 *
 * @return array<string, array>
 * @throws RuntimeException bei Fehlern
 */
function loadAllRights(): array
{
  if (!file_exists(RIGHTS_FILE)) {
    // Einmalig ausführen, um leere verschlüsselte Datei zu erzeugen:
    file_put_contents(
      __DIR__ . '/rights.json',
      openssl_encrypt("{}", 'aes-256-cbc', SECRET_KEY, 0, IV),
      LOCK_EX
    );
  }

  $rightsJson = file_get_contents(RIGHTS_FILE);
  if ($rightsJson === false) {
    throw new RuntimeException('Fehler beim Lesen der Rechteverwaltung');
  }

  $decrypted = openssl_decrypt($rightsJson, CIPHER, SECRET_KEY, 0, IV);
  if ($decrypted === false) {
    throw new RuntimeException('Fehler beim Entschlüsseln der Daten');
  }

  $data = json_decode($decrypted, true);
  if (!is_array($data)) {
    throw new RuntimeException('Fehler beim Laden der Rechteverwaltung');
  }

  return $data;
}

/**
 * Gibt die Rechte für einen Kalender zurück (leeres Array, wenn unbekannt).
 *
 * @param string $calendarId
 * @return array
 * @throws RuntimeException
 */
function loadRights(string $calendarId): array
{
  $rights = loadAllRights();
  return $rights[$calendarId] ?? [];
}

function loadUserRights(string $username): array
{
  $allRights = loadAllRights();
  $userRights = [];

  foreach ($allRights as $calendarId => $rights) {
    if (isset($rights[$username])) {
      $userRights[$calendarId] = $rights[$username];
    }
  }

  return $userRights;
}

/**
 * HTTP-Handler: Nur aktiv, wenn die Datei direkt aufgerufen wird.
 * Erwartet POST mit "username" (JSON-Body ODER x-www-form-urlencoded).
 */
if (
  php_sapi_name() !== 'cli' &&
  realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')
) {
  header('Content-Type: application/json; charset=utf-8');

  try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
      http_response_code(405);
      echo json_encode(['ok' => false, 'error' => 'Nur POST erlaubt']);
      exit;
    }

    // JSON oder klassische Form-POSTs akzeptieren
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($contentType, 'application/json') !== false) {
      $input = json_decode(file_get_contents('php://input') ?: '[]', true) ?? [];
    } else {
      $input = $_POST;
    }

    if (!isset($input['calendarId']) || $input['calendarId'] === '') {
      http_response_code(400);
      echo json_encode(['ok' => false, 'error' => 'Ungültige Eingabedaten']);
      exit;
    }

    $calendarId = (string)$input['calendarId'];

    // Optional: hier Auth prüfen (abhängig von deiner auth.php)
    // requireLoginOrThrow(); // Beispiel

    $calendarRights = loadRights($calendarId);

    echo json_encode(['ok' => true, 'rights' => $calendarRights], JSON_UNESCAPED_UNICODE);
  } catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
  }
}
