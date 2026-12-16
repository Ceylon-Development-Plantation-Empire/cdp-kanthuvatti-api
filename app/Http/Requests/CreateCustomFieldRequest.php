<?php

namespace App\Http\Requests;

use App\Models\CustomField;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CreateCustomFieldRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'applies_to' => ['required', Rule::in(CustomField::APPLIES_TO)],
            'code' => ['required', 'string', 'max:50', 'regex:/^[a-z0-9_]+$/', Rule::unique('custom_fields')->where('applies_to', (string) $this->input('applies_to'))],
            'field_type' => ['required', Rule::in(CustomField::TYPES)],
        ] + self::shared('required');
    }

    public static function shared(string $required): array
    {
        return [
            'label_ta' => [$required, 'string', 'max:150'],
            'label_en' => [$required, 'string', 'max:150'],
            'options' => ['nullable', 'array', 'max:100'],
            'options.*.value' => ['required', 'string', 'max:100', 'distinct'],
            'options.*.label_ta' => ['required', 'string', 'max:150'],
            'options.*.label_en' => ['required', 'string', 'max:150'],
            'is_required' => ['sometimes', 'boolean'],
            'min_value' => ['nullable', 'numeric'],
            'max_value' => ['nullable', 'numeric'],
            'max_length' => ['nullable', 'integer', 'between:1,500'],
            'pattern' => ['nullable', 'string', 'max:200', function (string $attribute, mixed $value, \Closure $fail) {
                if (@preg_match('~'.str_replace('~', '\~', (string) $value).'~u', '') === false) {
                    $fail('This pattern is not a valid regular expression.');
                }
            }],
            'is_searchable' => ['sometimes', 'boolean'],
            'show_in_list' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'between:0,65535'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $v) {
            if ($v->errors()->isEmpty() && $this->input('field_type') === 'select' && ! $this->input('options')) {
                $v->errors()->add('options', 'A select field needs at least one option.');
            }
        }];
    }
}
