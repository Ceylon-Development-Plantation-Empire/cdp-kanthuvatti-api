<?php

namespace App\Models;

use App\Support\Status;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

class Loan extends Model
{
    // Status is not fillable: only the approval cycle changes it, together with an event row.
    protected $fillable = [
        'loan_no', 'member_id', 'branch_id', 'member_group_id', 'group_loan_id', 'repayment_plan_id', 'plan_version',
        'terms_snapshot', 'principal', 'interest_rate', 'fee_rate', 'loan_date', 'purpose', 'place',
        'rate_override_reason', 'rate_override_by', 'payout_mode', 'payout_reference', 'created_by',
        'scaling_factor', 'rounding_unit', 'fee_type', 'base_fee', 'gst_treatment', 'gst_rate', 'gst_amount', 'total_fee',
        'net_disbursement', 'total_interest', 'total_repayment', 'total_customer_cost',
        'loan_type_id', 'loan_product_id', 'product_snapshot',
        'schedule_method', 'planned_due_dates',
    ];

    protected $hidden = ['open_marker'];

    protected $attributes = ['status' => Status::FORMING];

    /** Snapshots taken before GST and the total customer cost existed read as loans without GST. */
    protected function termsSnapshot(): Attribute
    {
        return Attribute::make(
            get: function (?string $value) {
                $terms = json_decode((string) $value, true);
                if ($terms === null) {
                    return null;
                }
                $terms += ['gst' => '0.00', 'gst_rate' => '0', 'total_charges' => $terms['fee'] ?? '0.00'];

                return $terms + [
                    'gst_treatment' => BigDecimal::of($terms['gst'])->isZero() ? 'DISABLED' : 'ADDED_ON_TOP',
                    'total_customer_cost' => (string) BigDecimal::of($terms['total_repayment'] ?? '0')->plus($terms['total_charges'])->toScale(2),
                ];
            },
            set: fn (?array $value) => json_encode($value),
        );
    }

    /**
     * The totals of a loan as columns, copied from its agreed terms. Nothing is worked out again.
     * scaling_factor is for showing and audit only.
     *
     * @param  array<string, mixed>  $terms  a terms snapshot
     * @return array<string, mixed>
     */
    public static function totals(array $terms, RepaymentPlan $plan): array
    {
        $terms += ['gst_treatment' => 'DISABLED', 'total_charges' => $terms['fee']];

        return [
            'scaling_factor' => $terms['scaling_factor'] ?? (string) BigDecimal::of($terms['principal'])->dividedBy($plan->reference_amount, 8, RoundingMode::HALF_UP),
            'rounding_unit' => $terms['rounding_unit'] ?? $plan->rounding_unit,
            'fee_type' => $terms['fee_type'] ?? 'percentage',
            'base_fee' => $terms['fee'],
            'gst_treatment' => $terms['gst_treatment'],
            'gst_rate' => $terms['gst_rate'],
            'gst_amount' => $terms['gst'],
            'total_fee' => $terms['total_charges'],
            'net_disbursement' => $terms['net_disbursement'],
            'total_interest' => $terms['total_interest'],
            'total_repayment' => $terms['total_repayment'],
            'total_customer_cost' => $terms['total_customer_cost'],
        ];
    }

    /** What is owed before and after each instalment, after the schedule has been changed. */
    public function restateBalances(): void
    {
        $owed = BigDecimal::of((string) $this->principal);
        foreach ($this->installments()->get() as $row) {
            $row->update(['opening_principal' => (string) $owed->toScale(2), 'closing_principal' => (string) ($owed = $owed->minus($row->principal_due))->toScale(2)]);
        }
    }

    protected $casts = [
        'product_snapshot' => 'array', 'planned_due_dates' => 'array',
        'principal' => 'decimal:2', 'interest_rate' => 'decimal:6',
        'fee_rate' => 'decimal:6', 'loan_date' => 'date:Y-m-d', 'scaling_factor' => 'decimal:8', 'rounding_unit' => 'decimal:2',
        'base_fee' => 'decimal:2', 'gst_rate' => 'decimal:2', 'gst_amount' => 'decimal:2', 'total_fee' => 'decimal:2',
        'net_disbursement' => 'decimal:2', 'total_interest' => 'decimal:2', 'total_repayment' => 'decimal:2', 'total_customer_cost' => 'decimal:2',
    ];

    public function member()
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    public function memberGroup()
    {
        return $this->belongsTo(MemberGroup::class);
    }

    public function groupLoan()
    {
        return $this->belongsTo(GroupLoan::class);
    }

    public function plan()
    {
        return $this->belongsTo(RepaymentPlan::class, 'repayment_plan_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function rateOverrider()
    {
        return $this->belongsTo(User::class, 'rate_override_by');
    }

    /** Papers kept for this loan (member documents with this loan_id), every version. */
    public function documents()
    {
        return $this->hasMany(MemberDocument::class);
    }

    public function witnesses()
    {
        return $this->hasMany(LoanWitness::class)->orderBy('witness_no');
    }

    public function installments()
    {
        return $this->hasMany(LoanInstallment::class)->orderBy('installment_no');
    }

    public function payments()
    {
        return $this->hasMany(LoanPayment::class)->orderBy('id');
    }

    public function events()
    {
        return $this->hasMany(LoanEvent::class)->orderBy('occurred_at')->orderBy('id');
    }

    public function customFieldValues()
    {
        return $this->hasMany(CustomFieldValue::class);
    }
}
