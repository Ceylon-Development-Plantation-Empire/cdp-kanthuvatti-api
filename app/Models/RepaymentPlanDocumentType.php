<?php

namespace App\Models;

use App\Exceptions\RuleException;
use Illuminate\Database\Eloquent\Model;

class RepaymentPlanDocumentType extends Model
{
    protected $fillable = ['repayment_plan_id', 'document_type_id', 'requirement'];

    public const LOCKED = 'Loan documents can be changed only on a draft version. Make a new version.';

    protected static function booted(): void
    {
        $guard = function (self $rule) {
            if (RepaymentPlan::whereKey($rule->repayment_plan_id)->where('status', '!=', RepaymentPlan::DRAFT)->exists()) {
                throw new RuleException(self::LOCKED, 'documents');
            }
        };
        static::saving($guard);
        static::deleting($guard);
    }

    public function documentType()
    {
        return $this->belongsTo(DocumentType::class);
    }
}
