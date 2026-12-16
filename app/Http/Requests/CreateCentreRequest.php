<?php

namespace App\Http\Requests;

use App\Models\Setting;
use App\Services\CustomValues;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CreateCentreRequest extends KitFormRequest
{
    public function rules(): array
    {
        $required = $this->creating() ? 'required' : 'sometimes';

        return [
            'branch_id' => [$required, 'integer', 'exists:branches,id'],
            'territory_id' => [$required, 'integer', 'exists:territories,id'],
            'code' => [$required, 'string', 'max:30', Rule::unique('centres', 'code')->ignore($this->route('centre'))],
            'name' => [$required, 'string', 'max:150'],
            'meeting_day' => [$required, 'integer', Rule::in(Setting::get('lookup.meeting_days'))],
            'meeting_place' => ['nullable', 'string', 'max:255'],
            'field_officer_id' => ['nullable', 'integer', 'exists:employees,id'],
            'formed_on' => [$required, 'date', 'before_or_equal:today'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            foreach (app(CustomValues::class)->errors('centre', $this->input('custom_fields'), $this->creating()) as $field => $messages) {
                foreach ($messages as $message) {
                    $v->errors()->add($field, $message);
                }
            }
        });
    }

    protected function creating(): bool
    {
        return true;
    }
}
