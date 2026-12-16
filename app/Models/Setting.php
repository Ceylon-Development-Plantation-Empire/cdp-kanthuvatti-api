<?php

namespace App\Models;

use App\Support\SettingRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Setting extends Model
{
    protected $fillable = ['branch_id', 'key', 'value', 'updated_by'];

    protected $casts = ['value' => 'json'];

    /** The branch row, else the company row, else the registry default. */
    public static function get(string $key, ?int $branchId = null): mixed
    {
        $row = static::where('key', $key)
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branchId))
            ->orderByRaw('branch_id IS NULL')
            ->first();

        return $row ? $row->value : SettingRegistry::definitions()[$key][0];
    }

    public static function put(string $key, mixed $value, ?int $branchId = null, ?int $userId = null): self
    {
        return DB::transaction(function () use ($key, $value, $branchId, $userId) {
            $row = static::where('key', $key)->where('branch_id', $branchId)->lockForUpdate()->first()
                ?? new static(['key' => $key, 'branch_id' => $branchId]);
            $row->fill(['value' => $value, 'updated_by' => $userId])->save();

            return $row;
        });
    }
}
