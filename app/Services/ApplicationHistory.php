<?php

namespace App\Services;

use App\Models\Loan;
use App\Models\Member;
use App\Support\Status;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/** What an officer sees of the earlier applications of the same person (spec section 5D). */
class ApplicationHistory
{
    public function members(Member $member): array
    {
        return $member->samePerson()->with('events.user.employee')->orderByDesc('id')->get()
            ->map(fn (Member $other) => [
                'member_id' => $other->id,
                'member_no' => $other->member_no,
                'applied_on' => $other->created_at->timezone('Asia/Kolkata')->toDateString(),
                'status' => $other->trashed() ? 'deleted' : $other->status,
                'rejection' => $this->rejection($other),
                'links' => ['events' => "/api/v1/members/{$other->id}/events", 'documents' => "/api/v1/members/{$other->id}/documents"],
            ])->all();
    }

    /** The person's earlier rejected loans, under this member record or an earlier one. */
    public function loans(Loan $loan): array
    {
        $member = $loan->member;
        $ids = $member->samePerson()->pluck('id')->push($member->id);

        return Loan::whereIn('member_id', $ids)->whereKeyNot($loan->id)->where('status', Status::REJECTED)
            ->with('events.user.employee')->orderByDesc('id')->get()
            ->map(fn (Loan $other) => [
                'loan_id' => $other->id,
                'loan_no' => $other->loan_no,
                'principal' => $other->principal,
                'loan_date' => $other->loan_date->toDateString(),
                'rejection' => $this->rejection($other),
                'links' => ['events' => "/api/v1/loans/{$other->id}/events"],
            ])->all();
    }

    /** @return array<int, int> member id => how often that person was rejected before */
    public function rejectedCounts(Collection $members): array
    {
        $columns = array_values(Member::IDENTITY_HASHES);
        $wanted = fn (string $column) => $members->pluck($column)->filter()->all();
        $rejected = Member::withTrashed()->where('status', Status::REJECTED)
            ->where(function ($q) use ($columns, $wanted) {
                foreach ($columns as $column) {
                    $q->orWhereIn($column, $wanted($column));
                }
            })->get(['id', ...$columns]);

        return $members->mapWithKeys(fn (Member $member) => [$member->id => $rejected
            ->filter(fn (Member $other) => $other->id !== $member->id
                && collect($columns)->contains(fn (string $column) => $member->$column && $member->$column === $other->$column))
            ->count()])->all();
    }

    /** The step and level a record had reached when it was refused, with who and why. */
    private function rejection(Model $record): ?array
    {
        $event = $record->events->last(fn (Model $e) => in_array($e->event, ['rejected', 'auto_rejected'], true));
        if (! $event) {
            return null;
        }
        $step = $event->from_status === Status::ON_HOLD
            ? $record->events->last(fn (Model $e) => $e->event === 'put_on_hold')?->from_status
            : $event->from_status;

        return [
            'step' => $step,
            'level_no' => $event->level_no,
            'reason' => $event->reason,
            'rejected_by' => $event->user_id ? $event->user?->name : 'System',
            'employee_code' => $event->user?->employee?->employee_code,
            'rejected_at' => $event->occurred_at->toIso8601String(),
        ];
    }
}
