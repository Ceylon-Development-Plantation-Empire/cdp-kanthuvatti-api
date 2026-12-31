<?php

namespace App\Http\Requests;

class TransferMemberRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'member_group_id' => ['required', 'integer', 'exists:member_groups,id'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}
