<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class MemberDocument extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'member_id', 'loan_id', 'document_type_id', 'version', 'file_path', 'original_name', 'mime_type', 'file_size_kb',
        'sha256', 'uploaded_by', 'status', 'rejection_reason', 'verified_by', 'verified_at', 'deleted_by',
    ];

    // The path stays on the server: files are only ever streamed.
    protected $hidden = ['file_path'];

    protected $casts = ['verified_at' => 'datetime', 'version' => 'integer'];

    public function loan()
    {
        return $this->belongsTo(Loan::class);
    }

    public function documentType()
    {
        return $this->belongsTo(DocumentType::class);
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function verifier()
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
