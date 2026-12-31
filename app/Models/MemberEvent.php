<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MemberEvent extends Model
{
    protected $fillable = ['member_id', 'event', 'from_status', 'to_status', 'level_no', 'reason', 'user_id', 'occurred_at'];

    protected $casts = ['occurred_at' => 'datetime', 'level_no' => 'integer'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** Names, not ids: who did it, with "System" for the scheduled job. */
    public function present(): array
    {
        return [
            'event' => $this->event, 'from_status' => $this->from_status, 'to_status' => $this->to_status,
            'level_no' => $this->level_no, 'reason' => $this->reason,
            'user_name' => $this->user_id ? $this->user?->name : 'System',
            'employee_code' => $this->user?->employee?->employee_code,
            'occurred_at' => $this->occurred_at->toIso8601String(),
        ];
    }
}
