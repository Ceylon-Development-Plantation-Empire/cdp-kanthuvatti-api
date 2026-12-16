<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RepaymentPlanDocumentType extends Model
{
    protected $fillable = ['repayment_plan_id', 'document_type_id', 'requirement'];

    public function documentType()
    {
        return $this->belongsTo(DocumentType::class);
    }
}
