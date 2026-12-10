<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SignedCopyUpload extends Model
{
    use HasFactory;

    protected $fillable = [
        'generated_document_id',
        'file_path',
        'mime',
        'pages',
        'sha256',
        'uploaded_by',
        'uploaded_at',
        'review_status',
        'reviewed_by',
        'reviewed_at',
        'review_remarks',
    ];

    protected $casts = [
        'pages' => 'integer',
        'uploaded_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    public function generatedDocument()
    {
        return $this->belongsTo(GeneratedDocument::class);
    }
}
