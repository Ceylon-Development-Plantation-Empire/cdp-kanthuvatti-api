<?php

use App\Models\ActivityLog;
use App\Models\ApprovalLevel;
use App\Models\DocumentTemplate;
use App\Models\DocumentType;
use App\Models\GeneratedDocument;
use App\Models\Loan;
use App\Models\Setting;
use App\Services\Documents\DocumentData;
use App\Services\Documents\LayoutRenderer;
use Database\Seeders\ApprovalLevelSeeder;
use Tests\Support\CdpRepaymentPlanSeeder;
use Database\Seeders\DocumentTemplateSeeder;
use Database\Seeders\MemberDocumentTypeSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

const DOC_ALL = [
    'Loan Index', 'Loan Create', 'Loan Update', 'Loan Submit', 'Loan Review', 'Member Document Index', 'Member Document Create', 'Member Document Verify',
    'Document Template Index', 'Document Template Create', 'Document Template Update', 'Document Template Delete', 'Document Template Preview',
    'Document Template Publish', 'Document Index', 'Document Print', 'Document Reprint', 'Document Download', 'Signed Copy Upload', 'Signed Copy Verify',
];

beforeEach(function () {
    $this->travelTo('2026-12-14 06:00:00');
    Storage::fake('private');
    $this->place = makePlace();
    $this->seed([ApprovalLevelSeeder::class, CdpRepaymentPlanSeeder::class, DocumentTemplateSeeder::class, MemberDocumentTypeSeeder::class]);
    $this->user = actingAsWithPermissions(DOC_ALL, 'Everything');
    $this->member = activeMember($this->place, 1, [
        'name_ta' => 'முத்துலட்சுமி சுப்பிரமணியன்', 'husband_name_ta' => 'சுப்பிரமணியன்', 'address' => '12, பிள்ளையார் கோவில் தெரு, திருநெல்வேலி',
    ]);
});

function formingLoan(array $extra = []): int
{
    return test()->postJson('/api/v1/loans', $extra + [
        'member_id' => test()->member->id, 'repayment_plan_id' => App\Models\RepaymentPlan::where('code', 'CDP-40W')->value('id'),
        'principal' => '30000', 'loan_date' => '2026-12-14', 'purpose' => 'பால் பண்ணை', 'witnesses' => [['name' => 'கமலா'], ['name' => 'ராதா']],
    ])->assertCreated()->json('data.id');
}

function printForm(string $owner, string $code = 'loan_application'): GeneratedDocument
{
    $id = test()->postJson("/api/v1/{$owner}/forms", ['code' => $code])->assertCreated()->json('data.id');

    return GeneratedDocument::findOrFail($id);
}

function fileOf(int $documentId): string
{
    return test()->get("/api/v1/documents/{$documentId}/download")->assertOk()->streamedContent();
}

function scan(int $documentId, int $size = 20)
{
    return test()->postJson("/api/v1/documents/{$documentId}/signed-copy", ['file' => UploadedFile::fake()->image('scan.jpg', $size, $size)]);
}

function layoutOf(string $code = 'loan_application'): array
{
    return DocumentTemplate::where('code', $code)->where('status', 'published')->firstOrFail()->layout;
}

function newTemplate(array $layout, string $code = 'note')
{
    return test()->postJson('/api/v1/document-templates', ['code' => $code, 'name' => 'Note', 'layout' => $layout]);
}

function simpleLayout(array ...$blocks): array
{
    return ['page' => ['size' => 'A5', 'orientation' => 'P', 'margins' => ['top' => 20, 'right' => 10, 'bottom' => 12, 'left' => 10]], 'blocks' => $blocks];
}

/** Every code point the font has a glyph for, read from its cmap table (formats 4 and 12). */
function glyphsOf(string $font): array
{
    $data = file_get_contents(resource_path("fonts/{$font}"));
    $u16 = fn (int $at) => unpack('n', $data, $at)[1];
    $u32 = fn (int $at) => unpack('N', $data, $at)[1];
    for ($i = 0, $cmap = 0; $i < $u16(4); $i++) {
        if (substr($data, 12 + $i * 16, 4) === 'cmap') {
            $cmap = $u32(12 + $i * 16 + 8);
        }
    }
    $have = [];
    for ($i = 0; $i < $u16($cmap + 2); $i++) {
        $table = $cmap + $u32($cmap + 4 + $i * 8 + 4);
        if ($u16($table) === 4) {
            $segments = $u16($table + 6) / 2;
            for ($s = 0; $s < $segments; $s++) {
                $end = $u16($table + 14 + $s * 2);
                $start = $u16($table + 16 + $segments * 2 + $s * 2);
                for ($c = $start; $c <= $end && $c < 0xFFFF; $c++) {
                    $have[$c] = true;
                }
            }
        }
        if ($u16($table) === 12) {
            for ($g = 0; $g < $u32($table + 12); $g++) {
                for ($c = $u32($table + 16 + $g * 12); $c <= $u32($table + 20 + $g * 12); $c++) {
                    $have[$c] = true;
                }
            }
        }
    }

    return $have;
}

it('prints the Tamil application with the fixed fonts and a glyph for every character', function () {
    $loan = Loan::find(formingLoan());
    $document = printForm("loans/{$loan->id}");

    expect($document->pages)->toBe(1)
        ->and($document->signed_status)->toBe('awaiting')
        ->and($document->file_path)->toBe('uploads/documents/2026/12/'.$document->document_no.'.pdf');
    Storage::disk('private')->assertExists($document->file_path);
    expect(Storage::disk('public')->exists($document->file_path))->toBeFalse();

    $pdf = fileOf($document->id);
    preg_match_all('#/BaseFont\s*/(?:[A-Z]{6}\+)?([A-Za-z-]+)#', $pdf, $found);
    $fonts = collect($found[1])->unique()->values()->all();
    expect($pdf)->toStartWith('%PDF')
        ->and(collect($fonts)->every(fn ($f) => str_starts_with($f, 'NotoSans')))->toBeTrue()
        ->and(collect($fonts)->contains(fn ($f) => str_starts_with($f, 'NotoSansTamil')))->toBeTrue();

    $data = app(DocumentData::class)->for($loan, 'ta');
    $html = app(LayoutRenderer::class)->html(layoutOf(), $data, 'ta');
    $text = html_entity_decode(strip_tags(preg_replace('#<style>.*?</style>#s', '', $html)), ENT_QUOTES | ENT_HTML5);
    $have = glyphsOf('NotoSansTamil-Regular.ttf') + glyphsOf('NotoSans-Regular.ttf');
    $missing = collect(mb_str_split(preg_replace('/\s/u', '', $text)))->unique()->reject(fn ($c) => isset($have[mb_ord($c)]))->values()->all();
    expect($missing)->toBe([])
        ->and($text)->toContain('கடன் விண்ணப்பம்')->toContain('முத்துலட்சுமி சுப்பிரமணியன்')->toContain('பிராமிசரி நோட்')
        ->toContain('(ரூபாய் முப்பதாயிரம் மட்டும்)')->toContain('ரூ. 30,000/-')->toContain('40 வாரங்கள்')->toContain('கமலா')->toContain('Approver - 1')->toContain('Approver - 2')->toContain('Disbursed by')
        ->not->toContain('{');
});

it('reprints the stored file byte for byte, whatever happens to the template', function () {
    asSuperAdmin();
    $loan = formingLoan();
    $document = printForm("loans/{$loan}");
    $first = fileOf($document->id);

    $old = DocumentTemplate::where('code', 'loan_application')->first();
    $this->putJson("/api/v1/document-templates/{$old->id}", ['name' => 'x'])->assertStatus(422);
    $this->deleteJson("/api/v1/document-templates/{$old->id}")->assertStatus(422);
    $draft = $this->postJson("/api/v1/document-templates/{$old->id}/draft")->assertCreated()
        ->assertJsonPath('data.version', 2)->assertJsonPath('data.status', 'draft')->assertJsonPath('data.based_on_id', $old->id)->json('data.id');
    $this->postJson("/api/v1/document-templates/{$old->id}/draft")->assertStatus(422); // one draft at a time

    $layout = layoutOf();
    $company = fn (array $l) => collect($l['elements'])->firstWhere('id', 'company')['text']['en'];
    foreach ($layout['elements'] as &$element) {
        if ($element['id'] === 'company') {
            $element['text']['en'] = 'CHANGED';
        }
    }
    unset($element);
    $this->putJson("/api/v1/document-templates/{$draft}", ['layout' => $layout])->assertOk();
    expect($company(layoutOf()))->toBe('CDP CAPITAL (PVT) LTD'); // the draft is not printed yet
    $this->postJson("/api/v1/document-templates/{$draft}/publish")->assertStatus(422); // needs a change note
    $this->postJson("/api/v1/document-templates/{$draft}/publish", ['change_note' => 'New heading'])->assertOk()->assertJsonPath('data.status', 'published');
    expect($old->fresh()->status)->toBe('archived');
    $this->putJson("/api/v1/document-templates/{$old->id}", ['name' => 'x'])->assertStatus(422);
    $this->deleteJson("/api/v1/document-templates/{$old->id}")->assertStatus(422);
    $this->getJson("/api/v1/document-templates/{$draft}/versions")->assertOk()->assertJsonCount(2, 'data');

    $again = $this->postJson("/api/v1/documents/{$document->id}/reprint")->assertOk()->assertHeader('X-Reprint', '1')->streamedContent();
    expect(hash('sha256', $again))->toBe($document->sha256)->and($again)->toBe($first)
        ->and($document->fresh()->print_count)->toBe(1)
        ->and(printForm("loans/{$loan}")->template->version)->toBe(2);

    $third = $this->postJson("/api/v1/document-templates/{$draft}/draft")->assertCreated()->json('data.id');
    $this->deleteJson("/api/v1/document-templates/{$third}")->assertOk(); // never published
});

it('refuses a font anywhere, unknown settings and unknown sources', function () {
    $text = ['id' => 'a', 'type' => 'text', 'text' => ['ta' => 'வணக்கம்']];
    foreach ([
        ['font' => 'dejavusans'] + simpleLayout($text),
        simpleLayout($text + ['font_family' => 'x']),
        simpleLayout($text) + ['style' => ['fontFamily' => 'x']],
        simpleLayout(['id' => 'a', 'type' => 'text', 'text' => ['ta' => 'x', 'font' => 'x']]),
    ] as $layout) {
        newTemplate($layout)->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'font') || str_contains($m, 'Font'));
    }
    newTemplate(simpleLayout($text + ['shadow' => true]))->assertStatus(422);
    newTemplate(simpleLayout(['id' => 'a', 'type' => 'text', 'text' => ['ta' => '{member.password}']]))->assertStatus(422);
    newTemplate(simpleLayout(['id' => 'a', 'type' => 'field_grid', 'fields' => [['label' => ['ta' => 'x'], 'source' => 'member.aadhaar']]]))->assertStatus(422);
    newTemplate(simpleLayout(['id' => 'a', 'type' => 'image', 'asset' => '../../.env', 'width' => 20]))->assertStatus(422);
    expect(DocumentTemplate::where('code', 'note')->exists())->toBeFalse();

    // A line written by hand and five blank rows need no code.
    $id = newTemplate(simpleLayout(
        ['id' => 'a', 'type' => 'field_grid', 'fields' => [['label' => ['ta' => 'குறிப்பு'], 'write_in' => true]]],
        ['id' => 'b', 'type' => 'table', 'rows' => 5, 'columns' => [['header' => ['ta' => 'பெயர்'], 'write_in' => true]]],
    ))->assertCreated()->json('data.id');
    $this->post("/api/v1/document-templates/{$id}/preview")->assertOk()->assertHeader('content-type', 'application/pdf');
    $html = app(LayoutRenderer::class)->html(DocumentTemplate::find($id)->layout, app(DocumentData::class)->sample('ta'), 'ta');
    expect(substr_count($html, '<tr>'))->toBe(7); // the field, the heading and five rows
    $this->getJson('/api/v1/document-templates/catalog')->assertOk()->assertJsonPath('data.page_sizes.A4', [210, 297]);
});

it('adds an approver row box when a level is added, and prints custom fields as they were', function () {
    asSuperAdmin();
    App\Models\CustomField::create([
        'applies_to' => 'loan', 'code' => 'asset', 'label_ta' => 'சொத்து', 'label_en' => 'Asset', 'field_type' => 'text', 'created_by' => $this->user->id,
    ]);
    $layout = layoutOf();
    $layout['elements'][] = ['id' => 'extra', 'type' => 'text', 'x' => 20, 'y' => 200, 'w' => 100, 'h' => 6, 'text' => ['ta' => 'சொத்து: {loan.custom.asset}']];
    $old = DocumentTemplate::where('code', 'loan_application')->first();
    $draft = $this->postJson("/api/v1/document-templates/{$old->id}/draft")->json('data.id');
    $this->putJson("/api/v1/document-templates/{$draft}", ['layout' => $layout])->assertOk();
    $this->postJson("/api/v1/document-templates/{$draft}/publish", ['change_note' => 'Asset line'])->assertOk();

    $loan = formingLoan(['custom_fields' => ['asset' => 'பசு']]);
    $first = printForm("loans/{$loan}");
    $bytes = fileOf($first->id);

    ApprovalLevel::create(['applies_to' => 'loan', 'level_no' => 3, 'name' => 'Approver 3', 'target_days' => 2, 'permission_id' => ApprovalLevel::permissionFor('loan', 3)->id]);
    $this->putJson("/api/v1/loans/{$loan}", ['custom_fields' => ['asset' => 'ஆடு']])->assertOk();
    $second = printForm("loans/{$loan}");

    expect($first->data_snapshot['values']['loan.custom.asset'])->toBe('பசு')
        ->and($second->data_snapshot['values']['loan.custom.asset'])->toBe('ஆடு')
        ->and($first->data_snapshot['approvers'])->toHaveCount(2)
        ->and($second->data_snapshot['approvers'])->toBe(['Approver 1', 'Approver 2', 'Approver 3'])
        ->and($this->postJson("/api/v1/documents/{$first->id}/reprint")->streamedContent())->toBe($bytes);
});

it('lets a loan move only with its signed copy checked', function () {
    $id = formingLoan();
    $submit = fn () => $this->postJson("/api/v1/loans/{$id}/submit");
    $submit()->assertStatus(422)->assertJsonPath('errors.0.field', 'signed_copy');
    $this->travel(1)->minutes();
    $document = printForm("loans/{$id}");
    $submit()->assertStatus(422);
    scan($document->id)->assertCreated()->assertJsonPath('data.signed_status', 'uploaded');
    $submit()->assertStatus(422); // uploaded, not yet checked

    $first = GeneratedDocument::find($document->id)->signed_file_path;
    expect($first)->toStartWith("uploads/documents/{$document->document_no}/signed/");
    $this->postJson("/api/v1/documents/{$document->id}/signed-copy/reject", ['reason' => 'Blurred'])->assertOk();
    $submit()->assertStatus(422);
    scan($document->id, 30)->assertCreated();
    Storage::disk('private')->assertExists($first); // the rejected scan stays
    $this->postJson("/api/v1/documents/{$document->id}/signed-copy/verify")->assertOk()->assertJsonPath('data.signed_status', 'verified');
    scan($document->id)->assertStatus(422);
    $this->get("/api/v1/documents/{$document->id}/signed-copy")->assertOk();
    $submit()->assertOk()->assertJsonPath('data.status', 'review');
    $this->postJson("/api/v1/loans/{$id}/review")->assertOk();
    expect(ActivityLog::where('description', "Uploaded the signed copy of {$document->document_no}")->count())->toBe(2);
});

it('takes an unchecked scan at submit only when the setting says so, and a changed loan needs a new form', function () {
    $id = formingLoan();
    $document = printForm("loans/{$id}");
    scan($document->id)->assertCreated();
    $this->travel(1)->minutes();
    signIn($this->user);
    $this->putJson("/api/v1/loans/{$id}", ['purpose' => 'Goats'])->assertOk();
    $this->postJson("/api/v1/loans/{$id}/submit")->assertStatus(422); // signed before the change

    $this->travel(1)->minutes();
    signIn($this->user);
    $document = printForm("loans/{$id}");
    scan($document->id)->assertCreated();
    Setting::put('loan.submit_requires_verified_copy', false);
    $this->postJson("/api/v1/loans/{$id}/submit")->assertOk();
    $this->postJson("/api/v1/loans/{$id}/review")->assertStatus(422); // the checker still has to check it
    $this->postJson("/api/v1/documents/{$document->id}/signed-copy/verify")->assertOk();
    $this->postJson("/api/v1/loans/{$id}/review")->assertOk();
});

it('prints each template only for what it is about, and only verified photos', function () {
    $photo = DocumentType::where('slug', 'member_photo')->value('id');
    $upload = $this->postJson("/api/v1/members/{$this->member->id}/documents", ['document_type_id' => $photo, 'file' => UploadedFile::fake()->image('me.jpg', 60, 80)])
        ->assertCreated()->json('data.id');
    $data = fn () => app(DocumentData::class)->for($this->member->fresh(), 'ta');
    expect($data()['photos']['member_photo'])->toBeNull();
    $this->postJson("/api/v1/member-documents/{$upload}/verify")->assertOk();
    expect($data()['photos']['member_photo'])->not->toBeNull();

    printForm("members/{$this->member->id}", 'member_registration');
    $this->postJson("/api/v1/members/{$this->member->id}/forms", ['code' => 'loan_application'])->assertStatus(422);
    $this->postJson("/api/v1/members/{$this->member->id}/forms", ['code' => 'nothing'])->assertStatus(422);

    $loan = formingLoan();
    printForm("loans/{$loan}", 'repayment_schedule');
    $this->postJson("/api/v1/loans/{$loan}/forms", ['code' => 'collection_sheet'])->assertStatus(422);
    $sheet = App\Models\CollectionSheet::create([
        'sheet_no' => 'CS-1', 'centre_id' => $this->place['centre']->id, 'collection_date' => '2026-12-14', 'collected_by' => $this->user->id,
    ]);
    expect(printForm("collection-sheets/{$sheet->id}", 'collection_sheet')->collection_sheet_id)->toBe($sheet->id);
    $this->getJson("/api/v1/documents?loan_id={$loan}")->assertOk()->assertJsonPath('data.total', 1)->assertJsonMissingPath('data.data.0.file_path');
});

it('keeps template images private and places them on the page', function () {
    $asset = $this->postJson('/api/v1/document-templates/assets', ['file' => UploadedFile::fake()->image('seal.png', 40, 40)])
        ->assertCreated()->json('data.asset');
    Storage::disk('private')->assertExists("uploads/template-assets/{$asset}");
    $this->get("/api/v1/document-templates/assets/{$asset}")->assertOk();
    $this->postJson('/api/v1/document-templates/assets', ['file' => UploadedFile::fake()->create('x.php', 1)])->assertStatus(422);

    $id = newTemplate(simpleLayout(['id' => 'seal', 'type' => 'image', 'asset' => $asset, 'width' => 20, 'position' => 'absolute', 'x' => 100, 'y' => 30]))
        ->assertCreated()->json('data.id');
    $this->post("/api/v1/document-templates/{$id}/preview")->assertOk();
});

it('answers 403 to every template and document action without its permission', function () {
    $loan = formingLoan();
    $document = printForm("loans/{$loan}");
    scan($document->id)->assertCreated();
    $photo = DocumentType::where('slug', 'member_photo')->value('id');
    $file = $this->postJson("/api/v1/members/{$this->member->id}/documents", ['document_type_id' => $photo, 'file' => UploadedFile::fake()->image('me.jpg')])
        ->json('data.id');
    $template = DocumentTemplate::where('code', 'loan_application')->value('id');

    // Holding one permission of the module opens that action only.
    actingAsWithPermissions(['Document Index', 'Document Template Index', 'Loan Index'], 'Looker');
    $this->getJson('/api/v1/documents')->assertOk();
    $this->getJson("/api/v1/document-templates/{$template}")->assertOk();
    foreach ([
        ['get', "member-documents/{$file}/download"], ['get', "documents/{$document->id}/download"], ['get', "documents/{$document->id}/signed-copy"],
        ['post', "documents/{$document->id}/reprint"], ['post', "loans/{$loan}/forms"], ['post', "documents/{$document->id}/signed-copy"],
        ['post', "documents/{$document->id}/signed-copy/verify"], ['post', 'document-templates'], ['put', "document-templates/{$template}"],
        ['delete', "document-templates/{$template}"], ['post', "document-templates/{$template}/publish"], ['post', "document-templates/{$template}/preview"],
        ['post', "document-templates/{$template}/draft"],
    ] as [$method, $uri]) {
        $this->json($method, "/api/v1/{$uri}")->assertForbidden();
    }

    actingAsWithPermissions(['Document Template Preview'], 'Previewer');
    $this->post("/api/v1/document-templates/{$template}/preview")->assertOk();
    $this->postJson("/api/v1/document-templates/{$template}/preview", ['loan_id' => $loan])->assertForbidden();
});

it('writes amounts in words the Indian way, with Tamil joining forms', function (string $amount, string $locale, string $words) {
    expect(App\Support\AmountInWords::of($amount, $locale))->toBe($words);
})->with([
    ['30000', 'ta', 'முப்பதாயிரம்'],
    ['1180', 'ta', 'ஆயிரத்து நூற்று எண்பது'],
    ['28820', 'ta', 'இருபத்தெட்டாயிரத்து எண்ணூற்று இருபது'],
    ['37200', 'ta', 'முப்பத்தேழாயிரத்து இருநூறு'],
    ['125500', 'ta', 'ஒரு லட்சத்து இருபத்தைந்தாயிரத்து ஐநூறு'],
    ['12500000', 'ta', 'ஒரு கோடியே இருபத்தைந்து லட்சம்'],
    ['1005.50', 'ta', 'ஆயிரத்து ஐந்து மற்றும் ஐம்பது பைசா'],
    ['0.05', 'ta', 'ஐந்து பைசா'],
    ['0', 'ta', 'பூஜ்ஜியம்'],
    ['30000', 'en', 'Thirty Thousand'],
    ['125500', 'en', 'One Lakh Twenty Five Thousand Five Hundred'],
    ['1250000000', 'en', 'One Hundred Twenty Five Crore'],
    ['1180.25', 'en', 'One Thousand One Hundred Eighty and Twenty Five Paise'],
]);

it('wraps the words in the wording of the settings', function () {
    expect(App\Support\AmountInWords::wording('30000', 'ta'))->toBe('ரூபாய் முப்பதாயிரம் மட்டும்')
        ->and(App\Support\AmountInWords::wording('30000', 'en'))->toBe('Rupees Thirty Thousand Only');
    Setting::put('documents.words_prefix_en', 'INR');
    Setting::put('documents.words_suffix_en', '');
    expect(App\Support\AmountInWords::wording('30000', 'en'))->toBe('INR Thirty Thousand');
});

it('fills each signature box with the name of who did that step', function () {
    $id = formingLoan();
    $loan = Loan::find($id);
    $level = 0;
    foreach (['reviewed' => null, 'approved' => 1, 'disbursed' => null] as $event => $at) {
        $loan->events()->create(['event' => $event, 'to_status' => 'approved', 'level_no' => $at, 'user_id' => App\Models\User::factory()->create(['name' => "Did {$event}"])->id, 'occurred_at' => now()]);
    }
    $values = app(DocumentData::class)->for($loan->fresh(), 'ta')['values'];

    expect($values['loan.reviewer_name'])->toBe('Did reviewed')
        ->and($values['loan.approver_1_name'])->toBe('Did approved')
        ->and($values['loan.disburser_name'])->toBe('Did disbursed')
        ->and($values)->not->toHaveKey('loan.approver_2_name');
    $this->getJson('/api/v1/document-templates/catalog')->assertOk()
        ->assertJsonPath('data.sources', fn (array $sources) => isset($sources['loan.reviewer_name'], $sources['loan.approver_2_name'], $sources['loan.disburser_name']));
});

it('previews exactly what it prints, apart from the number, the time and the code', function () {
    $spy = new class extends App\Services\Documents\MpdfRenderer
    {
        public array $calls = [];

        public function render(string $html, string $documentNo, string $printedAt, array $page, string $title, bool $placed = false): App\Services\Documents\PdfResult
        {
            $this->calls[] = [$html, $documentNo, $printedAt, $page, $title];

            return parent::render($html, $documentNo, $printedAt, $page, $title, $placed);
        }
    };
    app()->instance(App\Services\Documents\MpdfRenderer::class, $spy);
    $loan = formingLoan();
    $template = DocumentTemplate::where('code', 'loan_application')->value('id');

    $this->post("/api/v1/document-templates/{$template}/preview", ['loan_id' => $loan, 'locale' => 'ta'])->assertOk();
    $document = printForm("loans/{$loan}");
    [$preview, $print] = $spy->calls;

    // The same body, page and title reach the renderer, the document number and the scan address aside...
    $url = $print[3]['scan_code'];
    expect($url)->toEndWith('/d/'.$document->scan_token)
        ->and($preview[0])->toBe(str_replace([$url, $print[1]], 'PREVIEW', $print[0]))
        ->and($preview[3])->toEqual(['scan_code' => 'PREVIEW'] + $print[3])->and($preview[4])->toBe($print[4])
        ->and($preview[1])->toBe('PREVIEW')->and($print[1])->toBe($document->document_no);
    // ...and with the print's number and time the preview gives the stored PDF, but for the file's own stamps.
    $unstamped = fn (string $pdf) => preg_replace(['#/(CreationDate|ModDate) \([^)]*\)#', '#/ID \[[^\]]*\]#', '#<xmp:(CreateDate|ModifyDate|MetadataDate)>[^<]*<#', '#(uuid:)[0-9a-f-]+#', '#\d{10} \d{5} [fn]#', '#startxref\s+\d+#'], '', $pdf);
    app()->setLocale('ta'); // LayoutRenderer::pdf does this for the page footer
    $again = $spy->render(str_replace(['code="PREVIEW"', 'PREVIEW'], ["code=\"{$url}\"", $print[1]], $preview[0]), $print[1], $print[2], $print[3], $preview[4], true)->bytes;
    expect($unstamped($again))->toBe($unstamped(fileOf($document->id)));
});

// ---------------------------------------------------------------------------------------------------- forms

it('makes a new form blank or as a copy, for a kind of record, and refuses what does not fit', function () {
    $blank = $this->postJson('/api/v1/document-templates', ['code' => 'receipt', 'name' => 'Receipt', 'kind' => 'loan', 'page_size' => 'A5', 'orientation' => 'L'])
        ->assertCreated()->assertJsonPath('data.kind', 'loan')->assertJsonPath('data.status', 'draft')->json('data');
    expect($blank['layout']['version'])->toBe(2)->and($blank['layout']['page'])->toMatchArray(['size' => 'A5', 'orientation' => 'L']);

    $from = DocumentTemplate::where('code', 'loan_application')->value('id');
    $copy = $this->postJson('/api/v1/document-templates', ['code' => 'loan_application_2', 'name' => 'Loan application, branch copy', 'copy_from' => $from])
        ->assertCreated()->assertJsonPath('data.kind', 'loan')->json('data');
    expect($copy['layout']['elements'])->toBe(DocumentTemplate::find($from)->layout['elements']);

    $this->postJson('/api/v1/document-templates', ['code' => 'receipt', 'name' => 'Again', 'kind' => 'loan'])->assertStatus(422); // code taken
    $this->postJson('/api/v1/document-templates', ['code' => 'noname', 'name' => 'x'])->assertStatus(422); // no kind
    // A member form cannot show a loan: a copy of the loan form for a member is refused.
    $this->postJson('/api/v1/document-templates', ['code' => 'wrong', 'name' => 'Wrong', 'kind' => 'member', 'copy_from' => $from])->assertStatus(422);
    $this->putJson("/api/v1/document-templates/{$blank['id']}", ['layout' => $blank['layout']])->assertOk();
});

it('lists the forms, renames, archives and deletes them, and offers the published ones to print', function () {
    $loan = formingLoan();
    $printed = printForm("loans/{$loan}");
    $forms = collect($this->getJson('/api/v1/document-templates/forms')->assertOk()->json('data'));
    expect($forms->pluck('code')->all())->toBe(['collection_sheet', 'loan_application', 'member_passbook', 'member_registration', 'repayment_schedule'])
        ->and($forms->firstWhere('code', 'loan_application')['printed'])->toBe(1)
        ->and($forms->firstWhere('code', 'loan_application')['status'])->toBe('published')
        ->and($forms->firstWhere('code', 'member_passbook')['kind'])->toBe('loan')
        ->and($forms->firstWhere('code', 'collection_sheet')['kind'])->toBe('sheet');

    $id = DocumentTemplate::where('code', 'loan_application')->value('id');
    $this->putJson("/api/v1/document-templates/{$id}/rename", ['name' => 'Kadan vinnappam'])->assertOk();
    expect(DocumentTemplate::where('code', 'loan_application')->pluck('name')->unique()->all())->toBe(['Kadan vinnappam']);

    $codes = fn (string $kind) => collect($this->getJson("/api/v1/document-templates/printable?kind={$kind}")->assertOk()->json('data'))->pluck('code')->all();
    expect($codes('loan'))->toContain('loan_application')->toContain('repayment_schedule')->toContain('member_passbook')
        ->and($codes('member'))->toBe(['member_registration'])->and($codes('sheet'))->toBe(['collection_sheet']);

    // Archiving and deleting are Super Admin only (layer 2).
    $this->postJson("/api/v1/document-templates/{$id}/archive")->assertStatus(403);
    $this->deleteJson('/api/v1/document-templates/forms/collection_sheet')->assertStatus(403);
    asSuperAdmin();
    $this->postJson("/api/v1/document-templates/{$id}/archive")->assertOk();
    expect($codes('loan'))->not->toContain('loan_application');
    $this->postJson("/api/v1/loans/{$loan}/forms", ['code' => 'loan_application'])->assertStatus(422); // nothing published
    expect(fileOf($printed->id))->toStartWith('%PDF'); // what was printed is still there

    $this->deleteJson('/api/v1/document-templates/forms/loan_application')->assertStatus(422); // printed
    $this->deleteJson('/api/v1/document-templates/forms/collection_sheet')->assertOk();
    expect(DocumentTemplate::where('code', 'collection_sheet')->exists())->toBeFalse();
});

it('gives an old stacked form a new published version on the placed layout and leaves what it printed untouched', function () {
    $old = ['page' => ['size' => 'A4', 'orientation' => 'P', 'margins' => ['top' => 20, 'right' => 10, 'bottom' => 12, 'left' => 10]],
        'blocks' => [['id' => 'text', 'type' => 'text', 'text' => ['ta' => 'பழைய படிவம்', 'en' => 'Old form']]]];
    DocumentTemplate::where('code', 'repayment_schedule')->delete();
    $template = new DocumentTemplate(['code' => 'repayment_schedule', 'name' => 'Repayment schedule', 'kind' => 'loan', 'version' => 1, 'layout' => $old, 'change_note' => 'First version']);
    $template->status = 'published';
    $template->save();
    $loan = formingLoan();
    $document = printForm("loans/{$loan}", 'repayment_schedule');
    $before = fileOf($document->id);

    $this->seed(DocumentTemplateSeeder::class);

    $versions = DocumentTemplate::where('code', 'repayment_schedule')->orderBy('version')->get();
    expect($versions->pluck('status')->all())->toBe(['archived', 'published'])
        ->and($versions[0]->layout)->toEqual($old)
        ->and($versions[1]->layout['version'])->toBe(2)
        ->and($document->fresh()->document_template_id)->toBe($versions[0]->id)
        ->and(fileOf($document->id))->toBe($before);
    $this->seed(DocumentTemplateSeeder::class); // a second run changes nothing
    expect(DocumentTemplate::where('code', 'repayment_schedule')->count())->toBe(2);
});

it('prints every standard form for a loan, a member and a sheet without a leftover of the old layout', function () {
    foreach (DocumentTemplate::where('status', 'published')->get() as $template) {
        expect($template->layout['version'])->toBe(2)->and($template->kind)->toBeIn(['member', 'loan', 'sheet']);
    }
    $loan = formingLoan();
    foreach (['loan_application', 'repayment_schedule', 'member_passbook'] as $code) {
        expect(fileOf(printForm("loans/{$loan}", $code)->id))->toStartWith('%PDF');
    }
    expect(fileOf(printForm("members/{$this->member->id}", 'member_registration')->id))->toStartWith('%PDF');
});
