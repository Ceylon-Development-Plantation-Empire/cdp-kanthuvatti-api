<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One uploaded scan of a signed paper: matched to its form, or waiting for a person to match it. */
class SignedScan extends Model
{
    protected $fillable = [
        'original_name', 'file_path', 'sha256', 'status', 'reason', 'generated_document_id',
        'uploaded_by', 'matched_by', 'matched_at',
    ];

    protected $hidden = ['file_path'];

    protected $casts = ['matched_at' => 'datetime'];

    public function document()
    {
        return $this->belongsTo(GeneratedDocument::class, 'generated_document_id');
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
