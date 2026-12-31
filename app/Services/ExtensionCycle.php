<?php

namespace App\Services;

use App\Exceptions\RuleException;
use App\Models\Loan;
use App\Models\LoanExtension;
use App\Models\Setting;
use App\Models\User;
use App\Support\Status;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * An extension request goes through the shared approval cycle: submit, review, then every loan approval
 * level that applies to the principal, with hold, reopen and reject. The schedule changes only with the
 * last approval. Steps are taken through ExtensionService::step(), which holds the loan locks.
 */
class ExtensionCycle extends ApprovalCycle
{
    protected function label(): string
    {
        return 'Loan';
    }

    protected function model(): string
    {
        return LoanExtension::class;
    }

    protected function approvedStatus(): string
    {
        return Status::APPROVED;
    }

    /**
     * The loan approval levels whose amount range holds the principal. A group extension is one decision,
     * so it needs every level that any of its member loans needs.
     */
    protected function levels(Model $record): Builder
    {
        $amounts = $record->group_ref
            ? Loan::whereIn('id', LoanExtension::where('group_ref', $record->group_ref)->select('loan_id'))->pluck('principal')
            : collect([$record->loan->principal]);

        return parent::levels($record)->where(function (Builder $any) use ($amounts) {
            foreach ($amounts->unique() as $amount) {
                $any->orWhere(fn (Builder $q) => $q
                    ->where(fn (Builder $min) => $min->whereNull('min_amount')->orWhere('min_amount', '<=', $amount))
                    ->where(fn (Builder $max) => $max->whereNull('max_amount')->orWhere('max_amount', '>=', $amount)));
            }
        });
    }

    /** Whoever asked may not approve (extension spec 4.6 and 6.6), unless the owner allows it by setting. */
    public function approve(Model $record, User $user, array $extra = []): Model
    {
        if ($record->status === Status::IN_APPROVAL && ! Setting::get('extension.requester_may_approve') && (int) $record->requested_by === $user->id) {
            throw new RuleException('You cannot approve your own extension request.', null, 403);
        }

        return parent::approve($record, $user, $extra);
    }

    /** Whoever takes a step decides on the schedule as recorded, so the loan must not have changed since. */
    protected function requirements(Model $record, string $step): void
    {
        app(ExtensionService::class)->assertUnchanged($record);
    }

    /** A decided request stays decided: the shared cycle would otherwise let an approval be held or rejected. */
    protected function expect(Model $record, array $statuses, string $verb): void
    {
        if (in_array($record->status, [Status::APPROVED, Status::REJECTED], true)) {
            throw new RuleException('This extension request has already been decided.');
        }
        parent::expect($record, $statuses, $verb);
    }

    protected function record(Model $record, string $event, string $to, ?User $user, ?string $reason = null, ?int $level = null, array $extra = []): void
    {
        $decided = [];
        if (in_array($to, [Status::APPROVED, Status::REJECTED], true)) {
            $decided = [
                'open_marker' => null, 'decided_by' => $user?->id, 'decided_at' => now(),
                'decision_reason' => $to === Status::REJECTED ? $reason : null,
            ];
        }
        if ($to === Status::APPROVED) {
            $decided['cycle_no'] = app(ExtensionService::class)->activate($record, $user);
        }
        parent::record($record, $event, $to, $user, $reason, $level, $extra);
        if ($decided) {
            $record->update($decided);
        }
    }

    /** The same workflow rules as a loan; only the wording says it is an extension. */
    public function notify(Model $record, ?User $actor, string $title): void
    {
        parent::notify($record, $actor, preg_replace('/^Loan /', 'Extension ', $title));
    }
}
