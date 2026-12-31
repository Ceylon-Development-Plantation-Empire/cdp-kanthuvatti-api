<?php

namespace App\Services;

use App\Models\Loan;
use App\Models\MemberDocument;

/** Which papers a loan needs, from its repayment plan, and what is on file for each. */
class LoanDocuments
{
    /**
     * One row per document type the plan asks for (required or optional), with the state of the
     * current version: missing, pending, verified or rejected.
     *
     * A file uploaded on the loan always counts. With none, a reusable type falls back to the member's
     * current document of that type (no copy, only a link): `reused` says which one, and `state` follows it.
     * A replacement on the member side is a new version, so the loan then shows that version.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function checklist(Loan $loan): array
    {
        $own = MemberDocument::where('loan_id', $loan->id)->where('status', '!=', 'superseded')->get()->keyBy('document_type_id');
        $memberCurrent = MemberDocument::where('member_id', $loan->member_id)->whereNull('loan_id')
            ->whereIn('status', ['pending', 'verified'])->with('verifier:id,name')->get()->keyBy('document_type_id');

        return $loan->plan->documentRules()->with('documentType')->get()
            ->filter(fn ($rule) => $rule->documentType->is_active)
            ->map(function ($rule) use ($own, $memberCurrent) {
                $type = $rule->documentType;
                $mine = $own->get($rule->document_type_id);
                $reuse = ! $mine && $type->is_reusable && in_array($type->applies_to, ['member', 'both'], true) ? $memberCurrent->get($type->id) : null;
                $current = $mine ?? $reuse;

                return [
                    'document_type_id' => $type->id,
                    'document_name' => $type->document_name,
                    'slug' => $type->slug,
                    'description' => $type->description,
                    'requirement' => $rule->requirement,
                    'state' => $current?->status ?? 'missing',
                    'document_id' => $mine?->id,
                    'reused' => $reuse ? [
                        'member_document_id' => $reuse->id,
                        'version' => $reuse->version,
                        'status' => $reuse->status,
                        'original_name' => $reuse->original_name,
                        'mime_type' => $reuse->mime_type,
                        'file_size_kb' => $reuse->file_size_kb,
                        'created_at' => $reuse->created_at?->toIso8601String(),
                        'verified_by' => $reuse->verifier ? ['id' => $reuse->verifier->id, 'name' => $reuse->verifier->name] : null,
                        'verified_at' => $reuse->verified_at?->toIso8601String(),
                    ] : null,
                ];
            })->sortBy('document_name')->values()->all();
    }

    /** Names of the required papers that are not yet verified. */
    public static function missingRequired(Loan $loan): array
    {
        return collect(self::checklist($loan))
            ->filter(fn ($row) => $row['requirement'] === 'required' && $row['state'] !== 'verified')
            ->pluck('document_name')->all();
    }
}
