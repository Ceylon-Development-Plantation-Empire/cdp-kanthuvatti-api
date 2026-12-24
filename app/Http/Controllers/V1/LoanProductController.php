<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveLoanProductRequest;
use App\Models\LoanProduct;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

class LoanProductController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Loan Product Index', only: ['index', 'show']),
            // The short list feeds the forms of whoever may make or change a loan.
            new Middleware('permission:Loan Product Index|Loan Product Index|Loan Create|Loan Update|Group Loan Create', only: ['getLoanProductList']),
            new Middleware('permission:Loan Product Create', only: ['store']),
            new Middleware('permission:Loan Product Update', only: ['update']),
            new Middleware('permission:Loan Product Delete', only: ['destroy']),
            new Middleware('permission:Loan Product Toggle Status', only: ['toggleStatus']),
        ];
    }

    public function index(Request $request)
    {
        try {
            $query = LoanProduct::query()->with('type:id,code,name');
            if ($request->filled('loan_type_id')) {
                $query->where('loan_type_id', $request->integer('loan_type_id'));
            }
            if ($request->filled('lending_mode')) {
                $query->where('lending_mode', $request->lending_mode);
            }
            if ($request->has('is_active')) {
                $query->where('is_active', $request->boolean('is_active'));
            }
            if ($request->filled('search')) {
                $query->where(fn ($q) => $q->where('name', 'like', "%{$request->search}%")->orWhere('code', 'like', "%{$request->search}%"));
            }
            $loanProducts = $query->orderBy('name')->paginate(min($request->integer('per_page', 15), 100));

            return response()->json(['status' => 'success', 'message' => 'Loan products retrieved successfully', 'data' => $loanProducts], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to retrieve loan products', $th);
        }
    }

    public function store(SaveLoanProductRequest $request)
    {
        try {
            $data = $request->validated();
            $loanProduct = LoanProduct::create($data + ['created_by' => $request->user()->id, 'updated_by' => $request->user()->id])->load('type:id,code,name');
            $this->logActivity('CREATE', 'Loan product', "Created loan product: {$loanProduct->name}", $data);

            return response()->json(['status' => 'success', 'message' => 'Loan product created successfully', 'data' => $loanProduct], 201);
        } catch (\Throwable $th) {
            return $this->failed('Failed to create loan product', $th);
        }
    }

    public function show(string $id)
    {
        try {
            $loanProduct = LoanProduct::query()->with('type:id,code,name')->find($id);
            if (! $loanProduct) {
                return response()->json(['status' => 'error', 'message' => 'Loan product not found'], 404);
            }

            return response()->json(['status' => 'success', 'message' => 'Loan product retrieved successfully', 'data' => $loanProduct], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to retrieve loan product', $th);
        }
    }

    public function update(SaveLoanProductRequest $request, string $id)
    {
        try {
            $loanProduct = LoanProduct::find($id);
            if (! $loanProduct) {
                return response()->json(['status' => 'error', 'message' => 'Loan product not found'], 404);
            }

            $data = $request->validated();
            if (isset($data['loan_type_id']) && (int) $data['loan_type_id'] !== $loanProduct->loan_type_id && $loanProduct->isUsed()) {
                return response()->json(['status' => 'error', 'message' => 'The loan type of a used product cannot be changed.'], 422);
            }
            $before = $loanProduct->only(array_keys($data));
            $loanProduct->update($data + ['updated_by' => $request->user()->id]);
            $this->logActivity('UPDATE', 'Loan product', "Updated loan product: {$loanProduct->name}", ['before' => $before, 'after' => $data]);

            return response()->json(['status' => 'success', 'message' => 'Loan product updated successfully', 'data' => $loanProduct->load('type:id,code,name')], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to update loan product', $th);
        }
    }

    public function destroy(string $id)
    {
        try {
            // Layer 2 (spec 5F): the route permission is not enough for this action.
            if (! auth('api')->user()->hasRole('Super Admin')) {
                return response()->json(['status' => 'error', 'message' => 'Only Super Admin can delete loan products'], 403);
            }

            return DB::transaction(function () use ($id) {
                // Locked, so a loan cannot start using the loan product while it is being deleted.
                $loanProduct = LoanProduct::lockForUpdate()->find($id);
                if (! $loanProduct) {
                    return response()->json(['status' => 'error', 'message' => 'Loan product not found'], 404);
                }
                if ($loanProduct->isUsed()) {
                    return response()->json(['status' => 'error', 'message' => 'This loan product has been used; switch it off instead.'], 422);
                }
                $loanProduct->delete();
                $this->logActivity('DELETE', 'Loan product', "Deleted loan product: {$loanProduct->name}");

                return response()->json(['status' => 'success', 'message' => 'Loan product deleted successfully'], 200);
            });
        } catch (\Throwable $th) {
            return $this->failed('Failed to delete loan product', $th);
        }
    }

    public function toggleStatus(string $id)
    {
        try {
            $loanProduct = LoanProduct::find($id);
            if (! $loanProduct) {
                return response()->json(['status' => 'error', 'message' => 'Loan product not found'], 404);
            }

            $loanProduct->update(['is_active' => ! $loanProduct->is_active, 'updated_by' => auth('api')->id()]);
            $this->logActivity('TOGGLE_STATUS', 'Loan product', "Toggled loan product status: {$loanProduct->name}");

            return response()->json(['status' => 'success', 'message' => 'Loan product status updated successfully', 'data' => $loanProduct->only('id', 'is_active')], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to toggle loan product status', $th);
        }
    }

    public function getLoanProductList(Request $request)
    {
        try {
            $loanProducts = LoanProduct::where('is_active', true)
                ->whereHas('type', fn ($q) => $q->where('is_active', true))
                ->when($request->filled('loan_type_id'), fn ($q) => $q->where('loan_type_id', $request->integer('loan_type_id')))
                ->when($request->filled('mode'), fn ($q) => $q->whereIn('lending_mode', [$request->mode, 'both']))
                ->orderBy('name')
                ->get(['id', 'loan_type_id', 'code', 'name', 'lending_mode', 'default_plan_code']);

            return response()->json(['status' => 'success', 'message' => 'Loan products retrieved successfully', 'data' => $loanProducts], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to retrieve loan products', $th);
        }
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
