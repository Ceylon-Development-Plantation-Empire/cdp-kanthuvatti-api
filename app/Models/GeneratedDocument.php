<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class GeneratedDocument extends Model
{
    protected $fillable = [
        'document_no', 'scan_token', 'document_template_id', 'loan_id', 'group_loan_id', 'member_id', 'collection_sheet_id', 'locale', 'data_snapshot',
        'file_path', 'sha256', 'pages', 'print_count', 'generated_by', 'signed_status', 'signed_file_path', 'signed_uploaded_by',
        'signed_uploaded_at', 'signed_reviewed_by', 'signed_reviewed_at', 'signed_remarks',
    ];

    // Paths stay on the server, and the snapshot holds personal details: files are only ever streamed.
    protected $hidden = ['scan_token', 'scan_revoked_at', 'file_path', 'signed_file_path', 'data_snapshot'];

    protected $casts = [
        'data_snapshot' => 'array', 'signed_uploaded_at' => 'datetime', 'signed_reviewed_at' => 'datetime',
        'pages' => 'integer', 'print_count' => 'integer',
    ];

    public function template()
    {
        return $this->belongsTo(DocumentTemplate::class, 'document_template_id');
    }

    public function generator()
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    protected static function booted(): void
    {
        // Every printed form has a code, however its row is made.
        static::creating(fn (GeneratedDocument $document) => $document->scan_token ??= Str::random(32));
    }
}
