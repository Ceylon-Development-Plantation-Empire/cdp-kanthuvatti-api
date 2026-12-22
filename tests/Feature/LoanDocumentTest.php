<?php

use App\Models\ActivityLog;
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

const LD_ALL = [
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
    $this->user = actingAsWithPermissions(LD_ALL, 'Everything');
    $this->member = activeMember($this->place, 1);
    $this->plan = RepaymentPlan::where('code', 'CDP-40W')->first();
    $this->income = DocumentType::where('slug', 'income_proof')->first();
    $this->witnessId = DocumentType::where('slug', 'witness_id_proof')->first();
    $this->loanId = test()->postJson('/api/v1/loans', [
        'member_id' => $this->member->id, 'repayment_plan_id' => $this->plan->id, 'principal' => '30000', 'loan_date' => '2026-12-14',
        'purpose' => 'Dairy', 'witnesses' => [['name' => 'Kamala'], ['name' => 'Radha']],
    ])->assertCreated()->json('data.id');
});

function ldUpload(?int $loan = null, ?DocumentType $type = null, string $name = 'one.jpg', int $size = 10)
{
    return test()->postJson('/api/v1/loans/'.($loan ?? test()->loanId).'/documents', [
        'document_type_id' => ($type ?? test()->income)->id, 'file' => UploadedFile::fake()->image($name, $size, $size),
    ]);
}

function ldAs(array $permissions): void
{
    actingAsWithPermissions($permissions, 'Limited '.implode(',', $permissions));
}

it('asks each plan for its own documents, required or optional', function () {
    putPlanDocuments($this->plan, [
        ['document_type_id' => $this->income->id, 'requirement' => 'required'],
        ['document_type_id' => $this->witnessId->id, 'requirement' => 'optional'],
    ])->assertOk()->assertJsonCount(2, 'data');

    $rows = collect($this->getJson("/api/v1/repayment-plans/{$this->plan->id}/document-types")->assertOk()->json('data'))->keyBy('slug');
    expect($rows['income_proof']['requirement'])->toBe('required')->and($rows['witness_id_proof']['requirement'])->toBe('optional')
        ->and($rows->has('member_photo'))->toBeFalse(); // member-only types are not offered for a loan

    // A member-only type cannot be asked for on a loan; sending an empty list clears the plan.
    $photo = DocumentType::where('slug', 'member_photo')->value('id');
    putPlanDocuments($this->plan, [['document_type_id' => $photo, 'requirement' => 'required']])->assertStatus(422);
    putPlanDocuments($this->plan, [])->assertOk();
    expect($this->plan->documentRules()->count())->toBe(0);

    ldAs(['Repayment Plan Index']);
    $this->putJson("/api/v1/repayment-plans/{$this->plan->id}/document-types", ['documents' => []])->assertForbidden();
    ldAs(['Loan Index']);
    $this->getJson("/api/v1/repayment-plans/{$this->plan->id}/document-types")->assertForbidden();
});

it('keeps loan papers apart from the member papers and checks where a type applies', function () {
    ldUpload()->assertCreated()->assertJsonPath('data.loan_id', $this->loanId)->assertJsonPath('data.version', 1);
    $this->getJson("/api/v1/loans/{$this->loanId}/documents")->assertOk()->assertJsonCount(1, 'data');
    $this->getJson("/api/v1/members/{$this->member->id}/documents")->assertOk()->assertJsonCount(0, 'data');

    // A member-only type does not go on a loan, and a loan-only type does not go on the member.
    ldUpload(type: DocumentType::where('slug', 'member_photo')->first())->assertStatus(422)->assertJsonPath('errors.0.field', 'document_type_id');
    $this->postJson("/api/v1/members/{$this->member->id}/documents", ['document_type_id' => $this->income->id, 'file' => UploadedFile::fake()->image('x.jpg')])->assertStatus(422);
    // A type for "both" works in each place and the versions are counted apart.
    $this->income->update(['applies_to' => 'both']);
    $this->postJson("/api/v1/members/{$this->member->id}/documents", ['document_type_id' => $this->income->id, 'file' => UploadedFile::fake()->image('y.jpg', 12, 12)])->assertCreated()->assertJsonPath('data.version', 1);
    ldUpload(name: 'two.jpg', size: 30)->assertCreated()->assertJsonPath('data.version', 2);
    expect(MemberDocument::where('loan_id', $this->loanId)->where('status', 'superseded')->count())->toBe(1)
        ->and(MemberDocument::whereNull('loan_id')->where('status', 'pending')->count())->toBe(1);
});

it('lets a type be set for members, loans or both from the document type form', function () {
    $this->postJson('/api/v1/document-types', ['document_name' => 'Land record', 'applies_to' => 'loan'])->assertCreated()->assertJsonPath('data.applies_to', 'loan');
    $this->postJson('/api/v1/document-types', ['document_name' => 'Wrong', 'applies_to' => 'nonsense'])->assertStatus(422);
    $loanTypes = collect($this->getJson('/api/v1/document-types/list?applies_to=loan')->assertOk()->json('data'))->pluck('slug');
    expect($loanTypes)->toContain('income_proof', 'land-record')->not->toContain('member_photo');
    $id = DocumentType::where('slug', 'member_photo')->value('id');
    $this->putJson("/api/v1/document-types/{$id}", ['applies_to' => 'both'])->assertOk()->assertJsonPath('data.applies_to', 'both');
});

it('blocks the submit until every required loan document is verified', function () {
    putPlanDocuments($this->plan, [['document_type_id' => $this->income->id, 'requirement' => 'required'], ['document_type_id' => $this->witnessId->id, 'requirement' => 'optional']])->assertOk();
    $form = $this->postJson("/api/v1/loans/{$this->loanId}/forms", ['code' => 'loan_application'])->assertCreated()->json('data.id');
    $this->postJson("/api/v1/documents/{$form}/signed-copy", ['file' => UploadedFile::fake()->image('scan.jpg', 20, 20)])->assertCreated();
    $this->postJson("/api/v1/documents/{$form}/signed-copy/verify")->assertOk();

    $this->postJson("/api/v1/loans/{$this->loanId}/submit")->assertStatus(422)->assertJsonPath('errors.0.messages.0', fn ($m) => str_contains($m, 'Income proof'));
    $id = ldUpload()->assertCreated()->json('data.id');
    $this->postJson("/api/v1/loans/{$this->loanId}/submit")->assertStatus(422); // uploaded, not verified
    $checklist = collect($this->getJson("/api/v1/loans/{$this->loanId}/documents")->json('checklist'))->keyBy('slug');
    expect($checklist['income_proof']['state'])->toBe('pending')->and($checklist['witness_id_proof']['state'])->toBe('missing');

    $this->postJson("/api/v1/loan-documents/{$id}/verify")->assertOk();
    $this->postJson("/api/v1/loans/{$this->loanId}/submit")->assertOk(); // the optional paper is not needed
    expect(Loan::find($this->loanId)->status)->toBe('review');
});

it('refuses each loan document action without its own permission and allows it with it', function () {
    $id = ldUpload()->assertCreated()->json('data.id');
    $second = fn () => ldUpload(name: 'two.jpg', size: 30);

    ldAs(['Loan Document Create']);
    $this->getJson("/api/v1/loans/{$this->loanId}/documents")->assertForbidden();
    $this->get("/api/v1/loan-documents/{$id}/download")->assertForbidden();
    $this->get("/api/v1/loan-documents/{$id}/preview")->assertForbidden();
    $this->deleteJson("/api/v1/loan-documents/{$id}")->assertForbidden();
    $this->postJson("/api/v1/loan-documents/{$id}/verify")->assertForbidden();
    $second()->assertStatus(403); // a replacement is not a first upload

    ldAs(['Loan Document Update']);
    $second()->assertCreated()->assertJsonPath('data.version', 2); // replacing needs Update only
    ldUpload(type: $this->witnessId, name: 'new.jpg', size: 40)->assertStatus(403); // a first file needs Create

    ldAs(['Loan Document Index']);
    $this->getJson("/api/v1/loans/{$this->loanId}/documents")->assertOk()->assertJsonCount(2, 'data');
    $this->get("/api/v1/loan-documents/{$id}/download")->assertForbidden();

    ldAs(['Loan Document Download']);
    $this->get("/api/v1/loan-documents/{$id}/download")->assertOk()->assertHeader('content-disposition');
    $this->get("/api/v1/loan-documents/{$id}/preview")->assertForbidden();

    ldAs(['Loan Document Preview']);
    $this->get("/api/v1/loan-documents/{$id}/preview")->assertOk()->assertHeader('content-type', 'image/jpeg')
        ->assertHeader('x-content-type-options', 'nosniff')->assertHeader('content-security-policy');
    expect($this->get("/api/v1/loan-documents/{$id}/preview")->headers->get('content-disposition'))->toStartWith('inline');
    expect(ActivityLog::where('action', 'PREVIEW')->count())->toBeGreaterThanOrEqual(2);

    ldAs(['Loan Document Verify']);
    $current = MemberDocument::where('loan_id', $this->loanId)->where('status', 'pending')->value('id');
    $this->postJson("/api/v1/loan-documents/{$current}/reject", ['reason' => 'Blurred'])->assertOk()->assertJsonPath('data.status', 'rejected');

    ldAs(['Loan Document Delete']);
    $this->deleteJson("/api/v1/loan-documents/{$current}")->assertOk();
    expect(MemberDocument::find($current))->toBeNull()
        ->and(MemberDocument::withTrashed()->find($current)->deleted_by)->toBe(auth('api')->id())
        ->and(Storage::disk('private')->allFiles())->toHaveCount(2); // the files are kept
});

it('refuses each member document action without its own permission and allows it with it', function () {
    $photo = DocumentType::where('slug', 'member_photo')->first();
    $send = fn ($name = 'a.jpg', $size = 10) => test()->postJson("/api/v1/members/{$this->member->id}/documents", ['document_type_id' => $photo->id, 'file' => UploadedFile::fake()->image($name, $size, $size)]);
    $id = $send()->assertCreated()->json('data.id');

    ldAs(['Member Document Create']);
    $this->getJson("/api/v1/members/{$this->member->id}/documents")->assertForbidden();
    $this->get("/api/v1/member-documents/{$id}/download")->assertForbidden();
    $this->get("/api/v1/member-documents/{$id}/preview")->assertForbidden();
    $this->deleteJson("/api/v1/member-documents/{$id}")->assertForbidden();
    $this->postJson("/api/v1/member-documents/{$id}/verify")->assertForbidden();
    $send('b.jpg', 20)->assertStatus(403);

    ldAs(['Member Document Update']);
    $send('b.jpg', 20)->assertCreated()->assertJsonPath('data.version', 2);

    ldAs(['Member Document Download']);
    $this->get("/api/v1/member-documents/{$id}/download")->assertOk();
    $this->get("/api/v1/member-documents/{$id}/preview")->assertForbidden();

    ldAs(['Member Document Preview']);
    $this->get("/api/v1/member-documents/{$id}/preview")->assertOk()->assertHeader('content-type', 'image/jpeg');

    ldAs(['Member Document Verify']);
    $current = MemberDocument::whereNull('loan_id')->where('status', 'pending')->value('id');
    $this->postJson("/api/v1/member-documents/{$current}/verify")->assertOk();

    ldAs(['Member Document Delete']);
    $this->deleteJson("/api/v1/member-documents/{$current}")->assertOk();
    expect(MemberDocument::find($current))->toBeNull()->and(MemberDocument::withTrashed()->count())->toBe(2);
    // A loan document id is not a member document.
    $loanDoc = ldUpload()->json('data.id');
    $this->deleteJson("/api/v1/member-documents/{$loanDoc}")->assertNotFound();
});

it('previews only images and PDFs, and keeps a disbursed loan\'s papers', function () {
    $this->income->update(['applies_to' => 'both']);
    $text = tempnam(sys_get_temp_dir(), 'doc');
    file_put_contents($text, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
    $id = $this->postJson("/api/v1/loans/{$this->loanId}/documents", ['document_type_id' => $this->income->id, 'file' => new UploadedFile($text, 'a.pdf', 'application/pdf', null, true)])->assertCreated()->json('data.id');
    $this->get("/api/v1/loan-documents/{$id}/preview")->assertOk()->assertHeader('content-type', 'application/pdf');

    Loan::whereKey($this->loanId)->update(['status' => 'disbursed']);
    $this->deleteJson("/api/v1/loan-documents/{$id}")->assertStatus(422);
    expect(MemberDocument::find($id))->not->toBeNull();
    Loan::whereKey($this->loanId)->update(['status' => 'closed']);
    ldUpload(name: 'late.jpg', size: 50)->assertStatus(422);
});
