<?php

namespace App\Services;

use App\Exceptions\RuleException;
use App\Models\DocumentType;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;

/** Members: forming, review, approval, active. Documents are what a step waits for. */
class MemberCycle extends ApprovalCycle
{
    protected function label(): string
    {
        return 'Member';
    }

    protected function model(): string
    {
        return Member::class;
    }

    protected function approvedStatus(): string
    {
        return 'active';
    }

    protected function requirements(Model $record, string $step): void
    {
        match ($step) {
            'submit' => $this->requireDocuments($record, ['pending', 'verified'], 'Upload these documents before submitting'),
            'review' => $this->requireVerified($record),
            default => $this->requireDocuments($record, ['verified'], 'Verify these documents before approval'),
        };
    }

    private function requireVerified(Member $member): void
    {
        $this->requireDocuments($member, ['verified'], 'Verify these documents before the review');
        if ($member->documents()->whereIn('status', ['pending', 'rejected'])->exists()) {
            throw new RuleException('Every current document must be verified before the review.', 'documents');
        }
    }

    private function requireDocuments(Member $member, array $statuses, string $message): void
    {
        // These follow what was entered (spec 5D); every other type follows its "required" flag.
        $byIdentity = [
            'aadhaar_front' => $member->aadhaar_hash !== null,
            'aadhaar_back' => $member->aadhaar_hash !== null,
            'pan_card' => $member->pan_hash !== null,
            'passport' => $member->foreign_id_type === 'passport',
        ];
        $held = $member->documents()->whereIn('status', $statuses)->pluck('document_type_id');
        $missing = DocumentType::active()->whereIn('applies_to', ['member', 'both'])->whereNotIn('id', $held)->get()
            ->filter(fn (DocumentType $type) => $byIdentity[$type->slug] ?? $type->is_required)
            ->pluck('document_name');
        if ($missing->isNotEmpty()) {
            throw new RuleException("{$message}: {$missing->implode(', ')}.", 'documents');
        }
    }
}
