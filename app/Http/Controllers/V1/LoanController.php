<?php

namespace App\Http\Controllers\V1;

use App\Exceptions\LoanTermsException;
use App\Exceptions\RuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ApproveLoanRequest;
use App\Http\Requests\CloseLoanRequest;
use App\Http\Requests\CollectFeeRequest;
use App\Http\Requests\CreateLoanRequest;
use App\Http\Requests\DisburseLoanRequest;
use App\Http\Requests\PreviewLoanRequest;
use App\Http\Requests\ReasonRequest;
use App\Http\Requests\RescheduleLoanRequest;
use App\Http\Requests\UpdateLoanRequest;
use App\Http\Requests\WrittenOffOverrideRequest;
use App\Models\ApprovalLevel;
use App\Models\Loan;
use App\Services\ApplicationHistory;
use App\Services\CustomValues;
use App\Services\LoanCalculator;
use App\Services\LoanCycle;
use App\Services\LoanEligibility;
use App\Services\LoanService;
use App\Services\LoanServicing;
use App\Services\LoanSummary;
use App\Services\PaymentService;
use App\Support\Status;
use App\Traits\ActivityLogTrait;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LoanController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Loan Index', only: ['index', 'show', 'schedule', 'payments', 'events']),
            new Middleware('permission:Loan Create', only: ['preview', 'store']),
            new Middleware('permission:Loan Update', only: ['update']),
            new Middleware('permission:Loan Delete', only: ['destroy']),
            new Middleware('permission:Loan Submit', only: ['submit']),
            new Middleware('permission:Loan Review', only: ['review']),
            new Middleware('permission:Loan Put On Hold', only: ['hold']),
            new Middleware('permission:Loan Reopen Request', only: ['reopenRequest']),
            new Middleware('permission:Loan Reopen Approve', only: ['reopenAccept', 'reopenRefuse']),
            new Middleware('permission:Loan Reject', only: ['reject']),
            new Middleware('permission:Loan Cancel', only: ['cancel']),
            new Middleware('permission:Loan Collect Fee', only: ['collectFee']),
            new Middleware('permission:Loan Disburse', only: ['disburse']),
            new Middleware('permission:Loan Reschedule', only: ['reschedule']),
            new Middleware('permission:Loan Write Off', only: ['writeOff']),
            new Middleware('permission:Loan Close', only: ['close']),
            // The balance a member owes on written-off loans, for a form that is about to make a loan.
            new Middleware('permission:Loan Create|Group Loan Create', only: ['eligibility']),
            new Middleware('permission:Loan Written Off Override', only: ['writtenOffOverride']),
            // Which level is next depends on the loan; holding none at all is refused before looking it up.
            new Middleware(function ($request, $next) {
                $levels = ApprovalLevel::with('permission')->where('applies_to', 'loan')->where('is_active', true)->get();
                abort_unless($levels->contains(fn (ApprovalLevel $level) => $request->user()->can($level->permission->name)), 403, 'You may not approve loans.');

                return $next($request);
            }, only: ['approve']),
        ];
    }

    public function index(Request $request, CustomValues $custom, LoanCycle $cycle)
    {
        try {
            $query = Loan::query();
            foreach (['status', 'member_id', 'member_group_id', 'branch_id', 'group_loan_id', 'repayment_plan_id'] as $column) {
                if ($request->filled($column)) {
                    $query->where($column, $request->input($column));
                }
            }
            if ($request->filled('centre_id')) {
                $query->whereHas('memberGroup', fn ($q) => $q->where('centre_id', $request->centre_id));
            }
            if ($request->filled('search')) {
                $query->where(fn ($q) => $q->where('loan_no', 'like', "%{$request->search}%")
                    ->orWhereHas('member', fn ($m) => $m->search($request->search)));
            }
            $custom->filter($query, 'loan', $request->input('cf'));
            $query->with(['member:id,member_no,name_ta,name_en', 'memberGroup:id,code,name', 'creator:id,name', 'events.user'])->orderByDesc('id');
            $perPage = min($request->integer('per_page', 15), 100);
            // Only what this user can act on now: the step a loan waits for is a permission the user holds.
            if ($request->boolean('waiting_for_me')) {
                $mine = $query->whereIn('status', Status::LOAN_OPEN)->get()
                    ->filter(function (Loan $loan) use ($cycle, $request) {
                        $step = $cycle->summary($loan)['waiting_for'] ?? ($loan->status === Status::APPROVED ? 'Loan Disburse' : null);

                        return $step && $request->user()->can($step);
                    })->values();
                $page = max(1, $request->integer('page', 1));
                $loans = new LengthAwarePaginator($mine->forPage($page, $perPage)->values(), $mine->count(), $perPage, $page, ['path' => $request->url()]);
            } else {
                $loans = $query->paginate($perPage);
            }
            $custom->presentList($loans->getCollection());
            $loans->getCollection()->each(function (Loan $loan) use ($cycle) {
                foreach ($cycle->summary($loan) as $key => $value) {
                    $loan->setAttribute($key, $value);
                }
                $loan->member->setAppends([]);
                $loan->makeHidden('terms_snapshot')->unsetRelation('events');
            });

            return response()->json(['status' => 'success', 'message' => 'Loans retrieved successfully', 'data' => $loans], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve loans',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function eligibility(Request $request, LoanEligibility $eligibility)
    {
        try {
            $request->validate(['member_ids' => ['required', 'array', 'min:1', 'max:200'], 'member_ids.*' => ['integer', 'exists:members,id']]);

            return response()->json(['status' => 'success', 'message' => 'Eligibility retrieved successfully', 'data' => $eligibility->forMembers($request->input('member_ids'), $request->user())], 200);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve eligibility',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /** Approve the written-off exception for this loan only. The permission is checked again inside, from the signed-in user. */
    public function writtenOffOverride(WrittenOffOverrideRequest $request, string $id, LoanEligibility $eligibility, CustomValues $custom, LoanCycle $cycle)
    {
        try {
            $loan = Loan::find($id);
            if (! $loan) {
                return response()->json(['status' => 'error', 'message' => 'Loan not found'], 404);
            }
            if ($loan->group_loan_id) {
                throw new RuleException('This loan is part of a group loan: act on the group loan.');
            }
            DB::transaction(fn () => $eligibility->grant($loan, $request->user(), $request->validated('reason')), 3); // a deadlock victim runs again, whole

            return response()->json(['status' => 'success', 'message' => 'Written-off override approved successfully', 'data' => $this->present($loan->fresh(), $custom, $cycle)], 200);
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

    public function preview(PreviewLoanRequest $request, LoanService $loans)
    {
        try {
            ['snapshot' => $snapshot] = $loans->terms($request->validated(), 'individual', $request->user());

            return response()->json(['status' => 'success', 'message' => 'Loan calculated successfully', 'data' => $snapshot], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to preview the loan',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function store(CreateLoanRequest $request, LoanService $loans, CustomValues $custom, LoanCycle $cycle)
    {
        try {
            $data = $request->validated() + ['custom_fields' => $request->input('custom_fields')];
            $loan = $loans->create($data, $request->user());
            $this->logActivity('CREATE', 'Loan', "Created loan: {$loan->loan_no}", $request->validated());

            return response()->json(['status' => 'success', 'message' => 'Loan created successfully', 'data' => $this->present($loan, $custom, $cycle)], 201);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create loan',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function show(string $id, CustomValues $custom, LoanCycle $cycle)
    {
        try {
            $loan = Loan::find($id);
            if (! $loan) {
                return response()->json(['status' => 'error', 'message' => 'Loan not found'], 404);
            }

            return response()->json(['status' => 'success', 'message' => 'Loan retrieved successfully', 'data' => $this->present($loan, $custom, $cycle)], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve loan',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function update(UpdateLoanRequest $request, string $id, LoanService $loans, CustomValues $custom, LoanCycle $cycle)
    {
        try {
            $loan = Loan::find($id);
            if (! $loan) {
                return response()->json(['status' => 'error', 'message' => 'Loan not found'], 404);
            }

            $data = $request->validated() + ($request->has('custom_fields') ? ['custom_fields' => $request->input('custom_fields')] : []);
            $loan = $loans->update($loan, $data, $request->user());
            $this->logActivity('UPDATE', 'Loan', "Updated loan: {$loan->loan_no}", $request->validated());

            return response()->json(['status' => 'success', 'message' => 'Loan updated successfully', 'data' => $this->present($loan, $custom, $cycle)], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update loan',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function destroy(string $id)
    {
        try {
            // Layer 2 (spec 5F): the route permission is not enough for this action.
            if (! auth('api')->user()->hasRole('Super Admin')) {
                return response()->json(['status' => 'error', 'message' => 'Only Super Admin can delete loans'], 403);
            }

            $loan = Loan::find($id);
            if (! $loan) {
                return response()->json(['status' => 'error', 'message' => 'Loan not found'], 404);
            }
            if ($loan->group_loan_id) {
                throw new RuleException('This loan is part of a group loan: act on the group loan.');
            }
            if ($loan->status !== Status::FORMING) {
                throw new RuleException("A {$loan->status} loan is kept. Only a forming loan can be deleted.");
            }
            $loan->delete();
            $this->logActivity('DELETE', 'Loan', "Deleted loan: {$loan->loan_no}");

            return response()->json(['status' => 'success', 'message' => 'Loan deleted successfully'], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete loan',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function submit(Request $request, string $id, LoanCycle $cycle, CustomValues $custom)
    {
        try {
            $loan = Loan::find($id);
            if (! $loan) {
                return response()->json(['status' => 'error', 'message' => 'Loan not found'], 404);
            }
            if ($loan->group_loan_id) {
                throw new RuleException('This loan is part of a group loan: act on the group loan.');
            }
            $loan = $cycle->submit($loan, $request->user());
            $this->logActivity('SUBMITTED', 'Loan', "Loan submitted: {$loan->loan_no}");

            return response()->json(['status' => 'success', 'message' => 'Loan submitted successfully', 'data' => $this->present($loan, $custom, $cycle)], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to move loan through the cycle',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function review(Request $request, string $id, LoanCycle $cycle, CustomValues $custom)
    {
        try {
            $loan = Loan::find($id);
            if (! $loan) {
                return response()->json(['status' => 'error', 'message' => 'Loan not found'], 404);
            }
            if ($loan->group_loan_id) {
                throw new RuleException('This loan is part of a group loan: act on the group loan.');
            }
            $loan = $cycle->review($loan, $request->user());
            $this->logActivity('REVIEWED', 'Loan', "Loan reviewed: {$loan->loan_no}");

            return response()->json(['status' => 'success', 'message' => 'Loan reviewed successfully', 'data' => $this->present($loan, $custom, $cycle)], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to move loan through the cycle',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function approve(ApproveLoanRequest $request, string $id, LoanCycle $cycle, CustomValues $custom)
    {
        try {
            $loan = Loan::find($id);
            if (! $loan) {
                return response()->json(['status' => 'error', 'message' => 'Loan not found'], 404);
            }
            if ($loan->group_loan_id) {
                throw new RuleException('This loan is part of a group loan: act on the group loan.');
            }
            $loan = $cycle->approve($loan, $request->user(), $request->validated());
            $this->logActivity('APPROVED', 'Loan', "Loan approved: {$loan->loan_no}");

            return response()->json(['status' => 'success', 'message' => 'Loan approved successfully', 'data' => $this->present($loan, $custom, $cycle)], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to move loan through the cycle',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function hold(ReasonRequest $request, string $id, LoanCycle $cycle, CustomValues $custom)
    {
        try {
            $loan = Loan::find($id);
            if (! $loan) {
                return response()->json(['status' => 'error', 'message' => 'Loan not found'], 404);
            }
            if ($loan->group_loan_id) {
                throw new RuleException('This loan is part of a group loan: act on the group loan.');
            }
            $loan = $cycle->hold($loan, $request->user(), $request->validated('reason'));
            $this->logActivity('PUT_ON_HOLD', 'Loan', "Loan put on hold: {$loan->loan_no}", ['reason' => $request->validated('reason')]);

            return response()->json(['status' => 'success', 'message' => 'Loan put on hold successfully', 'data' => $this->present($loan, $custom, $cycle)], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to move loan through the cycle',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function reopenRequest(ReasonRequest $request, string $id, LoanCycle $cycle, CustomValues $custom)
    {
        try {
            $loan = Loan::find($id);
            if (! $loan) {
                return response()->json(['status' => 'error', 'message' => 'Loan not found'], 404);
            }
            if ($loan->group_loan_id) {
                throw new RuleException('This loan is part of a group loan: act on the group loan.');
            }
            $loan = $cycle->requestReopen($loan, $request->user(), $request->validated('reason'));
            $this->logActivity('REOPEN_REQUESTED', 'Loan', "Loan reopen requested: {$loan->loan_no}", ['reason' => $request->validated('reason')]);

            return response()->json(['status' => 'success', 'message' => 'Loan reopen requested successfully', 'data' => $this->present($loan, $custom, $cycle)], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to move loan through the cycle',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function reopenAccept(ReasonRequest $request, string $id, LoanCycle $cycle, CustomValues $custom)
    {
        try {
            $loan = Loan::find($id);
            if (! $loan) {
                return response()->json(['status' => 'error', 'message' => 'Loan not found'], 404);
            }
            if ($loan->group_loan_id) {
                throw new RuleException('This loan is part of a group loan: act on the group loan.');
            }
            $loan = $cycle->acceptReopen($loan, $request->user(), $request->validated('reason'));
            $this->logActivity('REOPENED', 'Loan', "Loan reopened: {$loan->loan_no}", ['reason' => $request->validated('reason')]);

            return response()->json(['status' => 'success', 'message' => 'Loan reopened successfully', 'data' => $this->present($loan, $custom, $cycle)], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to move loan through the cycle',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function reopenRefuse(ReasonRequest $request, string $id, LoanCycle $cycle, CustomValues $custom)
    {
        try {
            $loan = Loan::find($id);
            if (! $loan) {
                return response()->json(['status' => 'error', 'message' => 'Loan not found'], 404);
            }
            if ($loan->group_loan_id) {
                throw new RuleException('This loan is part of a group loan: act on the group loan.');
            }
            $loan = $cycle->refuseReopen($loan, $request->user(), $request->validated('reason'));
            $this->logActivity('REOPEN_REFUSED', 'Loan', "Loan reopen refused: {$loan->loan_no}", ['reason' => $request->validated('reason')]);

            return response()->json(['status' => 'success', 'message' => 'Loan reopen refused successfully', 'data' => $this->present($loan, $custom, $cycle)], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to move loan through the cycle',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function reject(ReasonRequest $request, string $id, LoanCycle $cycle, CustomValues $custom)
    {
        try {
            $loan = Loan::find($id);
            if (! $loan) {
                return response()->json(['status' => 'error', 'message' => 'Loan not found'], 404);
            }
            if ($loan->group_loan_id) {
                throw new RuleException('This loan is part of a group loan: act on the group loan.');
            }
            $loan = $cycle->reject($loan, $request->user(), $request->validated('reason'));
            $this->logActivity('REJECTED', 'Loan', "Loan rejected: {$loan->loan_no}", ['reason' => $request->validated('reason')]);

            return response()->json(['status' => 'success', 'message' => 'Loan rejected successfully', 'data' => $this->present($loan, $custom, $cycle)], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to move loan through the cycle',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function cancel(ReasonRequest $request, string $id, LoanCycle $cycle, CustomValues $custom)
    {
        try {
            $loan = Loan::find($id);
            if (! $loan) {
                return response()->json(['status' => 'error', 'message' => 'Loan not found'], 404);
            }
            if ($loan->group_loan_id) {
                throw new RuleException('This loan is part of a group loan: act on the group loan.');
            }
            $loan = $cycle->cancel($loan, $request->user(), $request->validated('reason'));
            $this->logActivity('CANCELLED', 'Loan', "Loan cancelled: {$loan->loan_no}", ['reason' => $request->validated('reason')]);

            return response()->json(['status' => 'success', 'message' => 'Loan cancelled successfully', 'data' => $this->present($loan, $custom, $cycle)], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to cancel loan',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function collectFee(CollectFeeRequest $request, string $id, LoanService $loans)
    {
        try {
            $loan = Loan::find($id);
            if (! $loan) {
                return response()->json(['status' => 'error', 'message' => 'Loan not found'], 404);
            }

            $loan = $loans->collectFee($loan, $request->user(), $request->validated('collected_on'), $request->validated('backdate_reason'), $request->validated('idempotency_key'));
            $this->logActivity('COLLECT_FEE', 'Loan', "Collected the fee of loan: {$loan->loan_no}", $request->validated());

            return response()->json(['status' => 'success', 'message' => 'Fee collected successfully', 'data' => $loan->payments()->live()->where('payment_type', 'fee')->first()], 201);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to collect fee',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function disburse(DisburseLoanRequest $request, string $id, LoanService $loans, CustomValues $custom, LoanCycle $cycle)
    {
        try {
            $loan = Loan::find($id);
            if (! $loan) {
                return response()->json(['status' => 'error', 'message' => 'Loan not found'], 404);
            }
            if ($loan->group_loan_id) {
                throw new RuleException('This loan is part of a group loan: act on the group loan.');
            }
            $loan = $loans->disburse($loan, $request->user(), $request->validated('payout_mode'), $request->validated('payout_reference'), $request->validated('disbursed_on'), $request->validated('backdate_reason'), $request->validated('idempotency_key'));
            $this->logActivity('DISBURSE', 'Loan', "Disbursed loan: {$loan->loan_no}", $request->validated());

            return response()->json(['status' => 'success', 'message' => 'Loan disbursed successfully', 'data' => $this->present($loan, $custom, $cycle)], 200);
        } catch (LoanTermsException $e) {
            return (new RuleException($e->getMessage(), $e->field, $e->status, $e->replace))->respond();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to disburse loan',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function reschedule(RescheduleLoanRequest $request, string $id, LoanServicing $servicing, CustomValues $custom, LoanCycle $cycle)
    {
        try {
            $loan = Loan::find($id);
            if (! $loan) {
                return response()->json(['status' => 'error', 'message' => 'Loan not found'], 404);
            }
            $loan = $servicing->reschedule($loan, $request->validated(), $request->user());
            $this->logActivity('RESCHEDULED', 'Loan', "Loan rescheduled: {$loan->loan_no}", $request->validated());

            return response()->json(['status' => 'success', 'message' => 'Loan rescheduled successfully', 'data' => $this->present($loan, $custom, $cycle)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to reschedule the loan',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function writeOff(ReasonRequest $request, string $id, LoanServicing $servicing, CustomValues $custom, LoanCycle $cycle)
    {
        try {
            // Layer 2 (spec 5F): the route permission is not enough for this action.
            if (! auth('api')->user()->hasRole('Super Admin')) {
                return response()->json(['status' => 'error', 'message' => 'Only Super Admin can write off a loan'], 403);
            }

            $loan = Loan::find($id);
            if (! $loan) {
                return response()->json(['status' => 'error', 'message' => 'Loan not found'], 404);
            }
            $loan = $servicing->writeOff($loan, $request->validated('reason'), $request->user());
            $this->logActivity('WRITTEN_OFF', 'Loan', "Loan written off: {$loan->loan_no}", $request->validated());

            return response()->json(['status' => 'success', 'message' => 'Loan written off successfully', 'data' => $this->present($loan, $custom, $cycle)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to write off the loan',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function close(CloseLoanRequest $request, string $id, LoanServicing $servicing, CustomValues $custom, LoanCycle $cycle)
    {
        try {
            $loan = Loan::find($id);
            if (! $loan) {
                return response()->json(['status' => 'error', 'message' => 'Loan not found'], 404);
            }
            $loan = $servicing->close($loan, $request->validated('amount'), $request->validated('reason'), $request->user());
            $this->logActivity('CLOSED', 'Loan', "Loan closed: {$loan->loan_no}", $request->validated());

            return response()->json(['status' => 'success', 'message' => 'Loan closed successfully', 'data' => $this->present($loan, $custom, $cycle)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to close the loan',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function schedule(string $id)
    {
        try {
            $loan = Loan::find($id);
            if (! $loan) {
                return response()->json(['status' => 'error', 'message' => 'Loan not found'], 404);
            }

            // Before payout there are no instalments yet: the agreed terms are shown, without dates.
            $rows = $loan->installments()->get();
            $dated = $rows->isNotEmpty();
            $planned = $dated ? null : $loan->planned_due_dates;
            $rows = $dated ? $rows->toArray() : $loan->terms_snapshot['rows'];
            if ($planned) {
                $rows = array_map(fn (array $row, int $i) => $row + ['due_date' => $planned[$i] ?? null], $rows, array_keys($rows));
            }
            // Opening and closing principal and the rate slab of every week.
            $running = app(LoanCalculator::class)->running($loan->terms_snapshot, array_map(
                fn (array $row) => ['principal' => $row['principal_due'] ?? $row['principal'], 'stage_no' => $row['stage_no']], $rows,
            ));
            $rows = array_map(fn (array $row) => $row + ['instalment' => (string) BigDecimal::of((string) ($row['principal_due'] ?? $row['principal']))
                ->plus((string) ($row['interest_due'] ?? $row['interest']))->toScale(2)], $rows);
            $data = ['dated' => $dated, 'planned' => (bool) $planned, 'rows' => array_map(fn (array $row, array $more) => $more + $row, $rows, $running)]
                + ['summary' => app(LoanSummary::class)->for($loan)];

            return response()->json(['status' => 'success', 'message' => 'Schedule retrieved successfully', 'data' => $data], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve schedule',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function payments(string $id)
    {
        try {
            $loan = Loan::find($id);
            if (! $loan) {
                return response()->json(['status' => 'error', 'message' => 'Loan not found'], 404);
            }

            return response()->json(['status' => 'success', 'message' => 'Payments retrieved successfully', 'data' => $this->paymentsWithFlag($loan)], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve payments',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function events(string $id)
    {
        try {
            $loan = Loan::find($id);
            if (! $loan) {
                return response()->json(['status' => 'error', 'message' => 'Loan not found'], 404);
            }

            return response()->json(['status' => 'success', 'message' => 'Loan events retrieved successfully', 'data' => $loan->events()->with('user.employee')->get()->map->present()], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve loan events',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /** Every payment row, each saying whether the API would let it be reversed. */
    private function paymentsWithFlag(Loan $loan)
    {
        $payments = app(PaymentService::class);

        return $loan->payments()->get()->each(fn ($payment) => $payment->setAttribute('can_reverse', $payments->cannotReverse($payment, $loan) === null));
    }

    private function present(Loan $loan, CustomValues $custom, LoanCycle $cycle): Loan
    {
        $loan->load(['member', 'memberGroup.centre:id,branch_id,code,name', 'plan:id,code,name', 'witnesses', 'creator:id,name', 'rateOverrider:id,name', 'events.user']);
        foreach ($cycle->summary($loan) as $key => $value) {
            $loan->setAttribute($key, $value);
        }
        $loan->setAttribute('custom_fields', $custom->present($loan));
        $loan->setAttribute('summary', app(LoanSummary::class)->for($loan));
        $loan->setAttribute('eligibility', app(LoanEligibility::class)->summary($loan, request()->user()));
        // What the reviewer and approvers must see (spec 5D).
        $history = app(ApplicationHistory::class);
        $earlierMember = $history->members($loan->member);
        $loan->setAttribute('member_previous_applications', $earlierMember);
        $loan->setAttribute('member_previously_rejected', collect($earlierMember)->where('status', 'rejected')->count());
        $loan->setAttribute('previous_rejected_loans', $history->loans($loan));
        // A fee taken for a loan that will never be paid out has to be handed back (reverse its payment).
        $loan->setAttribute('fee_refund_due', in_array($loan->status, Status::LOAN_NOT_PAID_OUT, true)
            && $loan->payments()->live()->where('payment_type', 'fee')->exists());

        return $loan->unsetRelation('events');
    }
}
