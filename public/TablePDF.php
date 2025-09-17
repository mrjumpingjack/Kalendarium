<?php
require_once 'auth.php';
require_once __DIR__ . '/lib/fpdf.php';

class TablePDF extends FPDF
{
    protected $widths = [];
    protected $aligns = [];

    function SetWidths($w)
    {
        $this->widths = $w;
    }
    function SetAligns($a)
    {
        $this->aligns = $a;
    }

    function Row($data, $lineHeight = 6, $fillColor = null)
    {
        $nb = 0;
        for ($i = 0; $i < count($data); $i++) {
            $nb = max($nb, $this->NbLines($this->widths[$i], (string) $data[$i]));
        }
        $h = $lineHeight * max(1, $nb);

        $this->CheckPageBreak($h);

        if ($fillColor) {
            [$r, $g, $b] = $fillColor;
            $this->SetFillColor($r, $g, $b);
        }

        for ($i = 0; $i < count($data); $i++) {
            $w = $this->widths[$i];
            $a = $this->aligns[$i] ?? 'L';
            $x = $this->GetX();
            $y = $this->GetY();

            // Rahmen & Füllung
            $this->Rect($x, $y, $w, $h, $fillColor ? 'DF' : 'D');
            $this->MultiCell($w, $lineHeight, (string) $data[$i], 0, $a);
            $this->SetXY($x + $w, $y);
        }
        $this->Ln($h);
    }


    function CheckPageBreak($h)
    {
        if ($this->GetY() + $h > $this->PageBreakTrigger) {
            $this->AddPage($this->CurOrientation);
        }
    }

    // Wie viele Zeilen MultiCell brauchen würde
    function NbLines($w, $txt)
    {
        $cw = &$this->CurrentFont['cw'];
        if ($w == 0)
            $w = $this->w - $this->rMargin - $this->x;
        $wmax = ($w - 2 * $this->cMargin) * 1000 / $this->FontSize;
        $s = str_replace("\r", '', (string) $txt);
        $nb = strlen($s);
        if ($nb > 0 && $s[$nb - 1] == "\n")
            $nb--;
        $sep = -1;
        $i = 0;
        $j = 0;
        $l = 0;
        $nl = 1;
        while ($i < $nb) {
            $c = $s[$i];
            if ($c == "\n") {
                $i++;
                $sep = -1;
                $j = $i;
                $l = 0;
                $nl++;
                continue;
            }
            if ($c == ' ')
                $sep = $i;
            $l += $cw[$c] ?? 0;
            if ($l > $wmax) {
                if ($sep == -1) {
                    if ($i == $j)
                        $i++;
                } else
                    $i = $sep + 1;
                $sep = -1;
                $j = $i;
                $l = 0;
                $nl++;
            } else {
                $i++;
            }
        }
        return $nl;
    }

    public function WillPageBreak($h)
    {
        return ($this->GetY() + $h) > $this->PageBreakTrigger;
    }

    protected $lineSpacingFactor = 1.2; // Standard-Zeilenabstand
    protected $cellPadding = 1.3;       // Standard-Abstand oben/unten in mm

    public function setLineSpacing($factor)
    {
        $this->lineSpacingFactor = $factor;
    }

    public function setCellPadding($padding)
    {
        $this->cellPadding = $padding;
    }

    public function getLineHeight()
    {
        return $this->FontSize * $this->lineSpacingFactor;
    }

    public function getCellPadding()
    {
        return $this->cellPadding;
    }
}


if (!class_exists('TablePDF')) {
    class TablePDF extends FPDF
    {
        protected $widths = [];
        protected $aligns = [];
        function SetWidths($w)
        {
            $this->widths = $w;
        }
        function SetAligns($a)
        {
            $this->aligns = $a;
        }
        function Row($data, $lineHeight = 6)
        {
            $nb = 0;
            for ($i = 0; $i < count($data); $i++)
                $nb = max($nb, $this->NbLines($this->widths[$i], (string) $data[$i]));
            $h = $lineHeight * max(1, $nb);
            $this->CheckPageBreak($h);
            for ($i = 0; $i < count($data); $i++) {
                $w = $this->widths[$i];
                $a = $this->aligns[$i] ?? 'L';
                $x = $this->GetX();
                $y = $this->GetY();
                $this->Rect($x, $y, $w, $h);
                $this->MultiCell($w, $lineHeight, (string) $data[$i], 0, $a);
                $this->SetXY($x + $w, $y);
            }
            $this->Ln($h);
        }
        function CheckPageBreak($h)
        {
            if ($this->GetY() + $h > $this->PageBreakTrigger)
                $this->AddPage($this->CurOrientation);
        }
        function NbLines($w, $txt)
        {
            $cw = &$this->CurrentFont['cw'];
            if ($w == 0)
                $w = $this->w - $this->rMargin - $this->x;
            $wmax = ($w - 2 * $this->cMargin) * 1000 / $this->FontSize;
            $s = str_replace("\r", '', $txt);
            $nb = strlen($s);
            if ($nb > 0 && $s[$nb - 1] == "\n")
                $nb--;
            $sep = -1;
            $i = 0;
            $j = 0;
            $l = 0;
            $nl = 1;
            while ($i < $nb) {
                $c = $s[$i];
                if ($c == "\n") {
                    $i++;
                    $sep = -1;
                    $j = $i;
                    $l = 0;
                    $nl++;
                    continue;
                }
                if ($c == ' ')
                    $sep = $i;
                $l += $cw[$c] ?? 0;
                if ($l > $wmax) {
                    if ($sep == -1) {
                        if ($i == $j)
                            $i++;
                    } else
                        $i = $sep + 1;
                    $sep = -1;
                    $j = $i;
                    $l = 0;
                    $nl++;
                } else
                    $i++;
            }
            return $nl;
        }
    }
}

// ---- FPDF Table Helper ----
if (!class_exists('FPDF')) {
    if (!is_file(FPDF_LIB)) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'FPDF missing']);
        exit;
    }
    require_once FPDF_LIB;
}
