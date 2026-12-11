<?php

namespace App\Services\Documents;

/**
 * Turns a stored layout into a PDF. Preview and print both come through here, so they cannot differ.
 * A layout holds data only: every text is escaped and every style value is a number or from a list.
 */
class LayoutRenderer
{
    public const FONTS = ['notosans', 'dejavusans', 'freesans', 'freeserif'];

    public const BLOCKS = ['header', 'field_grid', 'photos', 'table', 'text', 'signature_row', 'approver_row', 'footer'];

    /** Values a field or a {placeholder} may show. */
    public const SOURCES = [
        'member.name', 'member.code', 'member.husband_name', 'member.address', 'member.district', 'member.mobile1', 'member.mobile2', 'member.joined_on', 'member.aadhaar_masked',
        'branch.name', 'centre.code', 'centre.name', 'centre.leader_name', 'group.code',
        'loan.no', 'loan.date', 'loan.end_date', 'loan.amount', 'loan.amount_words', 'loan.term', 'loan.purpose', 'loan.documentation_fee',
        'loan.principal', 'loan.total_interest', 'loan.total_payable', 'loan.place', 'witness.1', 'witness.2',
        'sheet.date', 'sheet.centre', 'sheet.expected', 'template.title', 'template.note',
    ];

    /** Columns a table may show, by what fills it. */
    public const ROWS = [
        'schedule' => ['installment_no', 'due_date', 'principal_due', 'interest_due', 'total_due'],
        'collection_lines' => ['group', 'member_code', 'member_name', 'loan_no', 'expected', 'received', 'signature'],
    ];

    public const LOGO_PATH = '#^template-logos/[A-Za-z0-9]+\.(png|jpg|jpeg)$#';

    public function __construct(private MpdfRenderer $renderer) {}

    /**
     * @param  array<string, mixed>  $layout
     * @param  array{values: array<string, mixed>, rows?: list<array<string, mixed>>, approvers?: list<string>, photos?: array<string, ?string>}  $data
     */
    public function pdf(array $layout, array $data, string $locale, string $documentNo, string $printedAt): PdfResult
    {
        $table = collect($layout['blocks'])->firstWhere('type', 'table');
        $count = count($data['rows'] ?? []);

        // A table marked to stay on one page is tightened first, and paginated only if that is not enough.
        if ($table && ! empty($table['fit_one_page']) && $count > 0) {
            $perColumn = max((int) ($table['rows_per_column'] ?? 20), (int) ceil($count / max(1, (int) ($table['split'] ?? 1))));
            if ($perColumn <= (int) ($table['max_rows_per_column'] ?? $perColumn)) {
                foreach ([1.0, 0.92, 0.85] as $scale) {
                    $pdf = $this->output($layout, $data, $locale, $documentNo, $printedAt, $scale, $perColumn);
                    if ($pdf->pages === 1) {
                        return $pdf;
                    }
                }
            }
        }

        return $this->output($layout, $data, $locale, $documentNo, $printedAt, 1.0, (int) ($table['rows_per_column'] ?? 0));
    }

    private function output(array $layout, array $data, string $locale, string $documentNo, string $printedAt, float $scale, int $perColumn): PdfResult
    {
        // The running header and footer follow the document's language, not the screen's.
        $screen = app()->getLocale();
        app()->setLocale($locale);
        try {
            $header = collect($layout['blocks'])->firstWhere('type', 'header');

            return $this->renderer->render(
                $this->html($layout, $data, $locale, $scale, $perColumn),
                $documentNo,
                $printedAt,
                $layout['page']['size'] ?? 'A4',
                $layout['page']['orientation'] ?? 'P',
                ['margins' => $layout['page']['margins'] ?? [], 'title' => (string) ($data['values']['template.title'] ?? '') ?: $this->pick($header['title'] ?? null, $locale)],
            );
        } finally {
            app()->setLocale($screen);
        }
    }

    public function html(array $layout, array $data, string $locale, float $scale = 1.0, int $perColumn = 0): string
    {
        $style = $layout['style'] ?? [];
        $number = fn (string $key, float $default) => (float) ($style[$key] ?? $default);
        $base = $number('base_font_size', 9.5) * $scale;
        $heading = $number('heading_font_size', 11.5) * $scale;
        $cell = $number('table_font_size', 8) * $scale;
        $pad = $number('section_padding', 1.2) * $scale;
        $line = $number('line_height', 1.3);
        $font = in_array($style['latin_font'] ?? '', self::FONTS, true) ? $style['latin_font'] : 'notosans';
        $kind = in_array($style['border_style'] ?? '', ['solid', 'dashed', 'dotted', 'none'], true) ? $style['border_style'] : 'solid';
        $border = $number('border_width', 0.25).'mm '.$kind.' #000';

        $html = "<style>
            body { font-family: {$font}; font-size: {$base}pt; line-height: {$line}; color: #000; }
            table { width: 100%; border-collapse: collapse; }
            td, th { padding: {$pad}mm 2mm; vertical-align: top; }
            .box td, .box th, td.box { border: {$border}; }
            .section { text-align: center; font-weight: bold; font-size: {$heading}pt; padding: 2mm; border: {$border}; }
            .value { font-weight: bold; }
            .rows { font-size: {$cell}pt; }
            .rows th { background-color: #f2f2f2; border: {$border}; }
            .rows td { border: {$border}; }
        </style>";

        foreach ($layout['blocks'] as $block) {
            $title = $this->placeholders($this->pick($block['title'] ?? null, $locale), $data, plain: true);
            if ($title !== '' && $block['type'] !== 'header') {
                $html .= "<div class=\"section\">{$title}</div>";
            }
            $html .= match ($block['type']) {
                'header' => $this->header($block, $layout, $data, $locale),
                'field_grid' => $this->grid($block, $style, $data, $locale),
                'photos' => '<table><tr><td>'.$this->photos($block['boxes'] ?? [], $style, $data, $locale).'</td></tr></table>',
                'table' => $this->table($block, $data, $locale, $perColumn),
                'text' => ($body = $this->paragraphs($this->pick($block['text'] ?? null, $locale), $data)) === '' ? '' : '<table class="box"><tr><td>'.$body.'</td></tr></table>',
                'signature_row' => $this->signatures($block, $data, $locale),
                'approver_row' => $this->approvers($block, $data, $locale),
                'footer' => '<div style="font-size: '.($base - 1.5).'pt; margin-top: 2mm;">'.$this->paragraphs($this->pick($block['text'] ?? null, $locale), $data).'</div>',
                default => '',
            };
        }

        return $html;
    }

    private function header(array $block, array $layout, array $data, string $locale): string
    {
        $logo = $layout['logo'] ?? [];
        $path = preg_match(self::LOGO_PATH, (string) ($logo['path'] ?? ''))
            ? \Illuminate\Support\Facades\Storage::disk('private')->path($logo['path'])
            : resource_path('images/cdp-logo.png');
        $width = (float) ($logo['width'] ?? 38);
        $height = (float) ($logo['reserved_height'] ?? 0);
        $image = ! empty($block['logo']) && is_file($path) ? '<img src="'.e($path).'" style="width: '.$width.'mm;">' : '';
        $text = '<div style="font-size: 18pt; font-weight: bold;">'.e($this->pick($block['title'] ?? null, $locale)).'</div>'
            .'<div style="font-size: 11pt; font-weight: bold;">'.nl2br(e($this->pick($block['subtitle'] ?? null, $locale))).'</div>';
        $align = $logo['align'] ?? 'left';

        if ($image === '' || $align === 'center') {
            return '<table class="box"><tr><td style="text-align: center;">'.($image === '' ? '' : $image.'<br>').$text.'</td></tr></table>';
        }
        $imageCell = '<td style="width: '.($width + 6).'mm; text-align: center;'.($height ? " height: {$height}mm;" : '').'">'.$image.'</td>';
        $textCell = '<td style="text-align: center;">'.$text.'</td>';

        return '<table class="box"><tr>'.($align === 'right' ? $textCell.$imageCell : $imageCell.$textCell).'</tr></table>';
    }

    private function grid(array $block, array $style, array $data, string $locale): string
    {
        $columns = max(1, min(4, (int) ($block['columns'] ?? 1)));
        $fields = array_values(array_filter($block['fields'] ?? [], fn (array $f) => ($f['visible'] ?? true)
            && (empty($f['hide_if_empty']) || (string) ($data['values'][$f['source'] ?? ''] ?? '') !== '')));
        if ($fields === []) {
            return '';
        }

        // Fields flow left to right and wrap, so a new one never needs the others moved.
        $rows = [[]];
        $used = 0;
        foreach ($fields as $field) {
            $span = max(1, min($columns, (int) ($field['width'] ?? 1)));
            if ($used + $span > $columns) {
                $rows[] = [];
                $used = 0;
            }
            $rows[count($rows) - 1][] = $field + ['span' => $span];
            $used += $span;
        }

        $label = (float) ($style['label_width'] ?? 26) / $columns;
        $value = 100 / $columns - $label;
        $stacked = ! empty($block['stacked']);
        $html = '<table class="box">';
        foreach ($rows as $row) {
            $top = $bottom = '';
            foreach ($row as $field) {
                $name = e($this->pick($field['label'] ?? null, $locale));
                $shown = '<b>'.nl2br(e((string) ($data['values'][$field['source'] ?? ''] ?? ''))).'</b>';
                $span = $field['span'];
                if ($stacked) {
                    $top .= '<td colspan="'.$span.'" style="width: '.(100 / $columns * $span).'%;">'.$name.'</td>';
                    $bottom .= '<td colspan="'.$span.'">'.$shown.'</td>';
                } else {
                    $top .= '<td style="width: '.$label.'%; text-align: right;">'.$name.' :</td>'
                        .'<td colspan="'.($span * 2 - 1).'" style="width: '.($value + 100 / $columns * ($span - 1)).'%;">'.$shown.'</td>';
                }
            }
            $html .= "<tr>{$top}</tr>".($stacked ? "<tr>{$bottom}</tr>" : '');
        }
        $html .= '</table>';

        if (empty($block['photos'])) {
            return $html;
        }

        return '<table><tr><td style="width: 66%; padding: 0;">'.$html.'</td><td style="padding: 0 0 0 2mm;">'.$this->photos($block['photos'], $style, $data, $locale).'</td></tr></table>';
    }

    private function photos(array $boxes, array $style, array $data, string $locale): string
    {
        $width = (float) ($style['photo_width'] ?? 30);
        $height = (float) ($style['photo_height'] ?? 37);
        $cells = '';
        foreach ($boxes as $box) {
            $path = $data['photos'][$box] ?? null;
            $inside = $path ? '<img src="'.e($path).'" style="width: '.($width - 2).'mm; height: '.($height - 2).'mm;">'
                : e(__('application.'.($box === 'member' ? 'photo_member' : 'photo_husband'), [], $locale));
            $cells .= '<td style="width: '.$width.'mm; height: '.$height.'mm; border: 0.3mm solid #000; text-align: center; vertical-align: middle; font-size: 7.5pt;">'.$inside.'</td><td style="width: 2mm;"></td>';
        }

        return "<table style=\"width: auto;\"><tr>{$cells}</tr></table>";
    }

    private function table(array $block, array $data, string $locale, int $perColumn): string
    {
        $headers = $block['headers'] ?? [];
        $rows = $data['rows'] ?? [];
        $split = max(1, min(3, (int) ($block['split'] ?? 1)));

        $one = function (array $rows) use ($headers, $locale): string {
            $html = '<table class="rows" autosize="1"><thead><tr>';
            foreach ($headers as $h) {
                $html .= '<th style="'.$this->column($h).'">'.e($this->pick($h['label'] ?? null, $locale)).'</th>';
            }
            $html .= '</tr></thead><tbody>';
            foreach ($rows as $row) {
                $html .= '<tr>';
                foreach ($headers as $h) {
                    $html .= '<td style="'.$this->column($h).'">'.e((string) ($row[$h['key']] ?? '')).'</td>';
                }
                $html .= '</tr>';
            }

            return $html.'</tbody></table>';
        };

        // One column breaks across pages by itself and repeats its heading row.
        if ($split === 1) {
            return $one($rows);
        }

        $perColumn = $perColumn ?: 20;
        $pages = [];
        foreach (array_chunk($rows, $perColumn * $split) as $page) {
            $html = '<table><tr>';
            for ($i = 0; $i < $split; $i++) {
                $part = array_slice($page, $i * $perColumn, $perColumn);
                $html .= '<td style="width: '.(100 / $split).'%; padding: 0 1mm;">'.($part ? $one($part) : '').'</td>';
            }
            $pages[] = $html.'</tr></table>';
        }

        return implode('<pagebreak />', $pages);
    }

    private function column(array $header): string
    {
        $align = in_array($header['align'] ?? '', ['left', 'center', 'right'], true) ? $header['align'] : 'left';

        return "text-align: {$align};".(isset($header['width']) ? ' width: '.(float) $header['width'].'mm;' : '');
    }

    private function signatures(array $block, array $data, string $locale): string
    {
        $signers = $block['signers'] ?? [];
        if ($signers === []) {
            return '';
        }
        $height = (float) ($block['height'] ?? 22);
        $width = 100 / count($signers);
        $html = '<table class="box"><tr>';
        foreach ($signers as $signer) {
            $value = e((string) ($data['values'][$signer['source'] ?? ''] ?? ''));
            $label = e($this->pick($signer['label'] ?? null, $locale));
            $inline = ! empty($signer['inline']);
            $html .= '<td style="width: '.$width.'%; height: '.$height.'mm; vertical-align: bottom; text-align: '.($inline ? 'left' : 'center').';">'
                .($inline ? "{$label} &nbsp; {$value}" : ($value === '' ? '' : "{$value}<br>").$label).'</td>';
        }

        return $html.'</tr></table>';
    }

    /** One box for each active approval level, after the boxes the layout asks for. */
    private function approvers(array $block, array $data, string $locale): string
    {
        $height = (float) ($block['height'] ?? 24);
        $names = $data['approvers'] ?? [];
        $lead = implode('<br>', array_map(
            fn (array $field) => e($this->pick($field['label'] ?? null, $locale)).' : '.e((string) ($data['values'][$field['source'] ?? ''] ?? '')),
            $block['lead'] ?? [],
        ));
        $html = '<table class="box"><tr>';
        if ($lead !== '') {
            $html .= '<td style="width: 25%; height: '.$height.'mm; vertical-align: bottom;">'.$lead.'</td>';
        }
        foreach ($names as $name) {
            $html .= '<td style="width: '.(($lead === '' ? 100 : 75) / count($names)).'%; height: '.$height.'mm; vertical-align: bottom; text-align: center;">'.e($name).'</td>';
        }

        return $html.'</tr></table>';
    }

    private function paragraphs(string $text, array $data): string
    {
        $html = '';
        foreach (preg_split('/\R{2,}/', $text) as $paragraph) {
            // An empty note leaves no empty paragraph behind.
            if (trim($paragraph) === '{template.note}' && (string) ($data['values']['template.note'] ?? '') === '') {
                continue;
            }
            $html .= '<p style="text-align: justify;">'.nl2br($this->placeholders($paragraph, $data)).'</p>';
        }

        return $html;
    }

    /** Escapes the text, then puts the values in. A missing value leaves dots to write on. */
    private function placeholders(string $text, array $data, bool $plain = false): string
    {
        return preg_replace_callback('/\{([a-z]+\.[a-z0-9_]+)\}/', function (array $match) use ($data, $plain) {
            if (! in_array($match[1], self::SOURCES, true)) {
                return $match[0];
            }
            $value = (string) ($data['values'][$match[1]] ?? '');
            if ($plain) {
                return e($value);
            }

            return $match[1] === 'template.note' ? e($value) : '<b>'.e($value === '' ? str_repeat('.', 50) : $value).'</b>';
        }, e($text));
    }

    private function pick(?array $text, string $locale): string
    {
        return (string) (($text[$locale] ?? null) ?: ($text['en'] ?? null) ?: ($text['ta'] ?? '') ?: '');
    }

    /** Made-up values for previews and test prints, so no real person is on a draft. */
    public static function sample(string $locale): array
    {
        $values = array_combine(self::SOURCES, array_map(fn (string $source) => '['.$source.']', self::SOURCES));
        $values['template.note'] = '';
        $values['template.title'] = '';
        $rows = [];
        for ($i = 1; $i <= 40; $i++) {
            $rows[] = [
                'installment_no' => $i, 'due_date' => '01-01-2026', 'principal_due' => '750.00', 'interest_due' => '230.00', 'total_due' => '980.00',
                'group' => 'G-1', 'member_code' => "M{$i}", 'member_name' => $locale === 'ta' ? 'மாதிரி பெயர்' : 'Sample name', 'loan_no' => "L-{$i}",
                'expected' => '980.00', 'received' => '', 'signature' => '',
            ];
        }

        return ['values' => $values, 'rows' => $rows, 'approvers' => \App\Models\ApprovalLevel::active()->pluck('name')->all(), 'photos' => []];
    }
}
