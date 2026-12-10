<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LoanProduct extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'name_en',
        'name_ta',
        'loan_type',
        'interest_type',
        'interest_rate',
        'installment_pattern',
        'default_repayment_frequency',
        'default_first_due_after_days',
        'default_tenure_periods',
        'restrict_tenures',
        'allowed_tenures',
        'min_amount',
        'max_amount',
        'amount_step',
        'rounding_unit',
        'rounding_mode',
        'requires_joint_liability',
        'min_co_signers',
        'allowed_gender_policies',
        'allowed_genders',
        'required_signed_documents',
        'is_active',
        'version',
    ];

    protected $casts = [
        'allowed_tenures' => 'array',
        'allowed_gender_policies' => 'array',
        'allowed_genders' => 'array',
        'required_signed_documents' => 'array',
    ];
}
