<?php

namespace App\Http\Controllers\V1;

use App\Exceptions\RuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\PreviewExtensionPlanRequest;
use App\Http\Requests\SaveExtensionPlanRequest;
use App\Models\ExtensionPlan;
use App\Models\GroupLoan;
use App\Models\Loan;
use App\Models\LoanExtension;
use App\Services\ExtensionService;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

class ExtensionPlanController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Extension Plan Index', only: ['index', 'show']),
            new Middleware('permission:Extension Plan Create', only: ['store']),
            new Middleware('permission:Extension Plan Update', only: ['update']),
            new Middleware('permission:Extension Plan Toggle Status', only: ['toggleStatus']),
            new Middleware('permission:Extension Plan Delete', only: ['destroy']),
            new Middleware('permission:Extension Plan Index|Extension Plan Create|Extension Plan Update', only: ['preview']),
            // The dropdown of whoever may ask for an extension.
            new Middleware('permission:Loan Extension Request', only: ['forLoan', 'forGroupLoan']),
        ];
    }

    public function index(Request $request)
    {
        $plans = ExtensionPlan::query()
            ->when($request->has('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$request->search}%")->orWhere('code', 'like', "%{$request->search}%")))
            ->orderBy('name')->paginate(min($request->integer('per_page', 15), 100));

        return $this->ok('Extension plans retrieved successfully', $plans);
    }

    public function show(string $id)
    {
        $plan = ExtensionPlan::find($id);

        return $plan ? $this->ok('Extension plan retrieved successfully', $plan) : $this->missing('Extension plan not found');
    }

    public function store(SaveExtensionPlanRequest $request)
    {
        $data = $request->terms();
        $plan = ExtensionPlan::create($data + ['created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);
        $this->logActivity('CREATE', 'Extension plan', "Created extension plan: {$plan->code}", $data);

        return $this->ok('Extension plan created successfully', $plan->fresh(), 201);
    }

    public function update(SaveExtensionPlanRequest $request, string $id)
    {
        $plan = ExtensionPlan::find($id);
        if (! $plan) {
            return $this->missing('Extension plan not found');
        }
        $data = $request->terms();
        $before = $plan->only(array_keys($data));
        $plan->update($data + ['updated_by' => $request->user()->id]);
        $this->logActivity('UPDATE', 'Extension plan', "Updated extension plan: {$plan->code}", ['before' => $before, 'after' => $data]);

        return $this->ok('Extension plan updated successfully', $plan->fresh());
    }

    public function toggleStatus(Request $request, string $id)
    {
        $plan = ExtensionPlan::find($id);
        if (! $plan) {
            return $this->missing('Extension plan not found');
        }
        $plan->update(['is_active' => ! $plan->is_active, 'updated_by' => $request->user()->id]);
        $this->logActivity('TOGGLE_STATUS', 'Extension plan', "Toggled extension plan status: {$plan->code}");

        return $this->ok('Extension plan status updated successfully', $plan->only('id', 'is_active'));
    }

    /** Deletes a plan no request has ever used. A used plan is kept and can only be switched off. */
    public function destroy(string $id)
    {
        try {
            return DB::transaction(function () use ($id) {
                // A request being written holds a shared lock on its plan, so it finishes before this reads.
                $plan = ExtensionPlan::lockForUpdate()->find($id);
                if (! $plan) {
                    return $this->missing('Extension plan not found');
                }
                if (LoanExtension::where('extension_plan_id', $plan->id)->exists()) {
                    throw new RuleException('This extension plan has been used by an extension request and cannot be deleted. Switch it off instead.');
                }
                $plan->delete();
                $this->logActivity('DELETE', 'Extension plan', "Deleted extension plan: {$plan->code}", $plan->toArray());

                return $this->ok('Extension plan deleted successfully', ['id' => $plan->id]);
            });
        } catch (RuleException $e) {
            return $e->respond();
        }
    }

    public function preview(PreviewExtensionPlanRequest $request, ExtensionService $extensions)
    {
        try {
            return $this->ok('Extension preview', $extensions->estimate($request->validated()));
        } catch (RuleException $e) {
            return $e->respond();
        }
    }

    public function forLoan(string $id)
    {
        $loan = Loan::find($id);

        return $loan ? $this->ok('Extension plans retrieved successfully', $this->fitting(collect([$loan]), false)) : $this->missing('Loan not found');
    }

    /** Only plans that fit every member share. */
    public function forGroupLoan(string $id)
    {
        $groupLoan = GroupLoan::find($id);

        return $groupLoan
            ? $this->ok('Extension plans retrieved successfully', $this->fitting(Loan::where('group_loan_id', $groupLoan->id)->where('status', 'disbursed')->get(), true))
            : $this->missing('Group loan not found');
    }

    private function fitting($loans, bool $wholeGroup)
    {
        return ExtensionPlan::where('is_active', true)->orderBy('name')->get()
            ->filter(fn (ExtensionPlan $plan) => $loans->isNotEmpty() && $loans->every(fn (Loan $loan) => $plan->appliesTo($loan, $wholeGroup)))
            ->values();
    }

    private function ok(string $message, mixed $data, int $status = 200)
    {
        return response()->json(['status' => 'success', 'message' => $message, 'data' => $data], $status);
    }

    private function missing(string $message)
    {
        return response()->json(['status' => 'error', 'message' => $message], 404);
    }
}
