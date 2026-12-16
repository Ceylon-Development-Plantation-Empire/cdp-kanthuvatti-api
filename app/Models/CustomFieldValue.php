<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomFieldValue extends Model
{
    protected $fillable = [
        'custom_field_id', 'member_id', 'loan_id', 'member_group_id', 'centre_id',
        'value_text', 'value_number', 'value_date', 'value_bool', 'updated_by',
    ];

    public function field()
    {
        return $this->belongsTo(CustomField::class, 'custom_field_id');
    }

    /** The answer as the API gives it. */
    public function value(CustomField $field): mixed
    {
        $raw = $this->{$field->valueColumn()};

        return match (true) {
            $raw === null => null,
            $field->field_type === 'number' => (float) $raw,
            $field->field_type === 'date' => substr((string) $raw, 0, 10),
            $field->field_type === 'yes_no' => (bool) $raw,
            default => $raw,
        };
    }
}
