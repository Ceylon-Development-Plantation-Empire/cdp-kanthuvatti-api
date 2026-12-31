<?php

namespace App\Http\Controllers\V1;

use App\Exceptions\LoanTermsException;
use App\Exceptions\RuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\CalculatePlanRequest;
use App\Http\Requests\CreateRepaymentPlanRequest;
use App\Http\Requests\PreviewRepaymentPlanRequest;
use App\Http\Requests\KitFormRequest;
use App\Http\Requests\UpdateRepaymentPlanRequest;
use App\Models\GroupLoan;
use App\Models\Loan;
use App\Models\RepaymentPlan;
use App\Models\RepaymentPlanStage;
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
            new Middleware('permission:Repayment Plan Create', only: ['store', 'newVersion']),
            new Middleware('permission:Repayment Plan Approve', only: ['approve']),
            new Middleware('permission:Repayment Plan Activate', only: ['activate']),
            new Middleware('permission:Repayment Plan Update', only: ['update']),
            new Middleware('permission:Repayment Plan Delete', only: ['destroy']),
            new Middleware('permission:Repayment Plan Toggle Status', only: ['archive']),
            new Middleware('permission:Repayment Plan Index|Loan Create', only: ['calculate']),
            new Middleware('permission:Repayment Plan Create|Repayment Plan Update', only: ['preview']),
        ];
    }

    /** One line per code, its newest version, with the older ones as its history. */
    public function index(Request $request)
    {
        try {
            $query = RepaymentPlan::query()->whereRaw('version = (select max(v.version) from repayment_plans v where v.code = repayment_plans.code)');
            foreach (['loan_type', 'frequency', 'status'] as $column) {
                if ($request->filled($column)) {
                    $query->where($column, $request->input($column));
                }
            }
            if ($request->filled('search')) {
                $query->where(fn ($q) => $q->where('name', 'like', "%{$request->search}%")->orWhere('code', 'like', "%{$request->search}%"));
            }
            $plans = $query->with('stages')->orderBy('name')->paginate(min($request->integer('per_page', 15), 100));
            $older = RepaymentPlan::with('stages')->whereIn('code', $plans->pluck('code'))->whereNotIn('id', $plans->pluck('id'))
                ->orderByDesc('version')->get()->groupBy('code');
            $plans->getCollection()->each(fn (RepaymentPlan $plan) => $plan->setRelation('history', $older->get($plan->code, collect())->values()));

            return response()->json(['status' => 'success', 'message' => 'Repayment plans retrieved successfully', 'data' => $plans], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to retrieve repayment plans', $th);
        }
    }

    /** Always a draft of version 1: nothing can be lent on it until it is approved and activated. */
    public function store(CreateRepaymentPlanRequest $request)
    {
        try {
            if ($refused = $this->superAdminOnly('Only Super Admin can create repayment plans')) {
                return $refused;
            }
            $data = $request->validated();
            $plan = DB::transaction(function () use ($data) {
                $derived = RepaymentPlan::derive($data);
                $plan = new RepaymentPlan($data);
                $plan->forceFill($derived['plan'] + ['created_by' => auth('api')->id()])->save();
                $plan->stages()->createMany($derived['stages']);

                return $plan;
            });
            $this->logActivity('CREATE', 'Repayment plan', "Created repayment plan: {$plan->code} version {$plan->version}", ['after' => $data]);

            return response()->json(['status' => 'success', 'message' => 'Repayment plan created successfully', 'data' => $plan->refresh()->load('stages')], 201);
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
            if ($refused = $this->superAdminOnly('Only Super Admin can change repayment plans')) {
                return $refused;
            }
            if (! RepaymentPlan::whereKey($id)->exists()) {
                return $this->missing();
            }

            $data = $request->validated();
            [$plan, $before] = DB::transaction(function () use ($id, $data) {
                $plan = RepaymentPlan::lockForUpdate()->findOrFail($id);
                if ($plan->status !== RepaymentPlan::DRAFT) {
                    throw new RuleException('This version can no longer be edited. Make a new version.');
                }
                if ($data['code'] !== $plan->code && RepaymentPlan::where('code', $plan->code)->count() > 1) {
                    throw new RuleException('The code is shared with other versions of this plan and cannot change.', 'code');
                }
                $before = $plan->only($plan->getFillable()) + ['stages' => $plan->stageRows()];
                $derived = RepaymentPlan::derive($data);
                $plan->fill($data)->forceFill($derived['plan'] + ['updated_by' => auth('api')->id()])->save();
                $plan->stages()->delete();
                $plan->stages()->createMany($derived['stages']);

                return [$plan, $before];
            });
            $this->logActivity('UPDATE', 'Repayment plan', "Updated repayment plan: {$plan->code} version {$plan->version}", ['before' => $before, 'after' => $data]);

            return response()->json(['status' => 'success', 'message' => 'Repayment plan updated successfully', 'data' => $plan->refresh()->load('stages')], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return $this->failed('Failed to update repayment plan', $th);
        }
    }

    public function destroy(string $id)
    {
        try {
            if ($refused = $this->superAdminOnly('Only Super Admin can delete repayment plans')) {
                return $refused;
            }
            $plan = RepaymentPlan::find($id);
            if (! $plan) {
                return $this->missing();
            }
            if ($loans = Loan::where('repayment_plan_id', $plan->id)->count() + GroupLoan::where('repayment_plan_id', $plan->id)->count()) {
                return response()->json(['status' => 'error', 'message' => "Repayment plan has {$loans} loans; it cannot be deleted"], 422);
            }
            $plan->delete(); // only a draft can be; its stages go with it
            $this->logActivity('DELETE', 'Repayment plan', "Deleted repayment plan: {$plan->code} version {$plan->version}");

            return response()->json(['status' => 'success', 'message' => 'Repayment plan deleted successfully'], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return $this->failed('Failed to delete repayment plan', $th);
        }
    }

    public function approve(string $id, LoanCalculator $calculator)
    {
        return $this->move($id, 'approve', function (RepaymentPlan $plan) use ($calculator) {
            if ($plan->status !== RepaymentPlan::DRAFT) {
                throw new RuleException('Only a draft can be approved.');
            }
            if ($problems = $calculator->problems($plan->load('stages'))) {
                throw new RuleException($problems[0], 'stages');
            }
            $plan->forceFill(['status' => RepaymentPlan::APPROVED, 'approved_by' => auth('api')->id(), 'approved_at' => now()])->save();
        });
    }

    /** The version that was active on this code is archived in the same step: only one can be active. */
    public function activate(string $id)
    {
        return $this->move($id, 'activate', function (RepaymentPlan $plan) {
            if ($plan->status !== RepaymentPlan::APPROVED) {
                throw new RuleException('Only an approved version can be activated.');
            }
            RepaymentPlan::where('code', $plan->code)->where('status', RepaymentPlan::ACTIVE)->lockForUpdate()->get()
                ->each(function (RepaymentPlan $old) {
                    $old->forceFill(['status' => RepaymentPlan::ARCHIVED])->save();
                    $this->logActivity('ARCHIVE', 'Repayment plan', "Archived repayment plan: {$old->code} version {$old->version}",
                        ['before' => ['status' => RepaymentPlan::ACTIVE], 'after' => ['status' => RepaymentPlan::ARCHIVED]]);
                });
            $plan->forceFill(['status' => RepaymentPlan::ACTIVE, 'activated_by' => auth('api')->id(), 'activated_at' => now()])->save();
        });
    }

    public function archive(string $id)
    {
        return $this->move($id, 'archive', function (RepaymentPlan $plan) {
            if (! in_array($plan->status, [RepaymentPlan::APPROVED, RepaymentPlan::ACTIVE], true)) {
                throw new RuleException('Only an approved or active version can be archived.');
            }
            $plan->forceFill(['status' => RepaymentPlan::ARCHIVED])->save();
        });
    }

    /** A pricing change starts here: the version is copied, stages and document rules too, as a new draft. */
    public function newVersion(string $id)
    {
        try {
            if ($refused = $this->superAdminOnly('Only Super Admin can change repayment plans')) {
                return $refused;
            }
            $source = RepaymentPlan::with('documentRules')->find($id);
            if (! $source) {
                return $this->missing();
            }
            $plan = DB::transaction(function () use ($source) {
                $last = RepaymentPlan::where('code', $source->code)->lockForUpdate()->max('version');
                $plan = new RepaymentPlan($source->only($source->getFillable()));
                $plan->forceFill(['version' => $last + 1, 'created_by' => auth('api')->id()])->save();
                $plan->stages()->createMany($source->stageRows());
                $plan->documentRules()->createMany($source->documentRules->map->only('document_type_id', 'requirement')->all());

                return $plan;
            });
            $this->logActivity('NEW_VERSION', 'Repayment plan', "Created version {$plan->version} of repayment plan: {$plan->code}", ['copied_from' => $source->id]);

            return response()->json(['status' => 'success', 'message' => 'New draft version created', 'data' => $plan->refresh()->load('stages')], 201);
        } catch (\Throwable $th) {
            return $this->failed('Failed to create a new version', $th);
        }
    }

    /** A change of status, by Super Admin only, written to the activity log with what it was and is. */
    private function move(string $id, string $action, \Closure $change)
    {
        try {
            if ($refused = $this->superAdminOnly("Only Super Admin can {$action} repayment plans")) {
                return $refused;
            }
            if (! RepaymentPlan::whereKey($id)->exists()) {
                return $this->missing();
            }
            $plan = DB::transaction(function () use ($id, $action, $change) {
                $plan = RepaymentPlan::lockForUpdate()->findOrFail($id);
                $was = $plan->status;
                $change($plan);
                $plan->forceFill(['updated_by' => auth('api')->id()])->save();
                $this->logActivity(strtoupper($action), 'Repayment plan', ucfirst($action)." repayment plan: {$plan->code} version {$plan->version}",
                    ['before' => ['status' => $was], 'after' => ['status' => $plan->status]]);

                return $plan;
            });

            return response()->json(['status' => 'success', 'message' => 'Repayment plan status updated successfully', 'data' => $plan->refresh()->load('stages')], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return $this->failed("Failed to {$action} repayment plan", $th);
        }
    }

    public function getRepaymentPlanList(Request $request)
    {
        try {
            $plans = RepaymentPlan::activeOn(now('Asia/Kolkata')->toDateString())
                ->when($request->filled('loan_type'), fn ($q) => $q->whereIn('loan_type', [$request->loan_type, 'both']))
                ->orderBy('name')
                ->get(['id', 'code', 'version', 'status', 'name', 'loan_type', 'frequency', 'currency', 'min_amount', 'max_amount', 'amount_increment',
                    'rounding_unit', 'total_duration', 'interest_rate_default', 'fee_rate_default', 'fee_type', 'fee_amount', 'gst_treatment', 'gst_rate']);

            return response()->json(['status' => 'success', 'message' => 'Repayment plans retrieved successfully', 'data' => $plans], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to retrieve repayment plans', $th);
        }
    }

    /** The CDP sheet of a plan as it is being typed, before anything is saved. */
    public function preview(PreviewRepaymentPlanRequest $request, LoanCalculator $calculator)
    {
        try {
            $data = $request->validated();
            $plan = new RepaymentPlan(array_diff_key($data, ['stages' => 1, 'principals' => 1]));
            $plan->setRelation('stages', collect(RepaymentPlan::derive($data)['stages'])->map(fn (array $stage) => new RepaymentPlanStage($stage)));
            // A fee that is wrong or not yet typed must not hide the principal and interest.
            $results = array_map(fn ($principal) => $calculator->preview($plan, (string) $principal, true), $data['principals']);

            return response()->json(['status' => 'success', 'message' => 'Loan calculated successfully', 'data' => $results], 200);
        } catch (LoanTermsException $e) {
            return KitFormRequest::errorResponse(new MessageBag([$e->field => [$e->getMessage()]]));
        } catch (\Throwable $th) {
            return $this->failed('Failed to calculate the loan', $th);
        }
    }

    /** Layer 2 (spec 5F): only senior officials manage plans; the route permission alone is not enough. */
    private function superAdminOnly(string $message)
    {
        return auth('api')->user()->hasRole('Super Admin') ? null : response()->json(['status' => 'error', 'message' => $message], 403);
    }

    public function calculate(CalculatePlanRequest $request, string $id, LoanCalculator $calculator)
    {
        try {
            $plan = RepaymentPlan::with('stages')->find($id);
            if (! $plan) {
                return $this->missing();
            }

            $data = $request->validated();
            $result = $calculator->calculate($plan, (string) $data['principal'], Carbon::parse($data['loan_date'] ?? now('Asia/Kolkata')->toDateString()));

            return response()->json(['status' => 'success', 'message' => 'Loan calculated successfully', 'data' => $result], 200);
        } catch (LoanTermsException $e) {
            return KitFormRequest::errorResponse(new MessageBag([$e->field => [$e->getMessage()]]));
        } catch (\Throwable $th) {
            return $this->failed('Failed to calculate the loan', $th);
        }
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
