<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Dependency-free exports (CSV / PDF / XLSX) for admin reports.
 *
 * Plain PHP 8.1+ only: no extensions are required. The PDF writer emits a
 * hand-built PDF 1.4 file with a correct cross-reference table, and the XLSX
 * writer builds a real Office Open XML workbook inside a hand-built
 * stored-method (uncompressed) ZIP archive with CRC-32 checksums, so exports
 * work even on minimal shared hosting where optional extensions are absent.
 *
 * Rows are arrays of scalar values (string|int|float|null). Associative rows
 * are read in their natural order; missing cells become empty and surplus
 * cells beyond the header count are dropped in PDF/XLSX (CSV keeps rows
 * exactly as given).
 */
final class ExportService
{
    /* ------------------------------------------------------------------ CSV */

    /**
     * CSV with a UTF-8 BOM (so Excel opens accented/Urdu text correctly),
     * RFC 4180 quoting and CRLF line endings.
     *
     * @param array<int, mixed> $headers
     * @param array<int, array<int|string, mixed>> $rows
     */
    public static function csv(array $headers, array $rows): string
    {
        $out = "\xEF\xBB\xBF";
        if ($headers !== []) {
            $out .= self::csvLine(array_values($headers));
        }
        foreach ($rows as $row) {
            $out .= self::csvLine(is_array($row) ? array_values($row) : [$row]);
        }
        return $out;
    }

    /** @param array<int, mixed> $cells */
    private static function csvLine(array $cells): string
    {
        $fields = [];
        foreach ($cells as $cell) {
            $value = self::displayValue($cell);
            if (preg_match('/[",\r\n]/', $value) === 1
                || str_starts_with($value, ' ')
                || str_ends_with($value, ' ')) {
                $value = '"' . str_replace('"', '""', $value) . '"';
            }
            $fields[] = $value;
        }
        return implode(',', $fields) . "\r\n";
    }

    /* ------------------------------------------------------------------ PDF */

    /**
     * A valid multi-page PDF 1.4 document: A4 (landscape when there are six
     * or more columns), title/subtitle on the first page, the table header
     * repeated on every page, wrapped cell text and "Page X of Y" footers.
     * Text is converted to WinAnsi (CP1252); characters outside that set are
     * transliterated where a sensible Latin equivalent exists and otherwise
     * replaced with '?', because the built-in Helvetica font cannot draw them.
     *
     * @param array<int, mixed> $headers
     * @param array<int, array<int|string, mixed>> $rows
     */
    public static function pdf(string $title, array $headers, array $rows, string $subtitle = ''): string
    {
        $headerList = array_values($headers);
        $hasHeader = $headerList !== [];
        $rowList = [];
        foreach ($rows as $row) {
            $rowList[] = is_array($row) ? array_values($row) : [$row];
        }

        $columns = count($headerList);
        if ($columns === 0) {
            foreach ($rowList as $row) {
                $columns = max($columns, count($row));
            }
        }

        $landscape = $columns >= 6;
        $pageWidth = $landscape ? 841.89 : 595.28;
        $pageHeight = $landscape ? 595.28 : 841.89;
        $margin = 36.0;
        $availableWidth = $pageWidth - (2 * $margin);
        $footerReserve = 26.0;

        $titleText = self::toWinAnsi(trim($title) !== '' ? trim($title) : 'Report');
        $subtitleText = self::toWinAnsi(trim($subtitle));

        $fontSize = 8.5;
        $lineHeight = 10.5;
        $colWidths = $columns > 0
            ? self::pdfColumnWidths($headerList, $rowList, $columns, $availableWidth)
            : [];

        // Pre-wrap every cell so pagination knows each row's height.
        $headerCells = [];
        $headerHeight = 0.0;
        if ($hasHeader && $columns > 0) {
            $maxLines = 1;
            for ($c = 0; $c < $columns; $c++) {
                $lines = self::wrapText(
                    self::toWinAnsi(self::displayValue($headerList[$c] ?? null)),
                    $colWidths[$c] - 8.0,
                    $fontSize,
                    true,
                    3
                );
                $headerCells[] = $lines;
                $maxLines = max($maxLines, count($lines));
            }
            $headerHeight = max(18.0, ($maxLines * $lineHeight) + 7.0);
        }

        $preparedRows = [];
        foreach ($rowList as $row) {
            if ($columns === 0) {
                break;
            }
            $cells = [];
            $maxLines = 1;
            for ($c = 0; $c < $columns; $c++) {
                $value = $row[$c] ?? null;
                $lines = self::wrapText(
                    self::toWinAnsi(self::displayValue($value)),
                    $colWidths[$c] - 8.0,
                    $fontSize,
                    false,
                    12
                );
                $cells[] = ['lines' => $lines, 'numeric' => is_int($value) || is_float($value)];
                $maxLines = max($maxLines, count($lines));
            }
            $preparedRows[] = [
                'cells' => $cells,
                'height' => max(16.0, ($maxLines * $lineHeight) + 6.0),
            ];
        }

        // Title block height (first page only).
        $titleLines = self::wrapText($titleText, $availableWidth, 16.0, true, 2);
        $subtitleLines = $subtitleText !== ''
            ? self::wrapText($subtitleText, $availableWidth, 10.0, false, 2)
            : [];
        $titleBlockHeight = (count($titleLines) * 20.0)
            + ($subtitleLines !== [] ? (count($subtitleLines) * 13.0) + 2.0 : 0.0)
            + 12.0;

        // Paginate: each page is a list of prepared-row indexes.
        $pages = [];
        $current = [];
        $isFirstPage = true;
        $yTop = $pageHeight - $margin - $titleBlockHeight;
        $yBottom = $margin + $footerReserve;
        $cursor = $yTop - $headerHeight;

        if ($preparedRows === []) {
            $pages[] = [];
        } else {
            foreach ($preparedRows as $index => $prepared) {
                if ($prepared['height'] > ($cursor - $yBottom) && $current !== []) {
                    $pages[] = $current;
                    $current = [];
                    $isFirstPage = false;
                    $yTop = $pageHeight - $margin;
                    $cursor = $yTop - $headerHeight;
                }
                // A single row taller than a fresh page is drawn anyway (its
                // cell text is already capped) rather than looping forever.
                $current[] = $index;
                $cursor -= $prepared['height'];
            }
            $pages[] = $current;
        }

        $totalPages = count($pages);
        $contents = [];
        foreach ($pages as $pageIndex => $rowIndexes) {
            $contents[] = self::pdfPageContent(
                $pageIndex === 0,
                $titleLines,
                $subtitleLines,
                $headerCells,
                $headerHeight,
                $rowIndexes,
                $preparedRows,
                $colWidths,
                $pageWidth,
                $pageHeight,
                $margin,
                $footerReserve,
                $fontSize,
                $lineHeight,
                $pageIndex + 1,
                $totalPages,
                $titleText
            );
        }

        return self::assemblePdf($contents, $pageWidth, $pageHeight, trim($title) !== '' ? trim($title) : 'Report');
    }

    /**
     * Column widths proportional to the longest sampled content, scaled to
     * fill the printable width exactly.
     *
     * @param array<int, mixed> $headers
     * @param array<int, array<int, mixed>> $rows
     * @return array<int, float>
     */
    private static function pdfColumnWidths(array $headers, array $rows, int $columns, float $availableWidth): array
    {
        $desired = [];
        for ($c = 0; $c < $columns; $c++) {
            $longest = self::textLength(self::displayValue($headers[$c] ?? null));
            $sampled = 0;
            foreach ($rows as $row) {
                if (++$sampled > 500) {
                    break;
                }
                $longest = max($longest, self::textLength(self::displayValue($row[$c] ?? null)));
            }
            $desired[] = max(42.0, min(190.0, (min($longest, 42) * 4.6) + 12.0));
        }
        $total = array_sum($desired);
        $widths = [];
        foreach ($desired as $width) {
            $widths[] = $availableWidth * ($width / $total);
        }
        return $widths;
    }

    /**
     * @param array<int, string> $titleLines
     * @param array<int, string> $subtitleLines
     * @param array<int, array<int, string>> $headerCells
     * @param array<int, int> $rowIndexes
     * @param array<int, array{cells: array<int, array{lines: array<int, string>, numeric: bool}>, height: float}> $preparedRows
     * @param array<int, float> $colWidths
     */
    private static function pdfPageContent(
        bool $isFirstPage,
        array $titleLines,
        array $subtitleLines,
        array $headerCells,
        float $headerHeight,
        array $rowIndexes,
        array $preparedRows,
        array $colWidths,
        float $pageWidth,
        float $pageHeight,
        float $margin,
        float $footerReserve,
        float $fontSize,
        float $lineHeight,
        int $pageNumber,
        int $totalPages,
        string $titleText
    ): string {
        $ops = [];
        $y = $pageHeight - $margin;

        if ($isFirstPage) {
            foreach ($titleLines as $line) {
                $y -= 16.0;
                $ops[] = self::pdfText($margin, $y, $line, 16.0, true, [0.09, 0.16, 0.13]);
                $y -= 4.0;
            }
            foreach ($subtitleLines as $line) {
                $y -= 10.0;
                $ops[] = self::pdfText($margin, $y, $line, 10.0, false, [0.38, 0.42, 0.40]);
                $y -= 3.0;
            }
            $y -= 8.0;
            $ops[] = self::pdfLine($margin, $y, $pageWidth - $margin, $y, [0.72, 0.62, 0.35], 1.4);
            $y -= 4.0;
        }

        $tableLeft = $margin;
        $tableWidth = array_sum($colWidths);
        $tableTop = $y;

        if ($colWidths === []) {
            $ops[] = self::pdfText($margin, $y - 14.0, 'No records.', 10.0, false, [0.38, 0.42, 0.40]);
        } else {
            // Header band, repeated on every page.
            if ($headerCells !== []) {
                $ops[] = self::pdfRect($tableLeft, $y - $headerHeight, $tableWidth, $headerHeight, [0.10, 0.32, 0.24]);
                $x = $tableLeft;
                foreach ($headerCells as $c => $lines) {
                    foreach ($lines as $i => $line) {
                        $baseline = $y - 4.0 - $fontSize - ($i * $lineHeight);
                        $ops[] = self::pdfText($x + 4.0, $baseline, $line, $fontSize, true, [1.0, 1.0, 1.0]);
                    }
                    $x += $colWidths[$c];
                }
                $y -= $headerHeight;
            }

            if ($rowIndexes === []) {
                $rowHeight = 20.0;
                $ops[] = self::pdfRect($tableLeft, $y - $rowHeight, $tableWidth, $rowHeight, [0.97, 0.97, 0.96]);
                $ops[] = self::pdfText(
                    $tableLeft + 4.0,
                    $y - 4.0 - $fontSize,
                    'No records.',
                    $fontSize,
                    false,
                    [0.38, 0.42, 0.40]
                );
                $y -= $rowHeight;
            }

            foreach ($rowIndexes as $position => $rowIndex) {
                $row = $preparedRows[$rowIndex];
                $rowHeight = $row['height'];
                if ($position % 2 === 1) {
                    $ops[] = self::pdfRect($tableLeft, $y - $rowHeight, $tableWidth, $rowHeight, [0.955, 0.965, 0.955]);
                }
                $x = $tableLeft;
                foreach ($row['cells'] as $c => $cell) {
                    foreach ($cell['lines'] as $i => $line) {
                        if ($line === '') {
                            continue;
                        }
                        $baseline = $y - 3.5 - $fontSize - ($i * $lineHeight);
                        if ($cell['numeric']) {
                            $textX = $x + $colWidths[$c] - 4.0 - self::textWidth($line, $fontSize, false);
                        } else {
                            $textX = $x + 4.0;
                        }
                        $ops[] = self::pdfText($textX, $baseline, $line, $fontSize, false, [0.13, 0.15, 0.14]);
                    }
                    $x += $colWidths[$c];
                }
                $y -= $rowHeight;
                $ops[] = self::pdfLine($tableLeft, $y, $tableLeft + $tableWidth, $y, [0.86, 0.88, 0.86], 0.5);
            }

            // Table outline and column separators.
            $ops[] = self::pdfStrokeRect($tableLeft, $y, $tableWidth, $tableTop - $y, [0.62, 0.66, 0.63], 0.7);
            $x = $tableLeft;
            $lastColumn = count($colWidths) - 1;
            foreach ($colWidths as $c => $width) {
                $x += $width;
                if ($c !== $lastColumn) {
                    $ops[] = self::pdfLine($x, $tableTop, $x, $y, [0.86, 0.88, 0.86], 0.5);
                }
            }
        }

        // Footer: short title on the left, page number on the right.
        $footerY = $margin - 6.0;
        $ops[] = self::pdfLine($margin, $margin + 8.0, $pageWidth - $margin, $margin + 8.0, [0.86, 0.88, 0.86], 0.5);
        $footerTitle = $titleText;
        while ($footerTitle !== '' && self::textWidth($footerTitle, 8.0, false) > ($pageWidth / 2)) {
            $footerTitle = substr($footerTitle, 0, -1);
        }
        if ($footerTitle !== '') {
            $ops[] = self::pdfText($margin, $footerY, $footerTitle, 8.0, false, [0.45, 0.48, 0.46]);
        }
        $pageLabel = 'Page ' . $pageNumber . ' of ' . $totalPages;
        $ops[] = self::pdfText(
            $pageWidth - $margin - self::textWidth($pageLabel, 8.0, false),
            $footerY,
            $pageLabel,
            8.0,
            false,
            [0.45, 0.48, 0.46]
        );

        return implode("\n", $ops) . "\n";
    }

    /**
     * @param array<int, string> $contents One content stream per page.
     */
    private static function assemblePdf(array $contents, float $pageWidth, float $pageHeight, string $title): string
    {
        // Object map: 1 catalog, 2 pages, 3 regular font, 4 bold font,
        // 5 info, then (page, content) pairs from 6 onwards.
        $pageObjectIds = [];
        $nextId = 6;
        foreach ($contents as $ignored) {
            $pageObjectIds[] = $nextId;
            $nextId += 2;
        }

        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = implode(' ', array_map(static fn (int $id): string => $id . ' 0 R', $pageObjectIds));
        $objects[2] = '<< /Type /Pages /Kids [' . $kids . '] /Count ' . count($contents) . ' >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $objects[5] = '<< /Title ' . self::pdfMetadataString($title)
            . ' /Producer (Order Karo) /Creator (Order Karo) >>';

        foreach ($contents as $i => $content) {
            $pageId = $pageObjectIds[$i];
            $contentId = $pageId + 1;
            $objects[$pageId] = '<< /Type /Page /Parent 2 0 R'
                . ' /MediaBox [0 0 ' . self::pdfNumber($pageWidth) . ' ' . self::pdfNumber($pageHeight) . ']'
                . ' /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >>'
                . ' /Contents ' . $contentId . ' 0 R >>';
            $objects[$contentId] = '<< /Length ' . strlen($content) . " >>\nstream\n"
                . $content . 'endstream';
        }

        ksort($objects);
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $size = max(array_keys($objects)) + 1;
        $pdf .= "xref\n0 " . $size . "\n";
        $pdf .= "0000000000 65535 f \n";
        for ($id = 1; $id < $size; $id++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id] ?? 0);
        }
        $pdf .= "trailer\n<< /Size " . $size . " /Root 1 0 R /Info 5 0 R >>\n"
            . "startxref\n" . $xrefOffset . "\n%%EOF\n";

        return $pdf;
    }

    /** @param array{0: float, 1: float, 2: float} $rgb */
    private static function pdfText(float $x, float $y, string $text, float $size, bool $bold, array $rgb): string
    {
        return 'BT /' . ($bold ? 'F2' : 'F1') . ' ' . self::pdfNumber($size) . ' Tf '
            . self::pdfColor($rgb) . ' rg '
            . self::pdfNumber($x) . ' ' . self::pdfNumber($y) . ' Td '
            . self::pdfString($text) . ' Tj ET';
    }

    /** @param array{0: float, 1: float, 2: float} $rgb */
    private static function pdfRect(float $x, float $y, float $w, float $h, array $rgb): string
    {
        return self::pdfColor($rgb) . ' rg '
            . self::pdfNumber($x) . ' ' . self::pdfNumber($y) . ' '
            . self::pdfNumber($w) . ' ' . self::pdfNumber($h) . ' re f';
    }

    /** @param array{0: float, 1: float, 2: float} $rgb */
    private static function pdfStrokeRect(float $x, float $y, float $w, float $h, array $rgb, float $width): string
    {
        return self::pdfColor($rgb) . ' RG ' . self::pdfNumber($width) . ' w '
            . self::pdfNumber($x) . ' ' . self::pdfNumber($y) . ' '
            . self::pdfNumber($w) . ' ' . self::pdfNumber($h) . ' re S';
    }

    /** @param array{0: float, 1: float, 2: float} $rgb */
    private static function pdfLine(float $x1, float $y1, float $x2, float $y2, array $rgb, float $width): string
    {
        return self::pdfColor($rgb) . ' RG ' . self::pdfNumber($width) . ' w '
            . self::pdfNumber($x1) . ' ' . self::pdfNumber($y1) . ' m '
            . self::pdfNumber($x2) . ' ' . self::pdfNumber($y2) . ' l S';
    }

    /** @param array{0: float, 1: float, 2: float} $rgb */
    private static function pdfColor(array $rgb): string
    {
        return self::pdfNumber($rgb[0]) . ' ' . self::pdfNumber($rgb[1]) . ' ' . self::pdfNumber($rgb[2]);
    }

    private static function pdfNumber(float $value): string
    {
        $formatted = sprintf('%.2F', $value);
        if (str_contains($formatted, '.')) {
            $formatted = rtrim(rtrim($formatted, '0'), '.');
        }
        return $formatted === '-0' ? '0' : $formatted;
    }

    /** Escapes a WinAnsi byte string as a PDF literal string. */
    private static function pdfString(string $text): string
    {
        $escaped = '';
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            $code = ord($char);
            if ($char === '\\' || $char === '(' || $char === ')') {
                $escaped .= '\\' . $char;
            } elseif ($code < 32 || $code > 126) {
                $escaped .= sprintf('\\%03o', $code);
            } else {
                $escaped .= $char;
            }
        }
        return '(' . $escaped . ')';
    }

    /**
     * Document-info strings use UTF-16BE with a BOM (a plain literal string
     * would be read as PDFDocEncoding and mangle characters like an em dash).
     */
    private static function pdfMetadataString(string $utf8): string
    {
        $hex = 'FEFF';
        $length = strlen($utf8);
        $i = 0;
        while ($i < $length) {
            $byte = ord($utf8[$i]);
            if ($byte < 0x80) {
                $codePoint = $byte;
                $i++;
            } elseif (($byte & 0xE0) === 0xC0 && $i + 1 < $length) {
                $codePoint = (($byte & 0x1F) << 6) | (ord($utf8[$i + 1]) & 0x3F);
                $i += 2;
            } elseif (($byte & 0xF0) === 0xE0 && $i + 2 < $length) {
                $codePoint = (($byte & 0x0F) << 12)
                    | ((ord($utf8[$i + 1]) & 0x3F) << 6)
                    | (ord($utf8[$i + 2]) & 0x3F);
                $i += 3;
            } elseif (($byte & 0xF8) === 0xF0 && $i + 3 < $length) {
                $codePoint = (($byte & 0x07) << 18)
                    | ((ord($utf8[$i + 1]) & 0x3F) << 12)
                    | ((ord($utf8[$i + 2]) & 0x3F) << 6)
                    | (ord($utf8[$i + 3]) & 0x3F);
                $i += 4;
            } else {
                $i++;
                continue;
            }
            if ($codePoint < 0x20) {
                $codePoint = 0x20;
            }
            if ($codePoint > 0xFFFF) {
                $codePoint -= 0x10000;
                $hex .= sprintf('%04X%04X', 0xD800 + ($codePoint >> 10), 0xDC00 + ($codePoint & 0x3FF));
            } else {
                $hex .= sprintf('%04X', $codePoint);
            }
        }
        return '<' . $hex . '>';
    }

    /**
     * Word-wraps a WinAnsi byte string to a pixel width, breaking over-long
     * words and capping the number of lines with an ellipsis.
     *
     * @return array<int, string> Always at least one (possibly empty) line.
     */
    private static function wrapText(string $text, float $maxWidth, float $fontSize, bool $bold, int $maxLines): array
    {
        $maxWidth = max(10.0, $maxWidth);
        $lines = [];
        $paragraphs = explode("\n", str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $text));
        foreach ($paragraphs as $paragraph) {
            $words = array_values(array_filter(
                explode(' ', $paragraph),
                static fn (string $word): bool => $word !== ''
            ));
            if ($words === []) {
                $lines[] = '';
                continue;
            }
            $line = '';
            foreach ($words as $word) {
                // Break a single word that is wider than the whole column.
                while (self::textWidth($word, $fontSize, $bold) > $maxWidth && strlen($word) > 1) {
                    $fit = 1;
                    while ($fit < strlen($word)
                        && self::textWidth(substr($word, 0, $fit + 1), $fontSize, $bold) <= $maxWidth) {
                        $fit++;
                    }
                    if ($line !== '') {
                        $lines[] = $line;
                        $line = '';
                    }
                    $lines[] = substr($word, 0, $fit);
                    $word = substr($word, $fit);
                }
                $candidate = $line === '' ? $word : $line . ' ' . $word;
                if (self::textWidth($candidate, $fontSize, $bold) <= $maxWidth || $line === '') {
                    $line = $candidate;
                } else {
                    $lines[] = $line;
                    $line = $word;
                }
            }
            $lines[] = $line;
        }

        // Drop trailing blank lines created by trailing newlines.
        while (count($lines) > 1 && end($lines) === '') {
            array_pop($lines);
        }
        if ($lines === []) {
            $lines = [''];
        }

        if (count($lines) > $maxLines) {
            $lines = array_slice($lines, 0, $maxLines);
            $last = rtrim($lines[$maxLines - 1]);
            while ($last !== '' && self::textWidth($last . '...', $fontSize, $bold) > $maxWidth) {
                $last = substr($last, 0, -1);
            }
            $lines[$maxLines - 1] = $last . '...';
        }
        return $lines;
    }

    /** Approximate Helvetica advance width of a WinAnsi byte string. */
    private static function textWidth(string $text, float $fontSize, bool $bold): float
    {
        static $narrow = " iIlj.,:;'!|()[]";
        static $wide = 'mwMW@%';
        $units = 0.0;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            $code = ord($char);
            if (str_contains($narrow, $char)) {
                $units += 0.278;
            } elseif (str_contains($wide, $char)) {
                $units += ($char === 'W' || $char === '@') ? 0.944 : 0.833;
            } elseif ($code >= 48 && $code <= 57) {
                $units += 0.556; // digits are tabular in Helvetica
            } elseif ($code >= 65 && $code <= 90) {
                $units += 0.667;
            } elseif ($char === '-' || $char === '/' || $char === '\\') {
                $units += 0.333;
            } else {
                $units += 0.50;
            }
        }
        return $units * $fontSize * ($bold ? 1.04 : 1.0);
    }

    /**
     * Converts UTF-8 text to WinAnsi (CP1252) bytes for the PDF font.
     * Latin accents are preserved, common symbols are transliterated, and
     * anything else (Urdu/Arabic/CJK/emoji, combining marks aside) becomes
     * '?' rather than corrupting the document.
     */
    private static function toWinAnsi(string $text): string
    {
        static $cp1252 = [
            0x20AC => 0x80, 0x201A => 0x82, 0x0192 => 0x83, 0x201E => 0x84,
            0x2026 => 0x85, 0x2020 => 0x86, 0x2021 => 0x87, 0x02C6 => 0x88,
            0x2030 => 0x89, 0x0160 => 0x8A, 0x2039 => 0x8B, 0x0152 => 0x8C,
            0x017D => 0x8E, 0x2018 => 0x91, 0x2019 => 0x92, 0x201C => 0x93,
            0x201D => 0x94, 0x2022 => 0x95, 0x2013 => 0x96, 0x2014 => 0x97,
            0x02DC => 0x98, 0x2122 => 0x99, 0x0161 => 0x9A, 0x203A => 0x9B,
            0x0153 => 0x9C, 0x017E => 0x9E, 0x0178 => 0x9F,
        ];
        static $transliterate = [
            0x0100 => 'A', 0x0101 => 'a', 0x0102 => 'A', 0x0103 => 'a',
            0x0104 => 'A', 0x0105 => 'a', 0x0106 => 'C', 0x0107 => 'c',
            0x0108 => 'C', 0x0109 => 'c', 0x010A => 'C', 0x010B => 'c',
            0x010C => 'C', 0x010D => 'c', 0x010E => 'D', 0x010F => 'd',
            0x0110 => 'D', 0x0111 => 'd', 0x0112 => 'E', 0x0113 => 'e',
            0x0114 => 'E', 0x0115 => 'e', 0x0116 => 'E', 0x0117 => 'e',
            0x0118 => 'E', 0x0119 => 'e', 0x011A => 'E', 0x011B => 'e',
            0x011C => 'G', 0x011D => 'g', 0x011E => 'G', 0x011F => 'g',
            0x0120 => 'G', 0x0121 => 'g', 0x0122 => 'G', 0x0123 => 'g',
            0x0124 => 'H', 0x0125 => 'h', 0x0126 => 'H', 0x0127 => 'h',
            0x0128 => 'I', 0x0129 => 'i', 0x012A => 'I', 0x012B => 'i',
            0x012C => 'I', 0x012D => 'i', 0x012E => 'I', 0x012F => 'i',
            0x0130 => 'I', 0x0131 => 'i', 0x0132 => 'IJ', 0x0133 => 'ij',
            0x0134 => 'J', 0x0135 => 'j', 0x0136 => 'K', 0x0137 => 'k',
            0x0139 => 'L', 0x013A => 'l', 0x013B => 'L', 0x013C => 'l',
            0x013D => 'L', 0x013E => 'l', 0x013F => 'L', 0x0140 => 'l',
            0x0141 => 'L', 0x0142 => 'l', 0x0143 => 'N', 0x0144 => 'n',
            0x0145 => 'N', 0x0146 => 'n', 0x0147 => 'N', 0x0148 => 'n',
            0x014A => 'N', 0x014B => 'n', 0x014C => 'O', 0x014D => 'o',
            0x014E => 'O', 0x014F => 'o', 0x0150 => 'O', 0x0151 => 'o',
            0x0154 => 'R', 0x0155 => 'r', 0x0156 => 'R', 0x0157 => 'r',
            0x0158 => 'R', 0x0159 => 'r', 0x015A => 'S', 0x015B => 's',
            0x015C => 'S', 0x015D => 's', 0x015E => 'S', 0x015F => 's',
            0x0162 => 'T', 0x0163 => 't', 0x0164 => 'T', 0x0165 => 't',
            0x0166 => 'T', 0x0167 => 't', 0x0168 => 'U', 0x0169 => 'u',
            0x016A => 'U', 0x016B => 'u', 0x016C => 'U', 0x016D => 'u',
            0x016E => 'U', 0x016F => 'u', 0x0170 => 'U', 0x0171 => 'u',
            0x0172 => 'U', 0x0173 => 'u', 0x0174 => 'W', 0x0175 => 'w',
            0x0176 => 'Y', 0x0177 => 'y', 0x0179 => 'Z', 0x017A => 'z',
            0x017B => 'Z', 0x017C => 'z', 0x017F => 's', 0x0218 => 'S',
            0x0219 => 's', 0x021A => 'T', 0x021B => 't', 0x1E9E => 'SS',
            0x2190 => '<-', 0x2192 => '->', 0x2194 => '<->', 0x2212 => '-',
            0x2010 => '-', 0x2011 => '-', 0x2215 => '/', 0x2044 => '/',
            0x2713 => 'Yes', 0x2714 => 'Yes', 0x2717 => 'No', 0x2718 => 'No',
            0x2605 => '*', 0x25CF => '*', 0x2264 => '<=', 0x2265 => '>=',
            0x2260 => '!=', 0x2248 => '~', 0x221E => 'inf', 0x2032 => "'",
            0x2033 => '"', 0x20A8 => 'Rs. ', 0x20B9 => 'Rs. ',
            0x20B1 => 'PHP ', 0x20BD => 'RUB ', 0x09F3 => 'Tk. ',
            0xFFFD => '?',
        ];

        $out = '';
        $length = strlen($text);
        $i = 0;
        while ($i < $length) {
            $byte = ord($text[$i]);
            if ($byte < 0x80) {
                $codePoint = $byte;
                $i++;
            } elseif (($byte & 0xE0) === 0xC0 && $i + 1 < $length) {
                $codePoint = (($byte & 0x1F) << 6) | (ord($text[$i + 1]) & 0x3F);
                $i += 2;
            } elseif (($byte & 0xF0) === 0xE0 && $i + 2 < $length) {
                $codePoint = (($byte & 0x0F) << 12)
                    | ((ord($text[$i + 1]) & 0x3F) << 6)
                    | (ord($text[$i + 2]) & 0x3F);
                $i += 3;
            } elseif (($byte & 0xF8) === 0xF0 && $i + 3 < $length) {
                $codePoint = (($byte & 0x07) << 18)
                    | ((ord($text[$i + 1]) & 0x3F) << 12)
                    | ((ord($text[$i + 2]) & 0x3F) << 6)
                    | (ord($text[$i + 3]) & 0x3F);
                $i += 4;
            } else {
                // Invalid UTF-8 byte: skip it rather than emitting garbage.
                $i++;
                continue;
            }

            if ($codePoint === 0x0D || $codePoint === 0x0A) {
                $out .= "\n";
            } elseif ($codePoint === 0x09) {
                $out .= ' ';
            } elseif ($codePoint < 0x20 || $codePoint === 0x7F) {
                $out .= ' ';
            } elseif ($codePoint < 0x7F) {
                $out .= chr($codePoint);
            } elseif ($codePoint >= 0xA0 && $codePoint <= 0xFF) {
                $out .= chr($codePoint); // Latin-1 == WinAnsi in this range
            } elseif (isset($cp1252[$codePoint])) {
                $out .= chr($cp1252[$codePoint]);
            } elseif (isset($transliterate[$codePoint])) {
                $out .= $transliterate[$codePoint];
            } elseif (($codePoint >= 0x0300 && $codePoint <= 0x036F)   // combining marks
                || ($codePoint >= 0x200B && $codePoint <= 0x200F)       // zero-width / marks
                || $codePoint === 0xFEFF                                // BOM
                || $codePoint === 0x00AD) {                             // soft hyphen
                continue;
            } else {
                $out .= '?';
            }
        }
        return $out;
    }

    /* ----------------------------------------------------------------- XLSX */

    /**
     * A valid .xlsx workbook (Office Open XML) with inline strings, real
     * numeric cells, a bold header row, frozen panes, an auto-filter and
     * estimated column widths. The package is a stored-method ZIP archive
     * written by hand, so no zip extension is needed.
     *
     * @param array<int, mixed> $headers
     * @param array<int, array<int|string, mixed>> $rows
     */
    public static function xlsx(string $sheetName, array $headers, array $rows): string
    {
        $headerList = array_values($headers);
        $hasHeader = $headerList !== [];
        $rowList = [];
        foreach ($rows as $row) {
            $rowList[] = is_array($row) ? array_values($row) : [$row];
        }
        $columns = count($headerList);
        if ($columns === 0) {
            foreach ($rowList as $row) {
                $columns = max($columns, count($row));
            }
        }
        $sheet = self::sanitizeSheetName($sheetName);
        $landscape = $columns >= 6;

        $files = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                . '</Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                . '</Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
                . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<sheets><sheet name="' . self::xmlEscape($sheet) . '" sheetId="1" r:id="rId1"/></sheets>'
                . '<calcPr fullCalcOnLoad="1"/></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
                . '</Relationships>',
            'xl/styles.xml' => self::xlsxStyles(),
            'xl/worksheets/sheet1.xml' => self::xlsxSheet($headerList, $rowList, $columns, $hasHeader, $landscape),
        ];

        return self::zipStore($files);
    }

    private static function xlsxStyles(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="2">'
            . '<font><sz val="11"/><color theme="1"/><name val="Calibri"/><family val="2"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/><family val="2"/></font>'
            . '</fonts>'
            . '<fills count="3">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF1A5240"/><bgColor rgb="FF1A5240"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="2">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1">'
            . '<alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    /**
     * @param array<int, mixed> $headers
     * @param array<int, array<int, mixed>> $rows
     */
    private static function xlsxSheet(array $headers, array $rows, int $columns, bool $hasHeader, bool $landscape): string
    {
        $lastRow = ($hasHeader ? 1 : 0) + count($rows);
        $dimension = $columns > 0 && $lastRow > 0
            ? 'A1:' . self::columnLetters($columns - 1) . $lastRow
            : 'A1';

        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
            . '<dimension ref="' . $dimension . '"/>'
            . '<sheetViews><sheetView workbookViewId="0">'
            . ($hasHeader && $columns > 0
                ? '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
                    . '<selection pane="bottomLeft" activeCell="A2" sqref="A2"/>'
                : '<selection activeCell="A1" sqref="A1"/>')
            . '</sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="15"/>';

        if ($columns > 0) {
            $xml .= '<cols>';
            for ($c = 0; $c < $columns; $c++) {
                $longest = self::textLength(self::displayValue($headers[$c] ?? null));
                $sampled = 0;
                foreach ($rows as $row) {
                    if (++$sampled > 500) {
                        break;
                    }
                    $longest = max($longest, self::textLength(self::displayValue($row[$c] ?? null)));
                }
                $width = max(10, min(42, $longest + 2));
                $xml .= '<col min="' . ($c + 1) . '" max="' . ($c + 1)
                    . '" width="' . $width . '" customWidth="1"/>';
            }
            $xml .= '</cols>';
        }

        $xml .= '<sheetData>';
        $rowNumber = 0;
        if ($hasHeader) {
            $rowNumber++;
            $xml .= '<row r="' . $rowNumber . '">';
            for ($c = 0; $c < $columns; $c++) {
                $xml .= self::xlsxCell($c, $rowNumber, $headers[$c] ?? null, true);
            }
            $xml .= '</row>';
        }
        foreach ($rows as $row) {
            $rowNumber++;
            $xml .= '<row r="' . $rowNumber . '">';
            for ($c = 0; $c < $columns; $c++) {
                $xml .= self::xlsxCell($c, $rowNumber, $row[$c] ?? null, false);
            }
            $xml .= '</row>';
        }
        $xml .= '</sheetData>';

        if ($hasHeader && $columns > 0 && $rows !== []) {
            $xml .= '<autoFilter ref="A1:' . self::columnLetters($columns - 1) . $lastRow . '"/>';
        }
        $xml .= '<pageSetup paperSize="9" orientation="' . ($landscape ? 'landscape' : 'portrait')
            . '" fitToWidth="1" fitToHeight="0"/>'
            . '</worksheet>';

        return $xml;
    }

    private static function xlsxCell(int $column, int $row, mixed $value, bool $isHeader): string
    {
        $ref = self::columnLetters($column) . $row;
        $style = $isHeader ? ' s="1"' : '';

        if ($value === null || $value === '') {
            // Keep the header fill even for a blank header cell.
            return $isHeader ? '<c r="' . $ref . '"' . $style . '/>' : '';
        }
        if (is_bool($value)) {
            return '<c r="' . $ref . '"' . $style . ' t="b"><v>' . ($value ? '1' : '0') . '</v></c>';
        }
        if (is_int($value)) {
            return '<c r="' . $ref . '"' . $style . '><v>' . $value . '</v></c>';
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                return $isHeader ? '<c r="' . $ref . '"' . $style . '/>' : '';
            }
            return '<c r="' . $ref . '"' . $style . '><v>' . self::formatFloat($value) . '</v></c>';
        }
        if (!is_string($value)) {
            return $isHeader ? '<c r="' . $ref . '"' . $style . '/>' : '';
        }

        $preserve = (str_starts_with($value, ' ') || str_ends_with($value, ' ')
            || str_contains($value, "\n") || str_contains($value, "\t"))
            ? ' xml:space="preserve"'
            : '';
        return '<c r="' . $ref . '"' . $style . ' t="inlineStr"><is><t' . $preserve . '>'
            . self::xmlEscape($value) . '</t></is></c>';
    }

    /** Excel sheet names: max 31 chars, none of [ ] : * ? / \ and no edge quotes. */
    private static function sanitizeSheetName(string $name): string
    {
        $clean = trim(str_replace(['[', ']', ':', '*', '?', '/', '\\'], ' ', $name));
        $clean = trim($clean, " \t\r\n'");
        // Truncate to 31 characters without splitting a UTF-8 sequence.
        if (preg_match_all('/./us', $clean, $matches) !== false && count($matches[0]) > 31) {
            $clean = trim(implode('', array_slice($matches[0], 0, 31)), " \t\r\n'");
        }
        if ($clean === '') {
            return 'Sheet1';
        }
        if (strcasecmp($clean, 'History') === 0) {
            return 'History_';
        }
        return $clean;
    }

    private static function columnLetters(int $index): string
    {
        $letters = '';
        $n = $index + 1;
        while ($n > 0) {
            $remainder = ($n - 1) % 26;
            $letters = chr(65 + $remainder) . $letters;
            $n = intdiv($n - 1, 26);
        }
        return $letters;
    }

    private static function xmlEscape(string $text): string
    {
        // Strip characters that are illegal in XML 1.0 (keep tab/newline/CR).
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text) ?? $text;
        return htmlspecialchars($clean, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * Hand-written ZIP archive using the stored (no compression) method.
     * A fixed DOS timestamp keeps the output deterministic.
     *
     * @param array<string, string> $files Entry name => raw contents.
     */
    private static function zipStore(array $files): string
    {
        // 2024-01-01 00:00:00 in DOS date/time encoding.
        $dosTime = 0;
        $dosDate = ((2024 - 1980) << 9) | (1 << 5) | 1;
        $flags = 0x0800; // entry names / contents are UTF-8

        $archive = '';
        $central = '';
        foreach ($files as $name => $contents) {
            $crc = crc32($contents) & 0xFFFFFFFF;
            $size = strlen($contents);
            $offset = strlen($archive);

            $archive .= pack(
                'VvvvvvVVVvv',
                0x04034B50, // local file header signature
                20,         // version needed
                $flags,
                0,          // method 0 = stored
                $dosTime,
                $dosDate,
                $crc,
                $size,      // compressed size == stored size
                $size,      // uncompressed size
                strlen($name),
                0           // extra field length
            ) . $name . $contents;

            $central .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014B50, // central directory signature
                20,         // version made by
                20,         // version needed
                $flags,
                0,
                $dosTime,
                $dosDate,
                $crc,
                $size,
                $size,
                strlen($name),
                0,          // extra field length
                0,          // comment length
                0,          // disk number start
                0,          // internal attributes
                0,          // external attributes
                $offset
            ) . $name;
        }

        $archive .= $central;
        $archive .= pack(
            'VvvvvVVv',
            0x06054B50,     // end of central directory signature
            0,              // disk number
            0,              // central directory disk
            count($files),
            count($files),
            strlen($central),
            strlen($archive) - strlen($central),
            0               // comment length
        );

        return $archive;
    }

    /* -------------------------------------------------------------- Helpers */

    /** Display string for a scalar cell (CSV/PDF/width estimation). */
    private static function displayValue(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'TRUE' : 'FALSE';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            return is_finite($value) ? self::formatFloat($value) : '';
        }
        return is_string($value) ? $value : '';
    }

    private static function formatFloat(float $value): string
    {
        if ($value === 0.0) {
            return '0';
        }
        $abs = abs($value);
        if ($abs >= 1.0e15 || $abs < 0.0001) {
            $formatted = sprintf('%.10E', $value);
            // Trim trailing zeros in the mantissa: 1.5000000000E+20 -> 1.5E+20
            if (preg_match('/^(-?\d+\.\d*?)0+(E[+-]\d+)$/', $formatted, $m) === 1) {
                $formatted = rtrim($m[1], '.') . $m[2];
            }
            return str_replace(',', '.', $formatted);
        }
        $formatted = sprintf('%.10F', $value);
        $formatted = rtrim(rtrim($formatted, '0'), '.');
        return str_replace(',', '.', $formatted === '-0' ? '0' : $formatted);
    }

    /** Character count that works for UTF-8 without the mbstring extension. */
    private static function textLength(string $text): int
    {
        $count = preg_match_all('/./us', $text);
        return $count === false ? strlen($text) : $count;
    }
}
