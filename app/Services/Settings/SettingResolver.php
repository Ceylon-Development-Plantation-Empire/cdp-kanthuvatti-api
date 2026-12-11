<?php

namespace App\Services\Settings;

use App\Enums\Settings\SettingScopeType;
use App\Models\Settings\Setting;
use Illuminate\Support\Facades\Cache;

class SettingResolver
{
    public const CACHE_KEY = 'settings.global';

    /**
     * Every setting: [default, validation rules]. Add a business value here, never in code that uses it.
     *
     * @return array<string, array{0: mixed, 1: list<string>}>
     */
    public static function definitions(): array
    {
        return [
            'group.min_members' => [5, ['integer', 'min:1']],
            'group.max_members' => [15, ['integer', 'min:1']],
            'centre.min_members' => [5, ['integer', 'min:1']],
            'centre.max_members' => [50, ['integer', 'min:1']],
            'collection.allow_partial' => [false, ['boolean']],
            'loan.first_due_after_days' => [7, ['integer', 'min:0']],
            'credit.initial_score' => [70, ['integer', 'min:0', 'max:100']],
            'auth.max_failed_attempts' => [5, ['integer', 'min:1', 'max:100']],
            'auth.lock_minutes' => [15, ['integer', 'min:1', 'max:10080']],
            'loan.submit_requires_verified_copy' => [true, ['boolean']],
        ];
    }

    /**
     * Resolve setting in order: group -> product -> branch -> global -> code default.
     *
     * @param  array{group_id?: int|null, product_id?: int|null, branch_id?: int|null}  $context
     */
    public function get(string $key, array $context = [], mixed $fallback = null): mixed
    {
        $candidates = [
            [SettingScopeType::Group, $context['group_id'] ?? null],
            [SettingScopeType::Product, $context['product_id'] ?? null],
            [SettingScopeType::Branch, $context['branch_id'] ?? null],
        ];

        foreach ($candidates as [$scopeType, $scopeId]) {
            if ($scopeId === null) {
                continue;
            }

            $setting = Setting::query()->where(['scope_type' => $scopeType->value, 'scope_id' => $scopeId, 'key' => $key])->first();
            if ($setting !== null) {
                return $setting->value;
            }
        }

        $global = $this->globals();

        return array_key_exists($key, $global) ? $global[$key] : (self::definitions()[$key][0] ?? $fallback);
    }

    /** @return array<string, mixed> stored global values, cached until any setting changes */
    public function globals(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, fn () => Setting::query()
            ->where('scope_type', SettingScopeType::Global->value)->get()
            ->mapWithKeys(fn (Setting $s) => [$s->key => $s->value])->all());
    }

    public function set(string $key, mixed $value, ?int $userId = null): void
    {
        Setting::query()->updateOrCreate(
            ['scope_type' => SettingScopeType::Global->value, 'scope_id' => null, 'key' => $key],
            ['value' => $value, 'updated_by' => $userId],
        );
    }
}
