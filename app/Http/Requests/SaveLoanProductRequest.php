<?php

namespace App\Http\Requests;

use App\Models\LoanProduct;
use App\Models\LoanType;
use App\Models\RepaymentPlan;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveLoanProductRequest extends KitFormRequest
{
    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';
        $current = $this->current();

        return [
            'loan_type_id' => [$required, 'integer', 'exists:loan_types,id'],
            'code' => [$required, 'string', 'max:40', Rule::unique('loan_products', 'code')->ignore($current?->id)],
            'name' => [$required, 'string', 'max:150', Rule::unique('loan_products', 'name')
                ->where('loan_type_id', $this->input('loan_type_id', $current?->loan_type_id))->ignore($current?->id)],
            'description' => ['nullable', 'string', 'max:2000'],
            'lending_mode' => [$required, Rule::in(LoanProduct::LENDING_MODES)],
            'default_plan_code' => ['nullable', 'string', 'max:40'],
            'is_active' => ['sometimes', 'boolean'],
            // A product sets no price and no amount limit: those belong to the repayment plan.
            'min_amount' => ['prohibited'],
            'max_amount' => ['prohibited'],
            'interest_rate' => ['prohibited'],
            'fee_rate' => ['prohibited'],
        ];
    }

    /** A product goes only under an active type, and its default plan must be active and cover every way it lends. */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }
            $current = $this->current();
            $typeId = (int) $this->input('loan_type_id', $current?->loan_type_id);
            // A product already under a type that was switched off since stays editable.
            if ($typeId !== $current?->loan_type_id && ! LoanType::whereKey($typeId)->where('is_active', true)->exists()) {
                $v->errors()->add('loan_type_id', __('Choose an active loan type.'));
            }
            $code = $this->exists('default_plan_code') ? $this->input('default_plan_code') : $current?->default_plan_code;
            $mode = $this->input('lending_mode', $current?->lending_mode);
            // An unchanged default is not checked again, so a product stays editable after its plan is archived.
            if (! $code || ($current && $code === $current->default_plan_code && $mode === $current->lending_mode)) {
                return;
            }
            $plans = RepaymentPlan::where('code', $code)->activeOn(now('Asia/Kolkata')->toDateString())
                ->whereIn('loan_type', $mode === 'both' ? ['both'] : [$mode, 'both']);
            if (! $plans->exists()) {
                $v->errors()->add('default_plan_code', __('Choose an active repayment plan that covers the lending mode of this product.'));
            }
        });
    }

    private function current(): ?LoanProduct
    {
        $id = $this->route('loan_product');

        return $id ? LoanProduct::find($id) : null;
    }
}
