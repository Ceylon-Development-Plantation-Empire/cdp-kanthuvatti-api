<?php

namespace App\Http\Requests;

use App\Rules\WholeRupees;

class GroupLoanPaymentRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            // Left out: the money is shared out in proportion to what each member still owes.
            'member_id' => ['nullable', 'integer'],
            'amount' => ['required', 'decimal:0,2', new WholeRupees, 'gt:0', 'max:999999999999'],
            'collected_on' => ['nullable', 'date_format:Y-m-d'],
            'backdate_reason' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ];
    }
}
