<?php

namespace App\Http\Requests;

use App\Models\RepaymentPlan;
use App\Models\RepaymentPlanStage;
use App\Models\Setting;
use App\Services\LoanCalculator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** A draft version of a plan. Status, version and the approval stamps cannot be sent. */
class CreateRepaymentPlanRequest extends KitFormRequest
{
    protected function prepareForValidation(): void
    {
        $fixed = $this->input('fee_type') === 'fixed';
        // The principal basis B is worked out from the stages, never typed in.
        $stages = $this->input('stages');
        if (is_array($stages)) {
            // A stored "800.0000" or "180.0000" is the same as a typed 800 or 180.
            $plain = fn ($v) => is_numeric($v) ? (string) \Brick\Math\BigDecimal::of((string) $v)->stripTrailingZeros()->toScale(max(0, \Brick\Math\BigDecimal::of((string) $v)->stripTrailingZeros()->getScale())) : $v;
            $stages = array_map(fn ($s) => is_array($s)
                ? array_filter(['principal_value' => $plain($s['principal_value'] ?? null), 'interest_value' => $plain($s['interest_value'] ?? null)], fn ($v) => $v !== null) + $s
                : $s, $stages);
            $this->merge(['stages' => $stages]);
        }
        if (is_numeric($this->input('weekly_interest'))) {
            $this->merge(['weekly_interest' => (string) \Brick\Math\BigDecimal::of((string) $this->input('weekly_interest'))->stripTrailingZeros()->toScale(max(0, \Brick\Math\BigDecimal::of((string) $this->input('weekly_interest'))->stripTrailingZeros()->getScale()))]);
        }
        $this->merge(['reference_amount' => is_array($stages) && $stages !== [] && collect($stages)->every(fn ($s) => is_array($s))
            && collect($stages)->every(fn ($s) => is_numeric($s['principal_value'] ?? null) && is_numeric($s['duration'] ?? null))
            ? (string) RepaymentPlan::basisOf(array_values($stages))->toScale(2, \Brick\Math\RoundingMode::HALF_UP) : null]);
        // The amount step is always 1 (any amount from the smallest to the largest loan). The fee limits are company
        // settings, not plan fields; the plan columns only keep what the settings were when it was saved.
        $defaults = ['currency' => 'INR', 'rounding_unit' => 1, 'fee_type' => 'percentage', 'gst_treatment' => 'DISABLED'];
        foreach ($defaults as $key => $value) {
            if (! $this->filled($key)) {
                $this->merge([$key => $value]);
            }
        }
        $this->merge(['amount_increment' => 1]);
        $this->merge($fixed
            ? ['fee_rate_min' => 0, 'fee_rate_default' => 0, 'fee_rate_max' => 0, 'fee_min_amount' => Setting::get('loan.fee_amount_floor'), 'fee_max_amount' => Setting::get('loan.fee_amount_ceiling')]
            : ['fee_rate_min' => Setting::get('loan.fee_rate_floor'), 'fee_rate_max' => Setting::get('loan.fee_rate_ceiling'), 'fee_amount' => null, 'fee_min_amount' => null, 'fee_max_amount' => null]);
        if ($this->input('gst_treatment') === 'DISABLED') {
            $this->merge(['gst_rate' => null]);
        }
    }

    public function rules(): array
    {
        $money = ['bail', 'required', 'decimal:0,2', 'gt:0', 'max:999999999999'];
        $percentage = $this->input('fee_type') !== 'fixed';

        return [
            'code' => ['bail', 'required', 'string', 'max:40', $this->uniqueCode()],
            'name' => ['bail', 'required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'loan_type' => ['bail', 'required', Rule::in(RepaymentPlan::LOAN_TYPES)],
            'frequency' => ['bail', 'required', Rule::in(RepaymentPlan::FREQUENCIES)],
            'currency' => ['required', 'in:INR'],
            'reference_amount' => ['nullable', 'decimal:0,2'],
            'total_duration' => ['bail', 'required', 'integer', 'between:1,1000'],
            // Rates are worked out from the weekly interest; they are never accepted as input.
            'interest_rate_default' => ['prohibited'],
            'interest_mode' => ['bail', 'required', Rule::in(RepaymentPlan::INTEREST_MODES)],
            'weekly_interest' => ['bail', 'nullable', 'required_if:interest_mode,SAME', 'decimal:0,2', 'min:0', 'max:999999999'],
            'min_amount' => $money,
            'max_amount' => [...$money, 'gte:min_amount'],
            'amount_increment' => ['required', 'in:1'],
            'rounding_unit' => ['bail', 'required', 'numeric', Rule::in(['1', '1.00'])],
            'fee_type' => ['bail', 'required', Rule::in(RepaymentPlan::FEE_TYPES)],
            // The fee must be within the company's limits for its type (Setting page).
            'fee_rate_default' => $percentage
                ? ['bail', 'required', 'decimal:0,6', 'gt:0', 'between:'.Setting::get('loan.fee_rate_floor').','.Setting::get('loan.fee_rate_ceiling')]
                : ['nullable'],
            'fee_rate_min' => ['nullable', 'decimal:0,6'],
            'fee_rate_max' => ['nullable', 'decimal:0,6'],
            'fee_amount' => $percentage
                ? ['nullable']
                : ['bail', 'required', 'decimal:0,2', 'gt:0', 'between:'.Setting::get('loan.fee_amount_floor').','.Setting::get('loan.fee_amount_ceiling')],
            'fee_min_amount' => ['nullable', 'decimal:0,2'],
            'fee_max_amount' => ['nullable', 'decimal:0,2'],
            'gst_treatment' => ['bail', 'required', Rule::in(RepaymentPlan::GST_TREATMENTS)],
            'gst_rate' => ['bail', 'nullable', 'required_unless:gst_treatment,DISABLED', 'decimal:0,2', 'between:0,100'],
            'effective_from' => ['bail', 'required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'status' => ['prohibited'],
            'is_active' => ['prohibited'],
            'version' => ['prohibited'],
            'stages' => ['bail', 'required', 'array', 'min:1', 'max:50'],
            'stages.*.name' => ['bail', 'required', 'string', 'max:60'],
            'stages.*.duration' => ['bail', 'required', 'integer', 'min:1', 'max:1000'],
            'stages.*.stage_interest_rate' => ['prohibited'],
            'stages.*.principal_value' => ['bail', 'required', 'decimal:0,2', 'gt:0', 'max:999999999'],
            'stages.*.interest_value' => ['bail', 'nullable', 'required_if:interest_mode,PER_STAGE', 'decimal:0,2', 'min:0', 'max:999999999'],
        ];
    }

    /** A plain sentence for every field; none of Laravel's own wording reaches the form. */
    public function messages(): array
    {
        $invalid = __('Enter a valid :attribute.');
        $generic = array_fill_keys(['string', 'integer', 'numeric', 'decimal', 'date_format', 'in', 'max', 'min', 'between', 'gt', 'gte', 'lte', 'after_or_equal',
            'unique', 'array', 'prohibited', 'required_if', 'required_unless'], $invalid) + ['required' => __('Enter the :attribute.')];
        $negative = __('Weekly interest cannot be negative.');
        $fee = fn (string $key) => Setting::get($key);
        $money = fn (mixed $value) => number_format((float) $value);
        $feeRequired = $this->input('fee_type') === 'fixed' ? __('Enter the fee amount.') : __('Enter the fee rate.');

        return $generic + [
            'code.unique' => __('This plan code is already used.'),
            'rounding_unit.in' => __('A repayment plan rounds to whole rupees only (₹1).'),
            'min_amount.gt' => __('The minimum loan amount must be more than zero.'),
            'max_amount.gt' => __('The maximum loan amount must be more than zero.'),
            'max_amount.gte' => __('The maximum loan amount must not be less than the minimum.'),
            'total_duration.required' => __('The total duration must be greater than zero.'),
            'total_duration.integer' => __('The total duration must be greater than zero.'),
            'total_duration.between' => __('The total duration must be greater than zero.'),
            'effective_to.after_or_equal' => __('Effective to must be on or after effective from.'),
            'fee_rate_default.required' => $feeRequired,
            'fee_amount.required' => $feeRequired,
            'fee_rate_default.between' => __('Fee rate must be between :min% and :max%.', ['min' => $fee('loan.fee_rate_floor'), 'max' => $fee('loan.fee_rate_ceiling')]),
            'fee_amount.between' => __('Fee amount must be between Rs :min and Rs :max.', ['min' => $money($fee('loan.fee_amount_floor')), 'max' => $money($fee('loan.fee_amount_ceiling'))]),
            'gst_rate.required_unless' => __('Enter the GST rate.'),
            'gst_rate.between' => __('The GST rate must be between 0 and 100.'),
            'interest_mode.required' => __('Choose whether the weekly interest is the same in every stage or differs by stage.'),
            'interest_mode.in' => __('Choose whether the weekly interest is the same in every stage or differs by stage.'),
            'stages.required' => __('At least one repayment stage is required.'),
            'stages.min' => __('At least one repayment stage is required.'),
            'stages.array' => __('At least one repayment stage is required.'),
            'stages.*.name.required' => __('Enter the stage name.'),
            'stages.*.duration.required' => __('Stage duration must be greater than zero.'),
            'stages.*.duration.min' => __('Stage duration must be greater than zero.'),
            'stages.*.duration.integer' => __('Stage duration must be greater than zero.'),
            'stages.*.principal_value.required' => __('Principal Each must be greater than zero.'),
            'stages.*.principal_value.gt' => __('Principal Each must be greater than zero.'),
            'weekly_interest.min' => $negative,
            'stages.*.interest_value.min' => $negative,
            'weekly_interest.required_if' => __('Enter the weekly interest.'),
            'stages.*.interest_value.required_if' => __('Enter the weekly interest for every stage.'),
        ];
    }

    public function attributes(): array
    {
        return [
            'code' => __('plan code'), 'name' => __('plan name'), 'loan_type' => __('loan category'), 'frequency' => __('repayment frequency'),
            'min_amount' => __('minimum loan amount'), 'max_amount' => __('maximum loan amount'), 'total_duration' => __('total duration'),
            'rounding_unit' => __('rounding unit'), 'effective_from' => __('effective from date'), 'effective_to' => __('effective to date'),
            'fee_type' => __('document fee type'), 'fee_rate_default' => __('fee rate'), 'fee_amount' => __('fee amount'),
            'gst_treatment' => __('GST option'), 'gst_rate' => __('GST rate'), 'interest_mode' => __('interest mode'), 'weekly_interest' => __('weekly interest'),
            'description' => __('description'), 'stages' => __('stages'), 'stages.*.name' => __('stage name'), 'stages.*.duration' => __('stage duration'),
            'stages.*.principal_value' => __('Principal Each'), 'stages.*.interest_value' => __('weekly interest'),
        ];
    }

    public function after(): array
    {
        // The stages must add up to the plan's duration.
        return [function (Validator $v) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }
            $plan = new RepaymentPlan($this->only(['total_duration', 'interest_mode', 'weekly_interest', 'min_amount', 'max_amount']));
            $plan->setRelation('stages', collect(RepaymentPlan::derive($this->only(['interest_mode', 'weekly_interest', 'stages']))['stages'])->map(fn (array $s) => new RepaymentPlanStage($s)));
            foreach (app(LoanCalculator::class)->problems($plan) as $problem) {
                $v->errors()->add('stages', $problem);
            }
        }];
    }

    protected function uniqueCode()
    {
        return Rule::unique('repayment_plans', 'code');
    }
}
