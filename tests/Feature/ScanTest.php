<?php

use App\Models\ActivityLog;
use App\Models\GeneratedDocument;
use App\Models\Setting;
use App\Models\SignedScan;
use App\Services\Documents\ScanCode;
use Database\Seeders\ApprovalLevelSeeder;
use Tests\Support\CdpRepaymentPlanSeeder;
use Database\Seeders\DocumentTemplateSeeder;
use Database\Seeders\MemberDocumentTypeSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

const SCAN_PERMS = [
    'Loan Index', 'Loan Create', 'Member Index', 'Document Index', 'Document Print', 'Document Download', 'Signed Copy Upload', 'Signed Copy Verify',
];

beforeEach(function () {
    $this->travelTo('2026-12-14 06:00:00');
    Storage::fake('private');
    $this->place = makePlace();
    $this->seed([ApprovalLevelSeeder::class, CdpRepaymentPlanSeeder::class, DocumentTemplateSeeder::class, MemberDocumentTypeSeeder::class]);
    $this->user = actingAsWithPermissions(SCAN_PERMS, 'Scanner');
    $this->member = activeMember($this->place, 1, ['name_ta' => 'முத்துலட்சுமி']);
});

function printed5g(string $code = 'loan_application', ?int $loanId = null): GeneratedDocument
{
    $loanId ??= test()->postJson('/api/v1/loans', [
        'member_id' => test()->member->id, 'repayment_plan_id' => App\Models\RepaymentPlan::where('code', 'CDP-40W')->value('id'),
        'principal' => '30000', 'loan_date' => '2026-12-14', 'purpose' => 'பால்', 'witnesses' => [['name' => 'கமலா'], ['name' => 'ராதா']],
    ])->assertCreated()->json('data.id');
    $id = test()->postJson("/api/v1/loans/{$loanId}/forms", ['code' => $code])->assertCreated()->json('data.id');

    return GeneratedDocument::findOrFail($id);
}

/** A photograph of a printed page: off-white, a little turned, the code small in a corner, saved as JPEG. */
function photoOf(?string $code, string $name = 'photo.jpg'): UploadedFile
{
    $page = imagecreatetruecolor(1240, 1754);
    imagefill($page, 0, 0, imagecolorallocate($page, 236, 232, 224));
    $ink = imagecolorallocate($page, 40, 40, 40);
    for ($y = 320; $y < 1600; $y += 46) {
        imagestring($page, 5, 90, $y, str_repeat('signed form text ', 6), $ink);
    }
    if ($code !== null) {
        $png = (new Mpdf\QrCode\Output\Png)->output(new Mpdf\QrCode\QrCode($code, 'M'), 190);
        $qr = imagecreatefromstring($png);
        imagecopy($page, $qr, 960, 90, 0, 0, imagesx($qr), imagesy($qr));
    }
    $turned = imagerotate($page, 1.5, imagecolorallocate($page, 90, 80, 70));
    $path = tempnam(sys_get_temp_dir(), 'scan');
    imagejpeg($turned, $path, 70);

    return new UploadedFile($path, $name, 'image/jpeg', null, true);
}

/** What a scanner writes: a PDF holding a picture of the page. */
function scannerPdf(UploadedFile $photo, string $extension = 'jpg'): UploadedFile
{
    $image = $photo->getRealPath();
    if ($extension === 'png') {
        $copy = tempnam(sys_get_temp_dir(), 'png').'.png';
        imagepng(imagecreatefromstring(file_get_contents($image)), $copy);
        $image = $copy;
    }
    $mpdf = new Mpdf\Mpdf(['tempDir' => storage_path('app/mpdf'), 'margin_left' => 0, 'margin_right' => 0, 'margin_top' => 0]);
    $mpdf->WriteHTML('<img src="'.$image.'" style="width: 200mm;" />');
    $path = tempnam(sys_get_temp_dir(), 'pdf');
    file_put_contents($path, $mpdf->Output('', 'S'));

    return new UploadedFile($path, 'scanner.pdf', 'application/pdf', null, true);
}

function sendScans(UploadedFile ...$files)
{
    return test()->postJson('/api/v1/documents/signed-scans', ['files' => $files]);
}

it('gives every printed form its own random code and encodes the sign-in address', function () {
    $first = printed5g();
    $second = printed5g('repayment_schedule', $first->loan_id);

    expect($first->scan_token)->toMatch('/^[A-Za-z0-9_-]{22,}$/')
        ->and($second->scan_token)->not->toBe($first->scan_token)
        ->and(ScanCode::url($first->scan_token))->toBe("http://localhost:3000/d/{$first->scan_token}")
        ->and($first->toArray())->not->toHaveKey('scan_token');

    Setting::put('documents.scan_base_url', 'https://app.example.test/');
    expect(ScanCode::url('x'))->toBe('https://app.example.test/d/x');
});

it('matches both the new address and the number printed on older papers', function () {
    $document = printed5g();
    $codes = app(ScanCode::class);

    expect($codes->documentFor("https://any.example/d/{$document->scan_token}")->id)->toBe($document->id)
        ->and($codes->documentFor($document->document_no)->id)->toBe($document->id)
        ->and($codes->documentFor('PREVIEW'))->toBeNull();

    sendScans(photoOf($document->document_no))->assertCreated()->assertJsonPath('data.0.status', 'matched');
});

it('sends a signed-in user with the record permission to the loan or its payments', function () {
    $application = printed5g();
    $passbook = printed5g('member_passbook', $application->loan_id);
    actingAsWithPermissions(['Loan Index'], 'Lender');

    $this->getJson("/api/v1/documents/scan/{$application->scan_token}")->assertOk()->assertJsonPath('data', [
        'kind' => 'loan_application', 'record_id' => $application->loan_id,
        'document_no' => $application->document_no, 'target' => "/loans/{$application->loan_id}",
    ]);
    $this->getJson("/api/v1/documents/scan/{$passbook->scan_token}")->assertOk()
        ->assertJsonPath('data.target', "/loans/{$passbook->loan_id}#payments");
    expect(ActivityLog::where('action', 'SCAN')->count())->toBe(2);
});

// Signed in the real way: the other tests set the user without a JWT, which hid a clash over the route's name.
it('opens a code for a user signed in with a JWT', function () {
    $document = printed5g();
    $jwt = auth('api')->login($this->user);
    app('auth')->forgetGuards();

    $this->withToken($jwt)->getJson("/api/v1/documents/scan/{$document->scan_token}")->assertOk()
        ->assertJsonPath('data.target', "/loans/{$document->loan_id}");
});

it('answers unknown, revoked and not permitted codes alike', function () {
    $document = printed5g();
    actingAsWithPermissions(['Member Index'], 'No loans');
    $refused = $this->getJson("/api/v1/documents/scan/{$document->scan_token}")->assertNotFound()->json();
    $unknown = $this->getJson('/api/v1/documents/scan/'.str_repeat('a', 32))->assertNotFound()->json();

    actingAsWithPermissions(['Loan Index'], 'Lender');
    GeneratedDocument::whereKey($document->id)->update(['scan_revoked_at' => now()]);
    $revoked = $this->getJson("/api/v1/documents/scan/{$document->scan_token}")->assertNotFound()->json();

    expect($refused)->toBe($unknown)->and($revoked)->toBe($unknown)
        ->and(ActivityLog::where('action', 'SCAN')->count())->toBe(3);
});

it('limits how fast codes can be tried', function () {
    for ($i = 0; $i < 30; $i++) {
        $this->getJson('/api/v1/documents/scan/'.str_repeat('b', 32))->assertNotFound();
    }
    $this->getJson('/api/v1/documents/scan/'.str_repeat('b', 32))->assertStatus(429);
});

it('attaches the printed file, a photo of it and a scanner PDF to their forms, keeping each scan', function () {
    $document = printed5g();
    $bytes = Storage::disk('private')->get($document->file_path);

    sendScans(UploadedFile::fake()->createWithContent('printed.pdf', $bytes))->assertCreated()
        ->assertJsonPath('data.0.status', 'matched')->assertJsonPath('data.0.document.document_no', $document->document_no)
        ->assertJsonPath('data.0.document.loan_id', $document->loan_id);
    $first = $document->refresh()->signed_file_path;
    expect($document->signed_status)->toBe('uploaded');

    $code = ScanCode::url($document->scan_token);
    sendScans(photoOf($code), scannerPdf(photoOf($code)), scannerPdf(photoOf($code), 'png'))->assertCreated()
        ->assertJsonPath('data.0.status', 'matched')->assertJsonPath('data.1.status', 'matched')->assertJsonPath('data.2.status', 'matched');

    expect($document->refresh()->signed_file_path)->not->toBe($first);
    Storage::disk('private')->assertExists($first);
    Storage::disk('private')->assertExists($document->signed_file_path);
});

it('keeps what it cannot match, with the reason, until a person matches it', function () {
    $document = printed5g();

    $response = sendScans(photoOf(null), photoOf('http://localhost:3000/d/'.str_repeat('z', 32)))->assertCreated()
        ->assertJsonPath('data.0.reason', 'no_qr')->assertJsonPath('data.1.reason', 'unknown_code');
    $id = $response->json('data.0.id');
    $this->getJson('/api/v1/documents/signed-scans?status=needs_matching')->assertOk()->assertJsonPath('data.total', 2);
    $this->get("/api/v1/documents/signed-scans/{$id}/file")->assertOk();

    $this->postJson("/api/v1/documents/signed-scans/{$id}/match", ['document_no' => 'NOPE'])->assertStatus(422);
    $this->postJson("/api/v1/documents/signed-scans/{$id}/match", ['document_no' => $document->document_no])->assertOk()
        ->assertJsonPath('data.status', 'matched');
    expect($document->refresh()->signed_status)->toBe('uploaded');
    $this->postJson("/api/v1/documents/signed-scans/{$id}/match", ['document_no' => $document->document_no])->assertStatus(422);
});

it('never replaces a verified signed copy', function () {
    $document = printed5g();
    GeneratedDocument::whereKey($document->id)->update(['signed_status' => 'verified', 'signed_file_path' => 'kept']);

    sendScans(photoOf(ScanCode::url($document->scan_token)))->assertCreated()
        ->assertJsonPath('data.0.status', 'needs_matching')->assertJsonPath('data.0.reason', 'already_verified')
        ->assertJsonPath('data.0.document.document_no', $document->document_no);
    $this->postJson('/api/v1/documents/signed-scans/'.SignedScan::value('id').'/match', ['document_no' => $document->document_no])->assertStatus(422);
    expect($document->refresh()->signed_file_path)->toBe('kept');
});

it('refuses a scan whose code is of another document', function () {
    $application = printed5g();
    $schedule = printed5g('loan_application', $application->loan_id);

    $this->postJson("/api/v1/documents/{$application->id}/signed-copy", ['file' => photoOf(ScanCode::url($schedule->scan_token))])
        ->assertStatus(422)->assertJsonPath('errors.0.field', 'file');
    expect($application->refresh()->signed_status)->toBe('awaiting');

    $this->postJson("/api/v1/documents/{$application->id}/signed-copy", ['file' => photoOf(ScanCode::url($application->scan_token))])->assertCreated();

    $id = sendScans(photoOf(null))->json('data.0.id');
    SignedScan::whereKey($id)->update(['file_path' => $schedule->file_path]);
    $this->postJson("/api/v1/documents/signed-scans/{$id}/match", ['document_no' => $application->document_no])->assertStatus(422);
});

it('needs the upload permission to send scans and the index permission to see them', function () {
    actingAsWithPermissions(['Document Index'], 'Reader');
    sendScans(photoOf(null))->assertForbidden();
    $this->getJson('/api/v1/documents/signed-scans')->assertOk();

    actingAsWithPermissions(['Loan Index'], 'Lender');
    $this->getJson('/api/v1/documents/signed-scans')->assertForbidden();
});
