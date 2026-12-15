<?php

namespace App\Http\Requests;

use App\Models\Setting;
use Illuminate\Validation\Rule;

class DisburseLoanRequest extends KitFormRequest
{
    public function rules(): array
    {
        $mode = $this->input('payout_mode');

        return [
            'payout_mode' => ['required', Rule::in(Setting::get('loan.payout_modes'))],
            // Money that leaves through a bank has a reference to trace it by.
            'payout_reference' => [$mode === 'cash' ? 'nullable' : 'required', 'string', 'max:100'],
            'disbursed_on' => ['nullable', 'date_format:Y-m-d'],
            'backdate_reason' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ];
    }
}
