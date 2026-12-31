<?php

namespace App\Models;

use App\Support\Status;
use Illuminate\Database\Eloquent\Model;

class DocumentTemplate extends Model
{
    // Status is not fillable: only TemplateService publishes and archives.
    protected $fillable = ['code', 'name', 'kind', 'version', 'layout', 'requires_signed_copy', 'change_note', 'based_on_id', 'created_by'];

    protected $hidden = ['published_marker'];

    protected $attributes = ['status' => Status::DRAFT];

    protected $casts = ['layout' => 'array', 'requires_signed_copy' => 'boolean', 'version' => 'integer', 'published_at' => 'datetime'];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function publisher()
    {
        return $this->belongsTo(User::class, 'published_by');
    }
}
