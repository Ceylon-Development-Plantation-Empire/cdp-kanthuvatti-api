<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class DocumentType extends Model
{
    use HasFactory;

    protected $fillable = [
        'document_name',
        'slug',
        'applies_to',
        'description',
        'allowed_mimes',
        'max_upload_kb',
        'is_reusable',
        'is_required',
        'is_active',
    ];

    protected $attributes = ['is_reusable' => false];

    protected $casts = [
        'allowed_mimes' => 'array',
        'max_upload_kb' => 'integer',
        'is_reusable' => 'boolean',
        'is_required' => 'boolean',
        'is_active' => 'boolean',
    ];

    /**
     * Boot the model.
     */
    protected static function boot()
    {
        parent::boot();

        // Automatically generate slug from document name if not explicitly provided
        static::saving(function ($documentType) {
            if (empty($documentType->slug)) {
                $documentType->slug = Str::slug($documentType->document_name);
            }
        });
    }

    /** File extensions this type accepts: its own list, else the global setting. */
    public function allowedExtensions(): array
    {
        return ! empty($this->allowed_mimes) ? array_values($this->allowed_mimes) : array_values(Setting::get('documents.allowed_mimes'));
    }

    /** Size limit in KB: its own, else the global setting. */
    public function maxUploadKb(): int
    {
        return (int) ($this->max_upload_kb ?: Setting::get('documents.max_upload_kb'));
    }

    /** Whether a stored file (by mime type) is still inside this type's accepted formats. */
    public function acceptsMime(?string $mime): bool
    {
        $map = ['application/pdf' => ['pdf'], 'image/jpeg' => ['jpg', 'jpeg'], 'image/png' => ['png']];

        return (bool) array_intersect($map[$mime] ?? [], $this->allowedExtensions());
    }

    /**
     * Scope a query to only include active document types.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope a query to only include required document types.
     */
    public function scopeRequired(Builder $query): Builder
    {
        return $query->where('is_required', true);
    }

    /**
     * Scope a query to search document types by name, slug, or description.
     */
    public function scopeSearch(Builder $query, ?string $search): Builder
    {
        if (empty($search)) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($search) {
            $q->where('document_name', 'like', "%{$search}%")
                ->orWhere('slug', 'like', "%{$search}%")
                ->orWhere('description', 'like', "%{$search}%");
        });
    }
}
