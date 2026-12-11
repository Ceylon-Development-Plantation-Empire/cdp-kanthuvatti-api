<?php

namespace App\Services;

use App\Jobs\SendEscalationMail;
use App\Models\ApprovalLevel;
use App\Models\Loan;
use App\Models\NotificationDelivery;
use App\Models\NotificationRule;
use App\Models\User;
use App\Notifications\Escalation;
use App\Services\Access\AccessContext;
use App\Services\Access\BranchScope;
use App\Services\Settings\SettingResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rules are data: which event, after how many working days, how often again, and who hears of it.
 * A "record" is [key, branch_id, owner_id, since, days_allowed, permission, subject].
 */
class EscalationService
{
    public const EVENTS = ['COLLECTION_NOT_ENTERED', 'COLLECTION_NOT_VERIFIED', 'APPROVAL_WAITING', 'SIGNED_COPY_WAITING', 'BACKUP_FAILED'];

    public function __construct(
        private WorkingDays $workingDays,
        private SettingResolver $settings,
        private ApprovalService $approvals,
        private BranchScope $scope,
    ) {}

    /** Everything overdue right now, by rule. */
    public function pending(): Collection
    {
        return AccessContext::runAsSystem(fn () => NotificationRule::with('recipients')->where('is_active', true)->get()
            ->flatMap(fn (NotificationRule $rule) => collect($this->records($rule))
                ->filter(fn (array $r) => $this->workingDays->between($r['since'], today(), $r['branch_id']) > $r['days_allowed'] + $rule->offset_working_days)
                ->map(fn (array $r) => ['rule' => $rule] + $r))
            ->values());
    }

    /** @return int number of deliveries made */
    public function run(): int
    {
        return $this->pending()->sum(fn (array $r) => $this->deliver($r['rule'], $r));
    }

    /** For events that happen at a moment, such as a failed backup. */
    public function fire(string $event, string $recordKey, string $subject): int
    {
        return AccessContext::runAsSystem(fn () => NotificationRule::with('recipients')->where(['event_key' => $event, 'is_active' => true])->get()
            ->sum(fn (NotificationRule $rule) => $this->deliver($rule, ['key' => $recordKey, 'branch_id' => null, 'owner_id' => null, 'permission' => null, 'subject' => $subject])));
    }

    private function deliver(NotificationRule $rule, array $record): int
    {
        [$users, $emails] = $this->recipients($rule, $record);
        $sent = 0;

        foreach ($users as $user) {
            if ($this->due($rule, $record, 'database', "user:{$user->id}")) {
                $user->notify(new Escalation($rule->event_key, $rule->name, $record['subject'], $record['key']));
                $this->log($rule, $record, 'database', "user:{$user->id}", 'sent');
                $sent++;
            }
            if ($user->email) {
                $emails[] = $user->email;
            }
        }
        foreach (array_unique(array_map('strtolower', $emails)) as $email) {
            if ($this->due($rule, $record, 'mail', $email)) {
                $delivery = $this->log($rule, $record, 'mail', $email, 'queued');
                SendEscalationMail::dispatch($delivery->id, $rule->name, $record['subject']);
                $sent++;
            }
        }

        return $sent;
    }

    /** @return array{0: Collection<int, User>, 1: list<string>} */
    private function recipients(NotificationRule $rule, array $record): array
    {
        $users = collect();
        $emails = [];
        $owner = $record['owner_id'] ? User::find($record['owner_id']) : null;

        foreach ($rule->recipients as $recipient) {
            $value = $recipient->value;
            match ($recipient->recipient_type) {
                'permission' => $users = $users->concat($this->inBranch($this->holders($value ?: $record['permission']), $record['branch_id'])),
                'role' => $users = $users->concat($this->inBranch(User::whereHas('roles', fn ($q) => $q->where('name', $value))->get(), $record['branch_id'])),
                'user' => $users->push(User::find((int) $value)),
                'record_owner' => $users->push($owner),
                // Of a named user when one is given, otherwise of the record's owner.
                'reporting_manager_of' => $users->push(User::find(($value ? User::find((int) $value) : $owner)?->reporting_manager_id)),
                'email' => $emails[] = $value,
                default => null,
            };
        }

        return [$users->filter(fn (?User $u) => $u && $u->is_active)->unique('id')->values(), array_values(array_filter($emails))];
    }

    private function holders(?string $permission): Collection
    {
        if (! $permission) {
            return collect();
        }

        return User::whereHas('permissions', fn ($q) => $q->where('name', $permission))
            ->orWhereHas('roles.permissions', fn ($q) => $q->where('name', $permission))->get();
    }

    private function inBranch(Collection $users, ?int $branchId): Collection
    {
        return $branchId === null ? $users : $users->filter(fn (User $u) => in_array($branchId, $this->scope->ids($u), true));
    }

    /** Not sent before, or its repeat interval has passed. A failed attempt is tried again. */
    private function due(NotificationRule $rule, array $record, string $channel, string $recipient): bool
    {
        $last = NotificationDelivery::where(['rule_id' => $rule->id, 'record_key' => $record['key'], 'channel' => $channel, 'recipient' => $recipient])
            ->whereIn('status', ['queued', 'sent'])->latest('id')->first();

        if (! $last) {
            return true;
        }

        return $rule->repeat_working_days !== null
            && $this->workingDays->between($last->created_at, today(), $record['branch_id']) >= max(1, $rule->repeat_working_days);
    }

    private function log(NotificationRule $rule, array $record, string $channel, string $recipient, string $status): NotificationDelivery
    {
        return NotificationDelivery::create([
            'rule_id' => $rule->id, 'event_key' => $rule->event_key, 'record_key' => $record['key'], 'channel' => $channel,
            'recipient' => $recipient, 'status' => $status, 'sent_at' => $status === 'sent' ? now() : null,
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function records(NotificationRule $rule): array
    {
        return match ($rule->event_key) {
            'COLLECTION_NOT_ENTERED' => $this->notEntered(),
            'COLLECTION_NOT_VERIFIED' => DB::table('collection_sheets')->where('status', 'submitted')->get()
                ->map(fn ($s) => $this->record("sheet:{$s->id}", $s->branch_id, $s->entered_by, $s->entered_at, $s->sheet_no))->all(),
            'APPROVAL_WAITING' => $this->waitingApprovals(),
            'SIGNED_COPY_WAITING' => DB::table('signed_copy_uploads as u')->join('generated_documents as d', 'd.id', '=', 'u.generated_document_id')
                ->where('u.review_status', 'pending')->get(['u.id', 'd.branch_id', 'u.uploaded_by', 'u.uploaded_at', 'd.document_no'])
                ->map(fn ($u) => $this->record("signed:{$u->id}", $u->branch_id, $u->uploaded_by, $u->uploaded_at, $u->document_no))->all(),
            default => [],
        };
    }

    private function record(string $key, mixed $branchId, mixed $ownerId, mixed $since, string $subject, int $allowed = 0, ?string $permission = null): array
    {
        return [
            'key' => $key, 'branch_id' => $branchId ? (int) $branchId : null, 'owner_id' => $ownerId, 'since' => Carbon::parse($since),
            'days_allowed' => $allowed, 'permission' => $permission, 'subject' => $subject,
        ];
    }

    /** Centres that had money due on a day and have no entered sheet for that week. */
    private function notEntered(): array
    {
        $from = today()->subDays($this->settings->get('notifications.lookback_days'))->toDateString();
        $due = DB::table('loan_installments as i')->join('loans as l', 'l.id', '=', 'i.loan_id')->join('centres as c', 'c.id', '=', 'l.centre_id')
            ->where('l.status', 'disbursed')->where('i.status', '!=', 'paid')
            ->whereDate('i.due_date', '>=', $from)->whereDate('i.due_date', '<', today())
            ->distinct()->get(['c.id', 'c.name', 'c.branch_id', 'c.field_officer_user_id', 'i.due_date']);

        return $due->reject(fn ($row) => DB::table('collection_sheets')->where('centre_id', $row->id)->where('status', '!=', 'draft')
            ->whereDate('collection_date', '>=', substr($row->due_date, 0, 10))
            ->whereDate('collection_date', '<=', Carbon::parse($row->due_date)->addDays(6))->exists())
            ->map(fn ($row) => $this->record(
                "centre:{$row->id}:".substr($row->due_date, 0, 10), $row->branch_id, $row->field_officer_user_id, $row->due_date,
                "{$row->name} · ".Carbon::parse($row->due_date)->format('d-m-Y'),
                (int) $this->settings->get('collection.entry_window_working_days', ['branch_id' => $row->branch_id]),
            ))->values()->all();
    }

    private function waitingApprovals(): array
    {
        return Loan::where('status', 'in_approval')->get()->map(function (Loan $loan) {
            $level = $this->approvals->next($loan);
            if (! $level instanceof ApprovalLevel) {
                return null;
            }
            $since = DB::table('loan_status_history')->where('loan_id', $loan->id)->max('changed_at');

            return $this->record("loan:{$loan->id}:{$level->level_no}", $loan->branch_id, $loan->created_by, $since, "{$loan->loan_no} · {$level->name}", $level->target_days, $level->permission_name);
        })->filter()->values()->all();
    }
}
