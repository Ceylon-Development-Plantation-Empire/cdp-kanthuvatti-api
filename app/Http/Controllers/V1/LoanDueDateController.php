<?php

namespace App\Http\Controllers\V1;

use App\Exceptions\RuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\PreviewDueDatesRequest;
use App\Http\Requests\SaveDueDatesRequest;
use App\Models\GroupLoan;
use App\Models\Loan;
use App\Models\LoanDueDateChange;
use App\Services\LoanSchedule;
use App\Traits\ActivityLogTrait;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Collection;

class LoanDueDateController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        $any = 'Set Automatic Loan Schedule|Set Manual Loan Schedule|Update Loan Due Dates';

        return [
            new Middleware('permission:Set Automatic Loan Schedule|Update Loan Due Dates', only: ['preview']),
            new Middleware('permission:Loan Index', only: ['show', 'update']),
            new Middleware('permission:Group Loan Index', only: ['showGroup', 'updateGroup']),
            new Middleware("permission:{$any}", only: ['update', 'updateGroup']),
        ];
    }

    public function preview(PreviewDueDatesRequest $request, LoanSchedule $schedule)
    {
        $data = $request->validated();

        return response()->json(['status' => 'success', 'message' => 'Due dates calculated successfully', 'data' => [
            'due_dates' => $schedule->generate($data['frequency'], $data['first_due_date'], (int) $data['count']),
        ]], 200);
    }

    public function show(string $id, LoanSchedule $schedule)
    {
        $loan = Loan::find($id);
        if (! $loan) {
            return response()->json(['status' => 'error', 'message' => 'Loan not found'], 404);
        }

        return $this->respond('Due dates retrieved successfully', collect([$loan]), $schedule);
    }

    public function showGroup(string $id, LoanSchedule $schedule)
    {
        $groupLoan = GroupLoan::find($id);
        if (! $groupLoan) {
            return response()->json(['status' => 'error', 'message' => 'Group loan not found'], 404);
        }

        return $this->respond('Due dates retrieved successfully', $schedule->members($groupLoan), $schedule);
    }

    public function update(SaveDueDatesRequest $request, string $id, LoanSchedule $schedule)
    {
        try {
            $loan = Loan::find($id);
            if (! $loan) {
                return response()->json(['status' => 'error', 'message' => 'Loan not found'], 404);
            }
            if ($loan->group_loan_id) {
                throw new RuleException('This loan is part of a group loan: act on the group loan.');
            }
            $schedule->save($loan, $request->validated(), $request->user());
            $this->logActivity('DUE_DATES', 'Loan', "Saved due dates: {$loan->loan_no}", $request->validated());

            return $this->respond('Due dates saved successfully', collect([$loan->fresh()]), $schedule);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to save the due dates',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function updateGroup(SaveDueDatesRequest $request, string $id, LoanSchedule $schedule)
    {
        try {
            $groupLoan = GroupLoan::find($id);
            if (! $groupLoan) {
                return response()->json(['status' => 'error', 'message' => 'Group loan not found'], 404);
            }
            $schedule->saveGroup($groupLoan, $request->validated(), $request->user());
            $this->logActivity('DUE_DATES', 'Group loan', "Saved due dates: {$groupLoan->group_loan_no}", $request->validated());

            return $this->respond('Due dates saved successfully', $schedule->members($groupLoan), $schedule);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to save the due dates',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * The common schedule of the loans (one loan, or the member loans of a group), with its history.
     *
     * @param  Collection<int, Loan>  $loans
     */
    private function respond(string $message, Collection $loans, LoanSchedule $schedule)
    {
        $first = $loans->first();
        $rows = [];
        $paidOut = $first?->installments()->exists() ?? false;
        if ($paidOut) {
            $lines = $loans->map(fn (Loan $loan) => $loan->installments()->get()->keyBy('installment_no'));
            foreach ($lines->first() as $no => $row) {
                $rows[] = [
                    'installment_no' => $no, 'due_date' => $row->due_date->toDateString(),
                    'editable' => $loans->every(fn (Loan $loan) => $loan->status === 'disbursed')
                        && $lines->every(fn (Collection $of) => $of->has($no) && $schedule->untouched($of[$no])),
                ];
            }
        } elseif ($first) {
            foreach ($first->terms_snapshot['rows'] as $i => $row) {
                $rows[] = ['installment_no' => $row['installment_no'], 'due_date' => $first->planned_due_dates[$i] ?? null, 'editable' => true];
            }
        }
        $history = $first ? LoanDueDateChange::with('user:id,name')->where('loan_id', $first->id)->orderByDesc('id')->get() : collect();

        return response()->json(['status' => 'success', 'message' => $message, 'data' => [
            'disbursed' => $paidOut,
            'has_schedule' => $paidOut || $first?->planned_due_dates !== null,
            'method' => $first?->schedule_method,
            'frequency' => $first?->terms_snapshot['plan']['frequency'],
            'rows' => $rows,
            'history' => $history->map(fn (LoanDueDateChange $change) => [
                'installment_no' => $change->installment_no,
                'old_date' => $change->old_date?->toDateString(),
                'new_date' => $change->new_date->toDateString(),
                'reason' => $change->reason,
                'user_name' => $change->user?->name,
                'changed_at' => $change->created_at->toIso8601String(),
            ])->values(),
        ]], 200);
    }
}
