<?php

namespace App\Http\Controllers\V1;

use App\Exceptions\RuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\SyncPlanDocumentsRequest;
use App\Models\DocumentType;
use App\Models\RepaymentPlan;
use App\Models\RepaymentPlanDocumentType;
use App\Traits\ActivityLogTrait;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

/** Which loan documents a repayment plan asks for, and whether each is required or optional. */
class RepaymentPlanDocumentController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Repayment Plan Index', only: ['show']),
            new Middleware('permission:Repayment Plan Update', only: ['sync']),
        ];
    }

    /** Every active type collected on loans, with the plan's choice (null = not asked for). */
    public function show(string $id)
    {
        try {
            $plan = RepaymentPlan::with('documentRules')->find($id);
            if (! $plan) {
                return response()->json(['status' => 'error', 'message' => 'Repayment plan not found'], 404);
            }
            $rules = $plan->documentRules->keyBy('document_type_id');
            $data = DocumentType::active()->whereIn('applies_to', ['loan', 'both'])->orderBy('document_name')->get()
                ->map(fn (DocumentType $type) => [
                    'document_type_id' => $type->id, 'document_name' => $type->document_name, 'slug' => $type->slug,
                    'requirement' => $rules->get($type->id)?->requirement,
                ]);

            return response()->json(['status' => 'success', 'message' => 'Plan documents retrieved successfully', 'data' => $data], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to retrieve plan documents', $th);
        }
    }

    /** Replaces the plan's list. A type that is not in the body is no longer asked for. */
    public function sync(SyncPlanDocumentsRequest $request, string $id)
    {
        try {
            $plan = RepaymentPlan::find($id);
            if (! $plan) {
                return response()->json(['status' => 'error', 'message' => 'Repayment plan not found'], 404);
            }
            DB::transaction(function () use ($plan, $request) {
                $plan = RepaymentPlan::lockForUpdate()->findOrFail($plan->id);
                if ($plan->status !== RepaymentPlan::DRAFT) {
                    throw new RuleException(RepaymentPlanDocumentType::LOCKED, 'documents');
                }
                // One by one, so the model guard sees each.
                $plan->documentRules->each->delete();
                foreach ($request->validated('documents') as $row) {
                    $plan->documentRules()->create(['document_type_id' => $row['document_type_id'], 'requirement' => $row['requirement']]);
                }
            });
            $this->logActivity('UPDATE', 'Repayment plan', "Loan documents set for plan: {$plan->code}", ['repayment_plan_id' => $plan->id]);

            return $this->show($id);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return $this->failed('Failed to save plan documents', $th);
        }
    }

    private function failed(string $message, \Throwable $th)
    {
        return response()->json(['status' => 'error', 'message' => $message, 'error' => config('app.debug') ? $th->getMessage() : 'Internal server error'], 500);
    }
}
