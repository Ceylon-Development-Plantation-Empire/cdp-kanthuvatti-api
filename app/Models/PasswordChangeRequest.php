<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Someone asking for their own password to change. Only the hash is ever stored, and only until decided. */
class PasswordChangeRequest extends Model
{
    protected $fillable = ['user_id', 'password_hash', 'reason', 'status', 'open_marker', 'decided_by', 'decided_at', 'decision_reason'];

    protected $casts = ['decided_at' => 'datetime'];

    protected $hidden = ['password_hash', 'open_marker'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
