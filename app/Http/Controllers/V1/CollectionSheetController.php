<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\Loan;
use App\Services\Collection\CollectionSheetService;
use App\Services\Collection\RepaymentReversalService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class CollectionSheetController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('permission:collections.view', only: ['index', 'repayments']),
            new Middleware('permission:collections.create', only: ['submit']),
            new Middleware('permission:collections.verify', only: ['verify']),
            new Middleware('permission:collections.reverse', only: ['reverse']),
        ];
    }

    protected CollectionSheetService $collectionSheetService;

    protected RepaymentReversalService $repaymentReversalService;

    public function __construct(
        CollectionSheetService $collectionSheetService,
        RepaymentReversalService $repaymentReversalService
    ) {
        $this->collectionSheetService = $collectionSheetService;
        $this->repaymentReversalService = $repaymentReversalService;
    }

    public function index(Request $request)
    {
        try {
            $branchIds = $request->user()->branchIds();

            $centreId = $request->get('centre_id');

            $date = $request->get('date');

            $sheets = $this->collectionSheetService->buildOrOpen(
                $centreId,
                $date,
                auth('api')->id()
            );

            return response()->json([
                'status' => 'success',
                'message' => 'Collection sheets retrieved successfully',
                'data' => $sheets,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve collection sheets',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function submit(Request $request, string $id)
    {
        try {
            $result = $this->collectionSheetService->submit((int) $id, $request->validated(), auth('api')->id());

            return response()->json([
                'status' => 'success',
                'message' => 'Collection sheet submitted successfully',
                'data' => $result,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => $th->getMessage(),
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function verify(Request $request, string $id)
    {
        try {
            $result = $this->collectionSheetService->verify((int) $id, auth('api')->id());

            return response()->json([
                'status' => 'success',
                'message' => 'Collection sheet verified successfully',
                'data' => $result,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => $th->getMessage(),
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function repayments(string $id)
    {
        try {
            $loan = Loan::with(['repayments' => function ($q) {
                $q->latest('paid_on');
            }])->find($id);

            if (! $loan) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Loan not found',
                ], 404);
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Loan repayments retrieved successfully',
                'data' => $loan->repayments,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve loan repayments',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function reverse(Request $request, string $id)
    {
        try {
            $result = $this->repaymentReversalService->reverse((int) $id, $request->validated(), auth('api')->id());

            return response()->json([
                'status' => 'success',
                'message' => 'Repayment reversed successfully',
                'data' => $result,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => $th->getMessage(),
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }
}
