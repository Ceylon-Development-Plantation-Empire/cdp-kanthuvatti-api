<?php

namespace App\Http\Controllers\V1;

use App\Exceptions\RuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\GroupLoanPaymentRequest;
use App\Http\Requests\ReversePaymentRequest;
use App\Models\GroupLoan;
use App\Models\GroupShareEntry;
use App\Models\Loan;
use App\Services\CollectionSheetService;
use App\Services\GroupPaymentService;
use App\Services\SharedShares;
use App\Traits\ActivityLogTrait;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class GroupLoanPaymentController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Group Loan Index', only: ['index']),
            new Middleware('permission:Collection Direct Payment', only: ['store']),
            new Middleware('permission:Collection Reverse', only: ['reverse']),
        ];
    }

    /** What each member's share still owes, and every payment and reversal on the group loan. */
    public function index(string $id)
    {
        try {
            $groupLoan = GroupLoan::where('structure', 'shared')->find($id);
            if (! $groupLoan) {
                return response()->json(['status' => 'error', 'message' => 'Group loan not found'], 404);
            }
            $shares = Loan::where('group_loan_id', $groupLoan->id)->with('member:id,member_no,name_ta')->orderBy('id')->get()
                ->map(fn (Loan $loan) => [
                    'loan_id' => $loan->id, 'loan_no' => $loan->loan_no, 'status' => $loan->status,
                    'member_id' => $loan->member_id, 'member_no' => $loan->member->member_no, 'name_ta' => $loan->member->name_ta,
                    'share' => $loan->principal, 'outstanding' => (string) SharedShares::memberBalance($loan->id),
                ]);
            $entries = GroupShareEntry::with(['payment:id,receipt_no,collected_on,payment_type,reversal_of_id', 'payment.reversal:id,reversal_of_id', 'member:id,member_no,name_ta'])
                ->where('group_loan_id', $groupLoan->id)->orderByDesc('id')->get();

            return response()->json(['status' => 'success', 'message' => 'Payments retrieved successfully', 'data' => [
                'shares' => $shares, 'outstanding' => (string) SharedShares::groupBalance($groupLoan->id), 'entries' => $entries,
            ]], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to retrieve payments', $th);
        }
    }

    public function store(GroupLoanPaymentRequest $request, string $id, GroupPaymentService $payments)
    {
        try {
            $groupLoan = GroupLoan::find($id);
            if (! $groupLoan) {
                return response()->json(['status' => 'error', 'message' => 'Group loan not found'], 404);
            }
            $entries = $payments->pay($groupLoan, $request->validated(), $request->user());
            $this->logActivity('PAYMENT', 'Group loan', "Payment on group loan: {$groupLoan->group_loan_no}", $request->validated());

            return response()->json(['status' => 'success', 'message' => 'Payment recorded successfully', 'data' => $entries], 201);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return $this->failed('Failed to record the payment', $th);
        }
    }

    public function reverse(ReversePaymentRequest $request, string $id, string $batch, GroupPaymentService $payments, CollectionSheetService $sheets)
    {
        try {
            // Layer 2 (spec 5F): the route permission is not enough for this action.
            if (! auth('api')->user()->hasRole('Super Admin')) {
                return response()->json(['status' => 'error', 'message' => 'Only Super Admin can reverse a payment'], 403);
            }
            $groupLoan = GroupLoan::find($id);
            if (! $groupLoan) {
                return response()->json(['status' => 'error', 'message' => 'Group loan not found'], 404);
            }
            $entries = $payments->reverse($groupLoan, $batch, $request->validated('reason'), $request->user(), $sheets);
            $this->logActivity('REVERSE', 'Group loan', "Reversed a payment on group loan: {$groupLoan->group_loan_no}", ['reason' => $request->validated('reason'), 'batch' => $batch]);

            return response()->json(['status' => 'success', 'message' => 'Payment reversed successfully', 'data' => $entries], 201);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return $this->failed('Failed to reverse the payment', $th);
        }
    }

    private function failed(string $message, \Throwable $th)
    {
        return response()->json(['status' => 'error', 'message' => $message, 'error' => config('app.debug') ? $th->getMessage() : 'Internal server error'], 500);
    }
}
