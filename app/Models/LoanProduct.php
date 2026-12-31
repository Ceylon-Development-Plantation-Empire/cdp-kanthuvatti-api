<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What is offered to borrowers. It carries no price and no amount limit: those belong to the repayment plan. */
class LoanProduct extends Model
{
    public const LENDING_MODES = ['individual', 'group', 'both'];

    protected $fillable = ['loan_type_id', 'code', 'name', 'description', 'lending_mode', 'default_plan_code', 'is_active', 'created_by', 'updated_by'];

    protected $attributes = ['is_active' => true];

    protected $casts = ['loan_type_id' => 'integer', 'is_active' => 'boolean', 'first_used_at' => 'datetime'];

    public function type()
    {
        return $this->belongsTo(LoanType::class, 'loan_type_id');
    }

    public function offers(string $mode): bool
    {
        return in_array($this->lending_mode, [$mode, 'both'], true);
    }

    public function isUsed(): bool
    {
        return $this->first_used_at !== null
            || Loan::where('loan_product_id', $this->id)->exists()
            || GroupLoan::where('loan_product_id', $this->id)->exists();
    }
}
