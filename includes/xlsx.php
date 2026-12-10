<?php
// A real one-sheet .xlsx built with ZipArchive. Strings are written as inline text cells, never formulas,
// so a name such as =HYPERLINK(...) is shown as typed and not run by Excel.

function xlsx_text(string $s): string {
    $s = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', mb_scrub($s, 'UTF-8'));
    return htmlspecialchars(mb_substr($s, 0, 32000), ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

// $rows: arrays of int|string cells. $widths: column widths. $bold: row indexes (0-based) to print bold.
function xlsx_build(array $rows, array $widths, array $bold = []): string {
    $sheet = '';
    foreach (array_values($rows) as $r => $cells) {
        $sheet .= '<row r="' . ($r + 1) . '">';
        foreach (array_values($cells) as $c => $v) {
            $ref = chr(65 + $c) . ($r + 1);   // shortcut: columns A-Z only, widen if a report ever needs more
            $style = in_array($r, $bold, true) ? 1 : 2;
            $sheet .= is_int($v)
                ? "<c r=\"$ref\" s=\"$style\"><v>$v</v></c>"
                : "<c r=\"$ref\" s=\"$style\" t=\"inlineStr\"><is><t xml:space=\"preserve\">" . xlsx_text((string)$v) . '</t></is></c>';
        }
        $sheet .= '</row>';
    }
    $cols = '';
    foreach ($widths as $i => $w) $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . $w . '" customWidth="1"/>';

    $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $type = 'application/vnd.openxmlformats-officedocument.spreadsheetml';
    $parts = [
        '[Content_Types].xml' => "$x<Types xmlns=\"http://schemas.openxmlformats.org/package/2006/content-types\"><Default Extension=\"rels\" ContentType=\"application/vnd.openxmlformats-package.relationships+xml\"/><Default Extension=\"xml\" ContentType=\"application/xml\"/><Override PartName=\"/xl/workbook.xml\" ContentType=\"$type.sheet.main+xml\"/><Override PartName=\"/xl/worksheets/sheet1.xml\" ContentType=\"$type.worksheet+xml\"/><Override PartName=\"/xl/styles.xml\" ContentType=\"$type.styles+xml\"/></Types>",
        '_rels/.rels' => "$x<Relationships xmlns=\"http://schemas.openxmlformats.org/package/2006/relationships\"><Relationship Id=\"rId1\" Type=\"$rel/officeDocument\" Target=\"xl/workbook.xml\"/></Relationships>",
        'xl/workbook.xml' => "$x<workbook xmlns=\"$main\" xmlns:r=\"$rel\"><sheets><sheet name=\"Attendance\" sheetId=\"1\" r:id=\"rId1\"/></sheets></workbook>",
        'xl/_rels/workbook.xml.rels' => "$x<Relationships xmlns=\"http://schemas.openxmlformats.org/package/2006/relationships\"><Relationship Id=\"rId1\" Type=\"$rel/worksheet\" Target=\"worksheets/sheet1.xml\"/><Relationship Id=\"rId2\" Type=\"$rel/styles\" Target=\"styles.xml\"/></Relationships>",
        'xl/styles.xml' => "$x<styleSheet xmlns=\"$main\"><fonts count=\"2\"><font><sz val=\"11\"/><name val=\"Calibri\"/></font><font><b/><sz val=\"11\"/><name val=\"Calibri\"/></font></fonts><fills count=\"2\"><fill><patternFill patternType=\"none\"/></fill><fill><patternFill patternType=\"gray125\"/></fill></fills><borders count=\"1\"><border/></borders><cellStyleXfs count=\"1\"><xf numFmtId=\"0\" fontId=\"0\" fillId=\"0\" borderId=\"0\"/></cellStyleXfs><cellXfs count=\"3\"><xf xfId=\"0\"/><xf xfId=\"0\" fontId=\"1\" applyFont=\"1\"/><xf xfId=\"0\" applyAlignment=\"1\"><alignment vertical=\"top\" wrapText=\"1\"/></xf></cellXfs><cellStyles count=\"1\"><cellStyle name=\"Normal\" xfId=\"0\" builtinId=\"0\"/></cellStyles></styleSheet>",
        'xl/worksheets/sheet1.xml' => "$x<worksheet xmlns=\"$main\"><cols>$cols</cols><sheetData>$sheet</sheetData></worksheet>",
    ];
    $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Could not create the Excel file.');
    foreach ($parts as $name => $content) $zip->addFromString($name, $content);
    $zip->close();
    $bytes = file_get_contents($tmp);
    unlink($tmp);
    return $bytes;
}
