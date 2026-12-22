<?php

use App\Models\DocumentType;
use App\Models\Loan;
use App\Models\MemberDocument;
use App\Models\RepaymentPlan;
use Database\Seeders\ApprovalLevelSeeder;
use Tests\Support\CdpRepaymentPlanSeeder;
use Database\Seeders\DocumentTemplateSeeder;
use Database\Seeders\MemberDocumentTypeSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

const DR_ALL = [
    'Loan Index', 'Loan Create', 'Loan Update', 'Loan Submit', 'Document Print', 'Signed Copy Upload', 'Signed Copy Verify', 'Repayment Plan Index', 'Repayment Plan Update',
    'Loan Document Index', 'Loan Document Create', 'Loan Document Update', 'Loan Document Delete', 'Loan Document Download', 'Loan Document Preview', 'Loan Document Verify',
    'Member Document Index', 'Member Document Create', 'Member Document Update', 'Member Document Delete', 'Member Document Download', 'Member Document Preview', 'Member Document Verify',
    'Document Type Index', 'Document Type Create', 'Document Type Update',
];

beforeEach(function () {
    $this->travelTo('2026-12-14 06:00:00');
    Storage::fake('private');
    $this->place = makePlace();
    $this->seed([ApprovalLevelSeeder::class, CdpRepaymentPlanSeeder::class, DocumentTemplateSeeder::class, MemberDocumentTypeSeeder::class]);
    $this->user = actingAsWithPermissions(DR_ALL, 'Everything');
    $this->member = activeMember($this->place, 1);
    $this->plan = RepaymentPlan::where('code', 'CDP-40W')->first();
    // Income proof is asked for on loans and can also sit on the member file.
    $this->income = DocumentType::where('slug', 'income_proof')->first();
    $this->income->update(['applies_to' => 'both', 'is_reusable' => true]); // loan papers are not reusable unless set
    putPlanDocuments($this->plan, [['document_type_id' => $this->income->id, 'requirement' => 'required']])->assertOk();
    $this->newLoan = fn () => test()->postJson('/api/v1/loans', [
        'member_id' => test()->member->id, 'repayment_plan_id' => test()->plan->id, 'principal' => '30000', 'loan_date' => '2026-12-14',
        'purpose' => 'Dairy', 'witnesses' => [['name' => 'Kamala'], ['name' => 'Radha']],
    ])->assertCreated()->json('data.id');
});

function drMemberUpload(string $name = 'a.jpg', int $size = 10)
{
    return test()->postJson("/api/v1/members/".test()->member->id."/documents", ['document_type_id' => test()->income->id, 'file' => UploadedFile::fake()->image($name, $size, $size)]);
}

function drChecklistRow(int $loan): array
{
    return collect(test()->getJson("/api/v1/loans/{$loan}/documents")->assertOk()->json('checklist'))->firstWhere('slug', 'income_proof');
}

it('saves the formats, size limit and reuse switch on the document type', function () {
    $this->putJson("/api/v1/document-types/{$this->income->id}", ['allowed_mimes' => ['pdf', 'png'], 'max_upload_kb' => 500, 'is_reusable' => false, 'description' => 'Salary slip or bank page'])
        ->assertOk()->assertJsonPath('data.allowed_mimes', ['pdf', 'png'])->assertJsonPath('data.max_upload_kb', 500)->assertJsonPath('data.is_reusable', false);
    $row = collect($this->getJson('/api/v1/document-types/list?applies_to=loan')->json('data'))->firstWhere('slug', 'income_proof');
    expect($row['allowed_mimes'])->toBe(['pdf', 'png'])->and($row['max_upload_kb'])->toBe(500)->and($row['is_reusable'])->toBeFalse()->and($row['description'])->toBe('Salary slip or bank page');

    $this->putJson("/api/v1/document-types/{$this->income->id}", ['allowed_mimes' => ['exe']])->assertStatus(422);
    $this->putJson("/api/v1/document-types/{$this->income->id}", ['max_upload_kb' => 5])->assertStatus(422);
    // Null goes back to the global settings.
    $this->putJson("/api/v1/document-types/{$this->income->id}", ['allowed_mimes' => null, 'max_upload_kb' => null])->assertOk();
    expect($this->income->refresh()->allowedExtensions())->toBe(['pdf', 'jpg', 'jpeg', 'png'])->and($this->income->maxUploadKb())->toBe(10240);
});

it('refuses a wrong format with a clear message, for a first upload and a replacement', function () {
    $this->income->update(['allowed_mimes' => ['pdf']]);
    $loan = ($this->newLoan)();
    $post = fn (string $url, $file) => $this->postJson($url, ['document_type_id' => $this->income->id, 'file' => $file]);

    $post("/api/v1/loans/{$loan}/documents", UploadedFile::fake()->image('p.jpg', 10, 10))->assertStatus(422)
        ->assertJsonPath('errors.0.field', 'file')->assertJsonPath('errors.0.messages.0', fn ($m) => str_contains($m, 'Income proof accepts only these file types: PDF'));
    $post("/api/v1/loans/{$loan}/documents", UploadedFile::fake()->create('ok.pdf', 20, 'application/pdf'))->assertCreated();
    // The replacement goes through the same check.
    $post("/api/v1/loans/{$loan}/documents", UploadedFile::fake()->image('p2.png', 10, 10))->assertStatus(422);
    $post("/api/v1/members/{$this->member->id}/documents", UploadedFile::fake()->image('p3.jpg', 10, 10))->assertStatus(422);
    expect(MemberDocument::where('loan_id', $loan)->count())->toBe(1);
});

it('refuses a file over the size limit of the type, and falls back to the global limit', function () {
    $loan = ($this->newLoan)();
    $this->income->update(['max_upload_kb' => 100]);
    $post = fn ($file) => $this->postJson("/api/v1/loans/{$loan}/documents", ['document_type_id' => $this->income->id, 'file' => $file]);

    $post(UploadedFile::fake()->create('big.pdf', 150, 'application/pdf'))->assertStatus(422)
        ->assertJsonPath('errors.0.messages.0', fn ($m) => str_contains($m, 'too large') && str_contains($m, '100 KB'));
    $post(UploadedFile::fake()->create('small.pdf', 90, 'application/pdf'))->assertCreated();
    $post(UploadedFile::fake()->create('big2.pdf', 120, 'application/pdf'))->assertStatus(422); // replacement too

    $this->income->update(['max_upload_kb' => null]);
    $post(UploadedFile::fake()->createWithContent('mid.pdf', str_repeat('x', 150 * 1024)))->assertCreated(); // global limit is 10240 KB
});

it('refuses a preview of a file the type no longer accepts, but still downloads it', function () {
    $loan = ($this->newLoan)();
    $id = $this->postJson("/api/v1/loans/{$loan}/documents", ['document_type_id' => $this->income->id, 'file' => UploadedFile::fake()->image('p.jpg', 10, 10)])->assertCreated()->json('data.id');
    $this->get("/api/v1/loan-documents/{$id}/preview")->assertOk();
    $this->income->update(['allowed_mimes' => ['pdf']]);
    $this->get("/api/v1/loan-documents/{$id}/preview")->assertStatus(415)->assertJsonPath('message', fn ($m) => str_contains($m, 'no longer accepts'));
    $this->get("/api/v1/loan-documents/{$id}/download")->assertOk();
});

it('lets a verified member document satisfy the loan requirement without a new upload', function () {
    $memberDoc = drMemberUpload()->assertCreated()->json('data.id');
    $loan = ($this->newLoan)();

    // Pending on the member: shown on the loan, but not enough yet.
    $row = drChecklistRow($loan);
    expect($row['state'])->toBe('pending')->and($row['reused']['member_document_id'])->toBe($memberDoc)->and($row['document_id'])->toBeNull();
    expect(\App\Services\LoanDocuments::missingRequired(Loan::find($loan)))->toBe(['Income proof']);

    $this->postJson("/api/v1/member-documents/{$memberDoc}/verify")->assertOk();
    $row = drChecklistRow($loan);
    expect($row['state'])->toBe('verified')->and($row['reused']['version'])->toBe(1)->and($row['reused']['status'])->toBe('verified')
        ->and($row['reused']['verified_by']['id'])->toBe($this->user->id)->and($row['reused']['verified_at'])->not->toBeNull();
    expect(\App\Services\LoanDocuments::missingRequired(Loan::find($loan)))->toBe([]);
    expect(MemberDocument::where('loan_id', $loan)->count())->toBe(0); // linked, not copied
    expect(Storage::disk('private')->allFiles())->toHaveCount(1);

    // The submit goes through with no loan upload (after the signed copy).
    $form = $this->postJson("/api/v1/loans/{$loan}/forms", ['code' => 'loan_application'])->assertCreated()->json('data.id');
    $this->postJson("/api/v1/documents/{$form}/signed-copy", ['file' => UploadedFile::fake()->image('scan.jpg', 20, 20)])->assertCreated();
    $this->postJson("/api/v1/documents/{$form}/signed-copy/verify")->assertOk();
    $this->postJson("/api/v1/loans/{$loan}/submit")->assertOk();
});

it('shows the new version on the loan when the member document is replaced after reuse', function () {
    $memberDoc = drMemberUpload()->assertCreated()->json('data.id');
    $this->postJson("/api/v1/member-documents/{$memberDoc}/verify")->assertOk();
    $loan = ($this->newLoan)();
    expect(drChecklistRow($loan)['reused']['version'])->toBe(1);

    $v2 = drMemberUpload('b.jpg', 30)->assertCreated()->assertJsonPath('data.version', 2)->json('data.id');
    $row = drChecklistRow($loan);
    expect($row['reused']['member_document_id'])->toBe($v2)->and($row['reused']['version'])->toBe(2)->and($row['state'])->toBe('pending');
    expect(\App\Services\LoanDocuments::missingRequired(Loan::find($loan)))->toBe(['Income proof']); // the new version needs its own check

    $this->postJson("/api/v1/member-documents/{$v2}/verify")->assertOk();
    expect(drChecklistRow($loan)['state'])->toBe('verified');
});

it('does not reuse when the type is not reusable, or when the loan has its own file', function () {
    $memberDoc = drMemberUpload()->assertCreated()->json('data.id');
    $this->postJson("/api/v1/member-documents/{$memberDoc}/verify")->assertOk();
    $loan = ($this->newLoan)();

    $this->income->update(['is_reusable' => false]);
    expect(drChecklistRow($loan)['state'])->toBe('missing')->and(drChecklistRow($loan)['reused'])->toBeNull();

    $this->income->update(['is_reusable' => true]);
    $this->postJson("/api/v1/loans/{$loan}/documents", ['document_type_id' => $this->income->id, 'file' => UploadedFile::fake()->image('own.jpg', 15, 15)])->assertCreated();
    $row = drChecklistRow($loan);
    expect($row['reused'])->toBeNull()->and($row['state'])->toBe('pending')->and($row['document_id'])->not->toBeNull();
});

it('makes a document type not reusable unless it is a personal paper that stays valid', function () {
    $this->income->update(['is_reusable' => false]); // the shared setup turns it on for the reuse tests
    $reusable = DocumentType::where('is_reusable', true)->pluck('slug')->sort()->values()->all();
    expect($reusable)->toBe(['aadhaar_back', 'aadhaar_front', 'bank_passbook', 'member_photo', 'nominee_photo', 'pan_card', 'ration_card']);
    expect(DocumentType::whereIn('slug', ['income_proof', 'witness_id_proof', 'passport', 'other'])->where('is_reusable', true)->exists())->toBeFalse();
    // A new type starts not reusable.
    $this->postJson('/api/v1/document-types', ['document_name' => 'Land record'])->assertCreated()->assertJsonPath('data.is_reusable', false);
});

it('gives the loan page what it needs to preview and download a reused member document', function () {
    $memberDoc = drMemberUpload()->assertCreated()->json('data.id');
    $this->postJson("/api/v1/member-documents/{$memberDoc}/verify")->assertOk();
    $row = drChecklistRow(($this->newLoan)());
    expect($row['reused'])->toHaveKeys(['member_document_id', 'mime_type', 'file_size_kb', 'created_at', 'original_name']);
    // The files are served by the member routes, under the member permissions.
    actingAsWithPermissions(['Member Document Preview'], 'Previewer');
    $this->get("/api/v1/member-documents/{$row['reused']['member_document_id']}/preview")->assertOk();
    $this->get("/api/v1/member-documents/{$row['reused']['member_document_id']}/download")->assertForbidden();
});
