<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use Dompdf\Canvas;
use Dompdf\Dompdf;
use Dompdf\FontMetrics;
use Dompdf\Options;

final class DrrmOperationalReportPdf
{
    private const TEMPLATE_DIRECTORY = __DIR__ . '/../Reports/operational';
    private const MARGIN = 32;
    private const INK = [0.09, 0.19, 0.23];
    private const TEAL = [0.09, 0.24, 0.28];
    private const MUTED = [0.28, 0.35, 0.40];
    private const ROW_SIZE = 8;
    private const LINE_HEIGHT = 11;
    private const CELL_PADDING = 5;
    private const REGISTER_WIDTHS = [
        'incidents' => [13, 19, 11, 10, 9, 15, 11, 10, 10],
        'relief' => [16, 26, 26, 15, 17],
        'warnings' => [16, 42, 16, 12, 14],
        'coordination' => [17, 20, 21, 25, 17],
    ];

    private Canvas $canvas;
    private FontMetrics $fonts;
    private string $font;
    private string $bold;
    private float $y;
    private int $initialMemory;

    public static function options(): Options
    {
        $options = new Options();
        $options->setChroot(realpath(self::TEMPLATE_DIRECTORY));
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        // The controlled template uses the built-in font and has no resource URLs.
        $options->setAllowedProtocols([]);
        return $options;
    }

    public function render(array $sections, array $metadata, array $filters): string
    {
        DrrmOperationalReportExport::requireMemory(24 * 1024 * 1024);
        $this->initialMemory = memory_get_usage(true);
        $pdf = new Dompdf(self::options());
        $pdf->setPaper('a4', 'landscape');
        $pdf->loadHtml($this->cover($sections, $metadata, $filters), 'UTF-8');
        $pdf->render();

        $this->canvas = $pdf->getCanvas();
        $this->fonts = $pdf->getFontMetrics();
        $this->font = $this->fonts->getFont('DejaVu Sans', 'normal');
        $this->bold = $this->fonts->getFont('DejaVu Sans', 'bold');
        foreach (DrrmOperationalReportExport::SECTIONS as $key => $layout) {
            $section = $sections[$key];
            $title = $layout['summary'];
            $this->newPage($title);
            foreach ($this->wrap(DrrmOperationalReportPresentation::NOTES[$key], $this->width(), 9, $this->font) as $line) {
                $this->canvas->text(self::MARGIN, $this->y, $line, $this->font, 9, self::MUTED);
                $this->y += 13;
            }
            $this->y += 11;

            foreach ($section['breakdowns'] as $field => $values) {
                $rows = (static function () use ($values, $field, $key): iterable {
                    foreach ($values as $name => $value) {
                        yield DrrmOperationalReportPresentation::breakdownRow($key, $field, $name, $value);
                    }
                })();
                $this->table($title, DrrmOperationalReportPresentation::BREAKDOWNS[$field],
                    ['Group', str_starts_with($field, 'quantity_') ? 'Quantity' : 'Records'], [80, 20], $rows);
            }

            $columns = $layout['columns'];
            if ($key === 'incidents') {
                unset($columns['first_response_at'], $columns['resolved_at']);
            }
            $rows = (static function () use ($section, $columns): iterable {
                foreach ($section['rows'] as $row) {
                    $cells = [];
                    foreach ($columns as $field => $label) {
                        $value = DrrmOperationalReportExport::registerValue($field, $row);
                        $cells[] = $value ?? (str_ends_with($field, '_seconds') ? 'Not recorded' : '');
                    }
                    yield $cells;
                }
            })();
            $this->table($title, $layout['sheet'] . ' register', array_values($columns), self::REGISTER_WIDTHS[$key], $rows);
        }
        $this->checkCapacity();
        $footer = $this->canvas->get_height() - 23;
        $this->canvas->page_text(self::MARGIN, $footer, 'CIVENTRAL  |  DRRM Operational Report  |  Asia/Manila', $this->font, 8, self::MUTED);
        $this->canvas->page_text($this->canvas->get_width() - 112, $footer, 'Page {PAGE_NUM} of {PAGE_COUNT}', $this->font, 8, self::MUTED);
        return $pdf->output();
    }

    private function cover(array $sections, array $metadata, array $filters): string
    {
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        ob_start();
        try {
            require self::TEMPLATE_DIRECTORY . '/cover.php';
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private function table(string $section, string $title, array $labels, array $weights, iterable $rows): void
    {
        $widths = array_map(fn (int $weight): float => $this->width() * $weight / array_sum($weights), $weights);
        $header = $this->rowLines($labels, $widths, $this->bold);
        $wroteRows = false;
        foreach ($rows as $index => $row) {
            $lines = $this->rowLines($row, $widths, $this->font);
            $maxLines = max(array_map('count', $lines));
            $needsHeader = !$wroteRows;
            for ($offset = 0; $offset < $maxLines;) {
                $available = $this->bottom() - $this->y - ($needsHeader ? 22 + $this->rowHeight($header) : 0);
                if ($available < $this->rowHeight($lines) && ($offset === 0 || $available < self::LINE_HEIGHT + 2 * self::CELL_PADDING)) {
                    $this->newPage($section);
                    $needsHeader = true;
                    $available = $this->bottom() - $this->y - 22 - $this->rowHeight($header);
                }
                if ($needsHeader) {
                    $this->tableHeading($title, $header, $widths);
                }
                // Extremely long cells can continue onto the next page without losing text.
                $fit = (int) floor(($available - 2 * self::CELL_PADDING) / self::LINE_HEIGHT);
                $portion = array_map(static fn (array $cell): array => array_slice($cell, $offset, $fit), $lines);
                $this->drawRow($portion, $widths, false, $index % 2 === 0);
                $offset += $fit;
                $needsHeader = false;
            }
            $wroteRows = true;
        }
        if (!$wroteRows) {
            if ($this->y + 43 > $this->bottom()) {
                $this->newPage($section);
            }
            $this->canvas->text(self::MARGIN, $this->y, $title, $this->bold, 10, self::INK);
            $this->canvas->text(self::MARGIN, $this->y + 17, 'No matching records.', $this->font, 9, self::MUTED);
            $this->y += 37;
        }
        $this->y += 10;
    }

    private function tableHeading(string $title, array $header, array $widths): void
    {
        $this->canvas->text(self::MARGIN, $this->y, $title, $this->bold, 10, self::INK);
        $this->y += 20;
        $this->drawRow($header, $widths, true, false);
    }

    private function drawRow(array $lines, array $widths, bool $header, bool $shaded): void
    {
        $height = $this->rowHeight($lines);
        if ($header || $shaded) {
            $this->canvas->filled_rectangle(self::MARGIN, $this->y, $this->width(), $height, $header ? self::TEAL : [0.94, 0.96, 0.97]);
        }
        $x = self::MARGIN;
        foreach ($lines as $index => $cell) {
            foreach ($cell as $line => $value) {
                $this->canvas->text($x + self::CELL_PADDING, $this->y + self::CELL_PADDING + $line * self::LINE_HEIGHT,
                    $value, $header ? $this->bold : $this->font, self::ROW_SIZE, $header ? [1, 1, 1] : self::INK);
            }
            $x += $widths[$index];
        }
        $this->y += $height;
    }

    private function rowHeight(array $lines): int
    {
        return max(array_map('count', $lines)) * self::LINE_HEIGHT + 2 * self::CELL_PADDING;
    }

    private function rowLines(array $values, array $widths, string $font): array
    {
        $lines = [];
        foreach ($values as $column => $value) {
            $text = match (true) {
                $value instanceof DateTimeImmutable => $value->format('Y-m-d H:i:s'),
                is_int($value), is_float($value) => DrrmOperationalReportPresentation::number($value),
                default => (string) $value,
            };
            $lines[] = $this->wrap($text, $widths[$column] - 2 * self::CELL_PADDING, self::ROW_SIZE, $font);
        }
        return $lines;
    }

    private function wrap(string $text, float $width, int $size, string $font): array
    {
        $text = preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $text) ?? '';
        $lines = [];
        $line = '';
        foreach (explode(' ', trim($text)) as $word) {
            $candidate = $line === '' ? $word : $line . ' ' . $word;
            if ($this->fonts->getTextWidth($candidate, $font, $size) <= $width) {
                $line = $candidate;
                continue;
            }
            if ($line !== '') {
                $lines[] = $line;
            }
            $line = '';
            if ($this->fonts->getTextWidth($word, $font, $size) <= $width) {
                $line = $word;
                continue;
            }
            foreach (mb_str_split($word) as $character) {
                if ($this->fonts->getTextWidth($line . $character, $font, $size) > $width && $line !== '') {
                    $lines[] = $line;
                    $line = '';
                }
                $line .= $character;
            }
        }
        return [...$lines, $line];
    }

    private function newPage(string $section): void
    {
        $this->checkCapacity();
        $this->canvas->new_page();
        $this->canvas->text(self::MARGIN, 26, $section, $this->bold, 17, self::TEAL);
        $this->canvas->line(self::MARGIN, 53, self::MARGIN + $this->width(), 53, self::TEAL, 0.7);
        $this->y = 65;
    }

    private function checkCapacity(): void
    {
        // Dompdf retains page data and builds another buffer when serializing it.
        $growth = memory_get_usage(true) - $this->initialMemory;
        DrrmOperationalReportExport::requireMemory(24 * 1024 * 1024 + max(0, $growth));
    }

    private function width(): float
    {
        return $this->canvas->get_width() - 2 * self::MARGIN;
    }

    private function bottom(): float
    {
        return $this->canvas->get_height() - 35;
    }
}
