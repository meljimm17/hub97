<?php

namespace App\Support;

/**
 * Lightweight, dependency-free A4 PDF 1.4 generator for Hub 97 reports.
 */
final class PdfDocument
{
    private const PAGE_WIDTH = 595.28;

    private const PAGE_HEIGHT = 841.89;

    private const MARGIN_X = 40.0;

    private const MARGIN_BOTTOM = 46.0;

    /** @var list<string> */
    private array $pages = [];

    private string $currentStream = '';

    private float $y = 795.0;

    public function __construct()
    {
        $this->startPage();
    }

    public function header(string $title, string $subtitle): self
    {
        // Forest green header bar (#1B4332)
        $this->currentStream .= "0.106 0.263 0.196 rg\n";
        $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re f\n", self::MARGIN_X, $this->y - 36, self::PAGE_WIDTH - (self::MARGIN_X * 2), 42);

        $this->text(self::MARGIN_X + 12, $this->y - 16, $title, 13, true, '1 1 1');
        $this->text(self::MARGIN_X + 12, $this->y - 30, $subtitle, 8.5, false, '0.85 0.89 0.86');

        $this->y -= 54;

        return $this;
    }

    public function sectionTitle(string $title): self
    {
        $this->ensureSpace(34);
        $this->y -= 6;
        $this->text(self::MARGIN_X, $this->y, $title, 10.5, true, '0.106 0.263 0.196');
        $this->y -= 5;
        $this->line(self::MARGIN_X, $this->y, self::PAGE_WIDTH - self::MARGIN_X, $this->y, '0.847 0.886 0.863', 0.8);
        $this->y -= 14;

        return $this;
    }

    /**
     * @param  list<array{label: string, value: string}>  $pairs
     */
    public function keyValueGrid(array $pairs): self
    {
        foreach ($pairs as $pair) {
            $this->ensureSpace(16);
            $this->text(self::MARGIN_X, $this->y, $pair['label'], 9, false, '0.35 0.38 0.42');
            $this->text(self::MARGIN_X + 210, $this->y, $pair['value'], 9, true, '0.122 0.161 0.216');
            $this->y -= 15;
        }
        $this->y -= 6;

        return $this;
    }

    public function paragraph(string $text): self
    {
        $this->ensureSpace(18);
        $this->text(self::MARGIN_X, $this->y, $text, 8.5, false, '0.35 0.38 0.42');
        $this->y -= 14;

        return $this;
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<string>>  $rows
     * @param  list<float>  $widths
     * @param  list<'L'|'R'>  $aligns
     */
    public function table(array $headers, array $rows, array $widths, array $aligns): self
    {
        $this->drawTableHeader($headers, $widths, $aligns);

        if ($rows === []) {
            $this->ensureSpace(20);
            $this->text(self::MARGIN_X + 4, $this->y, 'No records matching the selected filter.', 8.5, false, '0.45 0.48 0.52');
            $this->y -= 18;

            return $this;
        }

        foreach ($rows as $idx => $row) {
            if ($this->y < self::MARGIN_BOTTOM + 20) {
                $this->startPage();
                $this->drawTableHeader($headers, $widths, $aligns);
            }

            if ($idx % 2 === 1) {
                $this->currentStream .= "0.969 0.945 0.875 rg\n";
                $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re f\n", self::MARGIN_X, $this->y - 4, array_sum($widths), 15);
            }

            $x = self::MARGIN_X;
            foreach ($row as $colIdx => $cell) {
                $w = $widths[$colIdx];
                $align = $aligns[$colIdx] ?? 'L';
                $text = $this->truncateToWidth((string) $cell, $w - 6, 8);
                $tx = $align === 'R' ? ($x + $w - 4 - $this->approxWidth($text, 8)) : ($x + 4);
                $this->text($tx, $this->y, $text, 8, false, '0.122 0.161 0.216');
                $x += $w;
            }

            $this->y -= 15;
        }

        $this->y -= 8;

        return $this;
    }

    public function toBinary(): string
    {
        $this->flushPage();

        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

        $pageRefs = [];
        $nextObj = 5;

        foreach ($this->pages as $pageIdx => $stream) {
            $footerStream = $stream.$this->buildFooter($pageIdx + 1, count($this->pages));
            $contentObj = $nextObj++;
            $pageObj = $nextObj++;

            $objects[$contentObj] = '<< /Length '.strlen($footerStream)." >>\nstream\n{$footerStream}\nendstream";
            $objects[$pageObj] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>',
                self::PAGE_WIDTH,
                self::PAGE_HEIGHT,
                $contentObj
            );
            $pageRefs[] = "{$pageObj} 0 R";
        }

        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $pageRefs).'] /Count '.count($pageRefs).' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [0 => 0];

        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $xrefPos = strlen($pdf);
        $pdf .= 'xref'."\n".'0 '.(count($objects) + 1)."\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }

        $pdf .= "trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF\n";

        return $pdf;
    }

    private function startPage(): void
    {
        if ($this->currentStream !== '') {
            $this->flushPage();
        }
        $this->currentStream = '';
        $this->y = 795.0;
    }

    private function flushPage(): void
    {
        if ($this->currentStream !== '') {
            $this->pages[] = $this->currentStream;
            $this->currentStream = '';
        }
    }

    private function ensureSpace(float $needed): void
    {
        if ($this->y - $needed < self::MARGIN_BOTTOM) {
            $this->startPage();
        }
    }

    /**
     * @param  list<string>  $headers
     * @param  list<float>  $widths
     * @param  list<'L'|'R'>  $aligns
     */
    private function drawTableHeader(array $headers, array $widths, array $aligns): void
    {
        $this->ensureSpace(34);
        $this->currentStream .= "0.969 0.945 0.875 rg\n";
        $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re f\n", self::MARGIN_X, $this->y - 4, array_sum($widths), 16);

        $x = self::MARGIN_X;
        foreach ($headers as $colIdx => $label) {
            $w = $widths[$colIdx];
            $align = $aligns[$colIdx] ?? 'L';
            $tx = $align === 'R' ? ($x + $w - 4 - $this->approxWidth($label, 8)) : ($x + 4);
            $this->text($tx, $this->y, $label, 8, true, '0.106 0.263 0.196');
            $x += $w;
        }
        $this->y -= 17;
    }

    private function buildFooter(int $page, int $total): string
    {
        $y = 24.0;
        $out = sprintf("0.847 0.886 0.863 RG 0.6 w %.2F %.2F m %.2F %.2F l S\n", self::MARGIN_X, $y + 10, self::PAGE_WIDTH - self::MARGIN_X, $y + 10);
        $left = $this->escape('Hub 97 Billiards, Cafe & Restobar · Generated '.now()->timezone(config('app.timezone'))->format('M j, Y g:i A'));
        $right = $this->escape("Page {$page} of {$total}");
        $out .= sprintf("BT /F1 7.5 Tf 0.45 0.48 0.52 rg %.2F %.2F Td (%s) Tj ET\n", self::MARGIN_X, $y, $left);
        $out .= sprintf("BT /F1 7.5 Tf 0.45 0.48 0.52 rg %.2F %.2F Td (%s) Tj ET\n", self::PAGE_WIDTH - self::MARGIN_X - $this->approxWidth($right, 7.5), $y, $right);

        return $out;
    }

    private function text(float $x, float $y, string $text, float $size, bool $bold, string $rgb): void
    {
        $font = $bold ? 'F2' : 'F1';
        $safe = $this->escape($text);
        $this->currentStream .= sprintf("BT /%s %.2F Tf %s rg %.2F %.2F Td (%s) Tj ET\n", $font, $size, $rgb, $x, $y, $safe);
    }

    private function line(float $x1, float $y1, float $x2, float $y2, string $rgb, float $width = 0.75): void
    {
        $this->currentStream .= sprintf("%s RG %.2F w %.2F %.2F m %.2F %.2F l S\n", $rgb, $width, $x1, $y1, $x2, $y2);
    }

    private function approxWidth(string $text, float $size): float
    {
        return strlen($text) * ($size * 0.48);
    }

    private function truncateToWidth(string $text, float $maxWidth, float $size): string
    {
        $maxChars = max(4, (int) floor($maxWidth / ($size * 0.48)));
        $clean = str_replace(['₱', '·', '—', '–', '≤', '−'], ['PHP ', '-', '-', '-', '<=', '-'], $text);

        return strlen($clean) > $maxChars ? substr($clean, 0, $maxChars - 2).'..' : $clean;
    }

    private function escape(string $text): string
    {
        $clean = str_replace(['₱', '·', '—', '–', '≤', '−'], ['PHP ', '-', '-', '-', '<=', '-'], $text);
        $encoded = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $clean);
        $str = $encoded !== false ? $encoded : $clean;

        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $str);
    }
}
