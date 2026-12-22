<?php

use App\Models\Setting;
use App\Services\Documents\DocumentData;
use App\Services\Documents\ElementRenderer;
use App\Services\Documents\FieldRegistry;
use App\Services\Documents\LayoutSchema;
use Database\Seeders\ApprovalLevelSeeder;

beforeEach(function () {
    $this->seed(ApprovalLevelSeeder::class);
    $this->place = makePlace();
    $this->user = actingAsWithPermissions([
        'Document Template Index', 'Document Template Create', 'Document Template Update', 'Custom Field Index', 'Custom Field Create', 'Custom Field Update',
    ], 'Designer');
});

function placedText(array $extra = []): array
{
    return ['id' => 'a', 'type' => 'text', 'x' => 20, 'y' => 30, 'w' => 80, 'h' => 10, 'text' => ['ta' => 'கணவர் கையொப்பம்', 'en' => 'Husband signature']] + $extra;
}

function onePage(array ...$elements): array
{
    return ['version' => 2, 'page' => ['size' => 'A4', 'orientation' => 'P', 'margins' => ['top' => 10, 'right' => 10, 'bottom' => 10, 'left' => 10]], 'elements' => $elements];
}

function printed(array $layout, $member, array $context = []): string
{
    return (new ElementRenderer)->html($layout, app(DocumentData::class)->for($member->fresh(), 'en'), 'en', $context);
}

it('puts every new custom field in the catalog for the record it applies to, and prints its value', function (string $appliesTo, string $prefix, array $kinds) {
    $this->postJson('/api/v1/custom-fields', [
        'applies_to' => $appliesTo, 'code' => 'ration_card', 'label_ta' => 'ரேஷன் அட்டை', 'label_en' => 'Ration card', 'field_type' => 'text',
    ])->assertSuccessful();

    $source = "{$prefix}.custom.ration_card";
    $this->getJson('/api/v1/document-templates/catalog')->assertOk()
        ->assertJsonPath('data.sources', fn (array $sources) => $sources[$source]['en'] === 'Ration card' && $sources[$source]['ta'] === 'ரேஷன் அட்டை'
            && $sources[$source]['kinds'] === $kinds && $sources[$source]['active']);
    LayoutSchema::validate(onePage(['id' => 'a', 'type' => 'field', 'x' => 1, 'y' => 1, 'w' => 50, 'h' => 6, 'source' => $source]));
})->with([
    'member' => ['member', 'member', ['member', 'loan']],
    'loan' => ['loan', 'loan', ['loan']],
    'group' => ['member_group', 'group', ['member', 'loan']],
    'centre' => ['centre', 'centre', ['member', 'loan', 'sheet']],
]);

it('prints the answer of a custom field on the member', function () {
    $this->postJson('/api/v1/custom-fields', [
        'applies_to' => 'member', 'code' => 'ration_card', 'label_ta' => 'ரேஷன் அட்டை', 'label_en' => 'Ration card', 'field_type' => 'yes_no',
    ])->assertSuccessful();
    $member = activeMember($this->place, 1);
    app(App\Services\CustomValues::class)->save('member', $member, ['ration_card' => true], $this->user->id);

    $html = printed(onePage(['id' => 'a', 'type' => 'field', 'x' => 1, 'y' => 1, 'w' => 50, 'h' => 6, 'source' => 'member.custom.ration_card']), $member);
    expect($html)->toContain('Yes');
});

it('shows the husband signature only for a married member', function () {
    $layout = onePage(placedText(['show_if' => ['field' => 'member.marital_status', 'operator' => 'equals', 'value' => 'married']]));
    LayoutSchema::validate($layout);

    $married = activeMember($this->place, 1, ['marital_status' => 'married']);
    $widowed = activeMember($this->place, 2, ['marital_status' => 'widowed']);

    expect(printed($layout, $married))->toContain('Husband signature')
        ->and(printed($layout, $widowed))->not->toContain('Husband signature');
});

it('tests a condition with each operator', function (string $operator, ?string $value, bool $shown) {
    $member = activeMember($this->place, 1, ['marital_status' => 'married', 'occupation' => null]);
    $field = str_starts_with($operator, 'is_') ? 'member.occupation' : 'member.marital_status';

    expect(str_contains(printed(onePage(placedText(['show_if' => compact('field', 'operator', 'value')])), $member), 'Husband signature'))->toBe($shown);
})->with([
    ['not_equals', 'married', false], ['not_equals', 'widowed', true], ['is_empty', null, true], ['is_not_empty', null, false],
]);

it('shows everything in a preview with sample data, and refuses a condition it does not know', function () {
    $layout = onePage(placedText(['show_if' => ['field' => 'member.marital_status', 'operator' => 'equals', 'value' => 'married']]));
    expect((new ElementRenderer)->html($layout, app(DocumentData::class)->sample('en'), 'en'))->toContain('Husband signature');

    foreach ([['field' => 'member.secret', 'operator' => 'is_empty'], ['field' => 'member.name', 'operator' => 'greater'], ['field' => 'member.name', 'operator' => 'equals']] as $bad) {
        expect(fn () => LayoutSchema::validate(onePage(placedText(['show_if' => $bad]))))->toThrow(App\Exceptions\RuleException::class, 'show_if');
    }
});

it('puts only the scan address in the QR code, and no personal data', function () {
    $member = activeMember($this->place, 1);
    $html = printed(onePage(['id' => 'q', 'type' => 'qr', 'x' => 10, 'y' => 10, 'w' => 14, 'h' => 14]), $member, ['document_no' => 'D-B1-26-000001', 'scan_code' => 'http://localhost:3000/d/abc']);

    preg_match_all('/<barcode code="([^"]*)"/', $html, $codes);
    expect($codes[1])->toBe(['http://localhost:3000/d/abc'])
        ->and($html)->not->toContain($member->member_no)->not->toContain($member->name_ta);
});

it('takes page sizes, colours and ranges from the settings', function () {
    Setting::put('designer.page_sizes', ['A4' => [210, 297], 'Card' => [86, 54]]);
    Setting::put('designer.palette', ['black' => '#000000', 'brand' => '#c81929']);
    Setting::put('designer.ranges', ['padding' => [0, 3]]);

    $this->getJson('/api/v1/document-templates/catalog')->assertOk()
        ->assertJsonPath('data.page_sizes.Card', [86, 54])->assertJsonPath('data.palette.brand', '#c81929')
        ->assertJsonPath('data.ranges.padding', [0, 3])->assertJsonPath('data.ranges.margin', [0, 60]);

    $card = ['page' => ['size' => 'Card', 'orientation' => 'P', 'margins' => ['top' => 2, 'right' => 2, 'bottom' => 2, 'left' => 2]]] + onePage(placedText(['color' => 'brand']));
    LayoutSchema::validate($card);
    expect(fn () => LayoutSchema::validate(onePage(placedText(['padding' => 5]))))->toThrow(App\Exceptions\RuleException::class, 'padding')
        ->and(app(App\Services\Documents\LayoutRenderer::class)->pdf($card, ['values' => [], 'rows' => [], 'approvers' => [], 'photos' => []], 'en', 'PREVIEW', 'x', 'x')->pages)->toBe(1);
});

it('has a label in both languages for every field, element and row column', function () {
    foreach (FieldRegistry::all() as $key => $field) {
        expect($field['ta'])->not->toStartWith('designer.', $key)->and($field['en'])->not->toStartWith('designer.', $key);
    }
    expect(json_encode($this->getJson('/api/v1/document-templates/catalog')->json('data')))->not->toContain('designer.');
});

it('puts right a seeded loan form whose title did not fit, as a new version, and only once', function () {
    $this->seed(Database\Seeders\DocumentTemplateSeeder::class);
    $current = App\Models\DocumentTemplate::where('code', 'loan_application')->where('status', 'published')->firstOrFail();
    $old = $current->layout;
    foreach ($old['elements'] as &$element) {
        if ($element['id'] === 'company') {
            [$element['x'], $element['y'], $element['w'], $element['h']] = [67.3, 22.1, 87.5, 8.5];
        }
    }
    $current->forceFill(['layout' => $old])->save();

    $this->seed(Database\Seeders\DocumentTemplateSeeder::class);
    $this->seed(Database\Seeders\DocumentTemplateSeeder::class);

    $versions = App\Models\DocumentTemplate::where('code', 'loan_application')->orderBy('version')->get();
    $wide = collect($versions->last()->layout['elements'])->firstWhere('id', 'company')['w'];
    expect($versions->pluck('status')->all())->toBe(['archived', 'published'])->and((float) $wide)->toBe(136.5);
});
