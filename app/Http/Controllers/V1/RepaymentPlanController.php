<?php

namespace App\Http\Controllers\V1;

use App\Exceptions\LoanTermsException;
use App\Http\Controllers\Controller;
use App\Http\Requests\CalculatePlanRequest;
use App\Http\Requests\CreateRepaymentPlanRequest;
use App\Http\Requests\KitFormRequest;
use App\Http\Requests\UpdateRepaymentPlanRequest;
use App\Models\GroupLoan;
use App\Models\Loan;
use App\Models\RepaymentPlan;
use App\Services\LoanCalculator;
use App\Traits\ActivityLogTrait;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\MessageBag;

class RepaymentPlanController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Repayment Plan Index', only: ['index', 'show', 'getRepaymentPlanList']),
            new Middleware('permission:Repayment Plan Create', only: ['store']),
            new Middleware('permission:Repayment Plan Update', only: ['update']),
            new Middleware('permission:Repayment Plan Delete', only: ['destroy']),
            new Middleware('permission:Repayment Plan Toggle Status', only: ['toggleStatus']),
            new Middleware('permission:Repayment Plan Index|Loan Create', only: ['calculate']),
        ];
    }

    public function index(Request $request)
    {
        try {
            $query = RepaymentPlan::query();
            foreach (['loan_type', 'frequency'] as $column) {
                if ($request->filled($column)) {
                    $query->where($column, $request->input($column));
                }
            }
            if ($request->has('is_active')) {
                $query->where('is_active', $request->boolean('is_active'));
            }
            if ($request->filled('search')) {
                $query->where(fn ($q) => $q->where('name', 'like', "%{$request->search}%")->orWhere('code', 'like', "%{$request->search}%"));
            }
            $plans = $query->with('stages')->orderBy('name')->paginate(min($request->integer('per_page', 15), 100));

            return response()->json(['status' => 'success', 'message' => 'Repayment plans retrieved successfully', 'data' => $plans], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to retrieve repayment plans', $th);
        }
    }

    public function store(CreateRepaymentPlanRequest $request)
    {
        try {
            $data = $request->validated();
            $plan = DB::transaction(function () use ($data) {
                $plan = RepaymentPlan::create($data);
                $plan->stages()->createMany($data['stages']);

                return $plan;
            });
            $this->logActivity('CREATE', 'Repayment plan', "Created repayment plan: {$plan->code}", $data);

            return response()->json(['status' => 'success', 'message' => 'Repayment plan created successfully', 'data' => $plan->load('stages')], 201);
        } catch (\Throwable $th) {
            return $this->failed('Failed to create repayment plan', $th);
        }
    }

    public function show(string $id)
    {
        try {
            $plan = RepaymentPlan::with('stages')->find($id);
            if (! $plan) {
                return $this->missing();
            }

            return response()->json(['status' => 'success', 'message' => 'Repayment plan retrieved successfully', 'data' => $plan], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to retrieve repayment plan', $th);
        }
    }

    public function update(UpdateRepaymentPlanRequest $request, string $id)
    {
        try {
            $plan = RepaymentPlan::find($id);
            if (! $plan) {
                return $this->missing();
            }

            $data = $request->validated();
            DB::transaction(function () use ($plan, $data) {
                $old = $this->comparable($plan->stageRows());
                $plan->fill($data);
                $stagesChanged = $old !== $this->comparable($data['stages']);
                if ($stagesChanged || $plan->isDirty(RepaymentPlan::TERMS)) {
                    $plan->version++;
                }
                $plan->save();
                if ($stagesChanged) {
                    $plan->stages()->delete();
                    $plan->stages()->createMany($data['stages']);
                }
            });
            $this->logActivity('UPDATE', 'Repayment plan', "Updated repayment plan: {$plan->code}", $data);

            return response()->json(['status' => 'success', 'message' => 'Repayment plan updated successfully', 'data' => $plan->load('stages')], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to update repayment plan', $th);
        }
    }

    public function destroy(string $id)
    {
        try {
            // Layer 2 (spec 5F): the route permission is not enough for this action.
            if (! auth('api')->user()->hasRole('Super Admin')) {
                return response()->json(['status' => 'error', 'message' => 'Only Super Admin can delete repayment plans'], 403);
            }

            $plan = RepaymentPlan::find($id);
            if (! $plan) {
                return $this->missing();
            }

            // Stages go with the plan; loans keep it.
            if ($loans = Loan::where('repayment_plan_id', $plan->id)->count() + GroupLoan::where('repayment_plan_id', $plan->id)->count()) {
                return response()->json(['status' => 'error', 'message' => "Repayment plan has {$loans} loans; switch it off instead"], 422);
            }
            $plan->delete();
            $this->logActivity('DELETE', 'Repayment plan', "Deleted repayment plan: {$plan->code}");

            return response()->json(['status' => 'success', 'message' => 'Repayment plan deleted successfully'], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to delete repayment plan', $th);
        }
    }

    public function toggleStatus(string $id)
    {
        try {
            $plan = RepaymentPlan::find($id);
            if (! $plan) {
                return $this->missing();
            }

            $plan->is_active = ! $plan->is_active;
            $plan->save();
            $this->logActivity('TOGGLE_STATUS', 'Repayment plan', "Toggled repayment plan status: {$plan->code}");

            return response()->json(['status' => 'success', 'message' => 'Repayment plan status updated successfully', 'data' => $plan->only('id', 'is_active')], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to toggle repayment plan status', $th);
        }
    }

    public function getRepaymentPlanList(Request $request)
    {
        try {
            $plans = RepaymentPlan::activeOn(now('Asia/Kolkata')->toDateString())
                ->when($request->filled('loan_type'), fn ($q) => $q->whereIn('loan_type', [$request->loan_type, 'both']))
                ->orderBy('name')
                ->get(['id', 'code', 'name', 'loan_type', 'frequency', 'min_amount', 'max_amount',
                    'interest_rate_min', 'interest_rate_default', 'interest_rate_max', 'fee_rate_min', 'fee_rate_default', 'fee_rate_max']);

            return response()->json(['status' => 'success', 'message' => 'Repayment plans retrieved successfully', 'data' => $plans], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to retrieve repayment plans', $th);
        }
    }

    public function calculate(CalculatePlanRequest $request, string $id, LoanCalculator $calculator)
    {
        try {
            $plan = RepaymentPlan::with('stages')->find($id);
            if (! $plan) {
                return $this->missing();
            }

            $data = $request->validated();
            $result = $calculator->calculate(
                $plan,
                (string) $data['principal'],
                Carbon::parse($data['loan_date'] ?? now('Asia/Kolkata')->toDateString()),
                ['allow_above_max' => auth('api')->user()->can('Loan Rate Above Max') && auth('api')->user()->hasRole('Super Admin')] + $data,
            );

            return response()->json(['status' => 'success', 'message' => 'Loan calculated successfully', 'data' => $result], 200);
        } catch (LoanTermsException $e) {
            return $e->status === 403
                ? response()->json(['status' => 'error', 'message' => $e->getMessage()], 403)
                : KitFormRequest::errorResponse(new MessageBag([$e->field => [$e->getMessage()]]));
        } catch (\Throwable $th) {
            return $this->failed('Failed to calculate the loan', $th);
        }
    }

    private function comparable(array $stages): string
    {
        return json_encode(array_map(fn (array $s) => [
            (int) $s['stage_no'], $s['name'], (int) $s['from_period'], (int) $s['to_period'],
            number_format((float) $s['interest_value'], 4, '.', ''), number_format((float) $s['principal_value'], 4, '.', ''),
        ], array_values($stages)));
    }

    private function missing()
    {
        return response()->json(['status' => 'error', 'message' => 'Repayment plan not found'], 404);
    }

    private function failed(string $message, \Throwable $th)
    {
        return response()->json([
            'status' => 'error',
            'message' => $message,
            'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
        ], 500);
    }
}
