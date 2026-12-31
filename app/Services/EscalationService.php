<?php

namespace App\Services;

use App\Models\ApprovalLevel;
use App\Models\CollectionSheet;
use App\Models\GeneratedDocument;
use App\Models\Loan;
use App\Models\Member;
use App\Models\NotificationRule;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\EscalationNotification;
use App\Support\WorkingDays;
use App\Support\Status;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rules are data: which event, after how many working days, how often again, and who hears of it.
 * A waiting record is [key, since (Y-m-d), days allowed, owner id, default permission, subject].
 */
class EscalationService
{
    public function __construct(
        private readonly MemberCycle $members,
        private readonly LoanCycle $loans,
        private readonly Notifier $notifier,
    ) {}

    /** @return int how many deliveries were made */
    public function run(): int
    {
        $today = Backdate::today();
        $records = [];
        $sent = 0;
        foreach (NotificationRule::where('is_active', true)->whereIn('event_key', NotificationRule::TIMED)->with('permission')->get() as $rule) {
            foreach ($records[$rule->event_key] ??= $this->waiting($rule->event_key) as $record) {
                // A due reminder looks ahead: offset working days before the day. Everything else looks back.
                $late = $rule->event_key === 'installment_due'
                    ? WorkingDays::between($today, $record['since']) <= $rule->offset_working_days
                    : WorkingDays::between($record['since'], $today) > $record['allowed'] + $rule->offset_working_days;
                if ($late) {
                    $sent += $this->deliver($rule, $record);
                }
            }
        }

        return $sent;
    }

    private function deliver(NotificationRule $rule, array $record): int
    {
        $targets = isset($record['member']) && $rule->recipient_type === 'record_owner'
            ? $this->borrowerAndStaff($record)
            : $this->notifier->targets($rule, $record['owner'], $record['permission']);

        return $this->notifier->send(
            $rule, $record['key'], $record['message'] ?? "{$rule->name}: {$record['subject']}", $targets,
            fn () => new EscalationNotification($rule->event_key, $rule->name, $record['subject'], $record['key']),
        );
    }

    /** An instalment's owner is its borrower, reached by SMS, and the staff who follow them, told in the app. */
    private function borrowerAndStaff(array $record): array
    {
        $targets = [['ref' => "member:{$record['member']}", 'user' => null, 'phone' => $record['phone'], 'email' => null]];
        if ($user = User::find($record['owner'])) {
            $targets[] = ['ref' => "user:{$user->id}", 'user' => $user->is_active ? $user : null, 'phone' => null, 'email' => null];
        }

        return $targets;
    }

    /** @return list<array{key: string, since: string, allowed: int, owner: ?int, permission: ?string, subject: string}> */
    private function waiting(string $event): array
    {
        return match ($event) {
            'collection_not_entered' => $this->notEntered(),
            'collection_not_verified' => CollectionSheet::where('status', 'submitted')->get()
                ->map(fn (CollectionSheet $s) => $this->record("sheet:{$s->id}", $s->submitted_at, $s->collected_by, 'Collection Verify', $s->sheet_no))->all(),
            'approval_waiting' => $this->waitingApprovals(),
            'installment_due' => $this->installmentsDue(),
            'installment_overdue' => $this->installmentsOverdue(),
            'signed_copy_waiting' => GeneratedDocument::where('signed_status', 'uploaded')->get()
                ->map(fn (GeneratedDocument $d) => $this->record("document:{$d->id}", $d->signed_uploaded_at, $d->signed_uploaded_by, 'Signed Copy Verify', $d->document_no))->all(),
            default => [],
        };
    }

    private function record(string $key, mixed $since, ?int $owner, ?string $permission, string $subject, int $allowed = 0): array
    {
        return [
            'key' => $key, 'since' => Carbon::parse($since)->timezone('Asia/Kolkata')->toDateString(), 'allowed' => $allowed,
            'owner' => $owner, 'permission' => $permission, 'subject' => $subject,
        ];
    }

    /** Centres that had money due on a day and have no entered sheet for that week. */
    private function notEntered(): array
    {
        $today = Carbon::parse(Backdate::today());
        $due = DB::table('loan_installments as i')->join('loans as l', 'l.id', '=', 'i.loan_id')
            ->join('member_groups as g', 'g.id', '=', 'l.member_group_id')->join('centres as c', 'c.id', '=', 'g.centre_id')
            ->leftJoin('users as u', 'u.employee_id', '=', 'c.field_officer_id')
            ->where('l.status', Status::DISBURSED)->whereIn('i.status', ['due', 'partial'])
            ->where('i.due_date', '>=', $today->copy()->subDays((int) Setting::get('notifications.lookback_days'))->toDateString())
            ->where('i.due_date', '<', $today->toDateString())
            ->distinct()->get(['c.id', 'c.name', 'c.branch_id', 'u.id as officer', 'i.due_date']);

        return $due->reject(fn ($row) => CollectionSheet::where('centre_id', $row->id)->where('status', '!=', Status::DRAFT)
            ->whereBetween('collection_date', [$row->due_date, Carbon::parse($row->due_date)->addDays(6)->toDateString()])->exists())
            ->map(fn ($row) => [
                'key' => "centre:{$row->id}:{$row->due_date}", 'since' => $row->due_date,
                'allowed' => (int) Setting::get('collection.entry_window_working_days', $row->branch_id),
                'owner' => $row->officer, 'permission' => 'Collection Create',
                'subject' => "{$row->name} · ".Carbon::parse($row->due_date)->format('d-m-Y'),
            ])->values()->all();
    }

    /** Unpaid instalments falling due from today. The rule's offset is how many working days before. */
    private function installmentsDue(): array
    {
        return $this->unpaid()->where('i.due_date', '>=', Backdate::today())
            ->where('i.due_date', '<=', Carbon::parse(Backdate::today())->addDays(31)->toDateString())->get()
            ->map(fn (object $row) => $this->reminder("installment:{$row->id}", $row, $row->due_date, $row->amount, 'due'))->all();
    }

    /** One reminder for a loan, however many weeks it is behind. */
    private function installmentsOverdue(): array
    {
        return $this->unpaid()->where('i.due_date', '<', Backdate::today())->orderBy('i.due_date')->get()->groupBy('loan_id')
            ->map(fn (Collection $rows) => $this->reminder(
                "loan:{$rows->first()->loan_id}:overdue", $rows->first(), $rows->first()->due_date,
                (string) $rows->reduce(fn ($sum, object $row) => $sum->plus($row->amount), PaymentService::money(0)), 'overdue',
            ))->values()->all();
    }

    private function unpaid(): Builder
    {
        return DB::table('loan_installments as i')->join('loans as l', 'l.id', '=', 'i.loan_id')
            ->join('members as m', 'm.id', '=', 'l.member_id')->join('member_groups as g', 'g.id', '=', 'l.member_group_id')
            ->join('centres as c', 'c.id', '=', 'g.centre_id')->leftJoin('users as u', 'u.employee_id', '=', 'c.field_officer_id')
            ->where('l.status', Status::DISBURSED)->whereIn('i.status', ['due', 'partial'])
            ->select(['i.id', 'i.loan_id', 'i.due_date', 'l.loan_no', 'm.id as member_id', 'm.mobile1'])
            ->selectRaw('COALESCE(u.id, l.created_by) as officer')
            ->selectRaw('i.principal_due + i.interest_due + i.fee_due - i.principal_paid - i.interest_paid - i.fee_paid as amount');
    }

    private function reminder(string $key, object $row, string $date, mixed $amount, string $kind): array
    {
        $values = ['loan' => $row->loan_no, 'amount' => (string) PaymentService::money($amount), 'date' => Carbon::parse($date)->format('d-m-Y')];

        return [
            'key' => $key, 'since' => $date, 'allowed' => 0, 'owner' => (int) $row->officer, 'permission' => null,
            'subject' => "{$values['loan']} · {$values['amount']} · {$values['date']}",
            // Members read Tamil.
            'message' => __("reminders.{$kind}", $values, 'ta'), 'member' => $row->member_id, 'phone' => $row->mobile1,
        ];
    }

    /** Members and loans sitting at an approval level for longer than its target. */
    private function waitingApprovals(): array
    {
        $records = [];
        foreach ([[$this->members, Member::class, 'member', 'member_no'], [$this->loans, Loan::class, 'loan', 'loan_no']] as [$cycle, $model, $type, $number]) {
            $levels = ApprovalLevel::where('applies_to', $type)->with('permission')->get()->keyBy('permission.name');
            foreach ($model::where('status', 'in_approval')->with('events')->get() as $record) {
                $stage = $cycle->summary($record);
                if (! $level = $levels->get($stage['waiting_for'])) {
                    continue;
                }
                $records[] = $this->record(
                    "{$type}:{$record->id}:{$level->level_no}", $stage['stage_since'], $record->events->firstWhere('event', 'created')?->user_id,
                    $stage['waiting_for'], "{$record->{$number}} · {$level->name}", (int) $level->target_days,
                );
            }
        }

        return $records;
    }
}
