<?php

use App\Models\Province;
use App\Models\Territory;
use Database\Seeders\TamilNaduTerritorySeeder;

const TERRITORY_PERMISSIONS = ['Territory Index', 'Territory Create', 'Territory Update', 'Territory Delete', 'Territory Toggle Status'];

it('loads Tamil Nadu once and keeps staff Tamil names', function () {
    $this->seed(TamilNaduTerritorySeeder::class);
    Territory::where('level', 'block')->orderBy('id')->first()->update(['name_ta' => 'ஆனைமலை']);
    $this->seed(TamilNaduTerritorySeeder::class);

    $counts = Territory::selectRaw('level, count(*) n')->groupBy('level')->pluck('n', 'level');
    expect($counts->all())->toEqualCanonicalizing(['district' => 38, 'sub_district' => 317, 'block' => 392, 'village' => 18681, 'urban_local_body' => 650])
        ->and(Territory::where('level', 'block')->orderBy('id')->first()->name_ta)->toBe('ஆனைமலை')
        ->and(Territory::where('level', 'village')->whereHas('parent', fn ($q) => $q->where('level', 'sub_district'))->count())->toBe(1689)
        ->and(Territory::whereIn('level', ['district', 'urban_local_body'])->whereNull('province_id')->count())->toBe(0)
        ->and(Province::where('code', 'TN')->value('lgd_code'))->toBe('33');
});

it('manages places, checks the parent level and guards deletion', function () {
    // About a Layer-2 action: the user is a Super Admin.
    actingAsWithPermissions(TERRITORY_PERMISSIONS, 'Super Admin');
    $province = makeBranch()->province_id;

    $district = $this->postJson('/api/v1/territories', ['level' => 'district', 'code' => '1', 'name_en' => 'D', 'province_id' => $province])
        ->assertCreated()->json('data.id');
    $this->postJson('/api/v1/territories', ['level' => 'district', 'code' => '1', 'name_en' => 'Again', 'province_id' => $province])->assertStatus(422);
    $this->postJson('/api/v1/territories', ['level' => 'village', 'code' => '1', 'name_en' => 'V', 'parent_id' => $district])->assertStatus(422);
    $taluk = $this->postJson('/api/v1/territories', ['level' => 'sub_district', 'code' => '1', 'name_en' => 'T', 'parent_id' => $district])
        ->assertCreated()->json('data.id');
    $this->postJson('/api/v1/territories', ['level' => 'village', 'code' => '1', 'name_en' => 'V', 'parent_id' => $taluk])->assertCreated();

    $this->getJson('/api/v1/territories?level=village&search=V&per_page=500')->assertOk()->assertJsonPath('data.per_page', 100);
    $this->getJson('/api/v1/territories/list?level=village')->assertStatus(422);
    $this->getJson("/api/v1/territories/list?level=village&parent_id={$taluk}")->assertOk()->assertJsonCount(1, 'data');
    $this->putJson("/api/v1/territories/{$taluk}", ['name_en' => 'Taluk'])->assertOk();
    $this->putJson("/api/v1/territories/{$taluk}", ['level' => 'block'])->assertStatus(422);
    $this->patchJson("/api/v1/territories/{$taluk}/toggle-status")->assertOk()->assertJsonPath('data.is_active', false);

    $this->deleteJson("/api/v1/territories/{$district}")->assertStatus(422)->assertJsonPath('message', 'Territory has 1 places under it');
    expect(Territory::count())->toBe(3);
    $this->deleteJson('/api/v1/territories/999')->assertNotFound();

    actingAsWithPermissions([], 'Nobody');
    $this->getJson('/api/v1/territories')->assertForbidden();
    $this->getJson('/api/v1/territories/list')->assertForbidden();
});
