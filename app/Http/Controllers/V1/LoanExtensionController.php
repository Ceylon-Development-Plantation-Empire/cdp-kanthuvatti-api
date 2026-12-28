<?php

namespace App\Http\Controllers\V1;

use App\Exceptions\RuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\LoanExtensionRequest;
use App\Http\Requests\ReversePaymentRequest;
use App\Models\GroupLoan;
use App\Models\Loan;
use App\Models\LoanExtension;
use App\Services\ExtensionCycle;
use App\Services\ExtensionService;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class LoanExtensionController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Loan Index|Group Loan Index', only: ['queue']),
            new Middleware('permission:Loan Index', only: ['index']),
            new Middleware('permission:Group Loan Index', only: ['groupIndex']),
            new Middleware('permission:Loan Extension Request', only: ['preview', 'store', 'groupPreview', 'groupStore']),
            // The steps of the shared cycle, with its own permissions; approving also needs the level's permission.
            new Middleware('permission:Loan Review', only: ['review']),
            new Middleware('permission:Loan Extension Approve', only: ['approve']),
            new Middleware('permission:Loan Put On Hold', only: ['hold']),
            new Middleware('permission:Loan Reopen Request', only: ['reopenRequest']),
            new Middleware('permission:Loan Reopen Approve', only: ['reopenAccept', 'reopenRefuse']),
            new Middleware('permission:Loan Reject', only: ['reject']),
        ];
    }

    /**
     * Requests of every loan, newest first. There is no branch limit in this system: what is seen follows
     * the permission, single loans with Loan Index and shared group loans with Group Loan Index.
     */
    public function queue(Request $request)
    {
        return $this->answer('Failed to retrieve the extensions', function () use ($request) {
            $user = $request->user();
            $search = trim((string) $request->query('search'));
            $like = '%'.addcslashes($search, '%_\\').'%';
            $cycle = app(ExtensionCycle::class);
            $page = LoanExtension::query()
                ->with(['loan:id,loan_no,member_id,principal', 'loan.member:id,member_no,name_ta,name_en', 'groupLoan:id,group_loan_no', 'events.user'])
                ->when(! $user->can('Loan Index'), fn ($q) => $q->whereNotNull('group_loan_id'))
                ->when(! $user->can('Group Loan Index'), fn ($q) => $q->whereNull('group_loan_id'))
                ->when($request->filled('status'), fn ($q) => $q->where('status', (string) $request->query('status')))
                ->when($search !== '', fn ($q) => $q->where(fn ($any) => $any
                    ->whereHas('loan', fn ($loan) => $loan->where('loan_no', 'like', $like)
                        ->orWhereHas('member', fn ($member) => $member->where('name_ta', 'like', $like)->orWhere('name_en', 'like', $like)))
                    // The name the request was made with. JSON text compares by case, so both sides are lowered.
                    ->orWhereRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(plan_snapshot, '$.name'))) LIKE ?", [mb_strtolower($like)])))
                ->orderByDesc('id')
                ->paginate(max(1, min($request->integer('per_page', 20), 100)));
            $page->getCollection()->each(function (LoanExtension $extension) use ($cycle) {
                $extension->setAttribute('waiting_for', $cycle->summary($extension)['waiting_for']);
                $extension->unsetRelation('events')->makeHidden(['before_rows', 'after_rows']);
            });

            return $this->ok('Extensions retrieved successfully', $page);
        });
    }

    public function index(string $id)
    {
        return $this->answer('Failed to retrieve the extensions', function () use ($id) {
            $loan = Loan::find($id);

            return $loan ? $this->ok('Extensions retrieved successfully', $this->listed(LoanExtension::where('loan_id', $loan->id)))
                : $this->missing('Loan not found');
        });
    }

    public function groupIndex(string $id)
    {
        return $this->answer('Failed to retrieve the extensions', function () use ($id) {
            $groupLoan = GroupLoan::find($id);

            return $groupLoan ? $this->ok('Extensions retrieved successfully', $this->listed(LoanExtension::where('group_loan_id', $groupLoan->id)))
                : $this->missing('Group loan not found');
        });
    }

    public function preview(LoanExtensionRequest $request, string $id, ExtensionService $extensions)
    {
        return $this->answer('Failed to preview the extension', function () use ($request, $id, $extensions) {
            $loan = Loan::find($id);
            if (! $loan) {
                return $this->missing('Loan not found');
            }

            return $this->ok('Extension preview', [$this->shown($extensions->preview($loan, $request->validated()))]);
        });
    }

    public function groupPreview(LoanExtensionRequest $request, string $id, ExtensionService $extensions)
    {
        return $this->answer('Failed to preview the extension', function () use ($request, $id, $extensions) {
            $groupLoan = GroupLoan::find($id);
            if (! $groupLoan) {
                return $this->missing('Group loan not found');
            }

            return $this->ok('Extension preview', array_map(fn (array $p) => $this->shown($p), $extensions->previewGroup($groupLoan, $request->validated())));
        });
    }

    public function store(LoanExtensionRequest $request, string $id, ExtensionService $extensions)
    {
        return $this->answer('Failed to ask for the extension', function () use ($request, $id, $extensions) {
            $loan = Loan::find($id);
            if (! $loan) {
                return $this->missing('Loan not found');
            }
            $extension = $extensions->request($loan, $request->validated(), $request->user());
            $this->logActivity('EXTENSION_REQUESTED', 'Loan', "Extension asked for loan: {$loan->loan_no}", $request->validated());

            return $this->ok('Extension requested successfully', $extension, 201);
        });
    }

    public function groupStore(LoanExtensionRequest $request, string $id, ExtensionService $extensions)
    {
        return $this->answer('Failed to ask for the extension', function () use ($request, $id, $extensions) {
            $groupLoan = GroupLoan::find($id);
            if (! $groupLoan) {
                return $this->missing('Group loan not found');
            }
            $rows = $extensions->requestGroup($groupLoan, $request->validated(), $request->user());
            $this->logActivity('EXTENSION_REQUESTED', 'Group loan', "Extension asked for group loan: {$groupLoan->group_loan_no}", $request->validated());

            return $this->ok('Extension requested successfully', $rows, 201);
        });
    }

    // Each step takes one request by its id, or a whole group request by the group loan and its ref.

    public function review(Request $request, ExtensionService $extensions, string $id, ?string $ref = null)
    {
        return $this->step($request, $extensions, 'review', null, $id, $ref);
    }

    public function approve(Request $request, ExtensionService $extensions, string $id, ?string $ref = null)
    {
        return $this->step($request, $extensions, 'approve', null, $id, $ref);
    }

    public function hold(ReversePaymentRequest $request, ExtensionService $extensions, string $id, ?string $ref = null)
    {
        return $this->step($request, $extensions, 'hold', $request->validated('reason'), $id, $ref);
    }

    public function reopenRequest(ReversePaymentRequest $request, ExtensionService $extensions, string $id, ?string $ref = null)
    {
        return $this->step($request, $extensions, 'requestReopen', $request->validated('reason'), $id, $ref);
    }

    public function reopenAccept(ReversePaymentRequest $request, ExtensionService $extensions, string $id, ?string $ref = null)
    {
        return $this->step($request, $extensions, 'acceptReopen', $request->validated('reason'), $id, $ref);
    }

    public function reopenRefuse(ReversePaymentRequest $request, ExtensionService $extensions, string $id, ?string $ref = null)
    {
        return $this->step($request, $extensions, 'refuseReopen', $request->validated('reason'), $id, $ref);
    }

    public function reject(ReversePaymentRequest $request, ExtensionService $extensions, string $id, ?string $ref = null)
    {
        return $this->step($request, $extensions, 'reject', $request->validated('reason'), $id, $ref);
    }

    private function step(Request $request, ExtensionService $extensions, string $action, ?string $reason, string $id, ?string $ref)
    {
        return $this->answer('Failed to update the extension', function () use ($request, $extensions, $action, $reason, $id, $ref) {
            $rows = $ref === null
                ? LoanExtension::whereNull('group_ref')->whereKey($id)->get()
                : LoanExtension::where('group_loan_id', $id)->where('group_ref', $ref)->orderBy('loan_id')->get();
            if ($rows->isEmpty()) {
                return $this->missing('Extension request not found');
            }
            $done = $extensions->step($rows, $action, $request->user(), $reason);
            $what = $ref === null ? "loan: {$rows->first()->loan->loan_no}" : "group request: {$ref}";
            $this->logActivity('EXTENSION_'.strtoupper(Str::snake($action)), $ref === null ? 'Loan' : 'Group loan', "Extension {$action} for {$what}", ['reason' => $reason]);

            return $this->ok('Extension updated successfully', $ref === null ? $done->first() : $done);
        });
    }

    private function listed($query): Collection
    {
        $cycle = app(ExtensionCycle::class);

        return $query->with(['requester:id,name', 'decider:id,name', 'loan:id,loan_no,member_id,principal', 'loan.member:id,member_no,name_ta', 'events.user'])
            ->orderByDesc('id')->get()->each(function (LoanExtension $extension) use ($cycle) {
                foreach ($cycle->summary($extension) as $key => $value) {
                    $extension->setAttribute($key, $value);
                }
                $extension->setAttribute('history', $extension->events->map->present()->values());
                // A waiting request whose schedule no longer matches the loan can only be rejected.
                $extension->setAttribute('is_stale', $extension->open_marker && $this->stale($extension));
                $extension->unsetRelation('events');
            });
    }

    private function stale(LoanExtension $extension): bool
    {
        try {
            app(ExtensionService::class)->assertUnchanged($extension);

            return false;
        } catch (RuleException) {
            return true;
        }
    }

    private function shown(array $proposal): array
    {
        unset($proposal['schedule_hash']);

        return $proposal;
    }

    private function ok(string $message, mixed $data, int $status = 200)
    {
        return response()->json(['status' => 'success', 'message' => $message, 'data' => $data], $status);
    }

    private function missing(string $message)
    {
        return response()->json(['status' => 'error', 'message' => $message], 404);
    }

    private function answer(string $failure, \Closure $work)
    {
        try {
            return $work();
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => $failure,
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }
}
