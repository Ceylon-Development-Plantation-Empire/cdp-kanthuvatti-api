<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\ConfigVersion;
use App\Models\LoanConfigGroup;
use App\Models\RepaymentPlan;
use App\Services\ConfigService;
use App\Services\LoanCalculator;
use App\Traits\ActivityLogTrait;
use App\Traits\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;

class LoanConfigController extends Controller implements HasMiddleware
{
    use ActivityLogTrait, ApiResponse;

    public function __construct(private ConfigService $configs) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:schemes.view|schemes.manage', only: ['plans', 'groups', 'show']),
            new Middleware('permission:schemes.manage', only: ['storePlan', 'updatePlan', 'storeGroup', 'updateGroup']),
            new Middleware('permission:schemes.view|schemes.manage|loans.create|loans.edit', only: ['options', 'calculate']),
        ];
    }

    public function plans()
    {
        return $this->success(RepaymentPlan::with('stages')->orderBy('name')->get(), 'Repayment plans retrieved');
    }

    public function storePlan(Request $request)
    {
        $plan = $this->configs->savePlan($this->planData($request), $request->user()->id);
        $this->logActivity('CREATE', 'RepaymentPlan', "Created repayment plan: {$plan->name}");

        return $this->created($plan, 'Repayment plan saved');
    }

    public function updatePlan(Request $request, RepaymentPlan $plan)
    {
        $plan = $this->configs->savePlan($this->planData($request, $plan), $request->user()->id, $plan);
        $this->logActivity('UPDATE', 'RepaymentPlan', "Updated repayment plan: {$plan->name}");

        return $this->success($plan, 'Repayment plan saved');
    }

    public function groups()
    {
        return $this->success(LoanConfigGroup::withCount(['ranges', 'plans'])->orderBy('name')->get(), 'Loan schemes retrieved');
    }

    public function show(LoanConfigGroup $group)
    {
        return $this->success([
            ...$this->configs->export($group),
            'versions' => ConfigVersion::where('loan_config_group_id', $group->id)->leftJoin('users', 'users.id', '=', 'config_versions.changed_by')
                ->orderByDesc('version')->limit(50)->get(['version', 'users.name as by', 'config_versions.created_at']),
        ], 'Loan scheme retrieved');
    }

    public function storeGroup(Request $request)
    {
        $group = $this->configs->saveGroup($this->groupData($request), $request->user()->id);
        $this->logActivity('CREATE', 'LoanConfig', "Created loan scheme: {$group->name}");

        return $this->created(['id' => $group->id], 'Loan scheme saved');
    }

    public function updateGroup(Request $request, LoanConfigGroup $group)
    {
        $this->configs->saveGroup($this->groupData($request, $group), $request->user()->id, $group);
        $this->logActivity('UPDATE', 'LoanConfig', "Updated loan scheme: {$group->name}");

        return $this->success(['id' => $group->id], 'Loan scheme saved');
    }

    /** What can be chosen for a new loan: active groups with their active plans. */
    public function options()
    {
        $today = today()->toDateString();

        return $this->success(LoanConfigGroup::where('is_active', true)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $today))
            ->with(['plans' => fn ($q) => $q->where('is_active', true)])->orderBy('name')->get()
            ->map(fn ($g) => [
                'id' => $g->id, 'name' => $g->name, 'loan_type' => $g->loan_type,
                'plans' => $g->plans->map(fn ($p) => $p->only(['id', 'name', 'frequency', 'duration']))->values(),
            ]), 'Loan schemes retrieved');
    }

    public function calculate(Request $request, LoanCalculator $calculator)
    {
        $data = $request->validate([
            'config_group_id' => ['required', 'integer', 'exists:loan_config_groups,id'],
            'plan_id' => ['required', 'integer', 'exists:repayment_plans,id'],
            'principal' => ['required', 'numeric', 'decimal:0,2', 'min:1', 'max:100000000'],
            'loan_date' => ['required', 'date'],
        ]);

        return $this->success($calculator->calculate(
            LoanConfigGroup::findOrFail($data['config_group_id']), RepaymentPlan::findOrFail($data['plan_id']),
            $data['principal'], Carbon::parse($data['loan_date']),
        ), 'Calculation ready');
    }

    private function planData(Request $request, ?RepaymentPlan $plan = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('repayment_plans', 'name')->ignore($plan)],
            'description' => ['nullable', 'string', 'max:500'],
            'frequency' => ['required', 'in:weekly,monthly'],
            'duration' => ['required', 'integer', 'min:1', 'max:520'],
            'is_active' => ['required', 'boolean'],
            'stages' => ['required', 'array', 'min:1', 'max:100'],
            'stages.*.id' => ['nullable', 'integer'],
            'stages.*.name' => ['required', 'string', 'max:80'],
            'stages.*.from_period' => ['required', 'integer', 'min:1'],
            'stages.*.to_period' => ['required', 'integer', 'min:1'],
        ]);
    }

    private function groupData(Request $request, ?LoanConfigGroup $group = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('loan_config_groups', 'name')->ignore($group)],
            'description' => ['nullable', 'string', 'max:500'],
            'loan_type' => ['required', 'in:individual,group'],
            'is_active' => ['required', 'boolean'],
            'effective_from' => ['nullable', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'plan_ids' => ['required', 'array', 'min:1'],
            'plan_ids.*' => ['integer', 'distinct', 'exists:repayment_plans,id'],
            'ranges' => ['required', 'array', 'min:1', 'max:100'],
            'ranges.*.min_amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01'],
            'ranges.*.max_amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01'],
            'ranges.*.is_active' => ['boolean'],
            'ranges.*.rules' => ['required', 'array'],
            'ranges.*.rules.*.stage_id' => ['required', 'integer'],
            'ranges.*.rules.*.method' => ['required', 'in:fixed,percentage'],
            'ranges.*.rules.*.value' => ['required', 'numeric', 'decimal:0,4', 'min:0'],
            // Only the chosen method may carry its own fields.
            'ranges.*.rules.*.basis' => ['nullable', 'required_if:ranges.*.rules.*.method,percentage', 'prohibited_if:ranges.*.rules.*.method,fixed', 'in:original,remaining'],
            'ranges.*.rules.*.applies' => ['required', 'in:installment,interest,stage,tenure'],
            'fees' => ['array', 'max:100'],
            'fees.*.range_index' => ['nullable', 'integer', 'min:0'],
            'fees.*.method' => ['required', 'in:fixed,percentage'],
            'fees.*.value' => ['required', 'numeric', 'decimal:0,4', 'min:0'],
            'fees.*.basis' => ['nullable', 'required_if:fees.*.method,percentage', 'prohibited_if:fees.*.method,fixed', 'in:principal,total_repayment'],
            'fees.*.collect' => ['required', 'in:upfront,first_installment'],
            'fees.*.is_enabled' => ['boolean'],
            'fees.*.effective_from' => ['nullable', 'date'],
            'fees.*.effective_to' => ['nullable', 'date'],
        ]);
    }
}
