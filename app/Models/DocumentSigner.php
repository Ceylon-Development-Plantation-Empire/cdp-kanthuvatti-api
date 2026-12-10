<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DocumentSigner extends Model
{
    use HasFactory;

    protected $fillable = [
        'generated_document_id',
        'role',
        'name',
        'mark_type',
        'marked_by',
        'marked_at',
    ];

    protected $casts = [
        'marked_by' => 'integer',
        'marked_at' => 'datetime',
    ];

    public function generatedDocument()
    {
        return $this->belongsTo(GeneratedDocument::class);
    }
}
