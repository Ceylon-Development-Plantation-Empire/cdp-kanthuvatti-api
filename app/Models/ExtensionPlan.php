<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A prepared set of extension terms. A request picks one; it keeps its own copy. */
class ExtensionPlan extends Model
{
    /** What a request takes from the plan and keeps in its snapshot. */
    public const TERMS = ['basis', 'method', 'rate', 'weekly_amount', 'installments', 'principal_each', 'missed_method'];

    protected $fillable = [
        'code', 'name', 'description', 'used_for', 'frequency', 'installments', 'basis', 'method', 'rate', 'weekly_amount',
        'principal_each', 'missed_method', 'loan_type_ids', 'loan_product_ids', 'is_active', 'created_by', 'updated_by',
    ];

    protected $casts = ['is_active' => 'boolean', 'installments' => 'integer', 'loan_type_ids' => 'array', 'loan_product_ids' => 'array'];

    /** Whether an active plan fits this loan. A share of a group loan also follows the group rule. */
    public function appliesTo(Loan $loan, bool $wholeGroup = false): bool
    {
        $mode = $loan->group_loan_id ? 'group' : 'individual';

        return $this->is_active
            && in_array($this->used_for, [$mode, 'both'], true)
            && $this->frequency === ($loan->terms_snapshot['plan']['frequency'] ?? null)
            && (! $this->loan_type_ids || in_array($loan->loan_type_id, $this->loan_type_ids))
            && (! $this->loan_product_ids || in_array($loan->loan_product_id, $this->loan_product_ids))
            // One amount cannot be the principal of every member's instalment.
            && ! ($wholeGroup && $this->principal_each !== null);
    }
}
