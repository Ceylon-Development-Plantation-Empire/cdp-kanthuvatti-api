<?php

namespace App\Http\Requests;

use App\Models\MemberGroupCategory;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveMemberGroupCategoryRequest extends KitFormRequest
{
    public function rules(): array
    {
        $id = $this->route('member_group_category');
        $required = $id ? 'sometimes' : 'required';

        return [
            'code' => [$required, 'string', 'max:30', Rule::unique('member_group_categories', 'code')->ignore($id)],
            'name' => [$required, 'string', 'max:150', Rule::unique('member_group_categories', 'name')->ignore($id)],
            'description' => ['nullable', 'string', 'max:500'],
            'min_members' => [$required, 'integer', 'min:1', 'max:1000'],
            'max_members' => [$required, 'integer', 'min:1', 'max:1000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            if ($v->errors()->hasAny(['min_members', 'max_members'])) {
                return;
            }
            $current = $this->route('member_group_category')
                ? MemberGroupCategory::find($this->route('member_group_category')) : null;
            $min = $this->input('min_members', $current?->min_members);
            $max = $this->input('max_members', $current?->max_members);
            if ($min !== null && $max !== null && (int) $min > (int) $max) {
                $v->errors()->add('max_members', __('The maximum cannot be less than the minimum.'));
            }
        });
    }
}
