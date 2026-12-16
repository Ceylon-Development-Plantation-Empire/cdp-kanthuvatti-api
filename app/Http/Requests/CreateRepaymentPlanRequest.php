<?php

namespace App\Http\Requests;

use App\Models\Setting;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CreateRepaymentPlanRequest extends KitFormRequest
{
    public function rules(): array
    {
        $money = ['required', 'decimal:0,2', 'gt:0', 'max:999999999999'];
        $rate = ['required', 'decimal:0,4', 'min:0', 'max:999'];

        return [
            'code' => ['required', 'string', 'max:40', Rule::unique('repayment_plans')->ignore($this->route('repayment_plan'))],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'loan_type' => ['required', 'in:individual,group,both'],
            'frequency' => ['required', 'in:weekly,fortnightly,monthly'],
            'min_amount' => $money,
            'max_amount' => [...$money, 'gte:min_amount'],
            'entry_mode' => ['required', 'in:percentage,amount'],
            'reference_amount' => ['nullable', 'required_if:entry_mode,amount', 'decimal:0,2', 'gt:0', 'max:999999999999'],
            'interest_rate_min' => [...$rate, 'lte:interest_rate_default'],
            'interest_rate_default' => [...$rate, 'gt:0'],
            'interest_rate_max' => [...$rate, 'gte:interest_rate_default'],
            'fee_rate_min' => [...$rate, 'lte:fee_rate_default'],
            'fee_rate_default' => $rate,
            'fee_rate_max' => [...$rate, 'gte:fee_rate_default', 'lte:'.Setting::get('loan.fee_rate_ceiling')],
            'fee_collect' => ['required', 'in:deduct,upfront,first_installment'],
            'fee_round_to' => ['sometimes', 'decimal:0,2', 'gt:0', 'max:999999'],
            'effective_from' => ['nullable', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'is_active' => ['sometimes', 'boolean'],
            'stages' => ['required', 'array', 'min:1', 'max:50'],
            'stages.*.stage_no' => ['required', 'integer'],
            'stages.*.name' => ['required', 'string', 'max:60'],
            'stages.*.from_period' => ['required', 'integer', 'min:1', 'max:1000'],
            'stages.*.to_period' => ['required', 'integer', 'max:1000', 'gte:stages.*.from_period'],
            'stages.*.interest_value' => ['required', 'decimal:0,4', 'min:0', 'max:999999999'],
            'stages.*.principal_value' => ['required', 'decimal:0,4', 'min:0', 'max:999999999'],
        ];
    }

    public function after(): array
    {
        return [fn (Validator $v) => $v->errors()->isEmpty() && $this->checkStages($v)];
    }

    /** Stages run 1, 2, 3 without gaps, and add up to what the plan says (spec section 5). */
    private function checkStages(Validator $validator): void
    {
        $byAmount = $this->input('entry_mode') === 'amount';
        $next = 1;
        $principal = BigDecimal::zero();
        $interest = BigDecimal::zero();

        foreach (array_values($this->input('stages')) as $i => $stage) {
            if ((int) $stage['stage_no'] !== $i + 1 || (int) $stage['from_period'] !== $next) {
                $validator->errors()->add('stages', 'Stages must be numbered from 1 and follow each other without gaps or overlaps.');

                return;
            }
            $next = (int) $stage['to_period'] + 1;
            $times = $byAmount ? $next - (int) $stage['from_period'] : 1;
            $principal = $principal->plus(BigDecimal::of((string) $stage['principal_value'])->multipliedBy($times));
            $interest = $interest->plus(BigDecimal::of((string) $stage['interest_value'])->multipliedBy($times));
        }

        $default = BigDecimal::of((string) $this->input('interest_rate_default'));
        if ($byAmount) {
            $reference = BigDecimal::of((string) $this->input('reference_amount'));
            if (! $principal->isEqualTo($reference)) {
                $validator->errors()->add('stages', "The principal of all instalments must add up to {$reference}.");
            }
            $interest = $interest->multipliedBy(100)->dividedBy($reference, 4, RoundingMode::HALF_UP);
        } elseif ($principal->minus(100)->abs()->isGreaterThan('0.01')) {
            $validator->errors()->add('stages', 'The principal percentages must add up to 100.');
        }
        if (! $interest->isEqualTo($default)) {
            $validator->errors()->add('stages', "The stage interest must add up to the default rate {$default}.");
        }
    }
}
