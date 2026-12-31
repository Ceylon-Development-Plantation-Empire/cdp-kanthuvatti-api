<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One instalment date set or moved by hand: append-only history. */
class LoanDueDateChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['loan_id', 'installment_no', 'old_date', 'new_date', 'reason', 'user_id'];

    protected $casts = ['installment_no' => 'integer', 'old_date' => 'date:Y-m-d', 'new_date' => 'date:Y-m-d'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
