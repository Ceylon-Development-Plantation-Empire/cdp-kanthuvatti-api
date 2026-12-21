<?php

namespace App\Http\Requests;

use App\Rules\WholeRupees;
class LoanPaymentRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'amount' => ['required', 'decimal:0,2', new WholeRupees, 'gt:0', 'max:999999999999'],
            'payer_member_id' => ['nullable', 'integer', 'exists:members,id'],
            'collected_on' => ['nullable', 'date_format:Y-m-d'],
            'backdate_reason' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ];
    }
}
