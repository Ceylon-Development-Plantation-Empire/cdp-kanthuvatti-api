<?php

namespace App\Http\Requests;

class ChangePasswordRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string'],
            // Same policy as the kit's CreateUserRequest.
            'password' => ['required', 'string', 'min:8', 'regex:/[A-Z]/', 'regex:/[a-z]/', 'regex:/[0-9]/', 'regex:/[@$!%*#?&]/', 'confirmed', 'different:current_password'],
        ];
    }
}
