<?php

namespace App\Http\Controllers\V1;

use App\Exceptions\RuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\LoanPaymentRequest;
use App\Http\Requests\ReversePaymentRequest;
use App\Models\Loan;
use App\Models\LoanPayment;
use App\Services\PaymentService;
use App\Traits\ActivityLogTrait;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class LoanPaymentController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Collection Direct Payment', only: ['store']),
            new Middleware('permission:Collection Reverse', only: ['reverse']),
        ];
    }

    public function store(LoanPaymentRequest $request, string $id, PaymentService $payments)
    {
        try {
            $loan = Loan::find($id);
            if (! $loan) {
                return response()->json(['status' => 'error', 'message' => 'Loan not found'], 404);
            }
            $payment = $payments->direct($loan, $request->validated(), $request->user());
            $this->logActivity('PAYMENT', 'Loan', "Payment {$payment->receipt_no} on loan: {$loan->loan_no}", $request->validated());

            return response()->json(['status' => 'success', 'message' => 'Payment recorded successfully', 'data' => $payment->load('allocations')], 201);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to record the payment',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function reverse(ReversePaymentRequest $request, string $id, PaymentService $payments)
    {
        try {
            // Layer 2 (spec 5F): the route permission is not enough for this action.
            if (! auth('api')->user()->hasRole('Super Admin')) {
                return response()->json(['status' => 'error', 'message' => 'Only Super Admin can reverse a payment'], 403);
            }

            $payment = LoanPayment::find($id);
            if (! $payment) {
                return response()->json(['status' => 'error', 'message' => 'Payment not found'], 404);
            }
            $reversal = $payments->reverse($payment, $request->validated('reason'), $request->user(), $request->validated('idempotency_key'));
            $this->logActivity('REVERSE', 'Loan', "Reversed payment {$payment->receipt_no} with {$reversal->receipt_no}", ['reason' => $request->validated('reason')]);

            return response()->json(['status' => 'success', 'message' => 'Payment reversed successfully', 'data' => $reversal->load('allocations')], 201);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to reverse the payment',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }
}
