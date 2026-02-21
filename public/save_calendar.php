<?php
require_once 'auth.php';

// save_calendar.php
header('Content-Type: application/json; charset=utf-8');
// Wenn du lokal testest oder von einer anderen Domain aufrufst, CORS freischalten:
// header('Access-Control-Allow-Origin: *');
// header('Access-Control-Allow-Headers: Content-Type');

date_default_timezone_set('Europe/Berlin');


/**
 * iCalendar erfordert CRLF-Zeilenenden (\r\n).
 */
function crlf($s)
{
  return str_replace(["\r\n", "\r", "\n"], "\r\n", $s);
}

/**
 * RFC5545: Komma, Semikolon, Backslash und Zeilenumbrüche escapen.
 * Zeilenumbrüche als \n in den Feldwerten.
 */
function icsEscape($s)
{
  $s = (string)$s;
  $s = str_replace("\\", "\\\\", $s);
  $s = str_replace(",", "\,", $s);
  $s = str_replace(";", "\;", $s);
  $s = str_replace(["\r\n", "\n", "\r"], "\\n", $s);
  return $s;
}

/**
 * Einfache, stabile UID generieren (optional: auf Basis von Eventdaten).
 */
function makeUid($event)
{
  $basis = (isset($event['title']) ? $event['title'] : '') .
    (isset($event['start']) ? $event['start'] : '') .
    (isset($event['end'])   ? $event['end']   : '') .
    microtime(true);
  return hash('sha256', $basis) . '@kalendarium';
}


function normalizeHexColor($c)
{
  $c = trim((string)$c);
  if ($c === '') return null;
  if ($c[0] !== '#') $c = '#' . $c;
  if (!preg_match('/^#([A-Fa-f0-9]{6})$/', $c)) return null;
  return strtoupper($c);
}


/**
 * Hauptspeicherfunktion.
 */
function saveCalendar($calendar)
{
  // Name absichern -> Dateiname
  if (!isset($calendar['id'])) {
    throw new Exception('Missing calendar id');
  }
  $safeName = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)$calendar['id']);
  if ($safeName === '') {
    throw new Exception('Invalid calendar id');
  }

  $dir = __DIR__ . '/calendars';
  if (!is_dir($dir)) {
    if (!mkdir($dir, 0775, true)) {
      throw new Exception('Cannot create calendars directory');
    }
  }

  $ics  = "BEGIN:VCALENDAR\r";
  $ics .= "VERSION:2.0\r";
  $ics .= "PRODID:-//Kalendarium//DE\r";
  $ics .= "NAME:" . $calendar['name'] . "\r";
  $ics .= "CALSCALE:GREGORIAN\r";
  $ics .= "METHOD:PUBLISH\r";

  $events = isset($calendar['events']) && is_array($calendar['events']) ? $calendar['events'] : [];

  foreach ($events as $ev) {
    // Pflichtfelder prüfen
    if (!isset($ev['start']) || !isset($ev['end'])) {
      // Unvollständige Events überspringen
      continue;
    }

    $startTS = strtotime($ev['start']);
    $endTS   = strtotime($ev['end']);
    if ($startTS === false || $endTS === false) {
      // Ungültige Datumsangaben -> überspringen
      continue;
    }

    // Felder holen & escapen
    $title = isset($ev['title']) ? icsEscape($ev['title']) : '';
    $desc  = isset($ev['description']) ? icsEscape($ev['description']) : '';
    $loc   = isset($ev['location']) ? icsEscape($ev['location']) : '';
    $rec   = isset($ev['recurrence']) ? $ev['recurrence'] : 'none';

    // Zeitangaben als UTC mit Z schreiben (kompatibel mit den meisten Clients)
    $dtstart = gmdate('Ymd\THis\Z', $startTS);
    $dtend   = gmdate('Ymd\THis\Z', $endTS);

    $ics .= "BEGIN:VEVENT" . "\r\n";
    $ics .= "UID:" . makeUid($ev) . "\r\n";
    $ics .= "DTSTAMP:" . gmdate('Ymd\THis\Z') . "\r\n";
    $ics .= "DTSTART:$dtstart\r\n";
    $ics .= "DTEND:$dtend\r\n";
    if ($title !== '') $ics .= "SUMMARY:$title\r\n";
    if ($desc  !== '') $ics .= "DESCRIPTION:$desc\r\n";
    if ($loc   !== '') $ics .= "LOCATION:$loc\r\n";

    // Einfache Recurrence-Mapping
    if ($rec && $rec !== 'none') {
      $map = [
        'daily'   => 'DAILY',
        'weekly'  => 'WEEKLY',
        'monthly' => 'MONTHLY',
        'yearly'  => 'YEARLY',
      ];
      if (isset($map[$rec])) {
        $ics .= "RRULE:FREQ={$map[$rec]}\r\n";
      }
    }

    // Farbe: bevorzugt $ev['color'], sonst xkal['COLOR']
    $color = $ev['color'] ?? null;
    if (!$color && isset($ev['xkal']['COLOR'])) $color = $ev['xkal']['COLOR'];
    $color = normalizeHexColor($color);

    // Standard-RFC7986-Farbe
    if ($color) {
      $ics .= "COLOR:{$color}\r\n";
      // Zusätzlich eigene X-Property, damit du beim Import immer was hast
      $ics .= "X-KAL-COLOR:{$color}\r\n";
    }

    // generische X-KAL Felder (bestehender Code)
    if (isset($ev['xkal']) && is_array($ev['xkal'])) {
      foreach ($ev['xkal'] as $k => $v) {
        $K = preg_replace('/[^A-Z0-9\-]/', '', strtoupper($k));
        if ($K === '') continue;
        // COLOR wird oben schon geschrieben – doppelt vermeiden
        if ($K === 'COLOR' && $color) continue;
        $ics .= "X-KAL-{$K}:" . icsEscape($v) . "\r\n";
      }
    }

    $ics .= "END:VEVENT\r\n";
  }

  $ics .= "END:VCALENDAR\r\n";

  //Datei schreiben
  $file = $dir . '/' . $safeName . '.ics';
  if (file_put_contents($file, $ics) === false) {
    throw new Exception('Cannot write ICS file');
  }

  return ['ok' => true, 'file' => basename($file)];
}

// ---- ENTRYPOINT ----
try {
  $raw = file_get_contents('php://input');
  if ($raw === false) {
    throw new Exception('No request body');
  }

  // JSON strikt parsen (wirft Exception bei Fehler)
  $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
  if (!is_array($data)) {
    throw new Exception('Invalid JSON body');
  }

  $result = saveCalendar($data);
  echo json_encode($result, JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
  http_response_code(400);
  echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
