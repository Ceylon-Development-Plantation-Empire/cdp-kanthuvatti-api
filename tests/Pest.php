<?php

use App\Models\Branch;
use App\Models\Country;
use App\Models\Permission;
use App\Models\Province;
use App\Models\Region;
use App\Models\Role;
use App\Models\User;
use App\Models\Zonal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;

uses(Tests\TestCase::class, RefreshDatabase::class)->in('Feature');

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

/**
 * A user with exactly these permissions, in a normal role (Tester unless another name is given).
 * Only a test about a Layer-2 action (spec 5F) makes the user a Super Admin, with asSuperAdmin().
 */
function actingAsWithPermissions(array $permissions = [], string $roleName = 'Tester'): User
{
    foreach ($permissions as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'api'], ['group_name' => 'Test']);
    }

    $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'api']);
    $role->syncPermissions($permissions);

    $user = User::factory()->create();
    $user->assignRole($role);
    signIn($user);

    return $user;
}

/** Gives the signed-in user (or the one named) the Super Admin role on top of their permissions, for a Layer-2 action. */
function asSuperAdmin(?User $user = null): User
{
    $user ??= $GLOBALS['signed_in_user'];
    $user->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'api']));
    app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    signIn($user);

    return $user;
}

/** Sends a real token with the next requests: the kit's JWT middleware ignores actingAs(). */
function signIn(User $user): string
{
    $GLOBALS['signed_in_user'] = $user;
    forgetSession();
    $token = auth('api')->claims(['tv' => (int) $user->fresh()->token_version])->login($user);
    test()->withToken($token);

    return $token;
}

function forgetSession(): void
{
    app('auth')->forgetGuards();
    app('tymon.jwt')->unsetToken();
}

function makeBranch(string $code = 'B1'): Branch
{
    $country = Country::firstOrCreate(['code' => 'T1'], ['name' => 'Testland']);
    $province = Province::firstOrCreate(['code' => 'TP'], ['name' => 'Test province', 'country_id' => $country->id]);
    $zonal = Zonal::firstOrCreate(['code' => 'TZ'], ['name' => 'Test zone', 'province_id' => $province->id]);
    $region = Region::firstOrCreate(['code' => 'TR'], ['name' => 'Test region', 'zonal_id' => $zonal->id]);

    return Branch::create([
        'province_id' => $province->id, 'zone_id' => $zonal->id, 'region_id' => $region->id,
        'name' => "Branch {$code}", 'code' => $code, 'address_line1' => 'Main road', 'city' => 'Town',
        'phone_primary' => '9000000000', 'opening_date' => '2026-01-01', 'branch_type' => 'main',
    ]);
}

/** A branch, a district, a centre and a group, made through the models. */
function makePlace(string $gender = 'female_only'): array
{
    $branch = makeBranch();
    $india = App\Models\Country::firstOrCreate(['code' => 'IN'], ['name' => 'India']);
    $territory = App\Models\Territory::firstOrCreate(
        ['level' => 'district', 'code' => '900'],
        ['province_id' => $branch->province_id, 'name_en' => 'District'],
    );
    $centre = App\Models\Centre::create([
        'branch_id' => $branch->id, 'territory_id' => $territory->id, 'code' => 'B1C01', 'name' => 'Centre one',
        'meeting_day' => 3, 'formed_on' => '2026-01-01',
    ]);
    $group = App\Models\MemberGroup::create([
        'centre_id' => $centre->id, 'code' => 'B1C01G01', 'gender_policy' => $gender, 'formed_on' => '2026-01-01',
    ]);

    return compact('branch', 'territory', 'centre', 'group', 'india');
}

/** A well formed Aadhaar number that belongs to no one. */
function aadhaar(int $n = 1): string
{
    return App\Support\Verhoeff::generate('2'.str_pad((string) $n, 10, '0', STR_PAD_LEFT));
}

function memberPayload(array $place, array $extra = [], int $n = 1): array
{
    return $extra + [
        'member_group_id' => $place['group']->id, 'territory_id' => $place['territory']->id,
        'nationality_country_id' => $place['india']->id,
        'joined_group_on' => '2026-02-01', 'name_ta' => "உறுப்பினர் {$n}", 'marital_status' => 'married', 'husband_name_ta' => 'கணவர்',
        'gender' => 'female', 'address' => '1 Main road', 'mobile1' => '900000000'.($n % 10), 'aadhaar' => aadhaar($n),
    ];
}

/** A member already through the approval cycle. Sign someone in first: history records who. */
function activeMember(array $place, int $n = 1, array $extra = []): App\Models\Member
{
    $member = App\Models\Member::create(memberPayload($place, $extra, $n) + ['member_no' => "M-{$n}"]);
    App\Models\Member::whereKey($member->id)->update(['status' => 'active']);

    return $member->fresh();
}

/** For tests that are not about paper: the loan's signed form, already verified. */
function signedForm(int $loanId): void
{
    $template = App\Models\DocumentTemplate::firstOrCreate(['code' => 'signed_elsewhere', 'version' => 1], ['name' => 'Signed', 'layout' => []]);
    App\Models\GeneratedDocument::create([
        'document_no' => "SIGNED-{$loanId}", 'document_template_id' => $template->id, 'loan_id' => $loanId, 'locale' => 'ta',
        'data_snapshot' => [], 'file_path' => 'none', 'sha256' => str_repeat('0', 64), 'pages' => 1,
        'generated_by' => App\Models\User::value('id'), 'signed_status' => 'verified',
    ]);
}

/** Sets a plan's loan documents the only way the server allows: on a draft. The status is put back. */
function putPlanDocuments(App\Models\RepaymentPlan $plan, array $documents)
{
    $status = fn (string $value) => Illuminate\Support\Facades\DB::table('repayment_plans')->where('id', $plan->id)->update(['status' => $value]);
    $was = $plan->fresh()->status;
    $status('DRAFT');
    $response = test()->putJson("/api/v1/repayment-plans/{$plan->id}/document-types", ['documents' => $documents]);
    $status($was);

    return $response;
}
