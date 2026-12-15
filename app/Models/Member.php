<?php

namespace App\Models;

use App\Exceptions\RuleException;
use App\Services\MemberRules;
use App\Support\SensitiveValue;
use App\Support\Verhoeff;
use App\Support\Status;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Member extends Model
{
    use SoftDeletes;

    /** No longer part of their group's numbers. */
    public const GONE = [Status::REJECTED, Status::EXITED];

    public const PAN = '/^[A-Z]{5}[0-9]{4}[A-Z]$/';

    /** Identity kind => its hash column. */
    public const IDENTITY_HASHES = ['aadhaar' => 'aadhaar_hash', 'pan' => 'pan_hash', 'foreign_id_number' => 'foreign_id_hash'];

    /** Every record sharing any identity number: the same person. Trashed ones included. */
    public function samePerson(): Builder
    {
        $hashes = array_filter($this->only(array_values(self::IDENTITY_HASHES)));

        return static::withTrashed()->when($this->exists, fn ($q) => $q->whereKeyNot($this->id))
            ->where(function ($q) use ($hashes) {
                $q->whereRaw('1 = 0');
                foreach ($hashes as $column => $hash) {
                    $q->orWhere($column, $hash);
                }
            });
    }

    // Status is not fillable: only the approval cycle changes it, together with an event row.
    protected $fillable = [
        'member_no', 'member_group_id', 'territory_id', 'name_ta', 'name_en', 'marital_status', 'husband_name_ta', 'husband_name_en',
        'gender', 'date_of_birth', 'address', 'pincode', 'mobile1', 'mobile2', 'occupation', 'monthly_income',
        'nationality_country_id', 'aadhaar', 'pan', 'foreign_id_type', 'foreign_id_number', 'bank_name', 'bank_account', 'bank_ifsc', 'nominee_name_ta', 'nominee_name_en',
        'nominee_relationship', 'nominee_mobile', 'nominee_address', 'nominee_aadhaar', 'joined_group_on',
    ];

    protected $casts = ['date_of_birth' => 'date:Y-m-d', 'joined_group_on' => 'date:Y-m-d', 'monthly_income' => 'decimal:2'];

    protected $hidden = ['aadhaar_enc', 'aadhaar_hash', 'pan_enc', 'pan_hash', 'foreign_id_enc', 'foreign_id_hash', 'bank_account_enc', 'nominee_aadhaar_enc', 'nominee_aadhaar_hash', 'in_progress_marker'];

    protected $appends = ['aadhaar_masked', 'nominee_aadhaar_masked', 'pan_masked', 'foreign_id_masked', 'bank_account_masked'];

    protected $attributes = ['status' => Status::FORMING];

    protected static function booted(): void
    {
        // Here rather than in a controller, so the kit importer obeys the same rules.
        static::saving(fn (Member $member) => app(MemberRules::class)->check($member));
        static::created(fn (Member $member) => app(MemberRules::class)->opened($member));
        static::updated(fn (Member $member) => app(MemberRules::class)->moved($member));
    }

    /** Stored encrypted, with a keyed hash for duplicates. The clear number is never an attribute. */
    public function setAadhaarAttribute(?string $value): void
    {
        if ($value === null || $value === '') {
            return;
        }
        $number = preg_replace('/[\s-]+/', '', $value);
        if (! preg_match('/^[2-9][0-9]{11}$/', $number) || ! Verhoeff::isValid($number)) {
            throw new RuleException('This is not a valid Aadhaar number.', 'aadhaar');
        }
        $this->attributes['aadhaar_hash'] = SensitiveValue::hash($number);
        $this->attributes['aadhaar_last4'] = SensitiveValue::last4($number);
        if (! isset($this->attributes['aadhaar_enc']) || SensitiveValue::decrypt($this->attributes['aadhaar_enc']) !== $number) {
            $this->attributes['aadhaar_enc'] = SensitiveValue::encrypt($number);
        }
    }

    /**
     * The nominee's Aadhaar, kept like the member's own: encrypted, keyed hash, last four digits.
     * An empty value clears it. The clear number is never an attribute, a log entry or an error text.
     */
    public function setNomineeAadhaarAttribute(?string $value): void
    {
        if ($value === null || trim($value) === '') {
            $this->attributes['nominee_aadhaar_enc'] = $this->attributes['nominee_aadhaar_hash'] = $this->attributes['nominee_aadhaar_last4'] = null;

            return;
        }
        $number = preg_replace('/[\s-]+/', '', $value);
        if (! preg_match('/^[2-9][0-9]{11}$/', $number) || ! Verhoeff::isValid($number)) {
            throw new RuleException('This is not a valid Aadhaar number for the nominee.', 'nominee_aadhaar');
        }
        $this->attributes['nominee_aadhaar_hash'] = SensitiveValue::hash($number);
        $this->attributes['nominee_aadhaar_last4'] = SensitiveValue::last4($number);
        if (! isset($this->attributes['nominee_aadhaar_enc']) || SensitiveValue::decrypt($this->attributes['nominee_aadhaar_enc']) !== $number) {
            $this->attributes['nominee_aadhaar_enc'] = SensitiveValue::encrypt($number);
        }
    }

    public function getNomineeAadhaarMaskedAttribute(): ?string
    {
        return SensitiveValue::mask($this->attributes['nominee_aadhaar_last4'] ?? null);
    }

    public function setPanAttribute(?string $value): void
    {
        if ($value === null || $value === '') {
            return;
        }
        $number = strtoupper(preg_replace('/\s+/', '', $value));
        if (! preg_match(self::PAN, $number)) {
            throw new RuleException('This is not a valid PAN.', 'pan');
        }
        $this->attributes['pan_hash'] = SensitiveValue::hash($number);
        $this->attributes['pan_last4'] = SensitiveValue::last4($number);
        if (! isset($this->attributes['pan_enc']) || SensitiveValue::decrypt($this->attributes['pan_enc']) !== $number) {
            $this->attributes['pan_enc'] = SensitiveValue::encrypt($number);
        }
    }

    /** The hash also covers the country, so it is worked out by MemberRules once that is known. */
    public function setForeignIdNumberAttribute(?string $value): void
    {
        if ($value === null || $value === '') {
            return;
        }
        if (isset($this->attributes['foreign_id_enc']) && SensitiveValue::decrypt($this->attributes['foreign_id_enc']) === strtoupper(preg_replace('/[\s-]+/', '', $value))) {
            return;
        }
        $this->attributes['foreign_id_enc'] = SensitiveValue::encrypt($value);
        $this->attributes['foreign_id_last4'] = SensitiveValue::last4($value);
    }

    public function getPanMaskedAttribute(): ?string
    {
        $last4 = $this->attributes['pan_last4'] ?? null;

        return $last4 === null ? null : 'XXXXX'.$last4.'X';
    }

    public function getForeignIdMaskedAttribute(): ?string
    {
        $last4 = $this->attributes['foreign_id_last4'] ?? null;

        return $last4 === null ? null : 'XXXX'.$last4;
    }

    public function nationality()
    {
        return $this->belongsTo(Country::class, 'nationality_country_id');
    }

    public function loans()
    {
        return $this->hasMany(Loan::class);
    }

    /** A loan that is not yet closed, rejected, cancelled or written off. */
    public function hasOpenLoan(): bool
    {
        return $this->loans()->whereNotNull('open_marker')->exists();
    }

    public function setBankAccountAttribute(?string $value): void
    {
        $number = preg_replace('/[\s-]+/', '', (string) $value);
        $this->attributes['bank_account_enc'] = $number === '' ? null : SensitiveValue::encrypt($number);
        $this->attributes['bank_account_last4'] = $number === '' ? null : SensitiveValue::last4($number);
    }

    public function getAadhaarMaskedAttribute(): ?string
    {
        return SensitiveValue::mask($this->attributes['aadhaar_last4'] ?? null);
    }

    public function getBankAccountMaskedAttribute(): ?string
    {
        $last4 = $this->attributes['bank_account_last4'] ?? null;

        return $last4 === null ? null : 'XXXX'.$last4;
    }

    public function memberGroup()
    {
        return $this->belongsTo(MemberGroup::class);
    }

    public function territory()
    {
        return $this->belongsTo(Territory::class);
    }

    public function events()
    {
        return $this->hasMany(MemberEvent::class)->orderBy('occurred_at')->orderBy('id');
    }

    public function documents()
    {
        // Documents of a loan (loan_id set) belong to that loan, not to the member's own file.
        return $this->hasMany(MemberDocument::class)->whereNull('loan_id');
    }

    public function memberships()
    {
        return $this->hasMany(Membership::class);
    }

    public function customFieldValues()
    {
        return $this->hasMany(CustomFieldValue::class);
    }

    public function scopeSearch(Builder $query, string $search): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereAny(['member_no', 'name_ta', 'name_en', 'mobile1'], 'like', "%{$search}%"));
    }
}
