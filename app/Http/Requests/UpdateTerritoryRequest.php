<?php

namespace App\Http\Requests;

use App\Models\Territory;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateTerritoryRequest extends KitFormRequest
{
    public function rules(): array
    {
        $territory = Territory::find($this->route('territory'));

        return [
            'level' => ['prohibited'],
            'code' => ['sometimes', 'string', 'max:20', Rule::unique('territories')->where('level', $territory?->level)->ignore($territory?->id)],
            'census_code' => ['nullable', 'string', 'max:10'],
            'name_en' => ['sometimes', 'string', 'max:150'],
            'name_ta' => ['nullable', 'string', 'max:150'],
            'parent_id' => ['nullable', 'integer', 'exists:territories,id'],
            'province_id' => ['nullable', 'integer', 'exists:provinces,id'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $v) {
            $territory = Territory::find($this->route('territory'));
            if ($territory && $v->errors()->isEmpty()) {
                CreateTerritoryRequest::checkPlace($v, $territory->level,
                    $this->input('parent_id', $territory->parent_id), $this->input('province_id', $territory->province_id));
            }
        }];
    }
}
