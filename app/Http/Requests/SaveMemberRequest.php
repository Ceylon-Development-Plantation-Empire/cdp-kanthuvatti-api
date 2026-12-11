<?php

namespace App\Http\Requests;

use App\Rules\Aadhaar;
use App\Support\SensitiveValue;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $id = $this->route('id');
        $required = $id ? 'sometimes' : 'required';
        $mobile = 'regex:/^[6-9][0-9]{9}$/';

        return [
            'group_id' => [$required, 'integer', 'exists:groups,id'],
            'joined_group_on' => [$required, 'date', 'before_or_equal:today'],
            'name_ta' => [$required, 'string', 'max:120'],
            'name_en' => ['nullable', 'string', 'max:120'],
            'husband_name_ta' => [$required, 'string', 'max:120'],
            'husband_name_en' => ['nullable', 'string', 'max:120'],
            'gender' => ['sometimes', Rule::in(['female', 'male', 'other'])],
            'address' => [$required, 'string', 'max:500'],
            'district_id' => [$required, 'integer', 'exists:districts,id'],
            'pincode' => ['nullable', 'digits:6'],
            'mobile1' => [$required, $mobile],
            'mobile2' => ['nullable', $mobile],
            'dob' => ['nullable', 'date', 'before:today'],
            'occupation' => ['nullable', 'string', 'max:80'],
            'monthly_income' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'aadhaar' => ['nullable', 'string', new Aadhaar, function (string $attribute, mixed $value, \Closure $fail) use ($id) {
                $taken = \App\Models\Member::withoutGlobalScope('branch_scope')->withTrashed()
                    ->where('aadhaar_hash', SensitiveValue::hash((string) $value))
                    ->when($id, fn ($q) => $q->whereKeyNot($id))
                    ->exists();
                if ($taken) {
                    $fail('This Aadhaar number is already registered to another member.');
                }
            }],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'bank_account' => ['nullable', 'regex:/^[0-9]{6,20}$/'],
            'bank_ifsc' => ['nullable', 'regex:/^[A-Z]{4}0[A-Z0-9]{6}$/'],
            'status' => ['sometimes', Rule::in(['ACTIVE', 'INACTIVE', 'EXITED'])],
            'nominee_name_ta' => [$required, 'string', 'max:120'],
            'nominee_name_en' => ['nullable', 'string', 'max:120'],
            'relationship_id' => [$required, 'integer', 'exists:relationships,id'],
            'nominee_mobile' => ['nullable', $mobile],
            'member_photo' => [$id ? 'nullable' : 'required', 'image', 'mimes:jpg,jpeg,png', 'max:2048'],
            'nominee_photo' => [$id ? 'nullable' : 'required', 'image', 'mimes:jpg,jpeg,png', 'max:2048'],
        ];
    }
}
