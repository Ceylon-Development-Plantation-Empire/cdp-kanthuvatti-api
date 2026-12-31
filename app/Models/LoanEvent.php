<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LoanEvent extends Model
{
    protected $fillable = ['loan_id', 'risk_acknowledged', 'event', 'from_status', 'to_status', 'level_no', 'reason', 'user_id', 'occurred_at', 'effective_on', 'idempotency_key'];

    protected $casts = ['occurred_at' => 'datetime', 'level_no' => 'integer', 'risk_acknowledged' => 'boolean', 'effective_on' => 'date:Y-m-d'];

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
            'effective_on' => $this->effective_on?->toDateString(),
        ];
    }
}
