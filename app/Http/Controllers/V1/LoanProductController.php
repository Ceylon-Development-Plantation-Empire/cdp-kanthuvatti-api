<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreLoanProductRequest;
use App\Http\Requests\UpdateLoanProductRequest;
use App\Models\LoanProduct;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class LoanProductController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Loan Product Index', only: ['index', 'show', 'previewSchedule']),
            new Middleware('permission:Loan Product Create', only: ['store']),
            new Middleware('permission:Loan Product Edit', only: ['update']),
            new Middleware('permission:Loan Product Delete', only: ['destroy']),
        ];
    }

    public function index(Request $request)
    {
        try {
            $perPage = $request->get('per_page', 15);
            $query = LoanProduct::query();

            if ($request->has('active_only') && $request->active_only === 'true') {
                $query->where('is_active', true);
            }

            if ($request->has('loan_type')) {
                $query->where('loan_type', $request->loan_type);
            }

            if ($request->has('interest_type')) {
                $query->where('interest_type', $request->interest_type);
            }

            $products = $query->orderBy('code', 'asc')->paginate($perPage);

            return response()->json([
                'status' => 'success',
                'message' => 'Loan products retrieved successfully',
                'data' => $products,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve loan products',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function store(StoreLoanProductRequest $request)
    {
        try {
            $data = $request->validated();
            $product = LoanProduct::create($data);

            $this->logActivity('CREATE', 'LoanProduct', "Created loan product: {$product->code}", $data);

            return response()->json([
                'status' => 'success',
                'message' => 'Loan product created successfully',
                'data' => $product,
            ], 201);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create loan product',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function show(string $id)
    {
        try {
            $product = LoanProduct::find($id);

            if (! $product) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Loan product not found',
                ], 404);
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Loan product retrieved successfully',
                'data' => $product,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve loan product',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function update(UpdateLoanProductRequest $request, string $id)
    {
        try {
            $product = LoanProduct::find($id);

            if (! $product) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Loan product not found',
                ], 404);
            }

            $data = $request->validated();
            $product->update($data);

            $this->logActivity('UPDATE', 'LoanProduct', "Updated loan product: {$product->code}", $data);

            return response()->json([
                'status' => 'success',
                'message' => 'Loan product updated successfully',
                'data' => $product,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update loan product',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function destroy(string $id)
    {
        try {
            $product = LoanProduct::find($id);

            if (! $product) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Loan product not found',
                ], 404);
            }

            if (! auth('api')->user()->hasPermissionTo('Loan Product Delete')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Insufficient permissions',
                ], 403);
            }

            $productName = $product->code;
            $product->delete();

            $this->logActivity('DELETE', 'LoanProduct', "Deleted loan product: {$productName}");

            return response()->json([
                'status' => 'success',
                'message' => 'Loan product deleted successfully',
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete loan product',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function previewSchedule(Request $request, string $id)
    {
        try {
            $product = LoanProduct::find($id);

            if (! $product) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Loan product not found',
                ], 404);
            }

            $principal = (float) $request->get('principal', 30000);
            $tenure = max(1, min(520, (int) $request->get('tenure', 40)));
            $preview = app(\App\Services\SchedulePreview::class)->build($product, $principal, $tenure);

            return response()->json([
                'status' => 'success',
                'message' => 'Schedule preview generated',
                'data' => [
                    'product_code' => $product->code,
                    'principal' => $principal,
                    'tenure' => $tenure,
                    'schedule' => $preview['rows'],
                    'total_interest' => $preview['total_interest'],
                    'total_payable' => $preview['total_payable'],
                ],
            ], 200);
        } catch (\App\Exceptions\BusinessException $e) {
            throw $e;
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to generate schedule preview',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }
}
