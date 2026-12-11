<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NotificationRule extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['offset_working_days' => 'integer', 'repeat_working_days' => 'integer', 'is_active' => 'boolean'];

    public function recipients()
    {
        return $this->hasMany(NotificationRecipient::class, 'rule_id');
    }
}
