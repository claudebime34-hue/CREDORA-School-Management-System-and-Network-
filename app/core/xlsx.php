<?php
/**
 * Minimal Excel (.xlsx) writer and reader, no external library: an .xlsx file is a zip of XML parts.
 * Writer: several sheets, a bold coloured header row, column widths, a frozen header, inline strings.
 * Reader: the first sheet (or a named one) as rows of strings; Excel times (fractions of a day) become HH:MM.
 */

function xlsx_col(int $i): string
{
    $s = '';
    for ($i++; $i > 0; $i = intdiv($i - 1, 26)) $s = chr(65 + ($i - 1) % 26) . $s;
    return $s;
}

/** $sheets = [['name' => 'Teachers', 'rows' => [[...], ...], 'widths' => [30, 40, ...], 'header' => true], ...] → file bytes */
function xlsx_write(array $sheets): string
{
    $x = fn($s) => htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
    $z = new ZipArchive();
    $z->open($tmp, ZipArchive::OVERWRITE);
    $n = count($sheets);
    $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
    $wb = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
    $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
    foreach (array_values($sheets) as $i => $sh) {
        $k = $i + 1;
        $ct .= '<Override PartName="/xl/worksheets/sheet' . $k . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $wb .= '<sheet name="' . $x(mb_substr($sh['name'], 0, 31)) . '" sheetId="' . $k . '" r:id="rId' . $k . '"/>';
        $rels .= '<Relationship Id="rId' . $k . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $k . '.xml"/>';
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
        if (!empty($sh['header'])) $xml .= '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>';
        if (!empty($sh['widths'])) { $xml .= '<cols>'; foreach ($sh['widths'] as $c => $w) $xml .= '<col min="' . ($c + 1) . '" max="' . ($c + 1) . '" width="' . (float)$w . '" customWidth="1"/>'; $xml .= '</cols>'; }
        $xml .= '<sheetData>';
        foreach (array_values($sh['rows']) as $r => $row) {
            $xml .= '<row r="' . ($r + 1) . '">';
            foreach (array_values($row) as $c => $v) {
                if ($v === null || $v === '') continue;
                $style = ($r === 0 && !empty($sh['header'])) ? ' s="1"' : ' s="2"';
                $xml .= '<c r="' . xlsx_col($c) . ($r + 1) . '" t="inlineStr"' . $style . '><is><t xml:space="preserve">' . $x($v) . '</t></is></c>';
            }
            $xml .= '</row>';
        }
        $xml .= '</sheetData></worksheet>';
        $z->addFromString('xl/worksheets/sheet' . $k . '.xml', $xml);
    }
    $rels .= '<Relationship Id="rId' . ($n + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
    $z->addFromString('[Content_Types].xml', $ct . '</Types>');
    $z->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $z->addFromString('xl/workbook.xml', $wb . '</sheets></workbook>');
    $z->addFromString('xl/_rels/workbook.xml.rels', $rels);
    // Styles: 0 default · 1 header (bold white on indigo) · 2 body (top-aligned, wrapped)
    $z->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF3B3FD8"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf><xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf></cellXfs></styleSheet>');
    $z->close();
    $bytes = (string) file_get_contents($tmp);
    @unlink($tmp);
    return $bytes;
}

/** Rows of the first sheet (or the sheet called $sheetName) as arrays of trimmed strings. Throws on a file that is not .xlsx. */
function xlsx_read(string $path, string $sheetName = ''): array
{
    $z = new ZipArchive();
    if ($z->open($path) !== true) throw new RuntimeException(t('This file is not a valid Excel (.xlsx) file.'));
    $load = function (string $name) use ($z) { $s = $z->getFromName($name); return $s === false ? null : @simplexml_load_string($s, 'SimpleXMLElement', LIBXML_NONET); };
    $wb = $load('xl/workbook.xml');
    $rels = $load('xl/_rels/workbook.xml.rels');
    if (!$wb || !$rels) { $z->close(); throw new RuntimeException(t('This file is not a valid Excel (.xlsx) file.')); }
    $target = null;
    $relId = null;
    foreach ($wb->sheets->sheet as $s) {
        $rid = (string) $s->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        if ($relId === null || ($sheetName !== '' && strcasecmp((string)$s['name'], $sheetName) === 0)) $relId = $rid;
        if ($sheetName !== '' && strcasecmp((string)$s['name'], $sheetName) === 0) break;
    }
    foreach ($rels->Relationship as $r) if ((string)$r['Id'] === $relId) $target = 'xl/' . ltrim(preg_replace('#^/?xl/#', '', (string)$r['Target']), '/');
    $shared = [];
    if ($ss = $load('xl/sharedStrings.xml')) foreach ($ss->si as $si) { $t = ''; if (isset($si->t)) $t = (string)$si->t; else foreach ($si->r as $run) $t .= (string)$run->t; $shared[] = $t; }
    $sheet = $target ? $load($target) : null;
    $z->close();
    if (!$sheet) throw new RuntimeException(t('This file is not a valid Excel (.xlsx) file.'));
    $rows = [];
    foreach ($sheet->sheetData->row as $row) {
        $out = [];
        foreach ($row->c as $c) {
            $ref = (string)$c['r'];
            $col = 0;
            foreach (str_split(preg_replace('/\d/', '', $ref)) as $ch) $col = $col * 26 + (ord($ch) - 64);
            $type = (string)$c['t'];
            $v = $type === 's' ? ($shared[(int)$c->v] ?? '') : ($type === 'inlineStr' ? (string)($c->is->t ?? '') : (string)$c->v);
            // A time typed in Excel is stored as a fraction of a day
            if ($type === '' && is_numeric($v) && (float)$v > 0 && (float)$v < 1) { $m = (int) round((float)$v * 1440); $v = sprintf('%02d:%02d', intdiv($m, 60), $m % 60); }
            $out[max(0, $col - 1)] = trim($v);
        }
        if ($out) { $max = max(array_keys($out)); $rows[] = array_map(fn($i) => $out[$i] ?? '', range(0, $max)); }
    }
    return $rows;
}

/** Rows of a CSV file (comma or semicolon, as Excel saves it in French settings). */
function csv_read(string $path): array
{
    $raw = (string) file_get_contents($path);
    $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
    if (!mb_check_encoding($raw, 'UTF-8')) $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
    $first = strtok($raw, "\n");
    $sep = substr_count((string)$first, ';') > substr_count((string)$first, ',') ? ';' : ',';
    $rows = [];
    $fh = fopen('php://temp', 'r+');
    fwrite($fh, $raw);
    rewind($fh);
    while (($r = fgetcsv($fh, 0, $sep, '"', '')) !== false) $rows[] = array_map('trim', $r);
    fclose($fh);
    return $rows;
}
