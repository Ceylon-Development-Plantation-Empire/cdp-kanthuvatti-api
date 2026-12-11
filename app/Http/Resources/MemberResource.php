<?php

namespace App\Http\Resources;

use App\Support\SensitiveValue;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Member */
class MemberResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            ...$this->only([
                'id', 'member_no', 'branch_id', 'group_id', 'district_id', 'name_ta', 'name_en', 'husband_name_ta',
                'husband_name_en', 'gender', 'address', 'pincode', 'mobile1', 'mobile2', 'occupation',
                'monthly_income', 'bank_name', 'bank_ifsc', 'status',
            ]),
            'dob' => $this->dob?->toDateString(),
            'joined_group_on' => $this->joined_group_on?->toDateString(),
            'aadhaar_masked' => SensitiveValue::mask($this->aadhaar_last4),
            'bank_account_masked' => $this->bank_account_last4 ? 'XXXX '.$this->bank_account_last4 : null,
            'centre_id' => $this->group?->centre_id,
            'branch_name' => $this->branch?->name,
            'centre_name' => $this->group?->centre?->name,
            'group_code' => $this->group?->code,
            'district_name' => \App\Support\Localized::name($this->district),
            'nominee_name_ta' => $this->nominee?->name_ta,
            'nominee_name_en' => $this->nominee?->name_en,
            'nominee_mobile' => $this->nominee?->mobile,
            'relationship_id' => $this->nominee?->relationship_id,
            'relationship_name' => \App\Support\Localized::name($this->nominee?->relationship),
        ];
    }
}
