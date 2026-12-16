<?php

namespace App\Http\Requests;

use App\Models\RepaymentPlan;

/** A partial update is laid over the stored plan, so the whole result is checked like a new one. */
class UpdateRepaymentPlanRequest extends CreateRepaymentPlanRequest
{
    private ?RepaymentPlan $plan = null;

    protected function prepareForValidation(): void
    {
        $this->plan = RepaymentPlan::find($this->route('repayment_plan'));
        if ($this->plan) {
            $stored = collect($this->plan->attributesToArray())->only($this->plan->getFillable())->all();
            $this->merge($this->all() + $stored + ['stages' => $this->plan->stageRows()]);
        }
    }

    public function rules(): array
    {
        return $this->plan ? parent::rules() : []; // the controller answers 404
    }

    public function after(): array
    {
        return $this->plan ? parent::after() : [];
    }
}
