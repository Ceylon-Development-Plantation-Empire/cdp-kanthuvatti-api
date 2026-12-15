<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApprovalLevel extends Model
{
    protected $fillable = ['applies_to', 'level_no', 'name', 'permission_id', 'min_amount', 'max_amount', 'target_days', 'is_active'];

    protected $casts = [
        'is_active' => 'boolean',
        'level_no' => 'integer',
        'min_amount' => 'decimal:2',
        'max_amount' => 'decimal:2',
    ];

    public function permission()
    {
        return $this->belongsTo(Permission::class);
    }

    /** The permission of a level is named after it, and is created with the first level that needs it. */
    public static function permissionFor(string $appliesTo, int $levelNo): Permission
    {
        $module = ucfirst($appliesTo);

        return Permission::firstOrCreate(
            ['name' => "{$module} Approve Level {$levelNo}", 'guard_name' => 'api'],
            ['group_name' => "{$module} Management Permissions"],
        );
    }
}
