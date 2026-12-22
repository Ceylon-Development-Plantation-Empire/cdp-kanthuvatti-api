<?php

use App\Models\ActivityLog;
use App\Models\DocumentType;
use App\Models\MemberDocument;
use Database\Seeders\MemberDocumentTypeSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('private');
    Storage::fake('public');
    $this->seed(MemberDocumentTypeSeeder::class);
    $place = makePlace();
    $this->user = actingAsWithPermissions(['Member Create', 'Member Document Index', 'Member Document Create', 'Member Document Update', 'Member Document Download', 'Member Document Verify']);
    $this->id = $this->postJson('/api/v1/members', memberPayload($place))->assertCreated()->json('data.id');
    $this->photo = DocumentType::where('slug', 'member_photo')->value('id');
});

function upload(UploadedFile $file)
{
    return test()->postJson('/api/v1/members/'.test()->id.'/documents', ['document_type_id' => test()->photo, 'file' => $file]);
}

it('keeps every version on the private disk', function () {
    upload(UploadedFile::fake()->image('one.jpg', 10, 10))->assertCreated()->assertJsonPath('data.version', 1)->assertJsonMissingPath('data.file_path');
    upload(UploadedFile::fake()->image('two.jpg', 20, 20))->assertCreated()->assertJsonPath('data.version', 2);

    [$first, $second] = MemberDocument::orderBy('version')->get()->all();
    expect($first->status)->toBe('superseded')->and($second->status)->toBe('pending')
        ->and($first->file_path)->toMatch("#^uploads/members/{$this->id}/member_photo/[0-9a-f-]{36}\.jpg$#")
        ->and(Storage::disk('private')->allFiles())->toHaveCount(2)
        ->and(Storage::disk('public')->allFiles())->toBe([]);
    $this->getJson("/api/v1/members/{$this->id}/documents")->assertOk()->assertJsonCount(2, 'data');
});

it('refuses the same file twice, other types of file and files over the limit', function () {
    $image = UploadedFile::fake()->image('one.jpg');
    upload($image)->assertCreated();
    upload($image)->assertStatus(422)->assertJsonPath('errors.0.field', 'file');
    // A real upload, so the type is read from the content and not guessed from the name as fakes do.
    file_put_contents($path = tempnam(sys_get_temp_dir(), 'doc'), 'just some text');
    upload(new UploadedFile($path, 'photo.jpg', 'image/jpeg', null, true))->assertStatus(422);
    upload(UploadedFile::fake()->create('big.pdf', 20000, 'application/pdf'))->assertStatus(422);
    expect(MemberDocument::count())->toBe(1);
});

it('streams downloads only to permitted users and logs each one', function () {
    $id = upload(UploadedFile::fake()->image('one.jpg'))->json('data.id');
    $this->get("/api/v1/member-documents/{$id}/download")->assertOk()->assertHeader('content-type', 'image/jpeg');
    expect(ActivityLog::where('action', 'DOWNLOAD')->count())->toBe(1);

    actingAsWithPermissions(['Member Document Create'], 'Uploader only');
    $this->getJson("/api/v1/member-documents/{$id}/download")->assertForbidden();
    actingAsWithPermissions(['Member Document Verify'], 'Verifier');
    $this->postJson("/api/v1/member-documents/{$id}/reject", ['reason' => 'Blurred'])->assertOk()->assertJsonPath('data.status', 'rejected');
    $this->postJson("/api/v1/member-documents/{$id}/verify")->assertStatus(422);
});

it('lets the uploader verify their own document', function () {
    $id = upload(UploadedFile::fake()->image('one.jpg'))->json('data.id');
    $this->postJson("/api/v1/member-documents/{$id}/verify")->assertOk()->assertJsonPath('data.status', 'verified');
});
