<?php

namespace App\Http\Resources;

use App\Models\Permission;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\User */
class AuthUserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $permissions = $this->hasRole('Super Admin')
            ? Permission::where('guard_name', 'api')->pluck('name')
            : $this->getAllPermissions()->pluck('name');

        return [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'email' => $this->email,
            'user_type' => $this->user_type,
            'roles' => $this->getRoleNames()->values(),
            'permissions' => $permissions->values(),
            'must_change_password' => (bool) $this->must_change_password,
        ];
    }
}
