<?php

namespace App\Services;

class SimpleXlsxWriter
{
    /**
     * Build a binary OOXML (.xlsx) workbook from an array of sheet specs.
     * Each sheet spec supports:
     * - name: string (sheet tab name, <= 31 chars)
     * - company: string (Row 1 merged title)
     * - title: string (Row 2 merged report name)
     * - period: string (Row 3 merged From..To period)
     * - headers: array<int, string> (Row 5 column headers)
     * - widths: array<int, float|int> (1-based or 0-based column widths)
     * - rows: array<int, array<int, array|string|int|float>>
     *     Cell can be scalar or ['value' => ..., 'type' => 'string'|'number', 'align' => 'left'|'center'|'right', 'url' => '...']
     * - empty_message: ?string
     */
    public static function createWorkbook(array $sheets): string
    {
        if (empty($sheets)) {
            $sheets = [['name' => 'Report', 'headers' => ['Message'], 'rows' => [[['value' => 'No data found']]]]];
        }

        $usedNames = [];
        $normalizedSheets = [];
        foreach ($sheets as $idx => $sheet) {
            $rawName = (string) ($sheet['name'] ?? ('Sheet ' . ($idx + 1)));
            $cleanName = preg_replace('/[\[\]\*\?:\/\\\\]/', '_', $rawName);
            $cleanName = trim($cleanName) ?: ('Sheet ' . ($idx + 1));
            $base = mb_substr($cleanName, 0, 28);
            $candidate = mb_substr($cleanName, 0, 31);
            $suffix = 2;
            while (in_array(strtolower($candidate), $usedNames, true)) {
                $candidate = mb_substr($base, 0, max(1, 31 - strlen(" ({$suffix})"))) . " ({$suffix})";
                $suffix++;
            }
            $usedNames[] = strtolower($candidate);
            $sheet['name'] = $candidate;
            $normalizedSheets[] = $sheet;
        }

        $files = [];
        $contentTypesOverrides = [];
        $workbookSheetsXml = '';
        $workbookRelsXml = '';

        foreach ($normalizedSheets as $i => $sheet) {
            $sheetNum = $i + 1;
            $sheetPath = "xl/worksheets/sheet{$sheetNum}.xml";
            $contentTypesOverrides[] = '<Override PartName="/' . $sheetPath . '" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $workbookSheetsXml .= '<sheet name="' . self::xmlEsc($sheet['name']) . '" sheetId="' . $sheetNum . '" r:id="rId' . $sheetNum . '"/>';
            $workbookRelsXml .= '<Relationship Id="rId' . $sheetNum . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $sheetNum . '.xml"/>';

            [$sheetXml, $sheetRelsXml] = self::buildWorksheetXml($sheet);
            $files[$sheetPath] = $sheetXml;
            if ($sheetRelsXml !== null) {
                $files["xl/worksheets/_rels/sheet{$sheetNum}.xml.rels"] = $sheetRelsXml;
            }
        }

        $stylesRelId = count($normalizedSheets) + 1;
        $workbookRelsXml .= '<Relationship Id="rId' . $stylesRelId . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        $files['[Content_Types].xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . implode('', $contentTypesOverrides)
            . '</Types>';

        $files['_rels/.rels'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';

        $files['xl/workbook.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $workbookSheetsXml . '</sheets>'
            . '</workbook>';

        $files['xl/_rels/workbook.xml.rels'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $workbookRelsXml
            . '</Relationships>';

        $files['xl/styles.xml'] = self::buildStylesXml();

        return SimpleZipWriter::createZip($files);
    }

    private static function buildWorksheetXml(array $sheet): array
    {
        $headers = array_values($sheet['headers'] ?? []);
        $colCount = max(1, count($headers));
        $lastCol = self::colLetter($colCount);
        $widths = array_values($sheet['widths'] ?? []);

        $colsXml = '<cols>';
        for ($c = 1; $c <= $colCount; $c++) {
            $w = $widths[$c - 1] ?? 18;
            $colsXml .= '<col min="' . $c . '" max="' . $c . '" width="' . $w . '" customWidth="1"/>';
        }
        $colsXml .= '</cols>';

        $rowsXml = '';
        $merges = [];

        // Row 1: Company Name
        $company = trim((string) ($sheet['company'] ?? ''));
        $rowsXml .= '<row r="1" ht="26" customHeight="1">' . self::inlineCell("A1", $company, 1) . '</row>';
        if ($colCount > 1) {
            $merges[] = '<mergeCell ref="A1:' . $lastCol . '1"/>';
        }

        // Row 2: Report Title
        $title = trim((string) ($sheet['title'] ?? ''));
        $rowsXml .= '<row r="2" ht="22" customHeight="1">' . self::inlineCell("A2", $title, 2) . '</row>';
        if ($colCount > 1) {
            $merges[] = '<mergeCell ref="A2:' . $lastCol . '2"/>';
        }

        // Row 3: Period (From .. To ..)
        $period = trim((string) ($sheet['period'] ?? ''));
        $rowsXml .= '<row r="3" ht="19" customHeight="1">' . self::inlineCell("A3", $period, 3) . '</row>';
        if ($colCount > 1) {
            $merges[] = '<mergeCell ref="A3:' . $lastCol . '3"/>';
        }

        // Row 4: Blank spacer
        $rowsXml .= '<row r="4" ht="10" customHeight="1"/>';

        // Row 5: Column Headers
        $rowsXml .= '<row r="5" ht="24" customHeight="1">';
        foreach ($headers as $cIdx => $hText) {
            $ref = self::colLetter($cIdx + 1) . '5';
            $rowsXml .= self::inlineCell($ref, (string) $hText, 4);
        }
        $rowsXml .= '</row>';

        // Data Rows starting at Row 6
        $dataRows = $sheet['rows'] ?? [];
        $hyperlinks = [];
        $relCounter = 1;
        $rowNum = 6;

        if (empty($dataRows)) {
            $emptyMsg = (string) ($sheet['empty_message'] ?? 'No records found.');
            $rowsXml .= '<row r="' . $rowNum . '" ht="26" customHeight="1">' . self::inlineCell("A{$rowNum}", $emptyMsg, 6) . '</row>';
            if ($colCount > 1) {
                $merges[] = '<mergeCell ref="A' . $rowNum . ':' . $lastCol . $rowNum . '"/>';
            }
        } else {
            foreach ($dataRows as $rData) {
                $rCells = array_values($rData);
                $maxLines = 1;
                foreach ($rCells as $cIdx => $cell) {
                    $val = is_array($cell) ? (string) ($cell['value'] ?? '') : (string) $cell;
                    $colWidth = (float) ($widths[$cIdx] ?? 18);
                    $charsPerLine = max(10, (int) floor($colWidth * 0.92));
                    $lines = 0;
                    foreach (explode("\n", $val) as $seg) {
                        $lines += max(1, (int) ceil(max(1, mb_strlen($seg)) / $charsPerLine));
                    }
                    $maxLines = max($maxLines, $lines);
                }
                $rowHeight = max(22, min(95, $maxLines * 15 + 6));

                $rowsXml .= '<row r="' . $rowNum . '" ht="' . $rowHeight . '" customHeight="1">';
                for ($cIdx = 0; $cIdx < $colCount; $cIdx++) {
                    $cell = $rCells[$cIdx] ?? '';
                    $ref = self::colLetter($cIdx + 1) . $rowNum;

                    if (is_array($cell)) {
                        $val = $cell['value'] ?? '';
                        $type = $cell['type'] ?? 'string';
                        $align = $cell['align'] ?? 'center';
                        $url = $cell['url'] ?? null;

                        if (!empty($url)) {
                            $rId = 'rId' . $relCounter++;
                            $hyperlinks[] = ['ref' => $ref, 'rId' => $rId, 'url' => (string) $url];
                            $rowsXml .= self::inlineCell($ref, (string) $val, 7);
                        } elseif ($type === 'number' && is_numeric($val)) {
                            $styleId = $align === 'left' ? 5 : 6;
                            $rowsXml .= '<c r="' . $ref . '" s="' . $styleId . '" t="n"><v>' . (0 + $val) . '</v></c>';
                        } else {
                            $styleId = $align === 'left' ? 5 : 6;
                            $rowsXml .= self::inlineCell($ref, (string) $val, $styleId);
                        }
                    } else {
                        $styleId = ($cIdx === 0) ? 5 : 6;
                        $rowsXml .= self::inlineCell($ref, (string) $cell, $styleId);
                    }
                }
                $rowsXml .= '</row>';
                $rowNum++;
            }
        }

        $mergeXml = !empty($merges) ? '<mergeCells count="' . count($merges) . '">' . implode('', $merges) . '</mergeCells>' : '';
        $hyperlinksXml = '';
        $sheetRelsXml = null;

        if (!empty($hyperlinks)) {
            $hyperlinksXml = '<hyperlinks>';
            $relsBody = '';
            foreach ($hyperlinks as $hl) {
                $hyperlinksXml .= '<hyperlink ref="' . $hl['ref'] . '" r:id="' . $hl['rId'] . '"/>';
                $relsBody .= '<Relationship Id="' . $hl['rId'] . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="' . self::xmlEsc($hl['url']) . '" TargetMode="External"/>';
            }
            $hyperlinksXml .= '</hyperlinks>';
            $sheetRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . $relsBody
                . '</Relationships>';
        }

        $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheetViews><sheetView workbookViewId="0"/></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="20"/>'
            . $colsXml
            . '<sheetData>' . $rowsXml . '</sheetData>'
            . $mergeXml
            . $hyperlinksXml
            . '</worksheet>';

        return [$sheetXml, $sheetRelsXml];
    }

    private static function buildStylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="5">'
            . '<font><sz val="11"/><color rgb="FF000000"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="14"/><color rgb="FF000000"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="12"/><color rgb="FF000000"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FF000000"/><name val="Calibri"/></font>'
            . '<font><u/><sz val="11"/><color rgb="FF0563C1"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="2">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '</fills>'
            . '<borders count="3">'
            . '<border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border>'
            . '<left style="thin"><color rgb="FF000000"/></left>'
            . '<right style="thin"><color rgb="FF000000"/></right>'
            . '<top style="thin"><color rgb="FF000000"/></top>'
            . '<bottom style="thin"><color rgb="FF000000"/></bottom>'
            . '</border>'
            . '<border>'
            . '<left style="thin"><color rgb="FFD4D4D4"/></left>'
            . '<right style="thin"><color rgb="FFD4D4D4"/></right>'
            . '<top style="thin"><color rgb="FFD4D4D4"/></top>'
            . '<bottom style="thin"><color rgb="FFD4D4D4"/></bottom>'
            . '</border>'
            . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="8">'
            // 0: default
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            // 1: Company Name (14pt Bold Center)
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            // 2: Report Title (12pt Bold Center)
            . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            // 3: Period Subtitle (11pt Regular Center)
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            // 4: Table Header (11pt Bold Center Black Border)
            . '<xf numFmtId="0" fontId="3" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
            // 5: Data Left Wrap (Grey Border)
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="2" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            // 6: Data Center Wrap (Grey Border)
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="2" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
            // 7: Hyperlink Center (Blue Underlined Grey Border)
            . '<xf numFmtId="0" fontId="4" fillId="0" borderId="2" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            . '</cellXfs>'
            . '</styleSheet>';
    }

    private static function inlineCell(string $ref, string $text, int $styleId): string
    {
        return '<c r="' . $ref . '" s="' . $styleId . '" t="inlineStr"><is><t xml:space="preserve">' . self::xmlEsc($text) . '</t></is></c>';
    }

    private static function xmlEsc(string $text): string
    {
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text) ?? '';
        return htmlspecialchars($clean, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function colLetter(int $index): string
    {
        $letter = '';
        while ($index > 0) {
            $mod = ($index - 1) % 26;
            $letter = chr(65 + $mod) . $letter;
            $index = intdiv($index - $mod - 1, 26);
        }
        return $letter;
    }
}
