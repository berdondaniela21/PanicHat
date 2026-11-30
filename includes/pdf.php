<?php
// simpleng PDF maker para sa reports, no library needed (landscape A4, Courier font)

function pdf_escape(string $s): string
{
    $s = mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
}

function text_pdf(string $title, array $lines): string
{
    $W = 842; $H = 595; $margin = 36; $lineH = 10.5; $maxChars = 158;
    $wrapped = [];
    foreach ($lines as $line) {
        while (strlen($line) > $maxChars) {
            $wrapped[] = substr($line, 0, $maxChars);
            $line = '    ' . substr($line, $maxChars);
        }
        $wrapped[] = $line;
    }
    $perPage = (int)(($H - 2 * $margin - 28) / $lineH);
    $pages = $wrapped ? array_chunk($wrapped, $perPage) : [[]];

    $objects = [null, null,  // 1 = catalog, 2 = pages (fill in natin mamaya)
        '<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>',
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>'];
    $pageIds = [];
    foreach ($pages as $n => $chunk) {
        $y = $H - $margin;
        $ops = ['BT /F2 12 Tf ' . $margin . ' ' . ($y - 12) . ' Td (' . pdf_escape($title) . ') Tj ET',
                'BT /F1 7 Tf ' . ($W - $margin - 60) . ' ' . ($margin - 14) . ' Td (Page ' . ($n + 1) . ' of ' . count($pages) . ') Tj ET',
                "BT /F1 8 Tf $lineH TL $margin " . ($y - 34) . ' Td'];
        foreach ($chunk as $line) {
            $ops[] = '(' . pdf_escape($line) . ') Tj T*';
        }
        $ops[] = 'ET';
        $stream = implode("\n", $ops);
        $objects[] = '<< /Length ' . strlen($stream) . " >>\nstream\n$stream\nendstream";
        $content = count($objects);
        $objects[] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 $W $H] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents $content 0 R >>";
        $pageIds[] = count($objects);
    }
    $objects[0] = '<< /Type /Catalog /Pages 2 0 R >>';
    $objects[1] = '<< /Type /Pages /Kids [' . implode(' ', array_map(fn($i) => "$i 0 R", $pageIds)) . '] /Count ' . count($pageIds) . ' >>';

    $out = "%PDF-1.4\n%\xe2\xe3\xcf\xd3\n";
    $offsets = [];
    foreach ($objects as $i => $obj) {
        $offsets[] = strlen($out);
        $out .= ($i + 1) . " 0 obj\n$obj\nendobj\n";
    }
    $xref = strlen($out);
    $out .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
    foreach ($offsets as $off) {
        $out .= sprintf("%010d 00000 n \n", $off);
    }
    $out .= 'trailer << /Size ' . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    return $out;
}
