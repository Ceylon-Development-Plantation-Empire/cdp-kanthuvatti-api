<?php

use App\Exceptions\RuleException;
use App\Services\Documents\ElementRenderer;
use App\Services\Documents\LayoutRenderer;
use App\Services\Documents\LayoutSchema;
use Database\Seeders\ApprovalLevelSeeder;

function placed(array ...$elements): array
{
    return [
        'version' => 2, 'locale' => 'ta',
        'page' => ['size' => 'A4', 'orientation' => 'P', 'margins' => ['top' => 10, 'right' => 10, 'bottom' => 10, 'left' => 10]],
        'elements' => array_map(fn ($e, $i) => $e + ['id' => "e{$i}"], $elements, array_keys($elements)),
    ];
}

function box(array $extra = []): array
{
    return ['type' => 'text', 'x' => 20, 'y' => 30, 'w' => 80, 'h' => 10, 'text' => ['ta' => 'கடன்', 'en' => 'Loan']] + $extra;
}

it('accepts a placed layout and the seeded loan application', function () {
    $this->seed(ApprovalLevelSeeder::class); // the approver boxes are bound to the levels' names
    LayoutSchema::validate(placed(box(), ['type' => 'line', 'x' => 10, 'y' => 50, 'w' => 100, 'h' => 0]));
    $seed = require database_path('layouts/defaults.php');
    LayoutSchema::validate($seed['loan_application'][2]);
    expect($seed['loan_application'][2]['page'])->toMatchArray(['size' => 'A4', 'orientation' => 'P']);
});

it('refuses what a placed element may not hold', function (array $element, string $where) {
    expect(fn () => LayoutSchema::validate(placed($element)))->toThrow(RuleException::class, $where);
})->with([
    'a font' => [box(['font' => 'Arial']), 'font'],
    'a turn' => [box(['rotation' => 15]), 'rotation'],
    'no place' => [['type' => 'text', 'text' => ['ta' => 'x', 'en' => 'x']], 'x'],
    'a source that is not listed' => [['type' => 'field', 'x' => 1, 'y' => 1, 'w' => 5, 'h' => 5, 'source' => 'member.secret'], 'catalog'],
    'a cell with text and a source' => [['type' => 'table', 'x' => 1, 'y' => 1, 'w' => 50, 'h' => 10, 'rows' => 1, 'columns' => [['width' => 10]], 'cells' => ['0:0' => ['text' => ['ta' => 'a', 'en' => 'a'], 'source' => 'member.name']]], 'either'],
    'a row height count that is wrong' => [['type' => 'table', 'x' => 1, 'y' => 1, 'w' => 50, 'h' => 10, 'rows' => 2, 'row_heights' => [5], 'columns' => [['width' => 10]]], 'one height'],
    'a column that is not in the rows' => [['type' => 'table', 'x' => 1, 'y' => 1, 'w' => 50, 'h' => 10, 'rows' => 'schedule', 'columns' => [['width' => 10, 'source' => 'collection_lines.group']]], 'not a column'],
]);

it('refuses two elements with one id', function () {
    $layout = placed(box(), box());
    $layout['elements'][1]['id'] = 'e0';
    expect(fn () => LayoutSchema::validate($layout))->toThrow(RuleException::class, 'own id');
});

it('prints every element at its place in millimetres, with its border inside the box', function () {
    $html = (new ElementRenderer)->html(placed(
        box(['border' => true, 'border_width' => 0.5, 'padding' => 1]),
        ['type' => 'line', 'x' => 10, 'y' => 50, 'w' => 100, 'h' => 0],
        ['type' => 'field', 'x' => 15, 'y' => 60, 'w' => 40, 'h' => 6, 'source' => 'member.name'],
    ), ['values' => ['member.name' => 'கமலா'], 'rows' => [], 'photos' => []], 'ta');

    expect($html)->toContain('left: 20mm; top: 30mm; width: 77mm; height: 7mm;') // 80 - 2 x 0.5 - 2 x 1, 10 - 2 x 0.5 - 2 x 1
        ->toContain('border: 0.5mm solid #000000')
        ->toContain('left: 10mm; top: 49.875mm; width: 100mm')
        ->toContain('left: 15mm; top: 60mm')->toContain('கமலா')
        ->not->toMatch('/font-family:[^;]*;[^<]*<\/div>/');
});

it('prints a fixed table with its cell text, bindings, row heights and borders', function () {
    $html = (new ElementRenderer)->html(placed(['type' => 'table', 'x' => 10, 'y' => 20, 'w' => 100, 'h' => 20, 'rows' => 2, 'row_heights' => [8, 12], 'borders' => 'all',
        'columns' => [['width' => 40], ['width' => 60]],
        'cells' => ['0:0' => ['text' => ['ta' => 'பெயர்', 'en' => 'Name'], 'align' => 'right'], '0:1' => ['source' => 'member.name']]]),
        ['values' => ['member.name' => 'ராணி'], 'rows' => [], 'photos' => []], 'en');

    // Each cell is placed on its own: the second column starts 40 mm in, the second row 8 mm down.
    expect($html)->toContain('Name')->toContain('ராணி')->toContain('left: 50mm')->toContain('top: 28mm')->toContain('text-align: right')->toContain('overflow: hidden');
});

it('prints a placed layout as one PDF page with the preview data', function () {
    $pdf = app(LayoutRenderer::class)->pdf(placed(box(['border' => true])), ['values' => [], 'rows' => [], 'approvers' => [], 'photos' => []], 'ta', 'PREVIEW', '01-01-2026 10:00', 'x');
    expect($pdf->pages)->toBe(1)->and($pdf->bytes)->toStartWith('%PDF');
});

it('accepts an emptied text box, which the framework delivers as null', function () {
    LayoutSchema::validate(placed(box(['text' => ['ta' => 'கடன்', 'en' => null]])));
    expect(true)->toBeTrue();
});

it('keeps the logo in proportion and never stretches it', function () {
    $html = (new ElementRenderer)->html(placed(['type' => 'image', 'asset' => 'default', 'x' => 10, 'y' => 10, 'w' => 40, 'h' => 30]), ['values' => [], 'rows' => [], 'photos' => []], 'ta');
    preg_match('/width: ([\d.]+)mm; height: ([\d.]+)mm;" \/>/', $html, $m);
    [$w, $h] = getimagesize(resource_path('images/cdp-logo.png'));

    expect((float) $m[1] / (float) $m[2])->toEqualWithDelta($w / $h, 0.02)->and((float) $m[1])->toBeLessThanOrEqual(40.0);
});

it('draws the document number, its QR code and the page numbers only where the form places them', function () {
    $html = (new ElementRenderer)->html(placed(
        ['type' => 'qr', 'x' => 180, 'y' => 5, 'w' => 14, 'h' => 14],
        ['type' => 'text', 'x' => 10, 'y' => 280, 'w' => 100, 'h' => 5, 'text' => ['ta' => '{document.no} {page.number}/{page.total}', 'en' => '{document.no} {page.number}/{page.total}']],
    ), ['values' => [], 'rows' => [], 'photos' => []], 'en', ['document_no' => 'CDP-9', 'printed_at' => 'now']);

    expect($html)->toContain('code="CDP-9"')->toContain('CDP-9')->toContain('1/1');
});

it('adds a page when the rows of a table are more than it holds, side-by-side tables sharing them', function () {
    $table = fn (string $id, int $x, int $from) => ['id' => $id, 'type' => 'table', 'x' => $x, 'y' => 20, 'w' => 80, 'h' => 30, 'rows' => 'schedule', 'row_height' => 6, 'from_row' => $from,
        'columns' => [['width' => 30, 'source' => 'schedule.installment_no', 'header' => ['ta' => 'எண்', 'en' => 'No.']]]];
    $layout = ['version' => 2, 'locale' => 'ta', 'page' => ['size' => 'A4', 'orientation' => 'L', 'margins' => ['top' => 10, 'right' => 10, 'bottom' => 10, 'left' => 10]], 'elements' => [$table('left', 10, 1), $table('right', 100, 5)]];
    $rows = array_map(fn ($i) => ['installment_no' => (string) $i], range(1, 20));
    LayoutSchema::validate($layout);
    $html = (new ElementRenderer)->html($layout, ['values' => [], 'rows' => ['schedule' => $rows], 'photos' => []], 'en');

    // 4 rows a table, 8 a page: 20 rows are 3 pages, and the right table carries on from the left.
    expect(substr_count($html, '<pagebreak />'))->toBe(2);
    $pdf = app(LayoutRenderer::class)->pdf($layout, ['values' => [], 'rows' => ['schedule' => $rows], 'approvers' => [], 'photos' => []], 'en', 'N-1', 'now', 't');
    expect($pdf->pages)->toBe(3);
});

it('keeps a long address in its cell at its size instead of shrinking the table', function () {
    $layout = placed(['type' => 'table', 'x' => 10, 'y' => 20, 'w' => 100, 'h' => 14, 'rows' => 2, 'row_heights' => [7, 7], 'columns' => [['width' => 30], ['width' => 70]],
        'cells' => ['0:0' => ['text' => ['ta' => 'முகவரி', 'en' => 'Address']], '0:1' => ['source' => 'member.address']]]);
    $address = str_repeat('எண் 12, காந்தி தெரு, அண்ணா நகர் மேற்கு, மதுரை ', 4);
    $data = ['values' => ['member.address' => $address], 'rows' => [], 'approvers' => [], 'photos' => []];
    $html = (new ElementRenderer)->html($layout, $data, 'ta');

    // The cell is a box of its own that cuts what does not fit, and the writer is told not to fit tables.
    expect($html)->toContain('overflow: hidden')->and($html)->toContain('top: 20mm')->and($html)->toContain('left: 40mm');
    $pdf = app(LayoutRenderer::class)->pdf($layout, $data, 'ta', 'N-1', 'now', 't');
    expect($pdf->pages)->toBe(1);
});
