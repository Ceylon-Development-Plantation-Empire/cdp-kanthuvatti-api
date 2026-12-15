<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomField extends Model
{
    public const APPLIES_TO = ['member', 'loan', 'member_group', 'centre'];

    public const TYPES = ['text', 'number', 'date', 'select', 'yes_no', 'phone'];

    protected $fillable = [
        'applies_to', 'code', 'label_ta', 'label_en', 'field_type', 'options', 'is_required', 'min_value', 'max_value',
        'max_length', 'pattern', 'is_searchable', 'show_in_list', 'sort_order', 'is_active', 'created_by',
    ];

    protected $casts = [
        'options' => 'array', 'is_required' => 'boolean', 'is_searchable' => 'boolean', 'show_in_list' => 'boolean',
        'is_active' => 'boolean', 'min_value' => 'float', 'max_value' => 'float',
    ];

    public function values()
    {
        return $this->hasMany(CustomFieldValue::class);
    }

    /** The column of custom_field_values that holds this field's answers. */
    public function valueColumn(): string
    {
        return match ($this->field_type) {
            'number' => 'value_number',
            'date' => 'value_date',
            'yes_no' => 'value_bool',
            default => 'value_text',
        };
    }
}
