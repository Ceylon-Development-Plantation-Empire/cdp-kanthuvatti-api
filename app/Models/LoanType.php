<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LoanType extends Model
{
    // first_used_at is not fillable: only a loan being made sets it.
    protected $fillable = ['code', 'name', 'description', 'is_active', 'created_by', 'updated_by'];

    protected $attributes = ['is_active' => true];

    protected $casts = ['is_active' => 'boolean', 'first_used_at' => 'datetime'];

    public function products()
    {
        return $this->hasMany(LoanProduct::class);
    }

    /** A type that any loan was ever made under is kept. */
    public function isUsed(): bool
    {
        return $this->first_used_at !== null
            || Loan::where('loan_type_id', $this->id)->exists()
            || GroupLoan::where('loan_type_id', $this->id)->exists();
    }
}
