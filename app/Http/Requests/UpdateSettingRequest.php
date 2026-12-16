<?php

namespace App\Http\Requests;

use App\Support\SettingRegistry;

class UpdateSettingRequest extends KitFormRequest
{
    public function rules(): array
    {
        $definition = SettingRegistry::definitions()[$this->route('key')] ?? null;
        if (! $definition) {
            return []; // the controller answers 404
        }

        return [
            'value' => ['present', ...$definition[1]],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
        ] + (isset($definition[2]) ? ['value.*' => $definition[2]] : []);
    }
}
