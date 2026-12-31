<?php

namespace App\Services\Documents;

use Illuminate\Support\Facades\Storage;

/**
 * Version 2 layouts: every element is printed at its own position on the page, in millimetres from the
 * top-left corner of the paper, so the PDF is the canvas of the designer. Text is escaped; every style
 * value is a number or from a list. A border is drawn inside the element's box, not around it.
 */
class ElementRenderer
{
    /**
     * @param  array<string, mixed>  $data  see DocumentData
     * @param  array{document_no?: string, printed_at?: string, scan_code?: string}  $context  what the document number and time tokens print
     */
    public function html(array $layout, array $data, string $locale, array $context = []): string
    {
        $style = $layout['style'] ?? [];
        $this->palette = Catalog::palette();
        $this->base = (float) ($style['base_size'] ?? Catalog::DEFAULTS['base_size']);
        $this->line = (float) ($style['border_width'] ?? Catalog::DEFAULTS['border_width']);
        $this->ink = $this->colour($style['border_color'] ?? 'black');
        $this->data = $data;
        $this->locale = $locale;
        $this->documentNo = $context['document_no'] ?? '';
        $this->scanCode = $context['scan_code'] ?? $this->documentNo;
        $latin = config('documents.font_latin');
        $layout['elements'] = array_values(array_filter($layout['elements'], fn (array $e) => $this->shown($e)));

        // A table with rows from the data goes on to further pages when the rows do not fit: each table of a
        // source takes the next stretch of rows, so two side-by-side tables of 20 hold 40 rows a page.
        $this->stride = [];
        foreach ($layout['elements'] as $element) {
            if ($element['type'] === 'table' && is_string($element['rows'])) {
                $this->stride[$element['rows']] = ($this->stride[$element['rows']] ?? 0) + $this->fit($element);
            }
        }
        $pages = 1;
        foreach ($this->stride as $source => $stride) {
            $pages = max($pages, (int) ceil(count($data['rows'][$source] ?? []) / max(1, $stride)));
        }

        $html = "<style>body { font-family: {$latin}; font-size: {$this->base}pt; } table { border-collapse: collapse; } td, th { padding: 0; vertical-align: top; } p { margin: 0; }</style>";
        for ($page = 0; $page < $pages; $page++) {
            $this->page = $page;
            $this->data['values'] = $data['values'] ?? [];
            $this->data['values']['document.no'] = $this->documentNo;
            $this->data['values']['printed.at'] = $context['printed_at'] ?? '';
            $this->data['values']['page.number'] = (string) ($page + 1);
            $this->data['values']['page.total'] = (string) $pages;
            $html .= $page > 0 ? '<pagebreak />' : '';
            foreach ($layout['elements'] as $element) {
                $html .= $this->element($element);
            }
        }

        return $html;
    }

    /**
     * "Show only if", decided here on the record's own values. A preview with sample data has no record,
     * so it shows every element.
     */
    private function shown(array $e): bool
    {
        $condition = $e['show_if'] ?? null;
        if ($condition === null || ! isset($this->data['raw'])) {
            return true;
        }
        $actual = trim((string) ($this->data['raw'][$condition['field']] ?? ''));
        $wanted = trim((string) ($condition['value'] ?? ''));
        $same = is_numeric($actual) && is_numeric($wanted) ? (float) $actual === (float) $wanted : mb_strtolower($actual) === mb_strtolower($wanted);

        return match ($condition['operator']) {
            'equals' => $same,
            'not_equals' => ! $same,
            'is_empty' => $actual === '',
            'is_not_empty' => $actual !== '',
        };
    }

    private array $palette = [];

    private function colour(string $name): string
    {
        return $this->palette[$name] ?? '#000000';
    }

    private int $page = 0;

    private string $documentNo = '';

    private string $scanCode = '';

    /** @var array<string, int> rows a page holds, by data source */
    private array $stride = [];

    /** Rows of data a table has room for. */
    private function fit(array $e): int
    {
        $rowH = (float) ($e['row_height'] ?? Catalog::DEFAULTS['row_height']);

        return max(1, (int) floor(($e['h'] + 0.01) / $rowH) - (($e['show_header'] ?? true) ? 1 : 0));
    }

    private float $base = 10;

    private float $line = 0.25;

    private string $ink = '#000000';

    private array $data = [];

    private string $locale = 'en';

    private function element(array $e): string
    {
        return match ($e['type']) {
            'text' => $this->box($e, $this->richText($this->pick($e['text'] ?? null), true), true),
            'field' => $this->box($e, nl2br(e($this->value($e['source']))), true),
            'rect' => $this->box($e, '', false, true),
            'line' => $this->lineElement($e),
            'photo' => $this->photo($e),
            'signature' => $this->signature($e),
            'image' => $this->image($e),
            'qr' => $this->qr($e),
            'table' => $this->table($e),
            default => '',
        };
    }

    /**
     * The element's box. The border and the padding sit inside the given width and height. A box that is
     * to be centred or bottom-aligned up and down is a one-cell table, as the PDF writer has no such
     * setting for a plain box.
     */
    private function box(array $e, string $inner, bool $text, bool $border = false): string
    {
        $bw = $this->borderWidth($e, $border);
        $pad = (float) ($e['padding'] ?? ($text ? Catalog::DEFAULTS['padding']['text'] : 0));
        $w = max(0.1, $e['w'] - 2 * $bw - 2 * $pad);
        $h = max(0.1, $e['h'] - 2 * $bw - 2 * $pad);
        $css = $this->place($e['x'], $e['y'], $w, $h)
            .($bw > 0 ? "border: {$bw}mm solid {$this->ink};" : '')
            .($pad > 0 ? "padding: {$pad}mm;" : '')
            .(isset($e['fill']) ? 'background-color: '.$this->colour($e['fill']).';' : '');
        $valign = $e['valign'] ?? 'top';
        if ($valign !== 'top' && $text) {
            return "<div style=\"{$css}\">".$this->aligned($inner, $w, $h, $valign, $e['align'] ?? 'left', (float) ($e['size'] ?? $this->base), $this->type($e), (float) ($e['line_height'] ?? 1.3)).'</div>';
        }

        return "<div style=\"{$css}{$this->type($e)}\">{$inner}</div>";
    }

    /**
     * Text in a box of fixed size, placed at the top, middle or bottom. The writer centres by a one-cell
     * table, and a table whose text is taller than the cell is shrunk, which is never wanted: so text that
     * will not fit is put at the top and cut off at the box, the way the canvas shows it.
     */
    private function aligned(string $inner, float $w, float $h, string $valign, string $align, float $size, string $type, float $lineHeight): string
    {
        $text = html_entity_decode(strip_tags(str_replace(['<br />', '<br>'], "\n", $inner)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lineMm = $size * 0.3528 * max(1.3, $lineHeight);
        $perLine = max(1.0, $w / ($size * 0.3528 * 0.62));
        $lines = 0;
        foreach (explode("\n", $text) as $paragraph) {
            $lines += max(1, (int) ceil(mb_strlen($paragraph) / $perLine));
        }
        if ($valign === 'top' || $lines * $lineMm > $h) {
            return "<div style=\"text-align: {$align};{$type}\">{$inner}</div>";
        }

        return "<table style=\"width: {$w}mm; height: {$h}mm;\"><tr><td style=\"height: {$h}mm; vertical-align: {$valign}; text-align: {$align};{$type}\">{$inner}</td></tr></table>";
    }

    private function borderWidth(array $e, bool $default): float
    {
        return ($e['border'] ?? $default) ? (float) ($e['border_width'] ?? $this->line) : 0.0;
    }

    private function place(float|int $x, float|int $y, float|int $w, float|int $h): string
    {
        // overflow: hidden keeps the box as drawn; without it the writer shrinks the text to fit the box.
        return "position: absolute; left: {$x}mm; top: {$y}mm; width: {$w}mm; height: {$h}mm; overflow: hidden;";
    }

    /** Type settings. There is no font here: the document font is fixed. */
    private function type(array $e): string
    {
        return implode('', array_filter([
            isset($e['size']) ? "font-size: {$e['size']}pt;" : null,
            empty($e['bold']) ? null : 'font-weight: bold;',
            empty($e['italic']) ? null : 'font-style: italic;',
            empty($e['underline']) ? null : 'text-decoration: underline;',
            isset($e['align']) ? "text-align: {$e['align']};" : null,
            isset($e['color']) ? 'color: '.$this->colour($e['color']).';' : null,
            isset($e['line_height']) ? "line-height: {$e['line_height']};" : null,
        ]));
    }

    private function lineElement(array $e): string
    {
        $bw = max(0.05, (float) ($e['border_width'] ?? $this->line));
        $colour = isset($e['color']) ? $this->colour($e['color']) : $this->ink;
        // A rule is a thin filled bar: the writer cannot place a box of no height.
        if ($e['h'] > $e['w']) {
            return '<div style="position: absolute; left: '.($e['x'] - $bw / 2).'mm; top: '.$e['y'].'mm; width: '.$bw.'mm; height: '.$e['h']."mm; background-color: {$colour};\"></div>";
        }

        return '<div style="position: absolute; left: '.$e['x'].'mm; top: '.($e['y'] - $bw / 2).'mm; width: '.$e['w'].'mm; height: '.$bw."mm; background-color: {$colour};\"></div>";
    }

    private function photo(array $e): string
    {
        $path = $this->data['photos'][$e['source']] ?? null;
        $bw = $this->borderWidth($e, true);
        $inner = $path ? '<img src="'.e($path).'" style="width: '.max(1, $e['w'] - 2 * $bw - 1).'mm; height: '.max(1, $e['h'] - 2 * $bw - 1).'mm;" />' : '';

        return $this->box($e, $inner, false, true);
    }

    /** A box for signing: the name of who signed (if bound) and the label at the bottom. */
    private function signature(array $e): string
    {
        $name = isset($e['source']) ? e($this->value($e['source'])) : '';
        $label = e($this->pick($e['label']));
        $e += ['valign' => 'bottom', 'align' => 'center'];

        return $this->box($e, ($name === '' ? '' : "{$name}<br />").$label, true, false);
    }

    /** The picture keeps its proportions: it is scaled to fit the box, never stretched to it. */
    private function image(array $e): string
    {
        $path = $e['asset'] === 'default' ? resource_path('images/cdp-logo.png') : Storage::disk('private')->path("uploads/template-assets/{$e['asset']}");
        $size = is_file($path) ? @getimagesize($path) : false;
        $w = $e['w'];
        $h = $e['h'];
        if ($size && $size[0] > 0 && $size[1] > 0) {
            $scale = min($e['w'] / $size[0], $e['h'] / $size[1]);
            $w = round($size[0] * $scale, 2);
            $h = round($size[1] * $scale, 2);
        }
        $x = $e['x'] + match ($e['align'] ?? 'left') {
            'center' => ($e['w'] - $w) / 2, 'right' => $e['w'] - $w, default => 0,
        };

        return '<div style="'.$this->place($x, $e['y'], $w, $h).'"><img src="'.e($path).'" style="width: '.$w.'mm; height: '.$h.'mm;" /></div>';
    }

    /** The form's QR code: scanned, it opens the record; uploaded, it matches the scan to the form. */
    private function qr(array $e): string
    {
        $side = min($e['w'], $e['h']);

        return '<div style="'.$this->place($e['x'], $e['y'], $e['w'], $e['h']).'"><barcode code="'.e($this->scanCode).'" type="QR" size="'.round($side / 25, 3).'" error="M" disableborder="1" /></div>';
    }

    /**
     * A table is drawn cell by cell, each at its own place and size, so its columns and rows are exactly
     * as drawn on the canvas: the writer never fits a table to its text. A long value wraps in its cell.
     */
    private function table(array $e): string
    {
        $columns = $e['columns'];
        $total = array_sum(array_column($columns, 'width')) ?: 1;
        $source = is_string($e['rows']);
        $rowH = (float) ($e['row_height'] ?? Catalog::DEFAULTS['row_height']);
        $borders = $e['borders'] ?? 'all';
        $header = $e['show_header'] ?? true;
        $valign = $e['valign'] ?? 'middle';

        $rows = [];
        if ($source) {
            $data = $this->data['rows'][$e['rows']] ?? [];
            if ($header) {
                $rows[] = ['h' => $rowH, 'head' => true, 'cells' => array_map(fn (array $c) => ['t' => e($this->pick($c['header'] ?? null)), 'bold' => true], $columns)];
            }
            $start = ((int) ($e['from_row'] ?? 1) - 1) + $this->page * ($this->stride[$e['rows']] ?? $this->fit($e));
            foreach (array_slice($data, $start, $this->fit($e)) as $row) {
                $rows[] = ['h' => $rowH, 'cells' => array_map(fn (array $c) => ['t' => e((string) ($row[isset($c['source']) ? explode('.', $c['source'], 2)[1] : ''] ?? ''))], $columns)];
            }
        } else {
            for ($r = 0; $r < $e['rows']; $r++) {
                $cells = [];
                foreach ($columns as $c => $column) {
                    $def = $e['cells']["{$r}:{$c}"] ?? [];
                    $text = isset($def['source']) ? e($this->value($def['source'])) : $this->richText($this->pick($def['text'] ?? null), false);
                    $cells[] = ['t' => $text, 'bold' => $def['bold'] ?? false, 'align' => $def['align'] ?? null, 'size' => $def['size'] ?? null, 'fill' => $def['fill'] ?? null];
                }
                $rows[] = ['h' => (float) ($e['row_heights'][$r] ?? $rowH), 'cells' => $cells];
            }
        }

        $bw = $this->line;
        $lines = $rows === [] ? 0 : count($rows);
        $html = '';
        $y = $e['y'];
        foreach ($rows as $r => $row) {
            $x = $e['x'];
            foreach ($row['cells'] as $c => $cell) {
                $column = $columns[$c];
                $w = $e['w'] * $column['width'] / $total;
                // Lines are the cell's own right and bottom edge; the first column and row add the left and top.
                $edge = fn (bool $on) => $on ? $bw : 0.0;
                $left = $edge($borders !== 'none' && $c === 0);
                $top = $edge($borders !== 'none' && $r === 0);
                $right = $edge($borders === 'all' || ($borders === 'outer' && $c === count($columns) - 1));
                $bottom = $edge($borders === 'all' || ($borders === 'outer' && $r === $lines - 1));
                $css = ($left > 0 ? "border-left: {$bw}mm solid {$this->ink};" : '').($top > 0 ? "border-top: {$bw}mm solid {$this->ink};" : '')
                    .($right > 0 ? "border-right: {$bw}mm solid {$this->ink};" : '').($bottom > 0 ? "border-bottom: {$bw}mm solid {$this->ink};" : '');
                $fill = $cell['fill'] ?? (($row['head'] ?? false) ? ($e['header_fill'] ?? null) : null) ?? ($e['fill'] ?? null);
                $iw = max(0.1, $w - 2 - $left - $right);
                $ih = max(0.1, $row['h'] - 0.8 - $top - $bottom);
                $align = $cell['align'] ?? $column['align'] ?? (($row['head'] ?? false) ? 'center' : 'left');
                $font = $this->type(['size' => $cell['size'] ?? $e['size'] ?? null, 'bold' => $cell['bold'] ?? false, 'color' => $e['color'] ?? null, 'italic' => $e['italic'] ?? null, 'underline' => $e['underline'] ?? null]);
                $inner = $this->aligned($cell['t'], $iw, $ih, $valign, $align, (float) ($cell['size'] ?? $e['size'] ?? $this->base), '', 1.3);
                $html .= '<div style="'.$this->place($x, $y, $iw, $ih).'padding: 0.4mm 1mm;'.$css.$font."text-align: {$align};"
                    .($fill ? 'background-color: '.$this->colour($fill).';' : '').'">'.$inner.'</div>';
                $x += $w;
            }
            $y += $row['h'];
        }

        return $html;
    }

    private function value(?string $source): string
    {
        return $source === null ? '' : (string) ($this->data['values'][$source] ?? '');
    }

    private function pick(?array $text): string
    {
        return (string) (($text[$this->locale] ?? null) ?: ($text['en'] ?? null) ?: ($text['ta'] ?? '') ?: '');
    }

    /** Escapes the text, puts the values in, and turns **bold**, *italic* and __underline__ into type. */
    private function richText(string $text, bool $blank): string
    {
        $filled = preg_replace_callback('/\{([a-z_]+\.[a-z0-9_.]+)\}/', function (array $m) use ($blank) {
            $value = $this->value($m[1]);
            // The number, time and page of the document are plain text, not a filled-in value.
            if (preg_match('/^(document|printed|page)\./', $m[1])) {
                return e($value);
            }

            // A value that is not there leaves a gap to write in.
            return $blank ? '<b>'.($value === '' ? str_repeat('&#160;', 14) : e($value)).'</b>' : e($value);
        }, e($text));

        return nl2br(preg_replace(['/\*\*(.+?)\*\*/s', '/\*(.+?)\*/s', '/__(.+?)__/s'], ['<b>$1</b>', '<i>$1</i>', '<u>$1</u>'], $filled));
    }
}
