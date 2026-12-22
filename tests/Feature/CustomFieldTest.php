<?php

use App\Models\ActivityLog;

beforeEach(function () {
    $this->place = makePlace();
    $this->user = actingAsWithPermissions([
        'Custom Field Index', 'Custom Field Create', 'Custom Field Update', 'Custom Field Delete', 'Custom Field Toggle Status',
        'Member Create', 'Member Index', 'Member Update', 'Centre Index', 'Centre Update',
    ]);
});

function field(array $extra = []): int
{
    return test()->postJson('/api/v1/custom-fields', $extra + [
        'applies_to' => 'member', 'code' => 'husband_occupation', 'label_ta' => 'கணவர் தொழில்',
        'label_en' => "Husband's occupation", 'field_type' => 'text', 'is_required' => true, 'is_searchable' => true,
    ])->assertCreated()->json('data.id');
}

function newMember(array $custom = [], int $n = 1)
{
    return test()->postJson('/api/v1/members', memberPayload(test()->place, $custom ? ['custom_fields' => $custom] : [], $n));
}

it('asks for a required field and shows the answer', function () {
    field(['show_in_list' => true]);
    newMember()->assertStatus(422)->assertJsonPath('errors.0.field', 'custom_fields.husband_occupation');
    newMember(['nothing' => 'x', 'husband_occupation' => 'Farmer'])->assertStatus(422);
    $id = newMember(['husband_occupation' => 'Farmer'])->assertCreated()->json('data.id');

    $this->getJson("/api/v1/members/{$id}")->assertOk()
        ->assertJsonPath('data.custom_fields.husband_occupation.value', 'Farmer')
        ->assertJsonPath('data.custom_fields.husband_occupation.label_en', "Husband's occupation");
    $this->getJson('/api/v1/members')->assertJsonPath('data.data.0.custom_fields.husband_occupation.value', 'Farmer');

    $this->putJson("/api/v1/members/{$id}", ['custom_fields' => ['husband_occupation' => 'Driver']])->assertOk();
    $change = ActivityLog::where('module', 'Custom field value')->latest('id')->first();
    expect($change->payload)->toMatchArray(['old' => 'Farmer', 'new' => 'Driver'])->and($change->user_id)->toBe($this->user->id);
});

it('searches by text, number and date ranges', function () {
    field(['is_required' => false]);
    field(['code' => 'acres', 'field_type' => 'number', 'is_required' => false, 'min_value' => 0]);
    field(['code' => 'since', 'field_type' => 'date', 'is_required' => false]);
    field(['code' => 'private_note', 'is_required' => false, 'is_searchable' => false]);
    newMember(['husband_occupation' => 'Farmer', 'acres' => 2.5, 'since' => '2020-05-01'])->assertCreated();
    newMember(['husband_occupation' => 'Driver', 'acres' => 10, 'since' => '2024-05-01'], 2)->assertCreated();
    newMember(['acres' => -1], 3)->assertStatus(422);

    $found = fn (string $query) => $this->getJson("/api/v1/members?{$query}")->assertOk()->json('data.total');
    expect($found('cf[husband_occupation]=farmer'))->toBe(1)
        ->and($found('cf[acres][from]=5'))->toBe(1)
        ->and($found('cf[acres][from]=1&cf[acres][to]=20'))->toBe(2)
        ->and($found('cf[since][to]=2021-01-01'))->toBe(1);
    $this->getJson('/api/v1/members?cf[private_note]=x')->assertStatus(422);
    $this->getJson('/api/v1/members?cf[nope]=x')->assertStatus(422);
});

it('protects a field that has values', function () {
    asSuperAdmin();
    $options = fn (array $values) => array_map(fn ($v) => ['value' => $v, 'label_ta' => $v, 'label_en' => $v], $values);
    $id = field(['field_type' => 'select', 'options' => $options(['farmer', 'driver'])]);
    $member = newMember(['husband_occupation' => 'farmer'])->assertCreated()->json('data.id');

    $this->deleteJson("/api/v1/custom-fields/{$id}")->assertStatus(422);
    $this->putJson("/api/v1/custom-fields/{$id}", ['field_type' => 'text'])->assertStatus(422);
    $this->putJson("/api/v1/custom-fields/{$id}", ['code' => 'other'])->assertStatus(422);
    $this->putJson("/api/v1/custom-fields/{$id}", ['options' => $options(['driver'])])->assertStatus(422);
    $this->putJson("/api/v1/custom-fields/{$id}", ['options' => $options(['farmer'])])->assertOk();

    $this->patchJson("/api/v1/custom-fields/{$id}/toggle-status")->assertOk();
    newMember(n: 2)->assertCreated(); // no longer asked for
    $this->getJson("/api/v1/members/{$member}")->assertJsonPath('data.custom_fields.husband_occupation.value', 'farmer');
});

it('works for centres and follows the owner\'s permissions', function () {
    field(['applies_to' => 'centre', 'code' => 'landmark', 'is_required' => false]);
    $centre = $this->place['centre']->id;
    $this->putJson("/api/v1/centres/{$centre}", ['custom_fields' => ['landmark' => 'Temple']])->assertOk();
    $this->getJson('/api/v1/centres?cf[landmark]=temple')->assertOk()->assertJsonPath('data.total', 1);
    $id = newMember()->json('data.id');

    actingAsWithPermissions(['Member Index'], 'Reader');
    $this->putJson("/api/v1/members/{$id}", ['custom_fields' => []])->assertForbidden();
    $this->postJson('/api/v1/custom-fields', [])->assertForbidden();
});
