<?php

namespace App\Services\Documents;

use App\Exceptions\RuleException;
use Closure;
use Illuminate\Support\Facades\Storage;

/**
 * The one definition of what a layout may hold. Unknown keys are refused, every value has a type and a
 * range, and there is no key for a font anywhere.
 */
class LayoutSchema
{
    public const ASSET = '/^[0-9a-f-]{36}\.(png|jpg|jpeg)$/';

    /** Settings any block may carry besides its own. */
    private const COMMON = ['id', 'type', 'title', 'size', 'bold', 'italic', 'underline', 'align', 'color', 'border', 'space_before', 'line_height'];

    private array $sources;

    private array $palette;

    private array $sizes;

    private array $ranges;

    private function __construct()
    {
        $this->sources = array_keys(Catalog::sources());
        $this->palette = array_keys(Catalog::palette());
        $this->sizes = array_keys(Catalog::pageSizes());
        $this->ranges = Catalog::ranges();
    }

    private function range(string $name): Closure
    {
        return $this->number(...$this->ranges[$name]);
    }

    /** @throws RuleException naming the first place that is wrong */
    public static function validate(mixed $layout): void
    {
        self::refuseFonts($layout, 'layout');
        (new self)->layout($layout);
    }

    /** 'sheet', 'loan' or 'member': what the layout's data must come from. */
    public static function owner(array $layout): string
    {
        $uses = [];
        array_walk_recursive($layout, function ($value) use (&$uses) {
            if (! is_string($value)) {
                return;
            }
            if (in_array($value, ['schedule', 'collection_lines'], true)) {
                $uses[] = $value === 'schedule' ? 'loan' : 'sheet';
            }
            preg_match_all('/(?<![\w.])(sheet|loan|plan|witness)\.[a-z0-9_]/', $value, $found);
            foreach ($found[1] as $prefix) {
                $uses[] = $prefix === 'sheet' ? 'sheet' : 'loan';
            }
        });

        return match (true) {
            in_array('sheet', $uses, true) => 'sheet',
            in_array('loan', $uses, true) => 'loan',
            default => 'member',
        };
    }

    /** Every data field and table row source a layout reads: bindings, tokens in text and conditions. @return list<string> */
    public static function used(array $layout): array
    {
        $uses = [];
        array_walk_recursive($layout, function ($value) use (&$uses) {
            if (! is_string($value)) {
                return;
            }
            if (isset(FieldRegistry::ROWS[$value])) {
                $uses[] = $value;
            }
            preg_match_all('/(?<![\w.])(?:member|nominee|group|centre|branch|loan|plan|witness|date|sheet)\.[a-z0-9_]+(?:\.[a-z0-9_]+)?/', $value, $found);
            array_push($uses, ...$found[0]);
        });

        return array_values(array_unique($uses));
    }

    private static function refuseFonts(mixed $value, string $path): void
    {
        foreach (is_array($value) ? $value : [] as $key => $inner) {
            if (in_array(str_replace(['_', '-'], '', strtolower((string) $key)), ['font', 'fontfamily'], true)) {
                throw new RuleException('The font of a document cannot be chosen.', "{$path}.{$key}");
            }
            self::refuseFonts($inner, "{$path}.{$key}");
        }
    }

    private bool $placed = false;

    private function layout(mixed $layout): void
    {
        // Version 2 places every element at its own position on the page; version 1 stacks blocks.
        if (is_array($layout) && ($layout['version'] ?? 1) === 2) {
            $this->placed = true;
            $this->object($layout, 'layout', [
                'version' => $this->in([2]), 'locale' => $this->in(['ta', 'en']),
                'page' => $this->pageRule(), 'style' => $this->styleRule(),
                'elements' => fn ($v, $p) => $this->elements($v, $p),
            ], ['version', 'page', 'elements']);

            return;
        }
        $this->object($layout, 'layout', [
            'page' => $this->pageRule(), 'style' => $this->styleRule(),
            'blocks' => fn ($v, $p) => $this->blocks($v, $p),
        ], ['page', 'blocks']);
    }

    private function pageRule(): Closure
    {
        return fn ($v, $p) => $this->object($v, $p, [
            'size' => $this->in($this->sizes),
            'orientation' => $this->in(['P', 'L']),
            'margins' => fn ($m, $mp) => $this->object($m, $mp, array_fill_keys(['top', 'right', 'bottom', 'left'], $this->range('margin'))),
        ], ['size', 'orientation', 'margins']);
    }

    private function styleRule(): Closure
    {
        return fn ($v, $p) => $this->object($v, $p, [
            'base_size' => $this->range('base_size'), 'line_height' => $this->range('line_height'),
            'border_width' => $this->range('border_width'), 'border_color' => $this->in($this->palette),
        ]);
    }

    /** Version 2: a list of elements, each with its own place on the page. The order is the layering, last on top. */
    private function elements(mixed $elements, string $path): void
    {
        $this->list($elements, $path, 1, 300, function ($element, $p) {
            if (! is_array($element) || ! isset(Catalog::ELEMENTS[$element['type'] ?? ''])) {
                $this->fail($p.'.type', 'This is not an element type.');
            }
            [$rules, $required] = $this->elementRules($element['type']);
            $this->object($element, $p, $this->placement() + $rules, ['id', 'type', 'x', 'y', 'w', 'h', ...$required]);
            if ($element['type'] === 'table') {
                $this->placedTable($element, $p);
            }
        });
        $ids = array_column($elements, 'id');
        if (count($ids) !== count(array_unique($ids))) {
            $this->fail($path, 'Every element needs its own id.');
        }
    }

    /** What every element has: where it is, how big, and how it looks. Rotation is 0 for now. */
    private function placement(): array
    {
        return [
            'id' => $this->pattern('/^[A-Za-z0-9_-]{1,40}$/'), 'type' => $this->in(array_keys(Catalog::ELEMENTS)),
            'x' => $this->range('position'), 'y' => $this->range('position'), 'w' => $this->range('position'), 'h' => $this->range('position'),
            'rotation' => $this->in([0]),
            'size' => $this->range('size'), 'bold' => $this->boolean(), 'italic' => $this->boolean(), 'underline' => $this->boolean(),
            'align' => $this->in(['left', 'center', 'right', 'justify']), 'valign' => $this->in(['top', 'middle', 'bottom']),
            'color' => $this->in($this->palette), 'fill' => $this->in($this->palette),
            'border' => $this->boolean(), 'border_width' => $this->range('border_width'), 'padding' => $this->range('padding'),
            'line_height' => $this->range('line_height'),
            'show_if' => fn ($v, $p) => $this->condition($v, $p),
        ];
    }

    /** "Show only if": one field, one test, one value. There are no formulas. */
    private function condition(mixed $condition, string $path): void
    {
        $this->object($condition, $path, [
            'field' => $this->source(), 'operator' => $this->in(Catalog::OPERATORS),
            'value' => fn ($v, $p) => $v === null ? null : $this->string(200)($v, $p),
        ], ['field', 'operator']);
        if (in_array($condition['operator'], ['equals', 'not_equals'], true) && ! array_key_exists('value', $condition)) {
            $this->fail("{$path}.value", 'This is required.');
        }
    }

    /** @return array{0: array<string, Closure>, 1: list<string>} */
    private function elementRules(string $type): array
    {
        return match ($type) {
            'text' => [['text' => $this->words(5000)], ['text']],
            'field' => [['source' => $this->source()], ['source']],
            'rect', 'line', 'qr' => [[], []],
            'photo' => [['source' => $this->in(FieldRegistry::PHOTOS)], ['source']],
            'signature' => [['label' => $this->words(), 'source' => $this->source()], ['label']],
            'image' => [['asset' => fn ($v, $p) => $v === 'default' ? null : $this->asset($v, $p)], ['asset']],
            'table' => [[
                'rows' => fn ($v, $p) => is_string($v) ? $this->in(array_keys(FieldRegistry::ROWS))($v, $p) : $this->integer(...$this->ranges['table_rows'])($v, $p),
                'row_height' => $this->range('row_height'),
                'row_heights' => fn ($v, $p) => $this->list($v, $p, $this->ranges['table_rows'][0], $this->ranges['table_rows'][1], fn ($n, $np) => $this->range('row_height')($n, $np)),
                'from_row' => $this->integer(1, 5000), 'header_fill' => $this->in($this->palette),
                'show_header' => $this->boolean(), 'borders' => $this->in(['all', 'outer', 'none']),
                'columns' => fn ($v, $p) => $this->list($v, $p, $this->ranges['table_columns'][0], $this->ranges['table_columns'][1], fn ($c, $cp) => $this->object($c, $cp, [
                    'header' => $this->words(), 'source' => $this->string(80), 'write_in' => $this->boolean(),
                    'width' => $this->number(5, 400), 'align' => $this->in(['left', 'center', 'right']),
                ], ['width'])),
                'cells' => fn ($v, $p) => $this->cells($v, $p),
            ], ['rows', 'columns']],
        };
    }

    /** Cell text and bindings of a fixed table, keyed "row:column". */
    private function cells(mixed $cells, string $path): void
    {
        if (! is_array($cells) || ($cells !== [] && array_is_list($cells)) || count($cells) > 2400) {
            $this->fail($path, 'This must be an object of cells.');
        }
        foreach ($cells as $key => $cell) {
            if (! is_string($key) || ! preg_match('/^\d{1,3}:\d{1,2}$/', $key)) {
                $this->fail("{$path}.{$key}", 'A cell is named row:column, such as 0:1.');
            }
            $this->object($cell, "{$path}.{$key}", [
                'text' => $this->words(), 'source' => $this->source(), 'bold' => $this->boolean(),
                'align' => $this->in(['left', 'center', 'right']), 'size' => $this->range('size'),
                'fill' => $this->in($this->palette),
            ]);
            if (isset($cell['text'], $cell['source'])) {
                $this->fail("{$path}.{$key}", 'A cell has either text or a source.');
            }
        }
    }

    /** A table with rows from the data takes its columns from them; a fixed one may hold anything. */
    private function placedTable(array $element, string $path): void
    {
        $rows = $element['rows'] ?? null;
        foreach ($element['columns'] ?? [] as $i => $column) {
            $source = $column['source'] ?? null;
            if ($source === null) {
                continue;
            }
            $allowed = is_string($rows) ? array_map(fn ($key) => "{$rows}.{$key}", FieldRegistry::ROWS[$rows][1]) : [];
            if (! in_array($source, $allowed, true)) {
                $this->fail("{$path}.columns.{$i}.source", "{$source} is not a column of these rows.");
            }
        }
        if (isset($element['row_heights']) && is_int($rows) && count($element['row_heights']) !== $rows) {
            $this->fail("{$path}.row_heights", 'There must be one height for each row.');
        }
    }

    private function blocks(mixed $blocks, string $path): void
    {
        $this->list($blocks, $path, 1, 60, function ($block, $p) {
            if (! is_array($block) || ! in_array($block['type'] ?? null, Catalog::BLOCKS, true)) {
                $this->fail($p.'.type', 'This is not a block type.');
            }
            [$rules, $required] = $this->rules($block['type']);
            $this->object($block, $p, $this->common() + $rules, ['id', 'type', ...$required]);
        });
        $ids = array_column($blocks, 'id');
        if (count($ids) !== count(array_unique($ids))) {
            $this->fail($path, 'Every block needs its own id.');
        }
    }

    private function common(): array
    {
        $checks = [
            'id' => $this->pattern('/^[A-Za-z0-9_-]{1,40}$/'), 'type' => $this->in(Catalog::BLOCKS), 'title' => $this->words(),
            'size' => $this->number(6, 30), 'bold' => $this->boolean(), 'italic' => $this->boolean(), 'underline' => $this->boolean(),
            'align' => $this->in(['left', 'center', 'right', 'justify']), 'color' => $this->in($this->palette),
            'border' => $this->boolean(), 'space_before' => $this->number(0, 60), 'line_height' => $this->number(1, 2.5),
        ];

        return array_intersect_key($checks, array_flip(self::COMMON));
    }

    /** @return array{0: array<string, Closure>, 1: list<string>} the block's own settings and which must be there */
    private function rules(string $type): array
    {
        $photos = fn ($v, $p) => $this->list($v, $p, 1, 4, fn ($slot, $sp) => $this->object($slot, $sp, [
            'source' => $this->in(FieldRegistry::PHOTOS), 'width' => $this->number(10, 80), 'height' => $this->number(10, 100),
        ], ['source']));
        $labelled = fn (array $extra, array $required) => fn ($v, $p) => $this->list($v, $p, 0, 40, fn ($item, $ip) => $this->object($item, $ip, $extra + [
            'label' => $this->words(), 'source' => $this->source(),
        ], ['label', ...$required]));

        return match ($type) {
            'header' => [['logo' => fn ($v, $p) => $v === 'default' || $v === null ? null : $this->asset($v, $p), 'logo_width' => $this->number(10, 80), 'subtitle' => $this->words()], []],
            'field_grid' => [[
                'columns' => $this->integer(1, 4), 'stacked' => $this->boolean(), 'label_width' => $this->number(10, 90), 'photos' => $photos,
                'fields' => fn ($v, $p) => $this->list($v, $p, 1, 60, function ($field, $fp) {
                    $this->object($field, $fp, [
                        'label' => $this->words(), 'source' => $this->source(), 'write_in' => $this->boolean(),
                        'span' => $this->integer(1, 4), 'visible' => $this->boolean(), 'hide_if_empty' => $this->boolean(),
                    ], ['label']);
                    if (isset($field['source']) === ! empty($field['write_in'])) {
                        $this->fail($fp, 'A field has either a source or write_in.');
                    }
                }),
            ], ['fields']],
            'photo_box' => [['slots' => $photos], ['slots']],
            'text' => [['text' => $this->words(5000)], ['text']],
            'table' => [[
                'rows' => fn ($v, $p) => is_string($v) ? $this->in(array_keys(FieldRegistry::ROWS))($v, $p) : $this->integer(1, 200)($v, $p),
                'split' => $this->integer(1, 3), 'rows_per_column' => $this->integer(5, 60),
                'columns' => fn ($v, $p) => $this->list($v, $p, 1, 12, fn ($c, $cp) => $this->object($c, $cp, [
                    'header' => $this->words(), 'source' => $this->string(80), 'write_in' => $this->boolean(),
                    'width' => $this->number(5, 250), 'align' => $this->in(['left', 'center', 'right']),
                ], ['header'])),
            ], ['rows', 'columns']],
            'signature_row' => [['signers' => $labelled(['inline' => $this->boolean()], []), 'lead' => $labelled([], []), 'height' => $this->number(5, 80)], ['signers']],
            'approver_row' => [['height' => $this->number(5, 80), 'lead' => $labelled([], [])], []],
            'divider' => [[], []],
            'spacer' => [['height' => $this->number(1, 150)], ['height']],
            'image' => [[
                'asset' => fn ($v, $p) => $this->asset($v, $p), 'width' => $this->number(5, 250),
                'position' => $this->in(['flow', 'absolute']), 'x' => $this->number(0, 400), 'y' => $this->number(0, 400),
            ], ['asset', 'width']],
        };
    }

    /** A table's columns must match where its rows come from. Checked after the block itself. */
    private function tableSources(array $block, string $path): void
    {
        $rows = $block['rows'] ?? null;
        foreach ($block['columns'] ?? [] as $i => $column) {
            $source = $column['source'] ?? null;
            $written = ! empty($column['write_in']);
            if (($source !== null) === $written) {
                $this->fail("{$path}.columns.{$i}", 'A column has either a source or write_in.');
            }
            $allowed = is_string($rows) ? array_map(fn ($key) => "{$rows}.{$key}", FieldRegistry::ROWS[$rows][1]) : [];
            if ($source !== null && ! in_array($source, $allowed, true)) {
                $this->fail("{$path}.columns.{$i}.source", "{$source} is not a column of these rows.");
            }
        }
    }

    private function object(mixed $value, string $path, array $rules, array $required = []): void
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            $this->fail($path, 'This must be an object.');
        }
        foreach ($value as $key => $inner) {
            if (! isset($rules[$key])) {
                $this->fail("{$path}.{$key}", 'This setting is not known.');
            }
            $rules[$key]($inner, "{$path}.{$key}");
        }
        foreach ($required as $key) {
            if (! array_key_exists($key, $value)) {
                $this->fail("{$path}.{$key}", 'This is required.');
            }
        }
        if (($value['type'] ?? null) === 'table' && ! $this->placed) {
            $this->tableSources($value, $path);
        }
    }

    private function list(mixed $value, string $path, int $min, int $max, Closure $item): void
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) < $min || count($value) > $max) {
            $this->fail($path, "This must be a list of {$min} to {$max} items.");
        }
        foreach ($value as $i => $inner) {
            $item($inner, "{$path}.{$i}");
        }
    }

    /** Text in Tamil and English; every {source} in it must be known. */
    private function words(int $max = 300): Closure
    {
        return fn ($v, $p) => $this->object($v, $p, array_fill_keys(['ta', 'en'], function ($text, $tp) use ($max) {
            // An empty box arrives as null (the framework turns '' into null): that is empty text.
            if ($text === null) {
                return;
            }
            $this->string($max)($text, $tp);
            preg_match_all('/\{([a-z_]+\.[a-z0-9_.]+)\}/', $text, $found);
            foreach ($found[1] as $source) {
                $this->source()($source, $tp);
            }
        }));
    }

    private function source(): Closure
    {
        return fn ($v, $p) => in_array($v, $this->sources, true) ? null : $this->fail($p, 'This source is not in the catalog.');
    }

    private function asset(mixed $value, string $path): void
    {
        if (! is_string($value) || ! preg_match(self::ASSET, $value) || ! Storage::disk('private')->exists("uploads/template-assets/{$value}")) {
            $this->fail($path, 'Upload the image as a template asset first.');
        }
    }

    private function string(int $max): Closure
    {
        return fn ($v, $p) => is_string($v) && mb_strlen($v) <= $max ? null : $this->fail($p, "This must be text of at most {$max} characters.");
    }

    private function pattern(string $regex): Closure
    {
        return fn ($v, $p) => is_string($v) && preg_match($regex, $v) ? null : $this->fail($p, 'This is not in the right form.');
    }

    private function number(float $min, float $max): Closure
    {
        return fn ($v, $p) => (is_int($v) || is_float($v)) && $v >= $min && $v <= $max ? null : $this->fail($p, "This must be a number from {$min} to {$max}.");
    }

    private function integer(int $min, int $max): Closure
    {
        return fn ($v, $p) => is_int($v) && $v >= $min && $v <= $max ? null : $this->fail($p, "This must be a whole number from {$min} to {$max}.");
    }

    private function boolean(): Closure
    {
        return fn ($v, $p) => is_bool($v) ? null : $this->fail($p, 'This must be true or false.');
    }

    private function in(array $allowed): Closure
    {
        return fn ($v, $p) => in_array($v, $allowed, true) ? null : $this->fail($p, 'This must be one of: '.implode(', ', $allowed).'.');
    }

    private function fail(string $path, string $message): never
    {
        throw new RuleException("{$path}: {$message}", $path);
    }
}
