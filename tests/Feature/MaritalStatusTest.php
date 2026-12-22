<?php

use App\Models\Member;
use App\Models\Setting;

beforeEach(function () {
    $this->place = makePlace();
    $this->user = actingAsWithPermissions(['Member Create', 'Member Index', 'Member Update']);
});

function wed(array $extra = [], int $n = 1)
{
    $payload = $extra + memberPayload(test()->place, [], $n);
    foreach (['husband_name_ta', 'husband_name_en'] as $key) {
        if (array_key_exists($key, $extra) && $extra[$key] === null) {
            unset($payload[$key]);
        }
    }

    return test()->postJson('/api/v1/members', $payload);
}

it('requires the husband name for a married member', function () {
    wed(['marital_status' => 'married', 'husband_name_ta' => null])->assertStatus(422)->assertJsonPath('errors.0.field', 'husband_name_ta');
    wed(['marital_status' => 'married', 'husband_name_ta' => ''])->assertStatus(422)->assertJsonPath('errors.0.field', 'husband_name_ta');
    wed(['marital_status' => 'married'])->assertCreated()->assertJsonPath('data.marital_status', 'married')->assertJsonPath('data.husband_name_ta', 'கணவர்');
});

it('stores no husband name, and no filler, for the other statuses', function () {
    foreach (['unmarried', 'widowed', 'divorced', 'separated'] as $i => $status) {
        $id = wed(['marital_status' => $status, 'husband_name_ta' => null], $i + 1)->assertCreated()->assertJsonPath('data.marital_status', $status)->json('data.id');
        expect(Member::find($id)->husband_name_ta)->toBeNull()->and(Member::find($id)->husband_name_en)->toBeNull();
    }
});

it('drops a husband name sent for a status that does not need one', function () {
    $id = wed(['marital_status' => 'unmarried', 'husband_name_ta' => 'கணவர்', 'husband_name_en' => 'Husband'])->assertCreated()->json('data.id');
    expect(Member::find($id)->husband_name_ta)->toBeNull()->and(Member::find($id)->husband_name_en)->toBeNull();
});

it('refuses a status that is not in the lookup, or none at all', function () {
    wed(['marital_status' => 'engaged', 'husband_name_ta' => null])->assertStatus(422)->assertJsonPath('errors.0.field', 'marital_status');
    $payload = memberPayload($this->place);
    unset($payload['marital_status']);
    $this->postJson('/api/v1/members', $payload)->assertStatus(422)->assertJsonPath('errors.0.field', 'marital_status');
});

it('follows setting member.husband_required_for', function () {
    Setting::create(['key' => 'member.husband_required_for', 'value' => ['married', 'widowed']]);
    wed(['marital_status' => 'widowed', 'husband_name_ta' => null])->assertStatus(422)->assertJsonPath('errors.0.field', 'husband_name_ta');
    wed(['marital_status' => 'widowed', 'husband_name_ta' => 'மறைந்த கணவர்'])->assertCreated();

    Setting::where('key', 'member.husband_required_for')->update(['value' => []]);
    wed(['marital_status' => 'married', 'husband_name_ta' => null], 2)->assertCreated();
});

it('follows setting lookup.marital_statuses', function () {
    Setting::create(['key' => 'lookup.marital_statuses', 'value' => ['married', 'single']]);
    wed(['marital_status' => 'single', 'husband_name_ta' => null])->assertCreated();
    wed(['marital_status' => 'widowed', 'husband_name_ta' => null], 2)->assertStatus(422)->assertJsonPath('errors.0.field', 'marital_status');
});

it('clears the husband name when an update changes the status away from married', function () {
    $id = wed(['marital_status' => 'married'])->assertCreated()->json('data.id');
    $this->putJson("/api/v1/members/{$id}", ['marital_status' => 'widowed'])->assertOk()->assertJsonPath('data.husband_name_ta', null);
    $this->putJson("/api/v1/members/{$id}", ['marital_status' => 'married'])->assertStatus(422)->assertJsonPath('errors.0.field', 'husband_name_ta');
    $this->putJson("/api/v1/members/{$id}", ['marital_status' => 'married', 'husband_name_ta' => 'புதிய கணவர்'])->assertOk()->assertJsonPath('data.husband_name_ta', 'புதிய கணவர்');
});
