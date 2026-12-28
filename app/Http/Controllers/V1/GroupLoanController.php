<?php

namespace App\Http\Controllers\V1;

use App\Exceptions\LoanTermsException;
use App\Exceptions\RuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ApproveLoanRequest;
use App\Http\Requests\CreateGroupLoanRequest;
use App\Http\Requests\DisburseLoanRequest;
use App\Http\Requests\PreviewGroupLoanRequest;
use App\Http\Requests\ReasonRequest;
use App\Http\Requests\WrittenOffOverrideRequest;
use App\Models\ApprovalLevel;
use App\Models\GroupLoan;
use App\Models\Loan;
use App\Services\ApplicationHistory;
use App\Services\GroupLoanService;
use App\Services\LoanCycle;
use App\Services\LoanEligibility;
use App\Services\LoanService;
use App\Support\Status;
use App\Traits\ActivityLogTrait;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class GroupLoanController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Group Loan Index', only: ['index', 'show']),
            new Middleware('permission:Group Loan Create', only: ['preview', 'store']),
            new Middleware('permission:Group Loan Delete', only: ['destroy']),
            new Middleware('permission:Loan Submit', only: ['submit']),
            new Middleware('permission:Loan Review', only: ['review']),
            new Middleware('permission:Loan Put On Hold', only: ['hold']),
            new Middleware('permission:Loan Reopen Request', only: ['reopenRequest']),
            new Middleware('permission:Loan Reopen Approve', only: ['reopenAccept', 'reopenRefuse']),
            new Middleware('permission:Loan Reject', only: ['reject']),
            new Middleware('permission:Loan Disburse', only: ['disburse']),
            new Middleware('permission:Loan Written Off Override', only: ['writtenOffOverride']),
            // Which level is next depends on the loan; holding none at all is refused before looking it up.
            new Middleware(function ($request, $next) {
                $levels = ApprovalLevel::with('permission')->where('applies_to', 'loan')->where('is_active', true)->get();
                abort_unless($levels->contains(fn (ApprovalLevel $level) => $request->user()->can($level->permission->name)), 403, 'You may not approve loans.');

                return $next($request);
            }, only: ['approve']),
        ];
    }

    public function index(Request $request, LoanCycle $cycle)
    {
        try {
            $query = GroupLoan::query();
            foreach (['member_group_id', 'branch_id', 'repayment_plan_id'] as $column) {
                if ($request->filled($column)) {
                    $query->where($column, $request->input($column));
                }
            }
            if ($request->filled('status')) {
                $query->whereHas('loans', fn ($q) => $q->where('status', $request->status));
            }
            if ($request->filled('search')) {
                $query->where('group_loan_no', 'like', "%{$request->search}%");
            }
            $groupLoans = $query->with(['memberGroup:id,code,name', 'creator:id,name', 'loans.events.user'])->withCount('loans')->withSum('loans', 'principal')
                ->orderByDesc('id')->paginate(min($request->integer('per_page', 15), 100));
            $groupLoans->getCollection()->each(function (GroupLoan $groupLoan) use ($cycle) {
                $this->stage($groupLoan, $cycle);
                $groupLoan->unsetRelation('loans');
            });

            return response()->json(['status' => 'success', 'message' => 'Group loans retrieved successfully', 'data' => $groupLoans], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve group loans',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function preview(PreviewGroupLoanRequest $request, GroupLoanService $groups, LoanService $loans)
    {
        try {
            $data = $request->validated();
            $groups->group($data);
            // One working per different amount: separate loans have one, a shared loan one per share size.
            $amounts = $groups->amounts($data);
            $worked = [];
            foreach ($amounts as $amount) {
                $worked[$amount] ??= $loans->terms(['principal' => $amount] + $data, 'group', $request->user())['snapshot'];
            }
            $total = fn (string $key) => (string) array_reduce($amounts, fn (BigDecimal $sum, string $amount) => $sum->plus($worked[$amount][$key]), BigDecimal::of('0.00'))->toScale(2);
            $shared = ($data['structure'] ?? 'separate') === 'shared';

            return response()->json(['status' => 'success', 'message' => 'Group loan calculated successfully', 'data' => [
                'members' => count($amounts),
                // Every member's schedule has the same instalments: what the due dates are chosen for.
                'frequency' => reset($worked)['plan']['frequency'],
                'installments' => count(reset($worked)['rows']),
                'per_member' => $shared ? null : reset($worked),
                'shares' => $shared ? collect($amounts)->map(fn (string $amount, int $memberId) => ['member_id' => $memberId]
                    + Arr::only($worked[$amount], ['principal', 'total_interest', 'total_charges', 'net_disbursement', 'total_repayment']))->values() : null,
                'totals' => collect(['principal', 'total_interest', 'fee', 'gst', 'total_charges', 'net_disbursement', 'total_repayment', 'total_customer_cost'])
                    ->mapWithKeys(fn (string $key) => [$key => $total($key)]),
            ]], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to preview the group loan',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function store(CreateGroupLoanRequest $request, GroupLoanService $groups, LoanCycle $cycle)
    {
        try {
            $data = $request->validated() + ['custom_fields' => $request->input('custom_fields')];
            $groupLoan = $groups->create($data, $request->user());
            $this->logActivity('CREATE', 'Group loan', "Created group loan: {$groupLoan->group_loan_no}", $request->validated());

            return response()->json(['status' => 'success', 'message' => 'Group loan created successfully', 'data' => $this->present($groupLoan, $cycle)], 201);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create group loan',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /** One reason for the whole group loan; a record for each member and each earlier written-off loan. */
    public function writtenOffOverride(WrittenOffOverrideRequest $request, string $id, LoanEligibility $eligibility, LoanCycle $cycle)
    {
        try {
            $groupLoan = GroupLoan::find($id);
            if (! $groupLoan) {
                return response()->json(['status' => 'error', 'message' => 'Group loan not found'], 404);
            }
            DB::transaction(fn () => $eligibility->grantGroup($groupLoan, $request->user(), $request->validated('reason')), 3); // a deadlock victim runs again, whole

            return response()->json(['status' => 'success', 'message' => 'Written-off override approved successfully', 'data' => $this->present($groupLoan->fresh(), $cycle)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to approve the override',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function show(string $id, LoanCycle $cycle)
    {
        try {
            $groupLoan = GroupLoan::find($id);
            if (! $groupLoan) {
                return response()->json(['status' => 'error', 'message' => 'Group loan not found'], 404);
            }

            return response()->json(['status' => 'success', 'message' => 'Group loan retrieved successfully', 'data' => $this->present($groupLoan, $cycle)], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve group loan',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function destroy(string $id)
    {
        try {
            // Layer 2 (spec 5F): the route permission is not enough for this action.
            if (! auth('api')->user()->hasRole('Super Admin')) {
                return response()->json(['status' => 'error', 'message' => 'Only Super Admin can delete group loans'], 403);
            }

            $groupLoan = GroupLoan::find($id);
            if (! $groupLoan) {
                return response()->json(['status' => 'error', 'message' => 'Group loan not found'], 404);
            }

            if ($groupLoan->loans()->where('status', '!=', Status::FORMING)->exists()) {
                throw new RuleException('This group loan is kept. Only a forming group loan can be deleted.');
            }
            DB::transaction(function () use ($groupLoan) {
                $groupLoan->loans()->get()->each->delete();
                $groupLoan->delete();
            });
            $this->logActivity('DELETE', 'Group loan', "Deleted group loan: {$groupLoan->group_loan_no}");

            return response()->json(['status' => 'success', 'message' => 'Group loan deleted successfully'], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete group loan',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function submit(Request $request, string $id, GroupLoanService $groups, LoanCycle $cycle)
    {
        try {
            $groupLoan = GroupLoan::find($id);
            if (! $groupLoan) {
                return response()->json(['status' => 'error', 'message' => 'Group loan not found'], 404);
            }

            $groups->each($groupLoan, $request->user(), fn (Loan $loan) => $cycle->submit($loan, $request->user()));
            $this->logActivity('SUBMITTED', 'Group loan', "Group loan submitted: {$groupLoan->group_loan_no}");

            return response()->json(['status' => 'success', 'message' => 'Group loan submitted successfully', 'data' => $this->present($groupLoan, $cycle)], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to move group loan through the cycle',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function review(Request $request, string $id, GroupLoanService $groups, LoanCycle $cycle)
    {
        try {
            $groupLoan = GroupLoan::find($id);
            if (! $groupLoan) {
                return response()->json(['status' => 'error', 'message' => 'Group loan not found'], 404);
            }

            $groups->each($groupLoan, $request->user(), fn (Loan $loan) => $cycle->review($loan, $request->user()));
            $this->logActivity('REVIEWED', 'Group loan', "Group loan reviewed: {$groupLoan->group_loan_no}");

            return response()->json(['status' => 'success', 'message' => 'Group loan reviewed successfully', 'data' => $this->present($groupLoan, $cycle)], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to move group loan through the cycle',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function approve(ApproveLoanRequest $request, string $id, GroupLoanService $groups, LoanCycle $cycle)
    {
        try {
            $groupLoan = GroupLoan::find($id);
            if (! $groupLoan) {
                return response()->json(['status' => 'error', 'message' => 'Group loan not found'], 404);
            }

            $groups->each($groupLoan, $request->user(), fn (Loan $loan) => $cycle->approve($loan, $request->user(), $request->validated()));
            $this->logActivity('APPROVED', 'Group loan', "Group loan approved: {$groupLoan->group_loan_no}");

            return response()->json(['status' => 'success', 'message' => 'Group loan approved successfully', 'data' => $this->present($groupLoan, $cycle)], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to move group loan through the cycle',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function hold(ReasonRequest $request, string $id, GroupLoanService $groups, LoanCycle $cycle)
    {
        try {
            $groupLoan = GroupLoan::find($id);
            if (! $groupLoan) {
                return response()->json(['status' => 'error', 'message' => 'Group loan not found'], 404);
            }

            $groups->each($groupLoan, $request->user(), fn (Loan $loan) => $cycle->hold($loan, $request->user(), $request->validated('reason')));
            $this->logActivity('PUT_ON_HOLD', 'Group loan', "Group loan put on hold: {$groupLoan->group_loan_no}", ['reason' => $request->validated('reason')]);

            return response()->json(['status' => 'success', 'message' => 'Group loan put on hold successfully', 'data' => $this->present($groupLoan, $cycle)], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to move group loan through the cycle',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function reopenRequest(ReasonRequest $request, string $id, GroupLoanService $groups, LoanCycle $cycle)
    {
        try {
            $groupLoan = GroupLoan::find($id);
            if (! $groupLoan) {
                return response()->json(['status' => 'error', 'message' => 'Group loan not found'], 404);
            }

            $groups->each($groupLoan, $request->user(), fn (Loan $loan) => $cycle->requestReopen($loan, $request->user(), $request->validated('reason')));
            $this->logActivity('REOPEN_REQUESTED', 'Group loan', "Group loan reopen requested: {$groupLoan->group_loan_no}", ['reason' => $request->validated('reason')]);

            return response()->json(['status' => 'success', 'message' => 'Group loan reopen requested successfully', 'data' => $this->present($groupLoan, $cycle)], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to move group loan through the cycle',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function reopenAccept(ReasonRequest $request, string $id, GroupLoanService $groups, LoanCycle $cycle)
    {
        try {
            $groupLoan = GroupLoan::find($id);
            if (! $groupLoan) {
                return response()->json(['status' => 'error', 'message' => 'Group loan not found'], 404);
            }

            $groups->each($groupLoan, $request->user(), fn (Loan $loan) => $cycle->acceptReopen($loan, $request->user(), $request->validated('reason')));
            $this->logActivity('REOPENED', 'Group loan', "Group loan reopened: {$groupLoan->group_loan_no}", ['reason' => $request->validated('reason')]);

            return response()->json(['status' => 'success', 'message' => 'Group loan reopened successfully', 'data' => $this->present($groupLoan, $cycle)], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to move group loan through the cycle',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function reopenRefuse(ReasonRequest $request, string $id, GroupLoanService $groups, LoanCycle $cycle)
    {
        try {
            $groupLoan = GroupLoan::find($id);
            if (! $groupLoan) {
                return response()->json(['status' => 'error', 'message' => 'Group loan not found'], 404);
            }

            $groups->each($groupLoan, $request->user(), fn (Loan $loan) => $cycle->refuseReopen($loan, $request->user(), $request->validated('reason')));
            $this->logActivity('REOPEN_REFUSED', 'Group loan', "Group loan reopen refused: {$groupLoan->group_loan_no}", ['reason' => $request->validated('reason')]);

            return response()->json(['status' => 'success', 'message' => 'Group loan reopen refused successfully', 'data' => $this->present($groupLoan, $cycle)], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to move group loan through the cycle',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function reject(ReasonRequest $request, string $id, GroupLoanService $groups, LoanCycle $cycle)
    {
        try {
            $groupLoan = GroupLoan::find($id);
            if (! $groupLoan) {
                return response()->json(['status' => 'error', 'message' => 'Group loan not found'], 404);
            }

            $groups->each($groupLoan, $request->user(), fn (Loan $loan) => $cycle->reject($loan, $request->user(), $request->validated('reason')));
            $this->logActivity('REJECTED', 'Group loan', "Group loan rejected: {$groupLoan->group_loan_no}", ['reason' => $request->validated('reason')]);

            return response()->json(['status' => 'success', 'message' => 'Group loan rejected successfully', 'data' => $this->present($groupLoan, $cycle)], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to move group loan through the cycle',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function disburse(DisburseLoanRequest $request, string $id, GroupLoanService $groups, LoanService $loans, LoanCycle $cycle)
    {
        try {
            $groupLoan = GroupLoan::find($id);
            if (! $groupLoan) {
                return response()->json(['status' => 'error', 'message' => 'Group loan not found'], 404);
            }

            $user = $request->user();
            $groups->each($groupLoan, $user, fn (Loan $loan) => $loans->disburse($loan, $user, $request->validated('payout_mode'), $request->validated('payout_reference'), $request->validated('disbursed_on'), $request->validated('backdate_reason')));
            $this->logActivity('DISBURSE', 'Group loan', "Disbursed group loan: {$groupLoan->group_loan_no}", $request->validated());

            return response()->json(['status' => 'success', 'message' => 'Group loan disbursed successfully', 'data' => $this->present($groupLoan, $cycle)], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to disburse group loan',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /** The group loan stands where its member loans stand: they move together. */
    private function stage(GroupLoan $groupLoan, LoanCycle $cycle): void
    {
        if ($first = $groupLoan->loans->first()) {
            foreach ($cycle->summary($first) as $key => $value) {
                $groupLoan->setAttribute($key, $value);
            }
        }
    }

    private function present(GroupLoan $groupLoan, LoanCycle $cycle): GroupLoan
    {
        $groupLoan->load(['memberGroup.centre:id,branch_id,code,name', 'plan:id,code,name', 'creator:id,name', 'loans.member', 'loans.events.user']);
        $this->stage($groupLoan, $cycle);
        $history = app(ApplicationHistory::class);
        $eligibility = app(LoanEligibility::class);
        $groupLoan->loans->each(function (Loan $loan) use ($history, $eligibility) {
            $loan->setAttribute('eligibility', $eligibility->summary($loan, request()->user()));
            $loan->setAttribute('previous_rejected_loans', $history->loans($loan));
            $loan->makeHidden('terms_snapshot')->unsetRelation('events');
        });

        return $groupLoan;
    }
}
