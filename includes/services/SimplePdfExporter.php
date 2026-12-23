<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Zero-Dependency Print-Ready A4 PDF Report Exporter
 * Produces genuine %PDF-1.4 documents locally with zero external API calls.
 * Supports A4 portrait/landscape, navy header band, gold rule, repeating
 * column headers on every page, wrapped text cells, total count, and page numbers.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class SimplePdfExporter
{
    private static function toPdfText(string $text): string
    {
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
        if ($converted === false) {
            $converted = (string) preg_replace('/[^\x20-\x7E]/', '?', $text);
        }
        $converted = str_replace(["\r\n", "\r", "\n", "\t"], ' ', $converted);
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $converted);
    }

    /**
     * @return array<int, string>
     */
    private static function wrapText(string $text, int $maxChars): array
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', $text));
        if ($clean === '') {
            return ['—'];
        }
        $maxChars = max(6, $maxChars);
        $wrapped = wordwrap($clean, $maxChars, "\n", true);
        return explode("\n", $wrapped);
    }

    /**
     * Build a genuine print-ready A4 PDF binary.
     *
     * @param array<int, string> $headers
     * @param array<int, array<int, mixed>> $rows
     * @param array<string, string> $metaLines
     */
    public static function buildBinary(
        string $title,
        array $headers,
        array $rows,
        array $metaLines = []
    ): string {
        $colCount = max(1, count($headers));
        $landscape = $colCount >= 6;
        $pageW = $landscape ? 841.89 : 595.28;
        $pageH = $landscape ? 595.28 : 841.89;
        $marginX = 32.0;
        $usableW = $pageW - ($marginX * 2);

        $colW = $usableW / $colCount;
        $fontSize = $colCount >= 8 ? 7.0 : 8.0;
        $charWidth = $fontSize * 0.50;
        $maxCharsPerCol = max(8, (int) floor(($colW - 8) / $charWidth));
        $lineH = $fontSize + 3.5;

        $pagesContent = [];
        $currentStream = '';
        $y = $pageH - 32.0;

        $drawPageHeader = function (bool $isFirst) use (
            &$currentStream, &$y, $pageW, $pageH, $marginX, $usableW, $title, $metaLines, $headers, $colW, $fontSize
        ): void {
            // Navy brand header band (#0B1D37)
            $bandH = $isFirst ? 56.0 : 34.0;
            $currentStream .= "0.043 0.114 0.216 rg\n";
            $currentStream .= sprintf("%.2f %.2f %.2f %.2f re f\n", $marginX, $pageH - 28.0 - $bandH, $usableW, $bandH);
            // Gold accent line (#C3A15E)
            $currentStream .= "0.765 0.631 0.369 rg\n";
            $currentStream .= sprintf("%.2f %.2f %.2f 2.2 re f\n", $marginX, $pageH - 28.0 - $bandH - 2.2, $usableW);

            // Title text in white
            $currentStream .= "1 1 1 rg\n";
            $currentStream .= sprintf(
                "BT /F2 %d Tf %.2f %.2f Td (%s) Tj ET\n",
                $isFirst ? 13 : 10,
                $marginX + 12,
                $pageH - 28.0 - ($isFirst ? 24.0 : 21.0),
                self::toPdfText('JUDICIAL TRACK — Salem District Judiciary')
            );
            if ($isFirst) {
                $currentStream .= "0.91 0.82 0.60 rg\n";
                $currentStream .= sprintf(
                    "BT /F1 10 Tf %.2f %.2f Td (%s) Tj ET\n",
                    $marginX + 12,
                    $pageH - 28.0 - 42.0,
                    self::toPdfText($title)
                );
            }

            $y = $pageH - 28.0 - $bandH - 16.0;

            // Metadata block on page 1
            if ($isFirst && count($metaLines) > 0) {
                $currentStream .= "0.35 0.42 0.51 rg\n";
                foreach ($metaLines as $k => $v) {
                    $currentStream .= sprintf(
                        "BT /F1 8 Tf %.2f %.2f Td (%s) Tj ET\n",
                        $marginX,
                        $y,
                        self::toPdfText($k . ': ' . $v)
                    );
                    $y -= 11.5;
                }
                $y -= 6.0;
            }

            // Repeating table header bar
            $hdrH = 22.0;
            $currentStream .= "0.098 0.212 0.365 rg\n";
            $currentStream .= sprintf("%.2f %.2f %.2f %.2f re f\n", $marginX, $y - $hdrH, $usableW, $hdrH);
            $currentStream .= "1 1 1 rg\n";
            foreach ($headers as $ci => $h) {
                $x = $marginX + ($ci * $colW) + 4;
                $label = mb_substr($h, 0, max(8, (int) floor(($colW - 6) / ($fontSize * 0.52))), 'UTF-8');
                $currentStream .= sprintf(
                    "BT /F2 %.1f Tf %.2f %.2f Td (%s) Tj ET\n",
                    $fontSize,
                    $x,
                    $y - 14.0,
                    self::toPdfText($label)
                );
            }
            $y -= $hdrH;
        };

        $drawPageHeader(true);

        foreach ($rows as $idx => $row) {
            $wrappedCols = [];
            $maxLines = 1;
            foreach ($headers as $ci => $_) {
                $lines = self::wrapText((string) ($row[$ci] ?? ''), $maxCharsPerCol);
                $wrappedCols[$ci] = $lines;
                if (count($lines) > $maxLines) {
                    $maxLines = count($lines);
                }
            }
            $rowH = max(16.0, ($maxLines * $lineH) + 6.0);

            if (($y - $rowH) < 42.0) {
                $pagesContent[] = $currentStream;
                $currentStream = '';
                $drawPageHeader(false);
            }

            // Zebra striping
            if ($idx % 2 === 1) {
                $currentStream .= "0.957 0.965 0.976 rg\n";
                $currentStream .= sprintf("%.2f %.2f %.2f %.2f re f\n", $marginX, $y - $rowH, $usableW, $rowH);
            }

            // Bottom subtle divider
            $currentStream .= "0.86 0.89 0.93 RG 0.5 w\n";
            $currentStream .= sprintf("%.2f %.2f m %.2f %.2f l S\n", $marginX, $y - $rowH, $marginX + $usableW, $y - $rowH);

            // Cell text
            $currentStream .= "0.08 0.14 0.24 rg\n";
            foreach ($headers as $ci => $_) {
                $x = $marginX + ($ci * $colW) + 4;
                $textY = $y - $lineH - 1.5;
                foreach ($wrappedCols[$ci] as $line) {
                    $currentStream .= sprintf(
                        "BT /F1 %.1f Tf %.2f %.2f Td (%s) Tj ET\n",
                        $fontSize,
                        $x,
                        $textY,
                        self::toPdfText($line)
                    );
                    $textY -= $lineH;
                }
            }
            $y -= $rowH;
        }

        // Totals line
        if ($y < 52.0) {
            $pagesContent[] = $currentStream;
            $currentStream = '';
            $drawPageHeader(false);
        }
        $currentStream .= "0.973 0.953 0.906 rg\n";
        $currentStream .= sprintf("%.2f %.2f %.2f 20 re f\n", $marginX, $y - 24, $usableW);
        $currentStream .= "0.043 0.114 0.216 rg\n";
        $currentStream .= sprintf(
            "BT /F2 8.5 Tf %.2f %.2f Td (%s) Tj ET\n",
            $marginX + 8,
            $y - 17,
            self::toPdfText('Total Matching Records: ' . count($rows))
        );

        $pagesContent[] = $currentStream;

        // Add Page X of Y footer to each page
        $totalPages = count($pagesContent);
        foreach ($pagesContent as $pIdx => &$stream) {
            $footerText = sprintf('JUDICIAL TRACK — Salem District Judiciary | Page %d of %d', $pIdx + 1, $totalPages);
            $stream .= "0.40 0.46 0.54 rg\n";
            $stream .= sprintf(
                "BT /F1 7.5 Tf %.2f 18.0 Td (%s) Tj ET\n",
                $marginX,
                self::toPdfText($footerText)
            );
        }
        unset($stream);

        // Assemble valid PDF-1.4 objects
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $font1Id = 3; // Helvetica
        $font2Id = 4; // Helvetica-Bold
        $objects[$font1Id] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[$font2Id] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

        $pageIds = [];
        $nextId = 5;
        foreach ($pagesContent as $stream) {
            $contentId = $nextId++;
            $pageId = $nextId++;
            $pageIds[] = $pageId;

            $objects[$contentId] = sprintf(
                "<< /Length %d >>\nstream\n%s\nendstream",
                strlen($stream),
                $stream
            );
            $objects[$pageId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2f %.2f] /Resources << /Font << /F1 %d 0 R /F2 %d 0 R >> >> /Contents %d 0 R >>',
                $pageW,
                $pageH,
                $font1Id,
                $font2Id,
                $contentId
            );
        }

        $kids = implode(' ', array_map(static fn (int $id): string => $id . ' 0 R', $pageIds));
        $objects[2] = sprintf('<< /Type /Pages /Kids [%s] /Count %d >>', $kids, count($pageIds));
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
        }

        $xrefPos = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 {$count}\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }
        $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF\n";

        return $pdf;
    }
}
