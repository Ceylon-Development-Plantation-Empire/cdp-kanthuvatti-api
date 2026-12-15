<?php

namespace App\Http\Requests;

use App\Models\MemberGroup;
use App\Services\CustomValues;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CreateMemberGroupRequest extends KitFormRequest
{
    public function rules(): array
    {
        $required = $this->creating() ? 'required' : 'sometimes';

        return [
            // A group does not move between centres: its members and history belong there.
            'centre_id' => $this->creating() ? ['required', 'integer', 'exists:centres,id'] : ['prohibited'],
            'code' => [$required, 'string', 'max:30', Rule::unique('member_groups', 'code')->ignore($this->route('member_group'))],
            'name' => ['nullable', 'string', 'max:150'],
            'gender_policy' => [$required, Rule::in(MemberGroup::GENDER_POLICIES)],
            'formed_on' => [$required, 'date', 'before_or_equal:today'],
            'dissolved_on' => ['nullable', 'date', 'before_or_equal:today'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            foreach (app(CustomValues::class)->errors('member_group', $this->input('custom_fields'), $this->creating()) as $field => $messages) {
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
