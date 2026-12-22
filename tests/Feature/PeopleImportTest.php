<?php

use App\Models\ActivityLog;
use App\Models\Centre;
use App\Models\Member;
use Illuminate\Http\UploadedFile;

function import(string $table, array $rows)
{
    $csv = implode("\n", array_map(fn (array $row) => implode(',', $row), [array_keys($rows[0]), ...array_map('array_values', $rows)]));

    return test()->postJson("/api/v1/import/{$table}", ['file' => UploadedFile::fake()->createWithContent("{$table}.csv", $csv)]);
}

it('imports centres and members under the same rules as the screens', function () {
    $place = makePlace();
    actingAsWithPermissions(['Bulk Import']);
    $centre = ['code' => 'B1C02', 'branch_id' => $place['branch']->id, 'territory_id' => $place['territory']->id, 'name' => 'Two', 'meeting_day' => 2, 'formed_on' => '2026-01-01'];
    import('centres', [$centre])->assertOk();
    expect(Centre::where('code', 'B1C02')->exists())->toBeTrue();

    $row = fn (string $no, string $aadhaar, string $gender) => [
        'member_no' => $no, 'member_group_id' => $place['group']->id, 'territory_id' => $place['territory']->id,
        'nationality_country_id' => $place['india']->id,
        'joined_group_on' => '2026-02-01', 'name_ta' => 'பெயர்', 'marital_status' => 'married', 'husband_name_ta' => 'கணவர்', 'gender' => $gender,
        'address' => 'Road', 'mobile1' => '9000000001', 'aadhaar' => $aadhaar, 'bank_account' => '998877665544',
    ];
    import('members', [$row('OLD-1', aadhaar(1), 'female'), $row('OLD-2', aadhaar(2), 'male'), $row('OLD-3', '234567890123', 'female')])->assertOk();

    $member = Member::sole();
    expect($member->member_no)->toBe('OLD-1')->and($member->status)->toBe('forming')
        ->and($member->events()->pluck('event')->all())->toBe(['created'])
        ->and($member->memberships()->count())->toBe(1);
    $stored = json_encode([Illuminate\Support\Facades\DB::table('members')->get(), ActivityLog::all()]);
    expect($stored)->not->toContain(aadhaar(1))->not->toContain(aadhaar(2))->not->toContain('234567890123')->not->toContain('998877665544');
});
