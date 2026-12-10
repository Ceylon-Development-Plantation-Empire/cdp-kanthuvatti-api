<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Employee extends Model
{
    use HasFactory;

    protected $fillable = [
        'f_name',
        'l_name',
        'full_name',
        'name_with_initials',
        'employee_code',
        'province_id',
        'region_id',
        'zonal_id',
        'branch_id',
        'department_id',
        'designation_id',
        'employee_type',
        'id_type',
        'id_number',
        'date_of_birth',
        'email',
        'phone',
        'address_line_1',
        'city',
        'state',
        'country',
        'postal_code',
        'phone_primary',
        'phone_secondary',
        'have_whatsapp',
        'whatsapp_number',
        'start_date',
        'end_date',
        'joined_at',
        'is_active',
    ];

    // The plaintext id_number column is legacy: never written, never serialised.
    protected $hidden = ['id_number', 'id_number_enc', 'id_number_hash', 'id_number_last4'];

    protected $appends = ['id_number_masked'];

    /** Write-only: stores the encrypted value, keyed hash and last 4 digits, never the plain number. */
    public function setIdNumberAttribute(?string $value): void
    {
        $this->attributes['id_number_enc'] = $value === null ? null : \App\Support\SensitiveValue::encrypt($value);
        $this->attributes['id_number_hash'] = $value === null ? null : \App\Support\SensitiveValue::hash($value);
        $this->attributes['id_number_last4'] = $value === null ? null : \App\Support\SensitiveValue::last4($value);
    }

    public function getIdNumberMaskedAttribute(): ?string
    {
        return \App\Support\SensitiveValue::mask($this->attributes['id_number_last4'] ?? null);
    }

    public function revealIdNumber(): ?string
    {
        $encrypted = $this->attributes['id_number_enc'] ?? null;

        return $encrypted ? \App\Support\SensitiveValue::decrypt($encrypted) : null;
    }

    protected $casts = [
        'is_active' => 'boolean',
        'have_whatsapp' => 'boolean',
        'date_of_birth' => 'date',
        'start_date' => 'date',
        'end_date' => 'date',
        'joined_at' => 'datetime',
    ];

    /**
     * Scope a query to only include active employees.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope a query to search employees by name, email, or employee code.
     */
    public function scopeSearch(Builder $query, ?string $search): Builder
    {
        if (empty($search)) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($search) {
            $q->where('f_name', 'like', "%{$search}%")
                ->orWhere('l_name', 'like', "%{$search}%")
                ->orWhere('full_name', 'like', "%{$search}%")
                ->orWhere('employee_code', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%");
        });
    }

    /**
     * Get the user account associated with the employee.
     */
    public function user(): HasOne
    {
        return $this->hasOne(User::class);
    }

    /**
     * Get the province associated with the employee.
     */
    public function province(): BelongsTo
    {
        return $this->belongsTo(Province::class);
    }

    /**
     * Get the region associated with the employee.
     */
    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    /**
     * Get the zonal associated with the employee.
     */
    public function zonal(): BelongsTo
    {
        return $this->belongsTo(Zonal::class, 'zonal_id');
    }

    /**
     * Get the branch where the employee works.
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Get the department where the employee works.
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * Get the designation of the employee.
     */
    public function designation(): BelongsTo
    {
        return $this->belongsTo(Designation::class);
    }
}
