<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NotificationDelivery extends Model
{
    protected $fillable = ['notification_rule_id', 'record_key', 'channel', 'recipient', 'status', 'error', 'sent_at'];

    protected $casts = ['sent_at' => 'datetime'];

    public function rule()
    {
        return $this->belongsTo(NotificationRule::class, 'notification_rule_id');
    }
}
