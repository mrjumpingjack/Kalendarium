<?php
require_once 'auth.php';
require_once __DIR__ . '/lib/fpdf.php';
require_once __DIR__ . '/TablePDF.php';

// export_calendar.php
header('Content-Type: application/json; charset=utf-8');
date_default_timezone_set('Europe/Berlin');

// ---- Pfade/Konstanten ----
define('CAL_DIR', __DIR__ . '/calendars');
define('CONF_DIR', __DIR__ . '/configs');
define('OUT_DIR', __DIR__ . '/exports');
define('LOGO_DIR', __DIR__ . '/logos');
define('CFG_FILE', __DIR__ . '/globalconfig.json');
define('FPDF_LIB', __DIR__ . '/lib/fpdf.php');


// ---- Helpers ----
function safeId($s)
{
    return preg_replace('/[^a-zA-Z0-9_\-]/', '', (string) $s);
}

// --- simple logger ---
function log_line($label, $data = null)
{
    $logFile = __DIR__ . '/export.log';
    $ts = date('Y-m-d H:i:s');
    $line = "[$ts] $label";
    if ($data !== null) {
        $line .= ': ' . var_export($data, true);
    }
    file_put_contents($logFile, $line . "\n", FILE_APPEND | LOCK_EX);
}

function normalizeVar($s)
{
    return preg_replace('/[^A-Z0-9\-]/', '', strtoupper((string) $s));
}

function loadCalendarConfig($id, $name)
{
    $base = __DIR__ . "/configs";
    if ($id) {
        $p = "$base/config_{$id}.json";
        if (is_file($p)) {
            log_line('config_by_id_path', $p);
            $j = json_decode(file_get_contents($p), true);
            return is_array($j) ? $j : null;
        } else {
            log_line('config_by_id_missing', $p);
        }
    }
    return null;
}

/** Spalten normalisieren – behält Reihenfolge aus der Config */
function normalizeColumns($columns)
{
    if (!is_array($columns))
        return [];
    $out = [];

    $normAlign = function ($v) {
        $a = strtolower((string) ($v ?? 'left'));
        return in_array($a, ['left', 'center', 'right', 'block'], true) ? $a : 'left';
    };

    foreach ($columns as $c) {
        $kind = strtolower($c['kind'] ?? 'builtin');

        if ($kind === 'builtin') {
            $key = strtoupper($c['key'] ?? '');
            if ($key === '')
                continue;

            $col = [
                'kind' => 'builtin',
                'key' => $key,
                'title' => $c['title'] ?? $key,
                'align' => $normAlign($c['align'] ?? 'left'),
                'weight' => is_numeric($c['weight'] ?? null) ? (float) $c['weight'] : 1.0,
                'export' => ($c['export'] ?? true) !== false,
                'merge' => ($c['merge'] ?? false) === true,
            ];
            $out[] = $col;
        } elseif ($kind === 'xkal') {
            $var = normalizeVar($c['var'] ?? '');
            if ($var === '')
                continue;

            $col = [
                'kind' => 'xkal',
                'var' => $var,
                'label' => $c['label'] ?? $var,
                'align' => $normAlign($c['align'] ?? 'left'),
                'weight' => is_numeric($c['weight'] ?? null) ? (float) $c['weight'] : 1.0,
                'type' => $c['type'] ?? 'text',
                'required' => !empty($c['required']),
                'export' => ($c['export'] ?? true) !== false,
                'merge' => ($c['merge'] ?? false) === true,
                'options' => is_array($c['options'] ?? null) ? $c['options'] : [],
            ];
            $out[] = $col;
        }
    }

    log_line('normalizeColumns out', $out);
    return $out;
}

function normalizeIcs($txt)
{
    $txt = str_replace("\r\n", "\n", $txt);
    $txt = str_replace("\r", "\n", $txt);
    $lines = explode("\n", $txt);

    // Unfold
    $out = [];
    foreach ($lines as $line) {
        $line = rtrim($line, "\n");
        if (!empty($out) && isset($line[0]) && ($line[0] === ' ' || $line[0] === "\t")) {
            $out[count($out) - 1] .= substr($line, 1);
        } else {
            $out[] = $line;
        }
    }
    $out = array_values(array_filter($out, fn($l) => trim($l) !== ''));

    // Fix: zusammengeklebte Properties trennen
    $fixed = [];
    foreach ($out as $line) {
        if (preg_match('/^(BEGIN:VEVENT)(.+)$/', $line, $m)) {
            $fixed[] = 'BEGIN:VEVENT';
            $rest = ltrim($m[2]);
            $parts = preg_split(
                '/(?=(UID:|DTSTAMP:|DTSTART(?:;[^:]*)?:|DTEND(?:;[^:]*)?:|SUMMARY:|DESCRIPTION:|LOCATION:|RRULE:|CATEGORIES:|CONTACT:|X-[A-Z0-9\-]+:|END:VEVENT))/',
                $rest,
                -1,
                PREG_SPLIT_NO_EMPTY
            );
            foreach ($parts as $p)
                $fixed[] = ltrim($p);
            continue;
        }
        if (preg_match('/(UID:|DTSTAMP:|DTSTART(?:;[^:]*)?:|DTEND(?:;[^:]*)?:|SUMMARY:|DESCRIPTION:|LOCATION:|RRULE:|CATEGORIES:|CONTACT:|X-[A-Z0-9\-]+:|END:VEVENT).*(UID:|DTSTAMP:|DTSTART(?:;[^:]*)?:|DTEND(?:;[^:]*)?:|SUMMARY:|DESCRIPTION:|LOCATION:|RRULE:|CATEGORIES:|CONTACT:|X-[A-Z0-9\-]+:|END:VEVENT)/', $line)) {
            $parts = preg_split(
                '/(?=(UID:|DTSTAMP:|DTSTART(?:;[^:]*)?:|DTEND(?:;[^:]*)?:|SUMMARY:|DESCRIPTION:|LOCATION:|RRULE:|CATEGORIES:|CONTACT:|X-[A-Z0-9\-]+:|END:VEVENT))/',
                $line,
                -1,
                PREG_SPLIT_NO_EMPTY
            );
            foreach ($parts as $p)
                $fixed[] = ltrim($p);
            continue;
        }
        $fixed[] = $line;
    }
    return $fixed;
}

function icsUnescape(string $s): string
{
    // RFC5545 Unescape
    $s = str_replace('\\n', "\n", $s);
    $s = str_replace(['\\,', '\\;'], [',', ';'], $s);
    $s = str_replace('\\\\', '\\', $s);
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

function parsePropLine($line)
{
    $pos = strpos($line, ':');
    if ($pos === false)
        return null;
    $lhs = substr($line, 0, $pos);
    $value = substr($line, $pos + 1);

    $parts = explode(';', $lhs);
    $name = strtoupper(array_shift($parts));
    $params = [];
    foreach ($parts as $p) {
        $eq = strpos($p, '=');
        if ($eq !== false) {
            $k = strtoupper(substr($p, 0, $eq));
            $v = substr($p, $eq + 1);
            $params[$k] = $v;
        }
    }
    return ['name' => $name, 'params' => $params, 'value' => trim($value)];
}

function toIsoUtc($raw)
{
    $raw = trim($raw);
    if (preg_match('/^\d{8}$/', $raw)) {
        $dt = DateTime::createFromFormat('Ymd', $raw, new DateTimeZone('UTC'));
        return $dt ? $dt->format('c') : null;
    }
    if (preg_match('/^\d{8}T\d{6}Z$/', $raw)) {
        $dt = DateTime::createFromFormat('Ymd\THis\Z', $raw, new DateTimeZone('UTC'));
        return $dt ? $dt->format('c') : null;
    }
    if (preg_match('/^\d{8}T\d{6}$/', $raw)) {
        $dt = DateTime::createFromFormat('Ymd\THis', $raw, new DateTimeZone('UTC'));
        return $dt ? $dt->format('c') : null;
    }
    $ts = strtotime($raw);
    return $ts ? gmdate('c', $ts) : null;
}

function loadIcsEvents($file, $startDate = null, $endDate = null)
{
    if (!is_file($file))
        return [];

    $content = file_get_contents($file);

    if ($content === false)
        return [];

    $lines = normalizeIcs($content);

    $events = [];
    $inEvent = false;
    $cur = [];

    foreach ($lines as $line) {
        $U = strtoupper($line);
        if ($U === 'BEGIN:VEVENT') {
            $inEvent = true;
            $cur = ['recurrence' => 'none', 'xkal' => []];
            continue;
        }
        if ($U === 'END:VEVENT') {
            if (!empty($cur['title']) || (!empty($cur['start']) && !empty($cur['end']))) {
                $cur['description'] = $cur['description'] ?? '';
                $cur['summary'] = $cur['summary'] ?? '';
                $cur['location'] = $cur['location'] ?? '';
                $events[] = $cur;
            }
            $inEvent = false;
            $cur = [];
            continue;
        }
        if (!$inEvent)
            continue;

        $prop = parsePropLine($line);
        if (!$prop)
            continue;

        switch ($prop['name']) {
            case 'UID':
                $cur['id'] = trim(icsUnescape($prop['value']));
                break;
            case 'SUMMARY':
                $cur['title'] = icsUnescape($prop['value']);
                break;
            case 'DESCRIPTION':
                $cur['description'] = str_replace('\\n', "\n", icsUnescape($prop['value']));
                break;
            case 'LOCATION':
                $cur['location'] = icsUnescape($prop['value']);
                break;
            case 'DTSTART':
                $cur['start'] = toIsoUtc(icsUnescape($prop['value']));
                break;
            case 'DTEND':
                $cur['end'] = toIsoUtc(icsUnescape($prop['value']));
                break;
            case 'RRULE':
                if (preg_match('/FREQ=(DAILY|WEEKLY|MONTHLY|YEARLY)/', icsUnescape($prop['value']), $m)) {
                    $map = ['DAILY' => 'daily', 'WEEKLY' => 'weekly', 'MONTHLY' => 'monthly', 'YEARLY' => 'yearly'];
                    $cur['recurrence'] = $map[$m[1]];
                }
                break;
            case 'COLOR':
                $col = normalizeHexColor(icsUnescape($prop['value']));
                if ($col) {
                    $cur['color'] = $col;
                    $cur['xkal'] = $cur['xkal'] ?? [];
                    $cur['xkal']['COLOR'] = $col;
                }
                break;
            default:
                if (preg_match('/^X-KAL-([A-Z0-9\-]+)$/', $prop['name'], $m)) {
                    $var = strtoupper($m[1]);
                    $val = trim(icsUnescape($prop['value']));
                    if (!isset($cur['xkal']))
                        $cur['xkal'] = [];
                    if ($var === 'COLOR') {
                        $col = normalizeHexColor($val);
                        if ($col) {
                            $cur['xkal']['COLOR'] = $col;
                            if (empty($cur['color']))
                                $cur['color'] = $col;
                        }
                    } else {
                        $cur['xkal'][$var] = $val;
                    }
                }
                break;
        }
    }

    // Filter by date range
    if ($startDate || $endDate) {
        $events = array_filter($events, function ($ev) use ($startDate, $endDate) {
            if (empty($ev['start']))
                return false;
            $evStart = strtotime($ev['start']);
            if ($startDate && $evStart < strtotime($startDate . ' 00:00:00'))
                return false;
            if ($endDate && $evStart > strtotime($endDate . ' 23:59:59'))
                return false;
            return true;
        });
    }

    usort($events, fn($a, $b) => strcmp($a['start'] ?? '', $b['start'] ?? ''));
    return $events;
}

function GetCalendarNameFromFile($file)
{
    if (!is_file($file))
        return null;
    $content = file_get_contents($file);
    if ($content === false)
        return null;

    // 1) Zeilenenden normalisieren: CRLF ODER lone CR -> \n
    $content = preg_replace("/\r\n?/", "\n", $content);

    // 2) Gefaltete Zeilen entfal­ten (LWSP am Zeilenanfang entfernen)
    $content = preg_replace("/\n[ \t]/", '', $content);

    // 3) Nur im Header (vor dem ersten VEVENT) suchen
    $header = strstr($content, "BEGIN:VEVENT", true);
    if ($header === false)
        $header = $content;

    // 4) NAME (RFC 7986) oder X-WR-CALNAME finden – führende/Trailing Spaces erlauben
    if (preg_match('/^\s*NAME\s*:(.*)$/mi', $header, $m)) {
        return trim(icsUnescape($m[1]));
    }
    if (preg_match('/^\s*X-WR-CALNAME\s*:(.*)$/mi', $header, $m)) {
        return trim(icsUnescape($m[1]));
    }

    // Fallback: Dateiname ohne .ics
    return basename($file, '.ics');
}

function pdfTxt($s)
{
    return iconv('UTF-8', 'windows-1252//TRANSLIT', (string) $s);
}

// Liefert die finalen, exportierbaren Spalten (normalisiert, gefiltert, reindiziert)
function getExportColumns(array $cfgColumns, array $defaultColumns): array
{
    // 1) normalisieren
    $cols = normalizeColumns($cfgColumns);

    // 2) export=false rausfiltern
    $cols = array_values(array_filter($cols, fn($c) => ($c['export'] ?? true) === true));

    // 3) Fallback, falls alles rausgefiltert wurde
    if (empty($cols)) {
        $cols = normalizeColumns($defaultColumns);
    }
    return $cols;
}


// Liefert den Textwert einer Zelle für ein Event
$getCellValue = function (array $col, array $ev): string {
    if (($col['kind'] ?? '') === 'xkal') {
        $var = $col['var'] ?? '';
        return (string)($ev['xkal'][$var] ?? '');
    }
    if (($col['kind'] ?? '') === 'builtin') {
        switch (strtoupper($col['key'] ?? '')) {
            case 'DATE':
                return (string)($ev['start'] ?? '');
            case 'SUMMARY':
                return (string)($ev['title'] ?? '');
            case 'DESCRIPTION':
                return (string)($ev['description'] ?? '');
            case 'LOCATION':
                return (string)($ev['location'] ?? '');
        }
    }
    return '';
};

// Farbe zu einer Select-Option finden (Optionen: ["BBK", ...] ODER [{value:"BBK", color:"#FF0000"}, ...])
$getOptionColor = function (array $col, string $val): ?array {
    if (($col['type'] ?? '') !== 'select') return null;
    $opts = $col['options'] ?? [];
    $valN = mb_strtolower(trim($val), 'UTF-8');
    foreach ($opts as $opt) {
        if (is_array($opt)) {
            $ov = mb_strtolower(trim((string)($opt['value'] ?? '')), 'UTF-8');
            if ($ov !== '' && $ov === $valN) {
                $hex = (string)($opt['color'] ?? '');
                if (preg_match('/^#?[0-9a-f]{6}$/i', $hex)) {
                    $hex = ltrim($hex, '#');
                    return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
                }
                return null;
            }
        } else {
            // Nur Wert, keine Farbe
            $ov = mb_strtolower(trim((string)$opt), 'UTF-8');
            if ($ov !== '' && $ov === $valN) return null;
        }
    }
    return null;
};

$computeSelectMergeRuns = function (array $columns, array $dayEvents) use ($getCellValue, $getOptionColor): array {
    $res = [];
    $n = count($dayEvents);
    if ($n === 0) return $res;

    foreach ($columns as $ci => $col) {
        $doMerge = !empty($col['merge']) && (($col['kind'] ?? '') === 'xkal') && (($col['type'] ?? '') === 'select');
        if (!$doMerge) continue;

        $runs = [];
        $curVal = null;
        $runStart = 0;
        $runLen = 0;

        for ($ri = 0; $ri < $n; $ri++) {
            $val = $getCellValue($col, $dayEvents[$ri]);
            $valN = mb_strtolower(trim($val), 'UTF-8');

            if ($curVal === null) {
                $curVal = $valN;
                $runStart = $ri;
                $runLen = 1;
            } else if ($valN === $curVal) {
                $runLen++;
            } else {
                // Run abschließen
                if ($runLen >= 2) {
                    $color = $getOptionColor($col, $dayEvents[$runStart][$col['kind'] === 'xkal' ? 'xkal' : ''] ?? '' ? $getCellValue($col, $dayEvents[$runStart]) : '');
                    // besser: direkt aus $col/options anhand $curVal:
                    $color = $getOptionColor($col, $curVal);
                    $runs[] = ['start' => $runStart, 'len' => $runLen, 'value' => $curVal, 'color' => $color];
                }
                // neuer Run
                $curVal = $valN;
                $runStart = $ri;
                $runLen = 1;
            }
        }
        // letzter Run
        if ($runLen >= 2) {
            $color = $getOptionColor($col, $curVal);
            $runs[] = ['start' => $runStart, 'len' => $runLen, 'value' => $curVal, 'color' => $color];
        }

        if (!empty($runs)) $res[$ci] = $runs;
    }
    return $res;
};

// find option color for a select column (options are [{value, color}])
$optionColor = function (array $col, string $val): ?array {
    if (empty($col['options']) || !is_array($col['options'])) return null;
    foreach ($col['options'] as $opt) {
        $ov = (string)($opt['value'] ?? '');
        if ($ov === $val) {
            $hex = strtoupper(ltrim((string)($opt['color'] ?? ''), '#'));
            if (preg_match('/^[0-9A-F]{6}$/', $hex)) {
                return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
            }
        }
    }
    return null;
};

// compute merged value for a column across the day's events
$mergedValueForCol = function (array $col, array $dayEvents): string {
    // builtin mapping
    $getBuiltin = function (array $ev, string $key) {
        switch ($key) {
            case 'DATE':
                return ''; // handled separately
            case 'SUMMARY':
                return (string)($ev['title'] ?? '');
            case 'DESCRIPTION':
                return (string)($ev['description'] ?? '');
            case 'LOCATION':
                return (string)($ev['location'] ?? '');
            default:
                return '';
        }
    };

    $vals = [];
    foreach ($dayEvents as $ev) {
        if (($col['kind'] ?? '') === 'builtin') {
            $v = $getBuiltin($ev, strtoupper($col['key'] ?? ''));
        } else { // xkal
            $var = strtoupper($col['var'] ?? '');
            $v = (string)($ev['xkal'][$var] ?? '');
        }
        $v = trim($v);
        if ($v !== '') $vals[] = $v;
    }
    if (empty($vals)) return '';

    // if all equal -> that value; otherwise join unique short
    $unique = array_values(array_unique($vals));
    if (count($unique) === 1) return $unique[0];

    // for select: show first value only (keeps a clear center label)
    if (($col['type'] ?? '') === 'select') return $vals[0];

    // otherwise: concise list (first + ", …")
    return $unique[0] . ' …';
};

$hexToRgb = function (string $hex): array {
    $hex = ltrim($hex, '#');
    if (strlen($hex) === 8) { // AARRGGBB -> ignoriere Alpha
        return [hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2)), hexdec(substr($hex, 6, 2))];
    }
    if (strlen($hex) === 6) {
        return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    }
    return [255, 255, 255];
};

$alignCode = function (?string $a): string {
    $a = strtolower($a ?? 'left');
    return $a === 'center' ? 'C' : ($a === 'right' ? 'R' : ($a === 'block' ? 'J' : 'L'));
};

$computeWidths = function (array $columns, float $totalW): array {
    $weights = [];
    foreach ($columns as $col) {
        if (($col['kind'] ?? '') === 'builtin') {
            $key = strtoupper($col['key'] ?? '');
            $weights[] = $col['weight'] ?? (
                $key === 'DATE' ? 0.9 : ($key === 'SUMMARY' ? 1.6 : ($key === 'DESCRIPTION' ? 2.0 : ($key === 'LOCATION' ? 1.2 : 1.0)))
            );
        } else {
            $weights[] = $col['weight'] ?? 1.0;
        }
    }
    $sum = array_sum($weights) ?: 1.0;
    return array_map(fn($w) => $totalW * ($w / $sum), $weights);
};

$buildTitles = function (array $columns): array {
    $t = [];
    foreach ($columns as $c) {
        if (($c['kind'] ?? '') === 'builtin') {
            $t[] = $c['title'] ?? strtoupper($c['key'] ?? 'SPALTE');
        } else {
            $t[] = $c['label'] ?? ($c['var'] ?? 'X-KAL');
        }
    }
    return $t;
};

$buildAligns = function (array $columns): array {
    $map = function (?string $a): string {
        $a = strtolower($a ?? 'left');
        return $a === 'center' ? 'C'
            : ($a === 'right' ? 'R'
                : ($a === 'block' ? 'J' : 'L'));
    };

    $aligns = array_map(fn($c) => $map($c['align'] ?? 'left'), $columns);

    // Debug ins Log
    log_line('buildAligns input', $columns);
    log_line('buildAligns output', $aligns);

    return $aligns;
};

$groupByDay = function (array $events): array {
    $g = [];
    foreach ($events as $ev) {
        if (empty($ev['start'])) continue;

        $k = (new DateTime($ev['start']))->format('Y-m-d');

        // if color is pure white, put it into a separate index for that day
        $hasColor = isset($ev['color']) && strtoupper($ev['color']) != '#FFFFFF';
        $key = $k . ($hasColor ? '_' . strtoupper($ev['color']) : '');

        $g[$key][] = $ev;
    }
    ksort($g);

    log_line('groupByDay', $g);
    return $g;
};

$fmtDate = function (?string $iso): string {
    if (!$iso)
        return '';
    $d = new DateTime($iso);
    return $d->format('d.m.Y');
};

$firstColorFromEvents = function (array $dayEvents): ?array {
    foreach ($dayEvents as $ev) {
        $hex = $ev['color'] ?? '';
        if (!$hex)
            continue;
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 6) {
            return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
        }
    }
    return null;
};

$measureRows = function (TablePDF $pdf, array $columns, array $widths, array $dayEvents): array {
    // returns [rowTexts, rowHeights]
    $rowTexts = [];
    $rowHeights = [];
    $lineH = $pdf->getLineHeight();
    $pad = $pdf->getCellPadding();

    foreach ($dayEvents as $ri => $ev) {
        $maxLines = 1;
        $cells = [];
        foreach ($columns as $ci => $col) {
            $val = '';
            if (($col['kind'] ?? '') === 'builtin') {
                switch (strtoupper($col['key'] ?? '')) {
                    case 'DATE':
                        $val = '';
                        break; // separat
                    case 'SUMMARY':
                        $val = $ev['title'] ?? '';
                        break;
                    case 'DESCRIPTION':
                        $val = $ev['description'] ?? '';
                        break;
                    case 'LOCATION':
                        $val = $ev['location'] ?? '';
                        break;
                    default:
                        $val = '';
                        break;
                }
            } else {
                $var = $col['var'] ?? '';
                $val = $ev['xkal'][$var] ?? '';
            }
            $pt = pdfTxt($val);
            $cells[$ci] = $pt;
            $maxLines = max($maxLines, $pdf->NbLines($widths[$ci], $pt));
        }
        $rowTexts[$ri] = $cells;
        $rowHeights[$ri] = max(1, $maxLines) * $lineH + 2 * $pad;
    }
    return [$rowTexts, $rowHeights];
};

$renderHeaderBand = function (TablePDF $pdf, string $caption, string $calendarName, string $logoPath, int $HeaderFontSize) {
    // Maße
    $logoCellW = 25;
    $logoCellH = 20;
    $totalW = 190;
    $rightW = $totalW - $logoCellW;

    $x0 = $pdf->GetX();
    $y0 = $pdf->GetY();
    // Logo-Zelle
    $pdf->Cell($logoCellW, $logoCellH, '', 1, 0, 'C');
    if (is_file($logoPath)) {
        $maxW = $logoCellW - 4;
        $maxH = $logoCellH - 4;
        [$pxW, $pxH] = @getimagesize($logoPath) ?: [0, 0];
        if ($pxW > 0 && $pxH > 0) {
            $ratio = min($maxW / $pxW, $maxH / $pxH);
            $w = $pxW * $ratio;
            $h = $pxH * $ratio;
            $imgX = $x0 + ($logoCellW - $w) / 2;
            $imgY = $y0 + ($logoCellH - $h) / 2;
            $pdf->Image($logoPath, $imgX, $imgY, $w, $h);
        }
    }
    // Rechte Hälfte: 2 Zeilen
    $pdf->SetFont('Arial', '', $HeaderFontSize);
    $pdf->Cell($rightW, $logoCellH / 2, $caption, 1, 2, 'C');
    $pdf->SetFont('Arial', 'B', $HeaderFontSize);
    $pdf->Cell($rightW, $logoCellH / 2, $calendarName, 1, 1, 'C');
    $pdf->Ln(5);
};

$renderTableHeader = function (TablePDF $pdf, array $titles, array $widths, array $aligns, string $bgHex, string $fgHex, int $FontSize) {
    $hexToRgb = function ($hex) {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 8)
            $hex = substr($hex, 2); // ignore alpha if ARGB passed
        return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    };
    [$bgR, $bgG, $bgB] = $hexToRgb($bgHex);
    [$fgR, $fgG, $fgB] = $hexToRgb($fgHex);

    $pdf->SetFont('Arial', 'B', $FontSize);
    $pdf->SetFillColor($bgR, $bgG, $bgB);
    $pdf->SetTextColor($fgR, $fgG, $fgB);

    for ($i = 0; $i < count($titles); $i++) {
        $pdf->Cell($widths[$i], 8, pdfTxt($titles[$i]), 1, 0, $aligns[$i] ?? 'L', true);
    }
    $pdf->Ln(8);

    // reset text color for body
    $pdf->SetTextColor(0, 0, 0);
};











$renderDayBlock = function (
    TablePDF $pdf,
    array $columns,
    array $widths,
    array $aligns,
    array $dayEvents,
    ?int $dateColIndex
) use ($fmtDate, $measureRows) {

    if (empty($dayEvents)) return;

    // ---------- kleine Helfer ----------
    $snap = fn($v) => round($v, 1); // stabilere Linien (0.1mm Raster)
    $lineW = 0.2;

    // Zellenwert pro Spalte/Event
    $getCellValue = function (array $col, array $ev): string {
        $kind = strtolower($col['kind'] ?? '');
        if ($kind === 'xkal') {
            $var = $col['var'] ?? '';
            return (string)($ev['xkal'][$var] ?? '');
        }
        if ($kind === 'builtin') {
            switch (strtoupper($col['key'] ?? '')) {
                case 'DATE':
                    return (string)($ev['start'] ?? '');
                case 'SUMMARY':
                    return (string)($ev['title'] ?? '');
                case 'DESCRIPTION':
                    return (string)($ev['description'] ?? '');
                case 'LOCATION':
                    return (string)($ev['location'] ?? '');
            }
        }
        return '';
    };

    // Liefert RGB für eine Select-Option eines Spaltenwerts (oder null, wenn keine Farbe definiert)
    $getOptionColor = function (array $col, string $val): ?array {
        if (strtolower($col['type'] ?? '') !== 'select') return null;

        $opts = $col['options'] ?? [];
        $needle = mb_strtolower(trim($val), 'UTF-8');

        foreach ($opts as $opt) {
            // Optionen können entweder Objekte {value, color} oder Strings "VALUE|#RRGGBB" (oder "VALUE") sein
            $optValue = '';
            $hex = '';

            if (is_array($opt)) {
                $optValue = mb_strtolower(trim((string)($opt['value'] ?? '')), 'UTF-8');
                $hex = (string)($opt['color'] ?? '');
            } else {
                $raw = (string)$opt;
                [$v, $maybeHex] = array_pad(explode('|', $raw, 2), 2, '');
                $optValue = mb_strtolower(trim($v), 'UTF-8');
                $hex = $maybeHex;
            }

            if ($optValue !== $needle) continue;

            $hex = ltrim(trim($hex), '#');
            if ($hex === '') return null;             // Option ohne Farbe

            // #RRGGBB oder #AARRGGBB -> RGB zurückgeben
            if (strlen($hex) === 6) {
                return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
            }
            if (strlen($hex) === 8) {
                // Alpha ignorieren -> RRGGBB ab Position 2
                return [hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2)), hexdec(substr($hex, 6, 2))];
            }
            // sonst keine gültige Farbe
            return null;
        }

        return null;
    };




// Ermittelt "Runs" pro Select-Spalte:
// - Für Spalten mit merge=true: zusammenhängende Zeilen mit IDENTISCHEM Wert werden als ein Run (len >= 1) erfasst.
// - Für Spalten ohne merge: wir liefern len=1-Runs pro Zelle, aber nur wenn eine Option-Farbe existiert,
//   damit auch Einzelzellen farbig gefüllt werden können.
// Jeder Run hat: ['start'=>int,'len'=>int,'value'=>string(lowercase),'color'=>[r,g,b]|null]
$computeSelectMergeRuns = function(array $columns, array $events) use ($getCellValue, $getOptionColor): array {
    $res = [];
    $n = count($events);
    if ($n === 0) return $res;

    foreach ($columns as $ci => $col) {
        $isSelect = strtolower($col['type'] ?? '') === 'select';
        if (!$isSelect) continue;

        $isMerge = !empty($col['merge']) && (strtolower($col['kind'] ?? '') === 'xkal');

        // Helper: Zellwert normalisiert
        $valAt = function(int $row) use ($col, $events, $getCellValue): string {
            $raw = $getCellValue($col, $events[$row]);
            return mb_strtolower(trim($raw), 'UTF-8');
        };

        if ($isMerge) {
            // Merge: echte Runs gleicher Werte (len >= 1)
            $runs = [];
            $curVal = null; $runStart = 0; $runLen = 0;

            for ($ri = 0; $ri < $n; $ri++) {
                $v = $valAt($ri);
                if ($curVal === null) {
                    $curVal = $v; $runStart = $ri; $runLen = 1;
                } elseif ($v === $curVal) {
                    $runLen++;
                } else {
                    // vorherigen Run ablegen (auch len=1, damit Einzelereignis-Zelle color bekommt)
                    $color = $getOptionColor($col, $curVal);
                    $runs[] = ['start'=>$runStart, 'len'=>$runLen, 'value'=>$curVal, 'color'=>$color];
                    // neuen Run beginnen
                    $curVal = $v; $runStart = $ri; $runLen = 1;
                }
            }
            // letzter Run
            if ($curVal !== null) {
                $color = $getOptionColor($col, $curVal);
                $runs[] = ['start'=>$runStart, 'len'=>$runLen, 'value'=>$curVal, 'color'=>$color];
            }

            if (!empty($runs)) $res[$ci] = $runs;
        } else {
            // Kein Merge: einzelne farbige Zellen als "Runs" len=1 (nur wenn Option eine Farbe hat)
            $runs = [];
            for ($ri = 0; $ri < $n; $ri++) {
                $vNorm = $valAt($ri);
                if ($vNorm === '') continue;
                $color = $getOptionColor($col, $vNorm);
                if ($color) {
                    $runs[] = ['start'=>$ri, 'len'=>1, 'value'=>$vNorm, 'color'=>$color];
                }
            }
            if (!empty($runs)) $res[$ci] = $runs;
        }
    }

    return $res;
};






    // ---------- Zeilen messen (Texte + Höhen) ----------
    [$rowTexts, $rowHeights] = $measureRows($pdf, $columns, $widths, $dayEvents);
    $dayH = array_sum($rowHeights);
    if ($dayH <= 0) return;

    // Pagebreak?
    if (method_exists($pdf, 'WillPageBreak') && $pdf->WillPageBreak($dayH)) {
        $pdf->AddPage();
    }

    // Startkoordinaten / Maße
    $x0 = $snap($pdf->GetX());
    $y0 = $snap($pdf->GetY());
    $totalW = $snap(array_sum($widths));
    $leftX = $x0;
    $rightX = $x0 + $totalW;
    $topY = $y0;
    $botY = $y0 + $dayH;

    // Spalten-X (links -> rechts)
    $colX = [];
    $acc = $x0;
    for ($ci = 0; $ci < count($columns); $ci++) {
        $colX[$ci] = $acc;
        $acc += $widths[$ci];
    }

    // Select-Merge-Runs ermitteln
    $selectMergeRuns = $computeSelectMergeRuns($columns, $dayEvents);

    // Basis Zeichenstil
    $pdf->SetDrawColor(0, 0, 0);
    $pdf->SetLineWidth($lineW);

    $lineH = method_exists($pdf, 'getLineHeight') ? $pdf->getLineHeight() : 5;
    $pad   = method_exists($pdf, 'getCellPadding') ? $pdf->getCellPadding() : 1.5;

    // ---------- 1) Zeilen-Fills (ganze Zeile inkl. Datum) falls Eventfarbe gesetzt ----------
    $yCursor = $y0;
    foreach ($dayEvents as $ri => $ev) {
        $h = $rowHeights[$ri];
        if (!empty($ev['color']) && preg_match('/^#?[0-9a-f]{6}$/i', $ev['color'])) {
            $hex = ltrim($ev['color'], '#');
            $r = hexdec(substr($hex, 0, 2));
            $g = hexdec(substr($hex, 2, 2));
            $b = hexdec(substr($hex, 4, 2));
            $pdf->SetFillColor($r, $g, $b);
            $pdf->Rect($snap($leftX), $snap($yCursor), $snap($totalW), $snap($h), 'F');
        }
        $yCursor += $h;
    }

    // ---------- 2) Fills für Select-Merge-Runs (über mehrere Zeilen) ----------
    foreach ($selectMergeRuns as $ci => $runs) {
        $x = $colX[$ci];
        $w = $widths[$ci];
        foreach ($runs as $run) {
            $y = $y0 + array_sum(array_slice($rowHeights, 0, $run['start']));
            $h = 0;
            for ($k = 0; $k < $run['len']; $k++) $h += $rowHeights[$run['start'] + $k];

            if (!empty($run['color'])) {
                [$r, $g, $b] = $run['color'];
                $pdf->SetFillColor($r, $g, $b);
                $pdf->Rect($snap($x), $snap($y), $snap($w), $snap($h), 'F');
            }
        }
    }

    // ---------- 3) Außenrahmen + vertikale Trenner ----------
    // Außen
    $pdf->Line($snap($leftX),  $snap($topY), $snap($leftX),  $snap($botY));
    $pdf->Line($snap($rightX), $snap($topY), $snap($rightX), $snap($botY));
    $pdf->Line($snap($leftX),  $snap($topY), $snap($rightX), $snap($topY));
    $pdf->Line($snap($leftX),  $snap($botY), $snap($rightX), $snap($botY));
    // Vertikal
    $acc = 0;
    for ($ci = 0; $ci < count($columns) - 1; $ci++) {
        $acc += $widths[$ci];
        $x = $snap($x0 + $acc);
        $pdf->Line($x, $snap($topY), $x, $snap($botY));
    }

    // ---------- 4) Horizontale Trenner – Datumsspalte & gemergte Select-Spannen aussparen ----------
    $buildSpansAtRow = function (int $rowIdx) use ($dateColIndex, $columns, $widths, $colX, $selectMergeRuns, $snap): array {
        $spans = [];

        // gemergte Select-Blöcke, wenn die Linie _innerhalb_ des Runs liegt
        foreach ($selectMergeRuns as $ci => $runs) {
            foreach ($runs as $run) {
                if ($rowIdx >= $run['start'] && $rowIdx < ($run['start'] + $run['len'] - 1)) {
                    $spans[] = [$snap($colX[$ci]), $snap($colX[$ci] + $widths[$ci])];
                }
            }
        }

        // Datumsspalte immer aussparen
        if ($dateColIndex !== null) {
            $spans[] = [$snap($colX[$dateColIndex]), $snap($colX[$dateColIndex] + $widths[$dateColIndex])];
        }

        return $spans;
    };

    $yLine = $y0;
    for ($ri = 0; $ri < count($rowHeights) - 1; $ri++) {
        $yLine = $snap($yLine + $rowHeights[$ri]);

        // Start: volle Breite
        $segments = [[$snap($leftX), $snap($rightX)]];
        $spans = $buildSpansAtRow($ri);

        // „Ausstanzen“
        foreach ($spans as [$mx1, $mx2]) {
            $newSegs = [];
            foreach ($segments as [$sx1, $sx2]) {
                if ($mx2 <= $sx1 || $mx1 >= $sx2) {
                    $newSegs[] = [$sx1, $sx2];
                    continue;
                }
                if ($mx1 > $sx1) $newSegs[] = [$sx1, $mx1];
                if ($mx2 < $sx2) $newSegs[] = [$mx2, $sx2];
            }
            $segments = $newSegs;
        }

        foreach ($segments as [$sx1, $sx2]) {
            if ($sx2 - $sx1 > 0.05) $pdf->Line($sx1, $yLine, $sx2, $yLine);
        }
    }

    // ---------- 5) Textausgabe ----------
    // Nicht-Datumsspalten, inkl. zentriertem Text für gemergte Select-Blöcke nur an Run-Start
    $yCursor = $y0;
    for ($ri = 0; $ri < count($dayEvents); $ri++) {
        $h = $rowHeights[$ri];
        $x = $x0;

        for ($ci = 0; $ci < count($columns); $ci++) {
            $w = $widths[$ci];

            if ($ci === $dateColIndex) {
                $x += $w;
                continue;
            }

            // Liegt diese Zelle in einem Select-Merge-Run?
            $runHere = null;
            if (isset($selectMergeRuns[$ci])) {
                foreach ($selectMergeRuns[$ci] as $run) {
                    if ($ri >= $run['start'] && $ri < $run['start'] + $run['len']) {
                        $runHere = $run;
                        break;
                    }
                }
            }

            if ($runHere) {
                // nur am Start des Runs zentriert über die gesamte Run-Höhe schreiben
                if ($ri === $runHere['start']) {
                    $yRun = $y0 + array_sum(array_slice($rowHeights, 0, $runHere['start']));
                    $hTot = 0;
                    for ($k = 0; $k < $runHere['len']; $k++) $hTot += $rowHeights[$runHere['start'] + $k];

                    $raw = $getCellValue($columns[$ci], $dayEvents[$ri]);
                    $txt = pdfTxt($raw);
                    $need = max(1, $pdf->NbLines($w, $txt));
                    $tH = $need * $lineH;
                    $yCent = $yRun + max($pad, ($hTot - $tH) / 2);

                    $pdf->SetXY($snap($x), $snap($yCent));
                    $pdf->MultiCell($w, $lineH, $txt, 0, 'C');
                }
                // innere Zellen leer lassen
                $x += $w;
                continue;
            }

            // normale Zelle
            $pdf->SetXY($snap($x), $snap($yCursor + $pad));
            $a = $aligns[$ci] ?? 'L';
            $pdf->MultiCell($w, $lineH, $rowTexts[$ri][$ci] ?? '', 0, $a);

            $x += $w;
        }

        $yCursor += $h;
    }

    // Datum groß, mittig zentriert über den gesamten Tagesblock
    if ($dateColIndex !== null && !empty($dayEvents[0]['start'])) {
        $wDate = $widths[$dateColIndex];
        $xDate = $colX[$dateColIndex];
        $dateText = pdfTxt($fmtDate($dayEvents[0]['start']));
        $need = max(1, $pdf->NbLines($wDate, $dateText));
        $textH = $need * $lineH;
        $yCentered = $y0 + ($dayH - $textH) / 2;
        $yDate = max($y0 + $pad, min($yCentered, $y0 + $dayH - $pad - $textH));
        $pdf->SetXY($snap($xDate), $snap($yDate));
        $pdf->MultiCell($wDate, $lineH, $dateText, 0, 'C');
    }

    // Cursor unter den Block setzen
    $pdf->SetXY($x0, $botY);
};









function safeDate($s): ?string {
    try {
        $d = new DateTime($s);
        return $d->format('Y-m-d');
    } catch (Exception $e) {
        return null;
    }
}








// ===== ENTRYPOINT =====
try {
    // Request
    $raw = file_get_contents('php://input');
    if ($raw === false)
        throw new Exception('No body');
    $body = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    $id = isset($body['id']) ? safeId($body['id']) : null;
    $name = isset($body['name']) ? safeId($body['name']) : null;

    $startDate = isset($body['startDate']) ? safeDate($body['startDate']) : null;
    $endDate = isset($body['endDate']) ? safeDate($body['endDate']) : null;

    // Config laden
    $config = [];
    $configFile = CONF_DIR . "/config_{$id}.json";
    if (is_file($configFile)) {
        log_line('config_by_id_path', $configFile);
        $rawCfg = file_get_contents($configFile);
        log_line('configFile_exists', $rawCfg);
        $config = json_decode($rawCfg, true);
        log_line('config_loaded', $config);
    }

    $HeaderBackgroundColor = $config['exportSettings']['HeaderBackgroundColor'] ?? '#FFFFFF';
    $HeaderFontColor = $config['exportSettings']['HeaderFontColor'] ?? '#000000';
    $FontSize = $config['exportSettings']['FontSize'] ?? 12;
    $HeaderFontSize = $config['exportSettings']['HeaderSize'] ?? 14;
    $FooterText = $config['exportSettings']['FooterText'] ?? '';

    // ICS bestimmen
    $icsFile = null;
    if ($name && is_file(CAL_DIR . "/{$name}.ics"))
        $icsFile = CAL_DIR . "/{$name}.ics";
    if (!$icsFile && $id && is_file(CAL_DIR . "/{$id}.ics"))
        $icsFile = CAL_DIR . "/{$id}.ics";
    if (!$icsFile)
        throw new Exception('Calendar ICS not found (by name or id)');

    // Events
    $events = loadIcsEvents($icsFile, $startDate, $endDate);
    log_line('icsFile', $icsFile);
    log_line('startDate', $startDate);
    log_line('endDate', $endDate);
    log_line('event_count', count($events));
    log_line('first_event', $events[0] ?? null);

    // Kalendername + Logo
    $calendarName = GetCalendarNameFromFile($icsFile);
    log_line('calendar_name', $calendarName);
    $LOGO_PATH = LOGO_DIR . '/' . ($config['exportSettings']['Logo'] ?? 'default1.png');
    log_line('logo_path', $LOGO_PATH);






    // 0) Hard Defaults – EINMAL definieren
    $cfg = [
        'mainCaption' => 'Export',
        'columns' => [
            ['kind' => 'builtin', 'key' => 'DATE', 'title' => 'Datum', 'export' => true],
            ['kind' => 'builtin', 'key' => 'SUMMARY', 'title' => 'Titel', 'export' => true],
            ['kind' => 'builtin', 'key' => 'DESCRIPTION', 'title' => 'Beschreibung', 'export' => true],
            ['kind' => 'builtin', 'key' => 'LOCATION', 'title' => 'Ort', 'export' => true],
        ],
    ];

    // Merke dir die ursprünglichen Default-Spalten als Fallback
    $baseColumns = $cfg['columns'];

    // 1) Globale defaults.json mergen (falls vorhanden)
    if (is_file(CFG_FILE)) {
        $g = json_decode(file_get_contents(CFG_FILE), true);
        if (is_array($g)) {
            if (isset($g['mainCaption'])) $cfg['mainCaption'] = $g['mainCaption'];
            if (isset($g['logo']))        $cfg['logo']        = $g['logo'];
        }
    }

    // 2) Kalender-Config laden (liefert verschachtelt exportSettings + config.columns)
    $per = loadCalendarConfig($id, $name);
    $exportSettings = [];
    if (is_array($per)) {
        $exportSettings = $per['exportSettings'] ?? [];
        if (isset($per['config']['columns']) && is_array($per['config']['columns'])) {
            $cfg['columns'] = $per['config']['columns'];
        }
    }

    // --- jetzt aufbereiten ---

    // normalisieren
    $columns = normalizeColumns($cfg['columns']);

    // export:false raus
    $columns = array_values(array_filter($columns, fn($c) => ($c['export'] ?? true) === true));

    // Fallback: wenn nach Filter nichts übrig ist -> ursprüngliche Defaults nehmen
    if (empty($columns)) {
        $columns = normalizeColumns($baseColumns);
    }

    // Aligns bauen (z.B. für MultiCell)
    $aligns = array_map(function ($c) {
        $a = strtolower($c['align'] ?? 'left');
        return $a === 'center' ? 'C' : ($a === 'right' ? 'R' : ($a === 'block' ? 'J' : 'L'));
    }, $columns);



    //Config-Parameter übernehmen
    $caption = $cfg['mainCaption'];








    // PDF Ausgabedatei
    if (!is_dir(OUT_DIR))
        mkdir(OUT_DIR, 0775, true);
    $baseName = $name ?: ($id ?: basename($icsFile, '.ics'));
    $fileName = $baseName . '_' . date('Ymd_His') . '.pdf';
    $outPath = OUT_DIR . '/' . $fileName;

    // PDF init
    $pdf = new TablePDF('P', 'mm', 'A4');
    $pdf->SetTitle($calendarName);
    $pdf->SetAutoPageBreak(true, 15);
    $pdf->AddPage();

    // Kopfband
    $renderHeaderBand($pdf, $caption, $calendarName, $LOGO_PATH,$HeaderFontSize);

    // Spaltenbreiten / Titel / Aligns
    $totalW = 190; // 10mm Ränder
    $widths = $computeWidths($columns, $totalW);
    $titles = $buildTitles($columns);
    $aligns = $buildAligns($columns);

    // Tabellenkopf mit Farbe
    $aligns = $buildAligns($columns);
    $renderTableHeader($pdf, $titles, $widths, $aligns, $HeaderBackgroundColor, $HeaderFontColor, $FontSize);

    // Keine Events?
    if (empty($events)) {
        $pdf->SetFont('Arial', '', $FontSize);
        $aligns = $buildAligns($columns);
        $pdf->SetWidths($widths);
        $pdf->SetAligns($aligns);
        $pdf->Row(array_map('pdfTxt', $titles), $FontSize);
        $pdf->Output('F', $outPath);
        echo json_encode(['ok' => true, 'file' => 'exports/' . $fileName, 'count' => 0], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Gruppiert pro Tag und rendern
    $groups = $groupByDay($events);

    // Index Datumsspalte
    $dateCol = null;
    foreach ($columns as $i => $col) {
        if (($col['kind'] ?? '') === 'builtin' && strtoupper($col['key'] ?? '') === 'DATE') {
            $dateCol = $i;
            break;
        }
    }

    foreach ($groups as $dayKey => $list) {
        // sort by start
        usort($list, fn($a, $b) => strcmp($a['start'] ?? '', $b['start'] ?? ''));
        $renderDayBlock($pdf, $columns, $widths, $aligns, $list, $dateCol);
    }

    $pdf->SetXY($pdf->GetX(), $pdf->GetY() + 3);

    // --- Footer (mehrzeilig) ---
    if (isset($FooterText) && trim($FooterText) !== '') {
        $text = str_replace(["\r\n", "\r"], "\n", (string)$FooterText);
        $pdf->SetFont('Arial', '', $FontSize);
        $pdf->SetTextColor(0, 0, 0);

        $lineH   = method_exists($pdf, 'getLineHeight') ? $pdf->getLineHeight() : 5;
        $usableW = 190;
        $lines   = max(1, $pdf->NbLines($usableW, pdfTxt($text))); // <— wichtig: pdfTxt()
        $blockH  = $lines * $lineH;

        $pdf->MultiCell(0, $lineH, pdfTxt($text), 0, 'L'); // <— wichtig: pdfTxt()
    }




    // Output
    $pdf->Output('F', $outPath);
    echo json_encode(['ok' => true, 'file' => 'exports/' . $fileName, 'count' => count($events)], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
