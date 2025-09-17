<?php
require_once 'auth.php';

header('Content-Type: application/json; charset=utf-8');
date_default_timezone_set('Europe/Berlin');

$dir = __DIR__ . '/calendars';
$out = [];


function log_line($label, $data = null)
{
  $logFile = __DIR__ . '/loadcalendar.log';
  $ts = date('Y-m-d H:i:s');
  $line = "[$ts] $label";
  if ($data !== null) {
    $line .= ': ' . var_export($data, true);
  }
  file_put_contents($logFile, $line . "\n", FILE_APPEND | LOCK_EX);
}

function icsUnescape($s) {
    $s = str_replace('\n', "\n", $s);
    $s = str_replace(['\\,', '\\;', '\\\\'], [',', ';', '\\'], $s);
    return $s;
}


function normalizeHexColor($c)
{
  $c = trim((string) $c);
  if ($c === '')
    return null;
  if ($c[0] !== '#')
    $c = '#' . $c;
  if (!preg_match('/^#([A-Fa-f0-9]{6})$/', $c))
    return null;
  return strtoupper($c);
}

// Zeilenfaltung (folded lines) entfalten: Folgezeilen mit führendem Leerzeichen anhängen
function unfoldLines($txt)
{
  $txt = str_replace("\r\n", "\n", $txt);
  $lines = explode("\n", $txt);
  $out = [];
  foreach ($lines as $line) {
    if (isset($out[count($out) - 1]) && (isset($line[0]) && ($line[0] === ' ' || $line[0] === "\t"))) {
      $out[count($out) - 1] .= substr($line, 1);
    } else {
      $out[] = $line;
    }
  }
  return implode("\n", $out);
}

if (is_dir($dir)) {
  foreach (glob($dir . '/*.ics') as $file) {
    $id = basename($file, '.ics');
    $content = file_get_contents($file);
    if ($content === false) {
      continue;
    }


    // Zeilenenden normalisieren
    $content_name = preg_replace("/\r\n|\r/u", "\n", $content);

    // Nur im Header (vor dem ersten VEVENT) suchen
    $header = strstr($content_name, "BEGIN:VEVENT", true);
    if ($header === false) {
      $header = $content_name;
    }

    // Erst NAME:, sonst X-WR-CALNAME:
    $name = 'UNKNOWN';
    if (preg_match('/(?:^|\n)NAME\s*:(.*?)(?=\n|$)/iu', $header, $m)) {
      $name = trim($m[1]);
    } elseif (preg_match('/(?:^|\n)X-WR-CALNAME\s*:(.*?)(?=\n|$)/iu', $header, $m)) {
      $name = trim($m[1]);
    }


    $content = icsUnescape(unfoldLines($content));


    // VEVENT-Blöcke rausziehen
    preg_match_all('/BEGIN:VEVENT(.*?)END:VEVENT/s', $content, $blocks);
    $events = [];

    foreach ($blocks[1] as $b) {
      $ev = ['recurrence' => 'none'];

      if (preg_match('/^SUMMARY:(.*)$/m', $b, $m))
        $ev['title'] = trim($m[1]);
      if (preg_match('/^DESCRIPTION:(.*)$/m', $b, $m))
        $ev['description'] = str_replace('\\n', "\n", trim($m[1]));
      if (preg_match('/^LOCATION:(.*)$/m', $b, $m))
        $ev['location'] = trim($m[1]);

      // DTSTART/DTEND – mehrere Varianten:
      // 1) DTSTART:20250910T070000Z
      // 2) DTSTART:20250910T090000
      // 3) DTSTART;TZID=Europe/Berlin:20250910T090000
      // 4) DTSTART;VALUE=DATE:20250910   (ganztägig)
      if (preg_match('/^DTSTART(;[^:]+)?:([0-9TZ]+)$/m', $b, $m)) {
        $raw = $m[2];
        // VALUE=DATE (YYYYMMDD)
        if (preg_match('/^\d{8}$/', $raw)) {
          $ev['start'] = DateTime::createFromFormat('Ymd', $raw, new DateTimeZone('UTC'))->format('c');
        } else {
          $ev['start'] = gmdate('c', strtotime($raw));
        }
      }
      if (preg_match('/^DTEND(;[^:]+)?:([0-9TZ]+)$/m', $b, $m)) {
        $raw = $m[2];
        if (preg_match('/^\d{8}$/', $raw)) {
          // iCal: DTEND bei AllDay ist exklusiv -> hier trotzdem als UTC-Date setzen
          $ev['end'] = DateTime::createFromFormat('Ymd', $raw, new DateTimeZone('UTC'))->format('c');
        } else {
          $ev['end'] = gmdate('c', strtotime($raw));
        }
      }

      //BEGIN:VEVENTUID:8e5f1d63a87d82e6305ef6e4c6d23c62fb6013ed0290e712f8adf2bf405e3262@kalendarium
      if (preg_match('/^UID:(.+)$/m', $b, $m)) {
        $ev['id'] = trim($m[1]);
      }




      if (preg_match('/^RRULE:FREQ=(DAILY|WEEKLY|MONTHLY|YEARLY)/m', $b, $m)) {
        $map = ['DAILY' => 'daily', 'WEEKLY' => 'weekly', 'MONTHLY' => 'monthly', 'YEARLY' => 'yearly'];
        $ev['recurrence'] = $map[$m[1]];
      }


      // X-KAL-* einsammeln
      if (preg_match_all('/^X-KAL-([A-Z0-9\-]+):(.*)$/m', $b, $mm, PREG_SET_ORDER)) {
        $ev['xkal'] = $ev['xkal'] ?? [];
        foreach ($mm as $hit) {
          $ev['xkal'][strtoupper($hit[1])] = trim($hit[2]);
        }
      }


      // Nur Events zurückgeben, die wenigstens SUMMARY ODER Zeiten besitzen
      if (!empty($ev['title']) || (!empty($ev['start']) && !empty($ev['end']))) {
        $events[] = $ev;
      }
    }

    $out[] = ['id' => $id, 'name' => $name, 'events' => $events];
  }
}

echo json_encode($out, JSON_UNESCAPED_UNICODE);
