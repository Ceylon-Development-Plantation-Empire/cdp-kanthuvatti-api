<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One approval of a new loan beside an earlier written-off loan. Append-only: a row is never deleted,
 * and the only change allowed is that a valid row becomes superseded or invalidated, with its reason.
 */
class LoanEligibilityOverride extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $hidden = ['valid_marker'];

    protected $casts = ['balance_at_approval' => 'decimal:2', 'approved_at' => 'datetime', 'invalidated_at' => 'datetime', 'balance_at_invalidation' => 'decimal:2'];

    /** The only columns that may change once a row exists. */
    private const CLOSING = [
        'status', 'invalidation_reason', 'invalidated_at', 'superseded_by_id', 'invalidation_event', 'invalidating_payment_id',
        'invalidating_receipt_no', 'invalidating_loan_id', 'invalidating_loan_no', 'balance_at_invalidation', 'invalidated_by',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $row) {
            $other = array_diff(array_keys($row->getDirty()), self::CLOSING);
            if ($other || ($row->isDirty('status') && $row->getOriginal('status') !== 'valid' && $row->status === 'valid')) {
                throw new LogicException('An override record is history and cannot be edited.');
            }
            if ($row->getOriginal('status') !== 'valid' && array_diff(array_keys($row->getDirty()), ['superseded_by_id'])) {
                throw new LogicException('An override record is history and cannot be edited.');
            }
        });
        static::deleting(function () {
            throw new LogicException('An override record is history and cannot be deleted.');
        });
    }

    public function loan()
    {
        return $this->belongsTo(Loan::class);
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
