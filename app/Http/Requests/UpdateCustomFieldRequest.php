<?php

namespace App\Http\Requests;

use App\Models\CustomField;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateCustomFieldRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'applies_to' => ['prohibited'],
            'code' => ['prohibited'],
            'field_type' => ['sometimes', Rule::in(CustomField::TYPES)],
        ] + CreateCustomFieldRequest::shared('sometimes');
    }

    public function after(): array
    {
        return [function (Validator $v) {
            $field = CustomField::find($this->route('custom_field'));
            if (! $field || $v->errors()->isNotEmpty()) {
                return;
            }
            $type = $this->input('field_type', $field->field_type);
            if ($type !== $field->field_type && $field->values()->exists()) {
                $v->errors()->add('field_type', 'The type cannot change once values exist.');

                return;
            }
            $options = $this->exists('options') ? (array) $this->input('options') : (array) $field->options;
            if ($type !== 'select') {
                return;
            }
            if (! $options) {
                $v->errors()->add('options', 'A select field needs at least one option.');
            }
            $used = $field->values()->whereNotIn('value_text', array_column($options, 'value'))->distinct()->pluck('value_text');
            if ($used->isNotEmpty()) {
                $v->errors()->add('options', "These options are in use and cannot be removed: {$used->implode(', ')}.");
            }
        }];
    }
}
