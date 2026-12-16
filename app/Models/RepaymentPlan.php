<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class RepaymentPlan extends Model
{
    /** A change to any of these changes what a loan costs, so it makes a new version. */
    public const TERMS = ['frequency', 'min_amount', 'max_amount', 'entry_mode', 'reference_amount',
        'interest_rate_min', 'interest_rate_default', 'interest_rate_max',
        'fee_rate_min', 'fee_rate_default', 'fee_rate_max', 'fee_collect', 'fee_round_to'];

    protected $fillable = ['code', 'name', 'description', 'loan_type', 'frequency', 'min_amount', 'max_amount',
        'entry_mode', 'reference_amount', 'interest_rate_min', 'interest_rate_default', 'interest_rate_max',
        'fee_rate_min', 'fee_rate_default', 'fee_rate_max', 'fee_collect', 'fee_round_to',
        'effective_from', 'effective_to', 'is_active'];

    protected $attributes = ['version' => 1, 'fee_round_to' => 1, 'is_active' => true];

    protected $casts = [
        'is_active' => 'boolean',
        'version' => 'integer',
        'effective_from' => 'date:Y-m-d',
        'effective_to' => 'date:Y-m-d',
        'min_amount' => 'decimal:2',
        'max_amount' => 'decimal:2',
        'reference_amount' => 'decimal:2',
        'fee_round_to' => 'decimal:2',
        'interest_rate_min' => 'decimal:4',
        'interest_rate_default' => 'decimal:4',
        'interest_rate_max' => 'decimal:4',
        'fee_rate_min' => 'decimal:4',
        'fee_rate_default' => 'decimal:4',
        'fee_rate_max' => 'decimal:4',
    ];

    /** Which document types a loan on this plan must (required) or may (optional) carry. */
    public function documentRules()
    {
        return $this->hasMany(RepaymentPlanDocumentType::class);
    }

    public function stages()
    {
        return $this->hasMany(RepaymentPlanStage::class)->orderBy('stage_no');
    }

    public function scopeActiveOn(Builder $query, string $date): Builder
    {
        return $query->where('is_active', true)
            ->where(fn (Builder $q) => $q->whereNull('effective_from')->orWhereDate('effective_from', '<=', $date))
            ->where(fn (Builder $q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date));
    }

    /** @return list<array<string, mixed>> the stages as sent in, for comparing and for partial updates */
    public function stageRows(): array
    {
        return $this->stages()->get()
            ->map(fn (RepaymentPlanStage $s) => $s->only('stage_no', 'name', 'from_period', 'to_period', 'interest_value', 'principal_value'))
            ->all();
    }
}
