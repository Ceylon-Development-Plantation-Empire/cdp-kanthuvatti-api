<?php

namespace App\Http\Requests;

use App\Models\Territory;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CreateTerritoryRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'level' => ['required', Rule::in(array_keys(Territory::PARENTS))],
            'code' => ['required', 'string', 'max:20', Rule::unique('territories')->where('level', $this->input('level'))],
            'census_code' => ['nullable', 'string', 'max:10'],
            'name_en' => ['required', 'string', 'max:150'],
            'name_ta' => ['nullable', 'string', 'max:150'],
            'parent_id' => ['nullable', 'integer', 'exists:territories,id'],
            'province_id' => ['nullable', 'integer', 'exists:provinces,id'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [fn (Validator $v) => $v->errors()->isEmpty()
            && self::checkPlace($v, $this->input('level'), $this->input('parent_id'), $this->input('province_id'))];
    }

    public static function checkPlace(Validator $validator, string $level, mixed $parentId, mixed $provinceId): void
    {
        $allowed = Territory::PARENTS[$level];

        if ($allowed === []) {
            if ($parentId) {
                $validator->errors()->add('parent_id', "A {$level} has no parent.");
            }
            if (! $provinceId) {
                $validator->errors()->add('province_id', "A {$level} needs a province.");
            }

            return;
        }
        if ($provinceId) {
            $validator->errors()->add('province_id', "A {$level} takes its province from its parent.");
        }
        if (! $parentId || ! in_array(Territory::find($parentId)?->level, $allowed, true)) {
            $validator->errors()->add('parent_id', "A {$level} needs a parent of level: ".implode(' or ', $allowed).'.');
        }
    }
}
