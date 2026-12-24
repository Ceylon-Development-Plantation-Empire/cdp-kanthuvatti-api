<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveLoanTypeRequest;
use App\Models\LoanType;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

class LoanTypeController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Loan Type Index', only: ['index', 'show']),
            // The short list feeds the forms of whoever may make or change a loan.
            new Middleware('permission:Loan Type Index|Loan Product Index|Loan Create|Loan Update|Group Loan Create', only: ['getLoanTypeList']),
            new Middleware('permission:Loan Type Create', only: ['store']),
            new Middleware('permission:Loan Type Update', only: ['update']),
            new Middleware('permission:Loan Type Delete', only: ['destroy']),
            new Middleware('permission:Loan Type Toggle Status', only: ['toggleStatus']),
        ];
    }

    public function index(Request $request)
    {
        try {
            $query = LoanType::query();
            if ($request->has('is_active')) {
                $query->where('is_active', $request->boolean('is_active'));
            }
            if ($request->filled('search')) {
                $query->where(fn ($q) => $q->where('name', 'like', "%{$request->search}%")->orWhere('code', 'like', "%{$request->search}%"));
            }
            $loanTypes = $query->orderBy('name')->paginate(min($request->integer('per_page', 15), 100));

            return response()->json(['status' => 'success', 'message' => 'Loan types retrieved successfully', 'data' => $loanTypes], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to retrieve loan types', $th);
        }
    }

    public function store(SaveLoanTypeRequest $request)
    {
        try {
            $data = $request->validated();
            $loanType = LoanType::create($data + ['created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);
            $this->logActivity('CREATE', 'Loan type', "Created loan type: {$loanType->name}", $data);

            return response()->json(['status' => 'success', 'message' => 'Loan type created successfully', 'data' => $loanType], 201);
        } catch (\Throwable $th) {
            return $this->failed('Failed to create loan type', $th);
        }
    }

    public function show(string $id)
    {
        try {
            $loanType = LoanType::query()->find($id);
            if (! $loanType) {
                return response()->json(['status' => 'error', 'message' => 'Loan type not found'], 404);
            }

            return response()->json(['status' => 'success', 'message' => 'Loan type retrieved successfully', 'data' => $loanType], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to retrieve loan type', $th);
        }
    }

    public function update(SaveLoanTypeRequest $request, string $id)
    {
        try {
            $loanType = LoanType::find($id);
            if (! $loanType) {
                return response()->json(['status' => 'error', 'message' => 'Loan type not found'], 404);
            }

            $data = $request->validated();
            $before = $loanType->only(array_keys($data));
            $loanType->update($data + ['updated_by' => $request->user()->id]);
            $this->logActivity('UPDATE', 'Loan type', "Updated loan type: {$loanType->name}", ['before' => $before, 'after' => $data]);

            return response()->json(['status' => 'success', 'message' => 'Loan type updated successfully', 'data' => $loanType], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to update loan type', $th);
        }
    }

    public function destroy(string $id)
    {
        try {
            // Layer 2 (spec 5F): the route permission is not enough for this action.
            if (! auth('api')->user()->hasRole('Super Admin')) {
                return response()->json(['status' => 'error', 'message' => 'Only Super Admin can delete loan types'], 403);
            }

            return DB::transaction(function () use ($id) {
                // Locked, so a loan cannot start using the loan type while it is being deleted.
                $loanType = LoanType::lockForUpdate()->find($id);
                if (! $loanType) {
                    return response()->json(['status' => 'error', 'message' => 'Loan type not found'], 404);
                }
                if ($loanType->products()->exists()) {
                    return response()->json(['status' => 'error', 'message' => 'This loan type has products; switch it off instead.'], 422);
                }
                if ($loanType->isUsed()) {
                    return response()->json(['status' => 'error', 'message' => 'This loan type has been used; switch it off instead.'], 422);
                }
                $loanType->delete();
                $this->logActivity('DELETE', 'Loan type', "Deleted loan type: {$loanType->name}");

                return response()->json(['status' => 'success', 'message' => 'Loan type deleted successfully'], 200);
            });
        } catch (\Throwable $th) {
            return $this->failed('Failed to delete loan type', $th);
        }
    }

    public function toggleStatus(string $id)
    {
        try {
            $loanType = LoanType::find($id);
            if (! $loanType) {
                return response()->json(['status' => 'error', 'message' => 'Loan type not found'], 404);
            }

            $loanType->update(['is_active' => ! $loanType->is_active, 'updated_by' => auth('api')->id()]);
            $this->logActivity('TOGGLE_STATUS', 'Loan type', "Toggled loan type status: {$loanType->name}");

            return response()->json(['status' => 'success', 'message' => 'Loan type status updated successfully', 'data' => $loanType->only('id', 'is_active')], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to toggle loan type status', $th);
        }
    }

    public function getLoanTypeList(Request $request)
    {
        try {
            $loanTypes = LoanType::where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']);

            return response()->json(['status' => 'success', 'message' => 'Loan types retrieved successfully', 'data' => $loanTypes], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to retrieve loan types', $th);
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
