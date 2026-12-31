<?php

namespace App\Http\Requests;

use App\Models\ApprovalLevel;
use Illuminate\Validation\Validator;

class UpdateApprovalLevelRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            // The permission is named after these two, so they never change.
            'applies_to' => ['prohibited'],
            'level_no' => ['prohibited'],
            'name' => ['sometimes', 'string', 'max:255'],
            'min_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'max_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'target_days' => ['sometimes', 'integer', 'between:0,365'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $v) {
            $level = ApprovalLevel::find($this->route('approval_level'));
            $min = $this->exists('min_amount') ? $this->input('min_amount') : $level?->min_amount;
            $max = $this->exists('max_amount') ? $this->input('max_amount') : $level?->max_amount;
            if ($v->errors()->isEmpty() && $min !== null && $max !== null && $max < $min) {
                $v->errors()->add('max_amount', 'The max amount must not be below the min amount.');
            }
        }];
    }
}
