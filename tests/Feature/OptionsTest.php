<?php

use App\Models\MemberGroup;
use App\Models\Setting;
use App\Support\Options;
use App\Support\Status;

it('gives every dropdown to any signed-in user, and nobody else', function () {
    $this->getJson('/api/v1/options')->assertUnauthorized();

    actingAsWithPermissions([], 'Nobody');
    $data = $this->getJson('/api/v1/options')->assertOk()->json('data');

    expect($data['genders'])->toBe(['female', 'male', 'other'])
        ->and($data['meeting_days'])->toBe([1, 2, 3, 4, 5, 6, 7])
        ->and($data['loan_statuses'])->toBe(Status::LOAN)
        ->and($data['member_statuses'])->toBe(Status::MEMBER)
        ->and($data['gender_policies'])->toBe(MemberGroup::GENDER_POLICIES)
        ->and($data['relationships'])->toContain('husband')
        ->and($data['user_types'])->toBe(['admin', 'staff'])
        ->and($data['plan_loan_types'])->toBe(['individual', 'group', 'both'])
        ->and($data['plan_frequencies'])->toBe(['weekly', 'fortnightly', 'monthly'])
        ->and($data['rounding_units'])->toBe(['1'])
        ->and($data['fee_types'])->toBe(['percentage', 'fixed'])
        ->and($data['gst_treatments'])->toBe(['DISABLED', 'ADDED_ON_TOP', 'INCLUDED'])
        ->and($data['plan_statuses'])->toBe(['DRAFT', 'APPROVED', 'ACTIVE', 'ARCHIVED']);
});

it('follows the company settings for genders and meeting days', function () {
    Setting::put('lookup.genders', ['female', 'male']);
    Setting::put('lookup.meeting_days', [1, 2, 3]);
    actingAsWithPermissions([], 'Nobody');

    $this->getJson('/api/v1/options')->assertOk()
        ->assertJsonPath('data.genders', ['female', 'male'])
        ->assertJsonPath('data.meeting_days', [1, 2, 3]);
});

it('keeps the status lists the same as the database enums', function () {
    foreach (['members' => Status::MEMBER, 'loans' => Status::LOAN] as $table => $expected) {
        $type = collect(DB::select("SHOW COLUMNS FROM {$table} WHERE Field = 'status'"))->first()->Type;
        preg_match_all("/'([^']+)'/", $type, $found);
        expect($found[1])->toBe($expected, "{$table}.status");
    }
});

it('keeps the lists the kit validates in step with the lists offered', function () {
    // The `in:a,b,c` list of a field in a kit request file.
    $in = function (string $file, string $field): array {
        $line = collect(file(base_path($file)))->first(fn ($l) => str_contains($l, "'{$field}'") && str_contains($l, 'in:'));
        preg_match('/\bin:([A-Za-z,_]+)/', (string) $line, $found);

        return explode(',', $found[1] ?? '');
    };

    expect($in('app/Http/Requests/CreateBranchRequest.php', 'branch_type'))->toBe(Options::BRANCH_TYPES)
        ->and($in('app/Http/Requests/CreateDesignationRequest.php', 'level'))->toBe(Options::DESIGNATION_LEVELS)
        ->and($in('app/Http/Requests/CreateUserRequest.php', 'user_type'))->toBe(Options::USER_TYPES);
});

it('refuses a gender the company does not list', function () {
    Setting::put('lookup.genders', ['female', 'male']);
    $place = makePlace('mixed');
    actingAsWithPermissions(['Member Create']);

    $this->postJson('/api/v1/members', memberPayload($place, ['gender' => 'other']))->assertStatus(422)
        ->assertJsonPath('errors.0.field', 'gender');
});
