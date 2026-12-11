<?php

namespace App\Services;

use App\Models\GeneratedDocument;
use App\Models\Loan;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Who did what to a loan and how long it waited. Information only: nothing here acts on its own. */
class LoanTimeline
{
    public function __construct(private ApprovalService $approvals, private WorkingDays $workingDays) {}

    /** @return array{stages: list<array<string, mixed>>, waiting: ?array<string, mixed>} */
    public function for(Loan $loan): array
    {
        $events = [['created', $loan->created_at, $loan->created_by, null]];

        $documents = GeneratedDocument::where(['documentable_type' => Loan::class, 'documentable_id' => $loan->id])->orderBy('id')->get();
        foreach ($documents as $d) {
            $events[] = ['form_printed', $d->generated_at, $d->generated_by, $d->document_no];
        }
        foreach (DB::table('signed_copy_uploads')->whereIn('generated_document_id', $documents->modelKeys())->orderBy('id')->get() as $u) {
            $events[] = ['signed_copy_uploaded', $u->uploaded_at, $u->uploaded_by, null];
            if ($u->reviewed_at) {
                $events[] = ["signed_copy_{$u->review_status}", $u->reviewed_at, $u->reviewed_by, $u->review_remarks];
            }
        }
        foreach ($loan->approvals()->get() as $a) {
            $events[] = ["level_{$a->level}_{$a->decision}", $a->decided_at, $a->approver_user_id, $a->remarks];
        }
        $names = ['in_approval' => 'submitted', 'approved' => 'approved', 'disbursed' => 'disbursed', 'closed' => 'closed', 'rejected' => 'rejected', 'cancelled' => 'cancelled'];
        foreach (DB::table('loan_status_history')->where('loan_id', $loan->id)->orderBy('id')->get() as $h) {
            $stage = match (true) {
                $h->from_status === 'in_approval' && $h->to_status === 'draft' => 'sent_back',
                $h->from_status === $h->to_status => null,
                default => $names[$h->to_status] ?? null,
            };
            if ($stage) {
                $events[] = [$stage, $h->changed_at, $h->changed_by, $h->reason];
            }
        }

        // usort keeps the order above for events in the same second.
        usort($events, fn (array $a, array $b) => Carbon::parse($a[1]) <=> Carbon::parse($b[1]));
        $users = User::whereIn('id', array_column($events, 2))->pluck('name', 'id');
        $previous = null;
        $stages = [];
        foreach ($events as [$stage, $at, $by, $remarks]) {
            $at = Carbon::parse($at);
            $stages[] = [
                'stage' => $stage, 'at' => $at->toIso8601String(), 'by' => $users[$by] ?? null, 'remarks' => $remarks,
                'elapsed_seconds' => $previous ? (int) $previous->diffInSeconds($at) : 0,
            ];
            $previous = $at;
        }

        return ['stages' => $stages, 'waiting' => $this->waiting($loan)];
    }

    /** @return array{level_no:int, level:string, since:string, days:int, target_days:int, over_target:bool}|null */
    public function waiting(Loan $loan): ?array
    {
        $level = $loan->status === 'in_approval' ? $this->approvals->next($loan) : null;
        if (! $level) {
            return null;
        }
        // Since submission or the previous approval, whichever came last.
        $since = Carbon::parse(DB::table('loan_status_history')->where('loan_id', $loan->id)->max('changed_at'));
        $days = $this->workingDays->between($since, today(), (int) $loan->branch_id);

        return [
            'level_no' => $level->level_no, 'level' => $level->name, 'since' => $since->toIso8601String(),
            'days' => $days, 'target_days' => $level->target_days, 'over_target' => $days > $level->target_days,
        ];
    }
}
