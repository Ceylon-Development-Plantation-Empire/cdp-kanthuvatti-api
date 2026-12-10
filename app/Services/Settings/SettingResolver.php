<?php

namespace App\Services\Settings;

use App\Enums\Settings\SettingScopeType;
use App\Models\Settings\Setting;

class SettingResolver
{
    private const DEFAULTS = [
        'group.min_members' => 5,
        'group.max_members' => 15,
        'centre.min_members' => 5,
        'centre.max_members' => 50,
        'collection.allow_partial' => false,
        'loan.first_due_after_days' => 7,
        'credit.initial_score' => 70,
    ];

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
            [SettingScopeType::Global, null],
        ];

        foreach ($candidates as [$scopeType, $scopeId]) {
            if ($scopeType !== SettingScopeType::Global && $scopeId === null) {
                continue;
            }

            $query = Setting::query()
                ->where('scope_type', $scopeType->value)
                ->where('key', $key);

            if ($scopeId === null) {
                $query->whereNull('scope_id');
            } else {
                $query->where('scope_id', $scopeId);
            }

            $setting = $query->first();
            if ($setting !== null) {
                return $setting->value;
            }
        }

        return self::DEFAULTS[$key] ?? $fallback;
    }
}
