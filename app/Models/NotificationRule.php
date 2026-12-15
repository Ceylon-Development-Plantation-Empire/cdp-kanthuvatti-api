<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** When something has waited too long, who hears of it. One recipient per row. */
class NotificationRule extends Model
{
    /** Looked for by notifications:run, after the rule's working days. */
    public const TIMED = [
        'collection_not_entered', 'collection_not_verified', 'approval_waiting', 'signed_copy_waiting',
        'installment_due', 'installment_overdue',
    ];

    /** Told the moment a member or loan moves; the offset and repeat do not apply. */
    public const WORKFLOW = [
        'workflow_waiting', 'workflow_on_hold', 'workflow_reopened', 'workflow_reopen_refused', 'workflow_rejected', 'workflow_approved',
        'workflow_auto_rejected',
    ];

    public const EVENTS = [...self::TIMED, ...self::WORKFLOW];

    public const CHANNELS = ['database', 'sms', 'mail'];

    public const RECIPIENTS = ['permission', 'reporting_manager', 'record_owner', 'email'];

    protected $fillable = [
        'event_key', 'name', 'recipient_type', 'recipient_permission_id', 'recipient_email', 'channels',
        'offset_working_days', 'repeat_working_days', 'is_active',
    ];

    protected $attributes = ['offset_working_days' => 0, 'is_active' => true];

    protected $casts = ['channels' => 'array', 'offset_working_days' => 'integer', 'repeat_working_days' => 'integer', 'is_active' => 'boolean'];

    public function permission()
    {
        return $this->belongsTo(Permission::class, 'recipient_permission_id');
    }

    public function deliveries()
    {
        return $this->hasMany(NotificationDelivery::class);
    }
}
