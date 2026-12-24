<?php

namespace App\Services\Documents;

use Illuminate\Support\Facades\Storage;

/**
 * Turns a stored layout into a PDF. Preview and print both come through here, so they cannot differ.
 * A layout holds data only: every text is escaped and every style value is a number or from a list.
 */
class LayoutRenderer
{
    public function __construct(private readonly MpdfRenderer $renderer) {}

    /**
     * @param  array<string, mixed>  $layout
     * @param  array{values: array<string, string>, rows: array<string, list<array<string, string>>>, approvers: list<string>, photos: array<string, ?string>}  $data
     */
    public function pdf(array $layout, array $data, string $locale, string $documentNo, string $printedAt, string $title, ?string $scanCode = null): PdfResult
    {
        // The page footer follows the document's language, not the screen's.
        $screen = app()->getLocale();
        app()->setLocale($locale);
        try {
            $placed = ($layout['version'] ?? 1) === 2;
            // Placed elements are measured from the paper's corner, so the writer is given no margins.
            $page = $placed ? ['margins' => array_fill_keys(['top', 'right', 'bottom', 'left'], 0)] + $layout['page'] : $layout['page'];

            return $this->renderer->render($this->html($layout, $data, $locale, ['document_no' => $documentNo, 'printed_at' => $printedAt, 'scan_code' => $scanCode ?? $documentNo]), $documentNo, $printedAt, $page + ['scan_code' => $scanCode ?? $documentNo], $title, $placed);
        } finally {
            app()->setLocale($screen);
        }
    }

    public function html(array $layout, array $data, string $locale, array $context = []): string
    {
        if (($layout['version'] ?? 1) === 2) {
            return (new ElementRenderer)->html($layout, $data, $locale, $context);
        }
        $style = $layout['style'] ?? [];
        $base = $style['base_size'] ?? 10;
        $line = $style['line_height'] ?? 1.3;
        $border = ($style['border_width'] ?? 0.25).'mm solid '.Catalog::palette()[$style['border_color'] ?? 'black'];
        $latin = config('documents.font_latin');

        $html = "<style>
            body { font-family: {$latin}; font-size: {$base}pt; line-height: {$line}; }
            table { width: 100%; border-collapse: collapse; }
            td, th { padding: 1.2mm 2mm; vertical-align: top; }
            .box td, .box th, td.box { border: {$border}; }
            .section { text-align: center; font-weight: bold; padding: 2mm; border: {$border}; }
            .rows th { background-color: #f2f2f2; border: {$border}; }
            .rows td { border: {$border}; height: 6mm; }
            p { margin: 0 0 1.5mm 0; }
        </style>";

        foreach ($layout['blocks'] as $block) {
            $body = match ($block['type']) {
                'header' => $this->header($block, $data, $locale),
                'field_grid' => $this->grid($block, $data, $locale),
                'photo_box' => '<table><tr><td style="text-align: '.($block['align'] ?? 'left').';">'.$this->photos($block['slots'], $data, $locale).'</td></tr></table>',
                'text' => $this->text($block, $data, $locale),
                'table' => $this->table($block, $data, $locale),
                'signature_row' => $this->signatures($block, $data, $locale),
                'approver_row' => $this->approvers($block, $data, $locale),
                'divider' => '<hr style="margin: 1mm 0;" />',
                'spacer' => '<div style="height: '.$block['height'].'mm;"></div>',
                'image' => $this->image($block),
                default => '',
            };
            $title = $this->fill($this->pick($block['title'] ?? null, $locale), $data);
            if ($title !== '' && $block['type'] !== 'header') {
                $body = "<div class=\"section\">{$title}</div>".$body;
            }
            $css = $this->css($block);
            $html .= $css === '' ? $body : "<div style=\"{$css}\">{$body}</div>";
        }

        return $html;
    }

    private function css(array $block): string
    {
        $css = [
            isset($block['size']) ? "font-size: {$block['size']}pt" : null,
            empty($block['bold']) ? null : 'font-weight: bold',
            empty($block['italic']) ? null : 'font-style: italic',
            empty($block['underline']) ? null : 'text-decoration: underline',
            isset($block['align']) ? "text-align: {$block['align']}" : null,
            isset($block['color']) ? 'color: '.Catalog::palette()[$block['color']] : null,
            isset($block['space_before']) ? "margin-top: {$block['space_before']}mm" : null,
            isset($block['line_height']) ? "line-height: {$block['line_height']}" : null,
        ];

        return implode('; ', array_filter($css));
    }

    private function box(array $block): string
    {
        return ($block['border'] ?? true) ? ' class="box"' : '';
    }

    private function header(array $block, array $data, string $locale): string
    {
        $logo = $block['logo'] ?? null;
        $path = match (true) {
            $logo === 'default' => resource_path('images/cdp-logo.png'),
            $logo !== null => $this->asset($logo),
            default => null,
        };
        $width = $block['logo_width'] ?? 38;
        $size = ($block['size'] ?? 18);
        $text = '<div style="font-size: '.$size.'pt; font-weight: bold;">'.$this->fill($this->pick($block['title'] ?? null, $locale), $data).'</div>'
            .'<div style="font-size: '.round($size * 0.6, 1).'pt; font-weight: bold;">'.nl2br($this->fill($this->pick($block['subtitle'] ?? null, $locale), $data)).'</div>';
        $image = $path ? '<td style="width: '.($width + 6).'mm; text-align: center;"><img src="'.e($path).'" style="width: '.$width.'mm;" /></td>' : '';

        return '<table'.$this->box($block).'><tr>'.$image.'<td style="text-align: center; vertical-align: middle;">'.$text.'</td></tr></table>';
    }

    private function grid(array $block, array $data, string $locale): string
    {
        $columns = $block['columns'] ?? 1;
        $fields = array_values(array_filter($block['fields'], fn (array $f) => ($f['visible'] ?? true)
            && (empty($f['hide_if_empty']) || $this->value($data, $f['source'] ?? null) !== '')));
        if ($fields === []) {
            return '';
        }

        // Fields flow left to right and wrap, so a new one never needs the others moved.
        $rows = [[]];
        $used = 0;
        foreach ($fields as $field) {
            $span = min($columns, $field['span'] ?? 1);
            if ($used + $span > $columns) {
                $rows[] = [];
                $used = 0;
            }
            $rows[count($rows) - 1][] = $field + ['width' => $span];
            $used += $span;
        }

        $label = ($block['label_width'] ?? 36) / $columns;
        $value = 100 / $columns - $label;
        $html = '<table'.$this->box($block).'>';
        foreach ($rows as $row) {
            $top = $bottom = '';
            foreach ($row as $field) {
                $name = $this->fill($this->pick($field['label'], $locale), $data);
                $shown = '<b>'.nl2br(e($this->value($data, $field['source'] ?? null))).'</b>';
                $span = $field['width'];
                if (! empty($block['stacked'])) {
                    $top .= '<td colspan="'.$span.'" style="width: '.(100 / $columns * $span).'%; text-align: center;">'.$name.'</td>';
                    $bottom .= '<td colspan="'.$span.'" style="text-align: center; height: 8mm;">'.$shown.'</td>';
                } else {
                    $top .= '<td style="width: '.$label.'%; text-align: right;">'.$name.' :</td>'
                        .'<td colspan="'.($span * 2 - 1).'" style="width: '.($value + 100 / $columns * ($span - 1)).'%;">'.$shown.'</td>';
                }
            }
            $html .= "<tr>{$top}</tr>".($bottom === '' ? '' : "<tr>{$bottom}</tr>");
        }
        $html .= '</table>';

        if (empty($block['photos'])) {
            return $html;
        }
        $needed = array_sum(array_map(fn (array $slot) => ($slot['width'] ?? 30) + 6, $block['photos']));

        return '<table'.$this->box($block).'><tr><td style="padding: 0;">'.$html.'</td><td style="width: '.$needed.'mm; padding: 1mm 0 1mm 2mm;">'
            .$this->photos($block['photos'], $data, $locale).'</td></tr></table>';
    }

    private function photos(array $slots, array $data, string $locale): string
    {
        $cells = '';
        foreach ($slots as $slot) {
            $width = $slot['width'] ?? 30;
            $height = $slot['height'] ?? 37;
            $path = $data['photos'][$slot['source']] ?? null;
            $inside = $path ? '<img src="'.e($path).'" style="width: '.($width - 2).'mm; height: '.($height - 2).'mm;" />'
                : e(__("designer.photos.{$slot['source']}", [], $locale).' - '.__('application.paste_photo', [], $locale));
            $cells .= '<td style="width: '.$width.'mm; height: '.$height.'mm; border: 0.3mm solid #000; text-align: center; vertical-align: middle; font-size: 7pt;">'.$inside.'</td><td style="width: 3mm;"></td>';
        }

        return "<table style=\"width: auto;\"><tr>{$cells}</tr></table>";
    }

    private function text(array $block, array $data, string $locale): string
    {
        $html = '';
        foreach (preg_split('/\R{2,}/', $this->pick($block['text'], $locale)) as $paragraph) {
            $html .= '<p>'.nl2br($this->rich($this->fill($paragraph, $data, blank: true))).'</p>';
        }

        return ($block['border'] ?? true) ? '<table class="box"><tr><td style="text-align: '.($block['align'] ?? 'justify').';">'.$html.'</td></tr></table>' : $html;
    }

    private function table(array $block, array $data, string $locale): string
    {
        $columns = $block['columns'];
        $rows = is_int($block['rows']) ? array_fill(0, $block['rows'], []) : ($data['rows'][$block['rows']] ?? []);
        $split = $block['split'] ?? 1;

        $one = function (array $part) use ($columns, $locale, $data): string {
            $html = '<table class="rows"><thead><tr>';
            foreach ($columns as $column) {
                $html .= '<th style="'.$this->column($column).'">'.$this->fill($this->pick($column['header'], $locale), $data).'</th>';
            }
            $html .= '</tr></thead><tbody>';
            foreach ($part as $row) {
                $html .= '<tr>';
                foreach ($columns as $column) {
                    $key = isset($column['source']) ? explode('.', $column['source'], 2)[1] : null;
                    $html .= '<td style="'.$this->column($column).'">'.e((string) ($row[$key] ?? '')).'</td>';
                }
                $html .= '</tr>';
            }

            return $html.'</tbody></table>';
        };

        // One column breaks across pages by itself and repeats its heading row.
        if ($split === 1) {
            return $one($rows);
        }
        $per = max($block['rows_per_column'] ?? 25, (int) ceil(count($rows) / $split));
        $html = '<table><tr>';
        for ($i = 0; $i < $split; $i++) {
            $part = array_slice($rows, $i * $per, $per);
            $html .= '<td style="width: '.(100 / $split).'%; padding: 0 1mm;">'.($part ? $one($part) : '').'</td>';
        }

        return $html.'</tr></table>';
    }

    private function column(array $column): string
    {
        return 'text-align: '.($column['align'] ?? 'left').';'.(isset($column['width']) ? " width: {$column['width']}mm;" : '');
    }

    private function signatures(array $block, array $data, string $locale): string
    {
        if ($block['signers'] === []) {
            return '';
        }
        $height = $block['height'] ?? 22;
        $lead = $this->lead($block, $data, $locale);
        $width = ($lead === '' ? 100 : 75) / count($block['signers']);
        $html = '<table'.$this->box($block).'><tr>';
        if ($lead !== '') {
            $html .= '<td style="width: 25%; height: '.$height.'mm; vertical-align: bottom;">'.$lead.'</td>';
        }
        foreach ($block['signers'] as $signer) {
            $value = e($this->value($data, $signer['source'] ?? null));
            $label = $this->fill($this->pick($signer['label'], $locale), $data);
            $inline = ! empty($signer['inline']);
            $html .= '<td style="width: '.$width.'%; height: '.$height.'mm; vertical-align: bottom; text-align: '.($inline ? 'left' : 'center').';">'
                .($inline ? "{$label} &#160; {$value}" : ($value === '' ? '' : "{$value}<br />").$label).'</td>';
        }

        return $html.'</tr></table>';
    }

    /** One box for each active loan approval level, after the lines the layout asks for. */
    private function approvers(array $block, array $data, string $locale): string
    {
        $height = $block['height'] ?? 24;
        $names = $data['approvers'];
        $lead = $this->lead($block, $data, $locale);
        $html = '<table'.$this->box($block).'><tr>';
        if ($lead !== '' || $names === []) {
            $html .= '<td style="width: 25%; height: '.$height.'mm; vertical-align: bottom;">'.$lead.'</td>';
        }
        foreach ($names as $name) {
            $html .= '<td style="width: '.(($lead === '' ? 100 : 75) / count($names)).'%; height: '.$height.'mm; vertical-align: bottom; text-align: center;">'.e($name).'</td>';
        }

        return $html.'</tr></table>';
    }

    /** Lines such as place and date, in the first cell of a row of boxes. */
    private function lead(array $block, array $data, string $locale): string
    {
        return implode('<br />', array_map(
            fn (array $field) => $this->fill($this->pick($field['label'], $locale), $data).' : '.e($this->value($data, $field['source'] ?? null)),
            $block['lead'] ?? [],
        ));
    }

    private function image(array $block): string
    {
        $image = '<img src="'.e($this->asset($block['asset'])).'" style="width: '.$block['width'].'mm;" />';
        if (($block['position'] ?? 'flow') !== 'absolute') {
            return '<div>'.$image.'</div>';
        }

        return '<div style="position: absolute; left: '.($block['x'] ?? 0).'mm; top: '.($block['y'] ?? 0).'mm; width: '.$block['width'].'mm;">'.$image.'</div>';
    }

    private function asset(string $name): string
    {
        return Storage::disk('private')->path("uploads/template-assets/{$name}");
    }

    private function value(array $data, ?string $source): string
    {
        return $source === null ? '' : (string) ($data['values'][$source] ?? '');
    }

    /** Escapes the text, then puts the values in. A missing value in running text leaves dots to write on. */
    private function fill(string $text, array $data, bool $blank = false): string
    {
        return preg_replace_callback('/\{([a-z_]+\.[a-z0-9_.]+)\}/', function (array $match) use ($data, $blank) {
            $value = $this->value($data, $match[1]);

            return $blank ? '<b>'.e($value === '' ? str_repeat('.', 40) : $value).'</b>' : e($value);
        }, e($text));
    }

    /** **bold**, *italic* and __underline__, applied to text that is already escaped. */
    private function rich(string $html): string
    {
        return preg_replace(['/\*\*(.+?)\*\*/s', '/\*(.+?)\*/s', '/__(.+?)__/s'], ['<b>$1</b>', '<i>$1</i>', '<u>$1</u>'], $html);
    }

    private function pick(?array $text, string $locale): string
    {
        return (string) (($text[$locale] ?? null) ?: ($text['en'] ?? null) ?: ($text['ta'] ?? '') ?: '');
    }
}
