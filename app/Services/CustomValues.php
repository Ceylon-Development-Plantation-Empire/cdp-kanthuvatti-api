<?php

namespace App\Services;

use App\Exceptions\RuleException;
use App\Models\CustomField;
use App\Models\CustomFieldValue;
use App\Traits\ActivityLogTrait;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Answers to the fields staff define themselves (spec section 5C). */
class CustomValues
{
    use ActivityLogTrait;

    /** @return array<string, list<string>> keyed custom_fields.{code} */
    public function errors(string $appliesTo, mixed $input, bool $creating): array
    {
        if ($input !== null && ! is_array($input)) {
            return ['custom_fields' => ['Send custom fields as code and value pairs.']];
        }
        $input ??= [];
        $fields = CustomField::where('applies_to', $appliesTo)->where('is_active', true)->get()->keyBy('code');
        $errors = [];
        foreach (array_diff(array_keys($input), $fields->keys()->all()) as $code) {
            $errors["custom_fields.{$code}"] = ['There is no such field.'];
        }
        foreach ($fields as $code => $field) {
            if (! array_key_exists($code, $input) && ! $creating) {
                continue;
            }
            $check = Validator::make(['value' => $input[$code] ?? null], ['value' => $this->rules($field)], [], ['value' => $field->label_en]);
            if ($check->fails()) {
                $errors["custom_fields.{$code}"] = $check->errors()->get('value');
            }
        }

        return $errors;
    }

    /** Stores what was sent and logs each change with the old and new value. */
    public function save(string $appliesTo, Model $owner, ?array $input, int $userId): void
    {
        if (! $input) {
            return;
        }
        $fields = CustomField::where('applies_to', $appliesTo)->whereIn('code', array_keys($input))->get()->keyBy('code');
        foreach ($fields as $code => $field) {
            $row = $owner->customFieldValues()->where('custom_field_id', $field->id)->first();
            $old = $row?->value($field);
            $new = $input[$code];
            if ($new === null || $new === '') {
                $row?->delete();
                $new = null;
            } else {
                $row = $owner->customFieldValues()->updateOrCreate(
                    ['custom_field_id' => $field->id],
                    [$field->valueColumn() => $new, 'updated_by' => $userId],
                );
                $new = $row->fresh()->value($field);
            }
            if ($old !== $new) {
                $this->logActivity('UPDATE', 'Custom field value', "Changed {$code} of {$appliesTo} {$owner->getKey()}", [
                    'field' => $code, 'owner' => $appliesTo, 'owner_id' => $owner->getKey(), 'old' => $old, 'new' => $new,
                ]);
            }
        }
    }

    /** {code: {label_ta, label_en, type, value}}, including fields since switched off. */
    public function present(Model $owner): object
    {
        return (object) $this->format($owner->customFieldValues()->with('field')->get());
    }

    /** Adds the show_in_list answers to every record of a page, in one query. */
    public function presentList(Collection $owners): void
    {
        $owners->load(['customFieldValues' => fn ($q) => $q->whereHas('field', fn ($f) => $f->where('show_in_list', true))->with('field')]);
        $owners->each(function (Model $owner) {
            $owner->setAttribute('custom_fields', (object) $this->format($owner->customFieldValues));
            $owner->unsetRelation('customFieldValues');
        });
    }

    /** cf[code]=value, or cf[code][from] / cf[code][to] for numbers and dates. */
    public function filter(Builder $query, string $appliesTo, mixed $filters): void
    {
        if (! $filters) {
            return;
        }
        if (! is_array($filters)) {
            throw new RuleException('Search custom fields as cf[code]=value.', 'cf');
        }
        $fields = CustomField::where('applies_to', $appliesTo)->where('is_searchable', true)->get()->keyBy('code');
        foreach ($filters as $code => $wanted) {
            $field = $fields->get($code) ?? throw new RuleException('This field cannot be searched.', "cf.{$code}");
            $column = $field->valueColumn();
            $ranged = is_array($wanted);
            if ($ranged && ! in_array($field->field_type, ['number', 'date'], true)) {
                throw new RuleException('Only numbers and dates can be searched by range.', "cf.{$code}");
            }
            $query->whereHas('customFieldValues', function ($values) use ($field, $column, $wanted, $ranged) {
                $values->where('custom_field_id', $field->id);
                if (! $ranged) {
                    $values->where($column, $field->field_type === 'yes_no' ? filter_var($wanted, FILTER_VALIDATE_BOOLEAN) : $wanted);

                    return;
                }
                foreach (['from' => '>=', 'to' => '<='] as $key => $operator) {
                    if (isset($wanted[$key]) && $wanted[$key] !== '') {
                        $values->where($column, $operator, $wanted[$key]);
                    }
                }
            });
        }
    }

    /** @param  Collection<int, CustomFieldValue>  $values */
    private function format(Collection $values): array
    {
        return $values->sortBy(fn (CustomFieldValue $v) => [$v->field->sort_order, $v->field->id])
            ->mapWithKeys(fn (CustomFieldValue $v) => [$v->field->code => [
                'label_ta' => $v->field->label_ta, 'label_en' => $v->field->label_en,
                'type' => $v->field->field_type, 'value' => $v->value($v->field),
            ]])->all();
    }

    private function rules(CustomField $field): array
    {
        $rules = [$field->is_required ? 'required' : 'nullable'];
        $pattern = $field->pattern ? ['regex:~'.str_replace('~', '\~', $field->pattern).'~u'] : [];
        $limits = fn () => array_values(array_filter([
            $field->min_value !== null ? "min:{$field->min_value}" : null,
            $field->max_value !== null ? "max:{$field->max_value}" : null,
        ]));

        return array_merge($rules, match ($field->field_type) {
            'number' => ['numeric', 'between:-99999999999999,99999999999999', ...$limits()],
            'date' => ['date_format:Y-m-d'],
            'select' => [Rule::in(array_column($field->options ?? [], 'value'))],
            'yes_no' => ['boolean'],
            'phone' => ['regex:/^[6-9][0-9]{9}$/', ...$pattern],
            default => ['string', 'max:'.($field->max_length ?: 500), ...$pattern],
        });
    }
}
