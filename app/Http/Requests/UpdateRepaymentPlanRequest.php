<?php

namespace App\Http\Requests;

use App\Models\RepaymentPlan;
use Illuminate\Validation\Rule;

/** A partial update is laid over the stored draft, so the whole result is checked like a new one. */
class UpdateRepaymentPlanRequest extends CreateRepaymentPlanRequest
{
    private ?RepaymentPlan $plan = null;

    protected function prepareForValidation(): void
    {
        $this->plan = RepaymentPlan::find($this->route('repayment_plan'));
        if ($this->plan) {
            // The rates stored with a plan are worked out from its weekly interest; they are never sent back in.
            $stored = collect($this->plan->attributesToArray())->only($this->plan->getFillable())->except('interest_rate_default')->all();
            $stages = array_map(fn (array $s) => array_diff_key($s, ['stage_interest_rate' => 1]), $this->plan->stageRows());
            $this->merge($this->all() + $stored + ['stages' => $stages]);
        }
        parent::prepareForValidation();
    }

    public function rules(): array
    {
        return $this->plan ? parent::rules() : []; // the controller answers 404
    }

    public function after(): array
    {
        return $this->plan ? parent::after() : [];
    }

    /** The versions of one plan share its code. */
    protected function uniqueCode()
    {
        return Rule::unique('repayment_plans', 'code')->where(fn ($q) => $q->where('code', '!=', $this->plan->code))->ignore($this->plan->id);
    }
}
