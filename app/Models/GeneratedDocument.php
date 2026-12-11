<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class GeneratedDocument extends Model
{
    use \App\Traits\BelongsToBranch;
    use HasFactory;

    protected $fillable = [
        'document_no',
        'template_id',
        'template_version',
        'documentable_type',
        'documentable_id',
        'locale',
        'data_snapshot',
        'file_path',
        'sha256',
        'pages',
        'signed_status',
        'generated_by',
        'generated_at',
        'print_count',
    ];

    protected $casts = [
        'data_snapshot' => 'array',
        'pages' => 'integer',
    ];

    public function template()
    {
        return $this->belongsTo(DocumentTemplate::class);
    }

    /** The branch that owns the member or loan this document was printed for. */
    public function branchId(): ?int
    {
        return $this->branch_id;
    }

    protected function inheritedBranchId(): ?int
    {
        return match ($this->documentable_type) {
            Member::class => Member::withoutGlobalScope('branch_scope')->withTrashed()->find($this->documentable_id)?->branch_id,
            Centre::class => Centre::withoutGlobalScope('branch_scope')->find($this->documentable_id)?->branch_id,
            Loan::class => Loan::withoutGlobalScope('branch_scope')->find($this->documentable_id)?->branch_id,
            default => null,
        };
    }

    public function signers()
    {
        return $this->hasMany(DocumentSigner::class);
    }
}
