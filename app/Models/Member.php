<?php

namespace App\Models;

use App\Models\Territory\District;
use App\Support\SensitiveValue;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Member extends Model
{
    use \App\Traits\BelongsToBranch;
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'branch_id', 'group_id', 'district_id', 'name_ta', 'name_en', 'husband_name_ta', 'husband_name_en',
        'gender', 'address', 'pincode', 'mobile1', 'mobile2', 'dob', 'occupation', 'monthly_income',
        'bank_name', 'bank_ifsc', 'joined_group_on', 'status',
    ];

    protected $hidden = ['aadhaar_enc', 'aadhaar_hash', 'bank_account_enc'];

    protected function casts(): array
    {
        return ['dob' => 'date', 'joined_group_on' => 'date', 'monthly_income' => 'decimal:2'];
    }

    public function setAadhaar(string $plain): void
    {
        $this->aadhaar_enc = SensitiveValue::encrypt($plain);
        $this->aadhaar_hash = SensitiveValue::hash($plain);
        $this->aadhaar_last4 = SensitiveValue::last4($plain);
    }

    public function setBankAccount(string $plain): void
    {
        $this->bank_account_enc = SensitiveValue::encrypt($plain);
        $this->bank_account_last4 = SensitiveValue::last4($plain);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function group()
    {
        return $this->belongsTo(Group::class);
    }

    public function district()
    {
        return $this->belongsTo(District::class);
    }

    public function nominee()
    {
        return $this->hasOne(Nominee::class);
    }
}
