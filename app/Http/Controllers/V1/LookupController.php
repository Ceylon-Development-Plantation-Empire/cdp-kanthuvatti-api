<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Centre;
use App\Models\Group;
use App\Models\LoanProduct;
use App\Models\Member;
use App\Models\Relationship;
use App\Models\Territory\District;
use App\Services\Access\BranchScope;
use App\Traits\ApiResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class LookupController extends Controller implements HasMiddleware
{
    use ApiResponse;

    public static function middleware(): array
    {
        return [new Middleware('permission:members.view|centres.view|groups.view|loans.create|loans.edit')];
    }

    public function __invoke(BranchScope $scope)
    {
        $branches = $scope->ids();

        return $this->success([
            'branches' => Branch::whereIn('id', $branches)->orderBy('name')->get(['id', 'name']),
            'centres' => Centre::whereIn('branch_id', $branches)->orderBy('code')->get(['id', 'branch_id', 'code', 'name']),
            'groups' => Group::whereIn('branch_id', $branches)->orderBy('code')->get(['id', 'centre_id', 'code', 'name']),
            'districts' => District::active()->orderBy('name_en')->get(['id', 'name_en', 'name_ta']),
            'relationships' => Relationship::orderBy('id')->get(['id', 'name_en', 'name_ta']),
            'members' => Member::whereIn('branch_id', $branches)->where('status', 'ACTIVE')->orderBy('member_no')->limit(2000)
                ->get(['id', 'member_no', 'name_ta', 'name_en'])
                ->map(fn (Member $m) => ['id' => $m->id, 'name' => $m->member_no.' · '.($m->name_en ?: $m->name_ta)]),
            'products' => LoanProduct::where('is_active', true)->orderBy('code')->get(['id', 'code', 'name_en', 'min_amount', 'default_tenure_periods']),
        ], 'Lookups retrieved');
    }
}
