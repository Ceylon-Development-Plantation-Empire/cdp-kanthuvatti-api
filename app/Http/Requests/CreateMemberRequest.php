<?php

namespace App\Http\Requests;

use App\Models\Member;
use App\Models\Setting;
use App\Rules\Aadhaar;
use App\Services\CustomValues;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CreateMemberRequest extends KitFormRequest
{
    public function rules(): array
    {
        $required = $this->creating() ? 'required' : 'sometimes';
        $mobile = 'regex:/^[6-9][0-9]{9}$/';

        return [
            'member_group_id' => [$required, 'integer', 'exists:member_groups,id'],
            'territory_id' => [$required, 'integer', 'exists:territories,id'],
            'joined_group_on' => [$required, 'date', 'before_or_equal:today'],
            'name_ta' => [$required, 'string', 'max:150'],
            'name_en' => ['nullable', 'string', 'max:150'],
            'marital_status' => [$required, Rule::in(Setting::get('lookup.marital_statuses'))],
            // Required, or refused, by the marital status: MemberRules decides.
            'husband_name_ta' => ['nullable', 'string', 'max:150'],
            'husband_name_en' => ['nullable', 'string', 'max:150'],
            'gender' => [$required, Rule::in(Setting::get('lookup.genders'))],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'address' => [$required, 'string', 'max:500'],
            'pincode' => ['nullable', 'digits:6'],
            'mobile1' => [$required, $mobile],
            'mobile2' => ['nullable', $mobile],
            'occupation' => ['nullable', 'string', 'max:80'],
            'monthly_income' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            // Which of these are needed follows the nationality: MemberRules decides (spec 5D).
            'nationality_country_id' => [$required, 'integer', 'exists:countries,id'],
            'aadhaar' => ['nullable', 'string', new Aadhaar],
            'pan' => ['nullable', 'string', 'regex:'.Member::PAN],
            'foreign_id_type' => ['nullable', Rule::in(Setting::get('kyc.foreign_id_types'))],
            'foreign_id_number' => ['nullable', 'string', 'regex:/^[A-Za-z0-9 -]{4,30}$/'],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'bank_account' => ['nullable', 'regex:/^[0-9]{6,20}$/'],
            'bank_ifsc' => ['nullable', 'regex:/^[A-Z]{4}0[A-Z0-9]{6}$/'],
            'nominee_name_ta' => ['nullable', 'string', 'max:150'],
            'nominee_name_en' => ['nullable', 'string', 'max:150'],
            'nominee_relationship' => ['nullable', Rule::in(Setting::get('lookup.relationships'))],
            'nominee_mobile' => ['nullable', $mobile],
            'nominee_aadhaar' => ['nullable', 'string', new Aadhaar],
            'nominee_address' => ['nullable', 'string', 'max:500'],
            // Only the approval cycle moves these.
            'status' => ['prohibited'],
            'member_no' => ['prohibited'],
            'risk_flag' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            foreach (app(CustomValues::class)->errors('member', $this->input('custom_fields'), $this->creating()) as $field => $messages) {
                foreach ($messages as $message) {
                    $v->errors()->add($field, $message);
                }
            }
        });
    }

    protected function creating(): bool
    {
        return true;
    }
}
