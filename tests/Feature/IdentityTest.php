<?php

use App\Models\ActivityLog;
use App\Models\Country;
use App\Models\Member;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->place = makePlace();
    $this->user = actingAsWithPermissions(['Member Create', 'Member Index', 'Member Update', 'Member Reject', 'Member Delete', 'Member Restore', 'Member Put On Hold']);
    $this->abroad = Country::create(['code' => 'LK', 'name' => 'Sri Lanka'])->id;
});

/** A member payload with exactly the identity fields given. */
function person(array $identity, int $n = 1): array
{
    $payload = $identity + memberPayload(test()->place, [], $n);
    if (! array_key_exists('aadhaar', $identity)) {
        unset($payload['aadhaar']);
    }

    return $payload;
}

function add(array $identity, int $n = 1)
{
    return test()->postJson('/api/v1/members', person($identity, $n));
}

it('asks Indians for Aadhaar or PAN and others for a foreign ID', function () {
    add(['pan' => 'ABCDE1234F'])->assertCreated()->assertJsonPath('data.pan_masked', 'XXXXX234FX');
    add(['aadhaar' => aadhaar(2)], 2)->assertCreated();
    add([], 3)->assertStatus(422);
    add(['aadhaar' => aadhaar(3), 'foreign_id_number' => 'N123456'], 3)->assertStatus(422)->assertJsonPath('errors.0.field', 'foreign_id_number');

    $foreign = ['nationality_country_id' => $this->abroad];
    add($foreign + ['pan' => 'ABCDE9999F'], 4)->assertStatus(422)->assertJsonPath('errors.0.field', 'pan');
    add($foreign + ['aadhaar' => aadhaar(4)], 4)->assertStatus(422)->assertJsonPath('errors.0.field', 'aadhaar');
    add($foreign, 4)->assertStatus(422)->assertJsonPath('errors.0.field', 'foreign_id_type');
    add($foreign + ['foreign_id_type' => 'passport', 'foreign_id_number' => 'N1234567'], 4)->assertCreated()->assertJsonPath('data.foreign_id_masked', 'XXXX4567');
});

it('checks the shape of each number', function () {
    add(['aadhaar' => substr(aadhaar(1), 0, 11).((substr(aadhaar(1), -1) + 1) % 10)])->assertStatus(422)->assertJsonPath('errors.0.field', 'aadhaar');
    add(['pan' => 'abcde1234f'])->assertStatus(422)->assertJsonPath('errors.0.field', 'pan');
    add(['pan' => 'ABC1234567'])->assertStatus(422);
});

it('clears the old identity when the nationality changes', function () {
    $id = add(['aadhaar' => aadhaar(1)])->json('data.id');
    $this->putJson("/api/v1/members/{$id}", ['nationality_country_id' => $this->abroad])->assertStatus(422);
    $this->putJson("/api/v1/members/{$id}", ['nationality_country_id' => $this->abroad, 'foreign_id_type' => 'passport', 'foreign_id_number' => 'N7654321'])
        ->assertOk()->assertJsonPath('data.aadhaar_masked', null);
    expect(Member::find($id)->only('aadhaar_enc', 'aadhaar_hash'))->toBe(['aadhaar_enc' => null, 'aadhaar_hash' => null]);
});

it('allows one live record per person and shows the earlier ones', function () {
    $first = add(['aadhaar' => aadhaar(1), 'pan' => 'ABCDE1234F'])->json('data.id');
    $second = add(['aadhaar' => aadhaar(1)], 2)->assertStatus(422);
    expect($second->json('errors.0.messages.0'))->toContain(Member::find($first)->member_no)->toContain('forming')->not->toContain(aadhaar(1));
    add(['pan' => 'ABCDE1234F'], 2)->assertStatus(422); // any one of the numbers is enough

    $this->postJson("/api/v1/members/{$first}/reject", ['reason' => 'Cannot repay'])->assertOk();
    $this->putJson("/api/v1/members/{$first}", ['address' => 'New'])->assertStatus(422);

    Setting::put('workflow.reapply_after_days', 30);
    $this->travel(10)->days();
    signIn($this->user);
    add(['aadhaar' => aadhaar(1)], 2)->assertStatus(422);
    $this->travel(20)->days();
    signIn($this->user);
    $new = add(['aadhaar' => aadhaar(1)], 2)->assertCreated()->assertJsonPath('data.previously_rejected', 1)->json('data.id');

    $this->getJson("/api/v1/members/{$new}/previous-applications")->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.member_id', $first)
        ->assertJsonPath('data.0.status', 'rejected')
        ->assertJsonPath('data.0.rejection.reason', 'Cannot repay')
        ->assertJsonPath('data.0.rejection.step', 'forming')
        ->assertJsonPath('data.0.rejection.rejected_by', $this->user->name);
    $this->getJson('/api/v1/members?status=forming')->assertJsonPath('data.data.0.previously_rejected', 1);
});

it('restores a deleted member instead of creating another', function () {
    asSuperAdmin();
    $id = add(['aadhaar' => aadhaar(1)])->json('data.id');
    $this->deleteJson("/api/v1/members/{$id}")->assertOk();
    add(['aadhaar' => aadhaar(1)], 2)->assertStatus(422);
    $this->postJson("/api/v1/members/{$id}/restore")->assertOk();
    expect(Member::find($id)->memberships()->whereNull('to_date')->count())->toBe(1);
});

it('never stores or logs a number in the clear', function () {
    $clear = [aadhaar(1), 'ABCDE1234F', 'N9988776', '123456789012'];
    $id = add(['aadhaar' => $clear[0], 'pan' => $clear[1], 'bank_account' => $clear[3]])->assertCreated()->json('data.id');
    add(['nationality_country_id' => $this->abroad, 'foreign_id_type' => 'passport', 'foreign_id_number' => $clear[2]], 2)->assertCreated();
    $errors = add(['aadhaar' => $clear[0]], 3)->assertStatus(422)->getContent();

    $this->getJson("/api/v1/members/{$id}/identity")->assertForbidden();
    $this->getJson("/api/v1/members/{$id}/bank-account")->assertForbidden();
    actingAsWithPermissions(['Member View Identity', 'Member View Bank Account'], 'Viewer');
    $this->getJson("/api/v1/members/{$id}/identity")->assertOk()->assertJsonPath('data.aadhaar', $clear[0])->assertJsonPath('data.pan', $clear[1]);
    $this->getJson("/api/v1/members/{$id}/bank-account")->assertOk()->assertJsonPath('data.bank_account', $clear[3]);
    expect(ActivityLog::where('action', 'VIEW')->count())->toBe(2);

    $export = app(App\Services\DataExportService::class)->exportTableToCsv('members');
    expect($export['record_count'])->toBe(2);
    $stored = $errors.json_encode([DB::table('members')->get(), DB::table('member_events')->get(), ActivityLog::all(), $export]);
    foreach ($clear as $value) {
        expect($stored)->not->toContain($value);
    }
});

it('asks for the documents that match what was entered', function () {
    $this->seed(Database\Seeders\MemberDocumentTypeSeeder::class);
    $this->user->roles->first()->givePermissionTo(Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'Member Submit', 'guard_name' => 'api'], ['group_name' => 'Test']));
    signIn($this->user);
    $asked = fn (int $id) => $this->postJson("/api/v1/members/{$id}/submit")->assertStatus(422)->json('errors.0.messages.0');

    $pan = $asked(add(['pan' => 'ABCDE1234F'])->json('data.id'));
    expect($pan)->toContain('PAN card')->not->toContain('Aadhaar')->not->toContain('Passport');
    $foreign = $asked(add(['nationality_country_id' => $this->abroad, 'foreign_id_type' => 'passport', 'foreign_id_number' => 'N1234567'], 2)->json('data.id'));
    expect($foreign)->toContain('Passport')->not->toContain('PAN')->not->toContain('Aadhaar');
});

it('keeps the nominee Aadhaar like the member\'s own: encrypted, hashed, masked, shown in full only to Member View Identity', function () {
    $number = aadhaar(7);
    $id = add(['aadhaar' => aadhaar(1), 'nominee_aadhaar' => $number])->assertCreated()
        ->assertJsonPath('data.nominee_aadhaar_masked', 'XXXX XXXX '.substr($number, -4))->json('data.id');

    // Not in the response, not in clear text in any column, not in the activity log.
    $body = $this->getJson("/api/v1/members/{$id}")->assertOk()->getContent();
    expect($body)->not->toContain($number)->not->toContain('nominee_aadhaar_enc')->not->toContain('nominee_aadhaar_hash');
    $row = (array) DB::table('members')->where('id', $id)->first();
    expect($row['nominee_aadhaar_last4'])->toBe(substr($number, -4))->and($row['nominee_aadhaar_hash'])->toHaveLength(64)
        ->and($row['nominee_aadhaar_enc'])->not->toContain($number)->and(implode('|', array_map('strval', $row)))->not->toContain($number);
    expect(DB::table('activity_logs')->get()->map(fn ($l) => json_encode($l))->implode(''))->not->toContain($number);

    // The full value only through the identity route, with its own permission, and every view is logged.
    $this->getJson("/api/v1/members/{$id}/identity")->assertForbidden();
    actingAsWithPermissions(['Member View Identity'], 'Identity viewer');
    $this->getJson("/api/v1/members/{$id}/identity")->assertOk()->assertJsonPath('data.nominee_aadhaar', $number);
    expect(ActivityLog::where('action', 'VIEW')->count())->toBeGreaterThanOrEqual(1);
});

it('checks the nominee Aadhaar, never repeats it in an error, and allows it for Indian members only', function () {
    $bad = substr(aadhaar(7), 0, 11).((substr(aadhaar(7), -1) + 1) % 10);
    $response = add(['aadhaar' => aadhaar(1), 'nominee_aadhaar' => $bad])->assertStatus(422)->assertJsonPath('errors.0.field', 'nominee_aadhaar');
    expect($response->getContent())->not->toContain($bad);

    // Optional, and the same nominee may stand for two members.
    add(['aadhaar' => aadhaar(1)])->assertCreated()->assertJsonPath('data.nominee_aadhaar_masked', null);
    add(['aadhaar' => aadhaar(2), 'nominee_aadhaar' => aadhaar(7)], 2)->assertCreated();
    add(['aadhaar' => aadhaar(3), 'nominee_aadhaar' => aadhaar(7)], 3)->assertCreated();

    // A foreign member has none, and moving to a foreign nationality clears an old one.
    $foreign = ['nationality_country_id' => $this->abroad, 'foreign_id_type' => 'passport', 'foreign_id_number' => 'N1234567'];
    add($foreign + ['nominee_aadhaar' => aadhaar(7)], 4)->assertStatus(422)->assertJsonPath('errors.0.field', 'nominee_aadhaar');
    $id = add(['aadhaar' => aadhaar(5), 'nominee_aadhaar' => aadhaar(7)], 5)->json('data.id');
    $this->putJson("/api/v1/members/{$id}", $foreign)->assertOk()->assertJsonPath('data.nominee_aadhaar_masked', null);
    expect(DB::table('members')->where('id', $id)->value('nominee_aadhaar_enc'))->toBeNull();

    // An empty value on edit clears it.
    $id = add(['aadhaar' => aadhaar(6), 'nominee_aadhaar' => aadhaar(7)], 6)->json('data.id');
    $this->putJson("/api/v1/members/{$id}", ['nominee_aadhaar' => ''])->assertOk()->assertJsonPath('data.nominee_aadhaar_masked', null);
});
