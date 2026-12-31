<?php

namespace App\Services;

use App\Exceptions\RuleException;
use App\Models\ApprovalLevel;
use App\Models\Setting;
use App\Models\User;
use App\Support\Status;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The approval cycle of spec section 5A, the same for members and loans. A status only changes here,
 * and always together with an event row naming who did it.
 *
 * Who may do a step is decided by permissions alone. A different-user check runs only while the
 * setting workflow.separate_users is switched on (it is off by default).
 */
abstract class ApprovalCycle
{

    /** Switched off by the group loan, which tells people once for all its loans. */
    public bool $notifications = true;

    /** "Member" or "Loan": the start of every permission name. */
    abstract protected function label(): string;

    /** The class of record this cycle moves. */
    abstract protected function model(): string;

    /** The status after the last approval level. */
    abstract protected function approvedStatus(): string;

    /** What must be in place before a step. */
    abstract protected function requirements(Model $record, string $step): void;

    public function submit(Model $record, User $user): Model
    {
        return $this->step($record, function (Model $record) use ($user) {
            $this->expect($record, [Status::FORMING], 'submitted');
            $this->requirements($record, 'submit');
            $this->record($record, 'submitted', Status::REVIEW, $user);

            return $this->label().' ready for review';
        }, $user);
    }

    public function review(Model $record, User $user): Model
    {
        return $this->step($record, function (Model $record) use ($user) {
            $this->expect($record, [Status::REVIEW], 'reviewed');
            $this->separate($user, $this->makers($record), 'The person who entered a record cannot review it.');
            $this->requirements($record, 'review');
            $this->record($record, 'reviewed', Status::IN_APPROVAL, $user);

            return $this->label().' waiting for approval';
        }, $user);
    }

    public function approve(Model $record, User $user, array $extra = []): Model
    {
        return $this->step($record, function (Model $record) use ($user, $extra) {
            $this->expect($record, [Status::IN_APPROVAL], 'approved');
            $level = $this->nextLevel($record) ?? throw new RuleException('No approval level applies to this record.');
            if (! $user->can($level->permission->name)) {
                throw new RuleException("Approval level {$level->level_no} needs the permission {$level->permission->name}.", null, 403);
            }
            $earlier = $record->events()->whereIn('event', ['reviewed', 'approved'])->pluck('user_id');
            $this->separate($user, $this->makers($record)->merge($earlier), 'Each step needs a different person.');
            $this->requirements($record, 'approve');

            $last = ! $this->levels($record)->where('level_no', '>', $level->level_no)->exists();
            $this->record($record, 'approved', $last ? $this->approvedStatus() : Status::IN_APPROVAL, $user, null, $level->level_no, $extra);

            return $last
                ? $this->label().' approved'
                : $this->label().' waiting for approval';
        }, $user);
    }

    public function hold(Model $record, User $user, string $reason): Model
    {
        return $this->step($record, function (Model $record) use ($user, $reason) {
            $this->expect($record, Status::HOLDABLE, 'put on hold');
            // An active member is past the cycle; "approved" only means waiting for loans.
            $this->record($record, 'put_on_hold', Status::ON_HOLD, $user, $reason, $this->approvals($record)->max('level_no'));

            return $this->label().' put on hold';
        }, $user);
    }

    public function requestReopen(Model $record, User $user, string $reason): Model
    {
        return $this->step($record, function (Model $record) use ($user, $reason) {
            $this->expect($record, [Status::ON_HOLD], 'reopened');
            $this->requireWindow($record);
            if ($this->pendingRequest($record)) {
                throw new RuleException('A reopen request is already waiting.');
            }
            $this->record($record, 'reopen_requested', Status::ON_HOLD, $user, $reason);

            return $this->label().' reopen requested';
        }, $user);
    }

    public function acceptReopen(Model $record, User $user, string $reason): Model
    {
        return $this->step($record, function (Model $record) use ($user, $reason) {
            $this->expect($record, [Status::ON_HOLD], 'reopened');
            $request = $this->pendingRequest($record) ?? throw new RuleException('There is no reopen request to accept.');
            $this->separate($user, collect([$request->user_id]), 'You cannot accept your own reopen request.');
            $this->requireWindow($record);
            $this->record($record, 'reopen_accepted', $this->holdOf($record)->from_status, $user, $reason);

            return $this->label().' reopened';
        }, $user);
    }

    public function refuseReopen(Model $record, User $user, string $reason): Model
    {
        return $this->step($record, function (Model $record) use ($user, $reason) {
            $this->expect($record, [Status::ON_HOLD], 'refused');
            if (! $this->pendingRequest($record)) {
                throw new RuleException('There is no reopen request to refuse.');
            }
            $this->record($record, 'reopen_refused', Status::ON_HOLD, $user, $reason);

            return $this->label().' reopen refused';
        }, $user);
    }

    public function reject(Model $record, User $user, string $reason): Model
    {
        return $this->step($record, function (Model $record) use ($user, $reason) {
            $this->expect($record, [...Status::HOLDABLE, Status::ON_HOLD], 'rejected');
            $this->record($record, 'rejected', Status::REJECTED, $user, $reason, $this->approvals($record)->max('level_no'));

            return $this->label().' rejected';
        }, $user);
    }

    /** Holds left past the reopen window become rejected, by "System". Returns how many. */
    public function autoReject(): int
    {
        if (! Setting::get('workflow.auto_reject_after_window')) {
            return 0;
        }
        $model = $this->model();

        return $model::where('status', Status::ON_HOLD)->get()
            ->filter(fn (Model $record) => $this->windowPassed($record))
            ->each(fn (Model $record) => $this->autoRejectOne($model, $record->id))->count();
    }

    private function autoRejectOne(string $model, int $id): void
    {
        $rejected = DB::transaction(function () use ($model, $id) {
            $locked = $model::lockForUpdate()->find($id);
            if ($locked?->status !== Status::ON_HOLD) {
                return null;
            }
            $this->record($locked, 'auto_rejected', Status::REJECTED, null, 'Not reopened in time', $this->approvals($locked)->max('level_no'));

            return $locked;
        });
        if ($rejected) {
            $this->notify($rejected, null, $this->label().' rejected automatically');
        }
    }

    /** Where a record stands, for index and show. Load events.user first to avoid extra queries. */
    public function summary(Model $record): array
    {
        $events = $record->events;
        $stage = $events->last(fn (Model $e) => $e->from_status !== $e->to_status || $e->event === 'approved');
        $last = $events->last();

        return [
            'current_stage' => $record->status,
            'stage_since' => $stage?->occurred_at->toIso8601String(),
            'last_action' => $last ? [
                'event' => $last->event,
                'user_name' => $last->user_id ? $last->user?->name : 'System',
                'occurred_at' => $last->occurred_at->toIso8601String(),
            ] : null,
            'waiting_for' => match ($record->status) {
                Status::FORMING => $this->label().' Submit',
                Status::REVIEW => $this->label().' Review',
                Status::IN_APPROVAL => $this->nextLevel($record)?->permission->name,
                Status::ON_HOLD => $this->label().($this->pendingRequest($record) ? ' Reopen Approve' : ' Reopen Request'),
                default => null,
            },
        ];
    }

    /** The active levels that apply to this record; loans narrow them by amount. */
    protected function levels(Model $record): Builder
    {
        return ApprovalLevel::where('applies_to', strtolower($this->label()))->where('is_active', true);
    }

    protected function nextLevel(Model $record): ?ApprovalLevel
    {
        return $this->levels($record)->with('permission')
            ->where('level_no', '>', (int) $this->approvals($record)->max('level_no'))
            ->orderBy('level_no')->first();
    }

    /** @param  \Closure(Model): string  $work  returns the title of the notice */
    protected function step(Model $record, \Closure $work, User $user): Model
    {
        [$record, $title] = DB::transaction(function () use ($record, $work) {
            $locked = $this->model()::lockForUpdate()->findOrFail($record->id);

            return [$locked, $work($locked)];
        }, 3); // a deadlock victim is run again, whole: nothing was kept, and the notice below is sent only after the commit
        if ($this->notifications) {
            $this->notify($record, $user, $title);
        }

        return $record;
    }

    /** Tells the notification rules what just happened, from the record's latest event. */
    public function notify(Model $record, ?User $actor, string $title): void
    {
        $event = $record->events()->reorder('id', 'desc')->first();
        $rule = match ($event?->event) {
            'submitted', 'reviewed', 'reopen_requested' => 'workflow_waiting',
            'approved' => $record->status === Status::IN_APPROVAL ? 'workflow_waiting' : 'workflow_approved',
            'put_on_hold' => 'workflow_on_hold',
            'reopen_accepted' => 'workflow_reopened',
            'reopen_refused' => 'workflow_reopen_refused',
            'rejected' => 'workflow_rejected',
            'auto_rejected' => 'workflow_auto_rejected',
            default => null,
        };
        if ($rule === null) {
            return;
        }
        $waitingFor = $this->summary($record->load('events.user'))['waiting_for'];
        $record->unsetRelation('events');
        app(Notifier::class)->workflow($rule, $record, $event, $actor, $waitingFor, $title);
    }

    protected function record(Model $record, string $event, string $to, ?User $user, ?string $reason = null, ?int $level = null, array $extra = []): void
    {
        $from = $record->status;
        $record->status = $to;
        $record->save();
        $record->events()->create($extra + [
            'event' => $event, 'from_status' => $from, 'to_status' => $to, 'level_no' => $level,
            'reason' => $reason, 'user_id' => $user?->id, 'occurred_at' => now(),
        ]);
        $record->unsetRelation('events');
    }

    protected function expect(Model $record, array $statuses, string $verb): void
    {
        // A member has no "approved" status and a loan no "active" one, so one list serves both.
        if (! in_array($record->status, $statuses, true)) {
            throw new RuleException("A {$record->status} ".strtolower($this->label())." cannot be {$verb}.");
        }
    }

    private function separate(User $user, Collection $others, string $message): void
    {
        if (Setting::get('workflow.separate_users') && $others->contains($user->id)) {
            throw new RuleException($message, null, 403);
        }
    }

    /** Whoever entered, changed before submitting, or submitted the record. */
    private function makers(Model $record): Collection
    {
        return $record->events()
            ->where(fn ($q) => $q->whereIn('event', ['created', 'submitted'])
                ->orWhere(fn ($u) => $u->where('event', 'updated')->where('from_status', Status::FORMING)))
            ->pluck('user_id');
    }

    /** Approvals since the record last came out of review. */
    private function approvals(Model $record): Collection
    {
        $reviewed = $record->events()->where('event', 'reviewed')->reorder('id', 'desc')->value('id');

        return $reviewed === null ? collect() : $record->events()->where('event', 'approved')->where('id', '>', $reviewed)->get();
    }

    private function holdOf(Model $record): Model
    {
        return $record->events()->where('event', 'put_on_hold')->reorder('id', 'desc')->firstOrFail();
    }

    private function pendingRequest(Model $record): ?Model
    {
        $last = $record->events()->whereIn('event', ['put_on_hold', 'reopen_requested', 'reopen_accepted', 'reopen_refused'])
            ->reorder('id', 'desc')->first();

        return $last?->event === 'reopen_requested' ? $last : null;
    }

    /** Calendar days in India: held on day 0, day 14 is the last day of a 14 day window. */
    private function windowPassed(Model $record): bool
    {
        $held = Carbon::parse($this->holdOf($record)->occurred_at)->timezone('Asia/Kolkata')->startOfDay();

        return $held->diffInDays(Carbon::now('Asia/Kolkata')->startOfDay()) > (int) Setting::get('workflow.reopen_window_days');
    }

    private function requireWindow(Model $record): void
    {
        if ($this->windowPassed($record)) {
            throw new RuleException('The time to reopen this record has passed.');
        }
    }
}
