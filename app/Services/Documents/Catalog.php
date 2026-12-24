<?php

namespace App\Services\Documents;

use App\Models\Setting;
use App\Support\SettingRegistry;

/**
 * Everything a layout may use, and what the designer screen is built from. Fields are in FieldRegistry;
 * page sizes, colours and ranges are settings; labels are in lang files.
 */
class Catalog
{
    public const BLOCKS = ['header', 'field_grid', 'photo_box', 'text', 'table', 'signature_row', 'approver_row', 'divider', 'spacer', 'image'];

    /** What a form is printed for. A group loan has no printed data yet, so it is not offered. */
    public const KINDS = ['member', 'loan', 'sheet'];

    public const OPERATORS = ['equals', 'not_equals', 'is_empty', 'is_not_empty'];

    /** What an element has when its own setting is not there: the renderer and the screen both use these. */
    public const DEFAULTS = [
        'base_size' => 10, 'line_height' => 1.3, 'border_width' => 0.25, 'row_height' => 6,
        'padding' => ['text' => 0.8, 'field' => 0.8, 'signature' => 0.8, 'rect' => 0, 'photo' => 0],
    ];

    /** The elements a version 2 layout is made of, each with what a newly dropped one starts as (mm). */
    public const ELEMENTS = [
        'text' => ['w' => 60, 'h' => 8, 'padding' => 0.8],
        'field' => ['w' => 60, 'h' => 6, 'padding' => 0.8, 'source' => 'member.name'],
        'table' => ['w' => 90, 'h' => 18, 'rows' => 3, 'row_heights' => [6, 6, 6], 'borders' => 'all', 'columns' => [['width' => 30], ['width' => 30], ['width' => 30]]],
        'photo' => ['w' => 28, 'h' => 32, 'source' => 'member_photo'],
        'signature' => ['w' => 45, 'h' => 20, 'align' => 'center', 'padding' => 0.5],
        'rect' => ['w' => 50, 'h' => 30, 'border' => true],
        'line' => ['w' => 60, 'h' => 0, 'border_width' => 0.2],
        'image' => ['w' => 40, 'h' => 18, 'asset' => 'default'],
        'qr' => ['w' => 14, 'h' => 14],
    ];

    /** @return array<string, array{0: int|float, 1: int|float}> name => [width, height] in mm, portrait */
    public static function pageSizes(): array
    {
        return (array) Setting::get('designer.page_sizes') + ['A4' => [210, 297]];
    }

    /** @return array<string, string> name => #rrggbb */
    public static function palette(): array
    {
        return (array) Setting::get('designer.palette') + ['black' => '#000000'];
    }

    /** What the company left out of the ranges keeps its default. @return array<string, array{0: int|float, 1: int|float}> */
    public static function ranges(): array
    {
        return array_replace(SettingRegistry::definitions()['designer.ranges'][0], (array) Setting::get('designer.ranges'));
    }

    /** @return array<string, array<string, mixed>> */
    public static function sources(): array
    {
        return FieldRegistry::all();
    }

    public static function all(): array
    {
        $labels = fn (string $key) => FieldRegistry::labels($key);

        $elements = [];
        foreach (self::ELEMENTS as $type => $defaults) {
            if ($type === 'text') {
                $defaults['text'] = $labels('designer.defaults.text');
            } elseif ($type === 'signature') {
                $defaults['label'] = $labels('designer.defaults.signature');
            }
            $elements[] = ['type' => $type, 'label' => $labels("designer.elements.{$type}"), 'defaults' => $defaults];
        }
        $rows = [];
        foreach (FieldRegistry::ROWS as $key => [$kinds, $columns]) {
            $rows[$key] = ['label' => $labels("designer.rows.{$key}"), 'kinds' => $kinds, 'columns' => []];
            foreach ($columns as $column) {
                $rows[$key]['columns'][$column] = $labels("designer.columns.{$key}.{$column}");
            }
        }
        $photos = [];
        foreach (FieldRegistry::PHOTOS as $slug) {
            $photos[$slug] = $labels("designer.photos.{$slug}");
        }

        return [
            'blocks' => self::BLOCKS,
            'elements' => $elements,
            'kinds' => self::KINDS,
            'page_sizes' => self::pageSizes(),
            'palette' => self::palette(),
            'ranges' => self::ranges(),
            'defaults' => self::DEFAULTS,
            'photos' => $photos,
            // Where a value is read from is the server's business.
            'sources' => array_map(fn (array $field) => array_diff_key($field, ['path' => 1]), self::sources()),
            'rows' => $rows,
            'operators' => array_map(fn (string $op) => ['value' => $op] + $labels("designer.operators.{$op}"), self::OPERATORS),
        ];
    }
}
