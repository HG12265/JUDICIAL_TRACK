<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Zero-Dependency Genuine OpenXML (.xlsx) Report Exporter
 * Uses PHP's native ZipArchive extension. Operates 100% locally offline.
 *
 * Security invariants:
 * - Every string cell uses inlineStr (preserves leading zeros & case numbers).
 * - Mitigates spreadsheet formula injection by prefixing leading
 *   =, +, -, @, \t, or \r characters with a single apostrophe (').
 * - Full UTF-8 XML escaping (supports Unicode & Tamil text natively).
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class SimpleXlsxExporter
{
    public static function sanitizeFormula(string $value): string
    {
        if ($value === '') {
            return '';
        }
        $first = $value[0];
        if ($first === '=' || $first === '+' || $first === '-' || $first === '@' || $first === "\t" || $first === "\r") {
            return "'" . $value;
        }
        return $value;
    }

    private static function xmlEsc(string $value): string
    {
        // Strip invalid XML 1.0 control chars
        $clean = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);
        return htmlspecialchars($clean, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function colLetter(int $index1Based): string
    {
        $letter = '';
        $n = $index1Based;
        while ($n > 0) {
            $rem = ($n - 1) % 26;
            $letter = chr(65 + $rem) . $letter;
            $n = intdiv($n - 1, 26);
        }
        return $letter;
    }

    /**
     * Build a genuine .xlsx binary string.
     *
     * @param array<int, string> $headers
     * @param array<int, array<int, mixed>> $rows
     * @param array<string, string> $metaLines Key-value context lines printed above the header
     */
    public static function buildBinary(
        string $title,
        array $headers,
        array $rows,
        array $metaLines = [],
        string $sheetName = 'Report'
    ): string {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('PHP ZipArchive extension is required to generate Excel reports.');
        }

        $safeSheet = substr((string) preg_replace('/[\\\\\\/\\?\\*\\[\\]:]/', ' ', $sheetName), 0, 31);
        if (trim($safeSheet) === '') {
            $safeSheet = 'Report';
        }

        $colCount = max(1, count($headers));
        $lastCol = self::colLetter($colCount);

        // Track column widths for clean readability
        $colWidths = array_fill(0, $colCount, 14);
        foreach ($headers as $ci => $h) {
            $colWidths[$ci] = max($colWidths[$ci], min(44, mb_strlen($h, 'UTF-8') + 6));
        }
        foreach ($rows as $row) {
            foreach ($headers as $ci => $_) {
                $len = mb_strlen((string) ($row[$ci] ?? ''), 'UTF-8') + 4;
                if ($len > $colWidths[$ci]) {
                    $colWidths[$ci] = min(48, $len);
                }
            }
        }

        $sheetRowsXml = '';
        $rNum = 1;

        // Title row (style 1 = Navy banner)
        $sheetRowsXml .= '<row r="' . $rNum . '" ht="26" customHeight="1">'
            . '<c r="A' . $rNum . '" s="1" t="inlineStr"><is><t>'
            . self::xmlEsc(self::sanitizeFormula('JUDICIAL TRACK — ' . $title))
            . '</t></is></c>';
        for ($c = 2; $c <= $colCount; $c++) {
            $sheetRowsXml .= '<c r="' . self::colLetter($c) . $rNum . '" s="1"/>';
        }
        $sheetRowsXml .= '</row>';
        $mergeRefs = ['A1:' . $lastCol . '1'];
        $rNum++;

        // Metadata rows (style 2 = soft ivory context)
        foreach ($metaLines as $k => $v) {
            $txt = $k . ': ' . $v;
            $sheetRowsXml .= '<row r="' . $rNum . '" ht="18" customHeight="1">'
                . '<c r="A' . $rNum . '" s="2" t="inlineStr"><is><t>'
                . self::xmlEsc(self::sanitizeFormula($txt))
                . '</t></is></c>';
            for ($c = 2; $c <= $colCount; $c++) {
                $sheetRowsXml .= '<c r="' . self::colLetter($c) . $rNum . '" s="2"/>';
            }
            $sheetRowsXml .= '</row>';
            $mergeRefs[] = 'A' . $rNum . ':' . $lastCol . $rNum;
            $rNum++;
        }

        // Blank separator row
        $rNum++;

        // Table Header row (style 3 = Navy bold header with gold bottom border)
        $headerRowNum = $rNum;
        $sheetRowsXml .= '<row r="' . $rNum . '" ht="24" customHeight="1">';
        foreach ($headers as $ci => $h) {
            $cellRef = self::colLetter($ci + 1) . $rNum;
            $sheetRowsXml .= '<c r="' . $cellRef . '" s="3" t="inlineStr"><is><t>'
                . self::xmlEsc(self::sanitizeFormula($h))
                . '</t></is></c>';
        }
        $sheetRowsXml .= '</row>';
        $rNum++;

        // Data rows (style 4 = regular bordered, style 5 = zebra subtle tint)
        $dataStartRow = $rNum;
        foreach ($rows as $idx => $row) {
            $style = ($idx % 2 === 1) ? 5 : 4;
            $sheetRowsXml .= '<row r="' . $rNum . '">';
            foreach ($headers as $ci => $_) {
                $raw = (string) ($row[$ci] ?? '');
                $cellRef = self::colLetter($ci + 1) . $rNum;
                $sheetRowsXml .= '<c r="' . $cellRef . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">'
                    . self::xmlEsc(self::sanitizeFormula($raw))
                    . '</t></is></c>';
            }
            $sheetRowsXml .= '</row>';
            $rNum++;
        }
        $lastDataRow = max($headerRowNum, $rNum - 1);

        // Totals row (style 6 = bold ivory summary)
        $sheetRowsXml .= '<row r="' . $rNum . '" ht="20" customHeight="1">'
            . '<c r="A' . $rNum . '" s="6" t="inlineStr"><is><t>'
            . self::xmlEsc('Total Records: ' . count($rows))
            . '</t></is></c>';
        for ($c = 2; $c <= $colCount; $c++) {
            $sheetRowsXml .= '<c r="' . self::colLetter($c) . $rNum . '" s="6"/>';
        }
        $sheetRowsXml .= '</row>';
        $mergeRefs[] = 'A' . $rNum . ':' . $lastCol . $rNum;

        $colsXml = '<cols>';
        foreach ($colWidths as $ci => $width) {
            $cNum = $ci + 1;
            $colsXml .= '<col min="' . $cNum . '" max="' . $cNum . '" width="' . $width . '" customWidth="1"/>';
        }
        $colsXml .= '</cols>';

        $mergesXml = '<mergeCells count="' . count($mergeRefs) . '">';
        foreach ($mergeRefs as $ref) {
            $mergesXml .= '<mergeCell ref="' . $ref . '"/>';
        }
        $mergesXml .= '</mergeCells>';

        $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0">'
            . '<pane ySplit="' . $headerRowNum . '" topLeftCell="A' . $dataStartRow . '" activePane="bottomLeft" state="frozen"/>'
            . '</sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="18"/>'
            . $colsXml
            . '<sheetData>' . $sheetRowsXml . '</sheetData>'
            . '<autoFilter ref="A' . $headerRowNum . ':' . $lastCol . $lastDataRow . '"/>'
            . $mergesXml
            . '</worksheet>';

        $stylesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="4">'
            . '<font><sz val="10"/><name val="Calibri"/><color rgb="FF14243C"/></font>'
            . '<font><b/><sz val="13"/><name val="Calibri"/><color rgb="FFFFFFFF"/></font>'
            . '<font><b/><sz val="10"/><name val="Calibri"/><color rgb="FFFFFFFF"/></font>'
            . '<font><b/><sz val="10"/><name val="Calibri"/><color rgb="FF0B1D37"/></font>'
            . '</fonts>'
            . '<fills count="5">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF0B1D37"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF8F3E7"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF4F6F9"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="3">'
            . '<border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border><left style="thin"><color rgb="FFDCE3EC"/></left><right style="thin"><color rgb="FFDCE3EC"/></right><top style="thin"><color rgb="FFDCE3EC"/></top><bottom style="thin"><color rgb="FFDCE3EC"/></bottom><diagonal/></border>'
            . '<border><left/><right/><top/><bottom style="medium"><color rgb="FFC3A15E"/></bottom><diagonal/></border>'
            . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="7">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" indent="1"/></xf>'
            . '<xf numFmtId="0" fontId="0" fillId="3" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center" indent="1"/></xf>'
            . '<xf numFmtId="0" fontId="2" fillId="2" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="0" fillId="4" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="3" fillId="3" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" indent="1"/></xf>'
            . '</cellXfs>'
            . '</styleSheet>';

        $contentTypesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>';

        $rootRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';

        $workbookXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="' . self::xmlEsc($safeSheet) . '" sheetId="1" r:id="rId1"/></sheets>'
            . '</workbook>';

        $wbRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';

        $tmpFile = tempnam(sys_get_temp_dir(), 'jt_xlsx_');
        if ($tmpFile === false) {
            throw new RuntimeException('Unable to allocate temporary file for Excel report.');
        }

        try {
            $zip = new ZipArchive();
            if ($zip->open($tmpFile, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
                throw new RuntimeException('Unable to initialise XLSX archive.');
            }
            $zip->addFromString('[Content_Types].xml', $contentTypesXml);
            $zip->addFromString('_rels/.rels', $rootRelsXml);
            $zip->addFromString('xl/workbook.xml', $workbookXml);
            $zip->addFromString('xl/_rels/workbook.xml.rels', $wbRelsXml);
            $zip->addFromString('xl/styles.xml', $stylesXml);
            $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
            $zip->close();

            $binary = file_get_contents($tmpFile);
            if ($binary === false) {
                throw new RuntimeException('Unable to read generated XLSX binary.');
            }
            return $binary;
        } finally {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }
}
