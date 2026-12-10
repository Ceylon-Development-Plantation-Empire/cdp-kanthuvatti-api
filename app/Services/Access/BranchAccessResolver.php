<?php

namespace App\Services\Access;

use App\Enums\Access\TerritoryScopeType;
use App\Models\Access\UserTerritoryAccess;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

class BranchAccessResolver
{
    private const CACHE_TTL_SECONDS = 3600;

    /**
     * @return list<int>
     */
    public function branchIdsFor(User $user): array
    {
        return Cache::remember(
            $this->cacheKey($user->id),
            self::CACHE_TTL_SECONDS,
            fn () => $this->resolve($user),
        );
    }

    public function forget(int $userId): void
    {
        Cache::forget($this->cacheKey($userId));
    }

    /**
     * @return list<int>
     */
    private function resolve(User $user): array
    {
        if ($user->hasRole('Super Admin')) {
            return Branch::query()->active()->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        $rows = UserTerritoryAccess::query()
            ->where('user_id', $user->id)
            ->enabled()
            ->get(['scope_type', 'scope_id']);

        if ($rows->isEmpty()) {
            return [];
        }

        if ($rows->contains(fn (UserTerritoryAccess $r) => $r->scope_type === TerritoryScopeType::All)) {
            return Branch::query()->active()->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        $branchIds = [];
        $regionIds = [];
        $zonalIds = [];
        $provinceIds = [];

        foreach ($rows as $row) {
            match ($row->scope_type) {
                TerritoryScopeType::Branch => $branchIds[] = (int) $row->scope_id,
                TerritoryScopeType::Region => $regionIds[] = (int) $row->scope_id,
                TerritoryScopeType::Zonal => $zonalIds[] = (int) $row->scope_id,
                TerritoryScopeType::Province => $provinceIds[] = (int) $row->scope_id,
                TerritoryScopeType::All => null,
            };
        }

        return Branch::query()
            ->active()
            ->where(function ($q) use ($branchIds, $regionIds, $zonalIds, $provinceIds) {
                if ($branchIds !== []) {
                    $q->orWhereIn('id', $branchIds);
                }
                if ($regionIds !== []) {
                    $q->orWhereIn('region_id', $regionIds);
                }
                if ($zonalIds !== []) {
                    $q->orWhereIn('zone_id', $zonalIds);
                }
                if ($provinceIds !== []) {
                    $q->orWhereIn('province_id', $provinceIds);
                }
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function cacheKey(int $userId): string
    {
        return "branch_access:user:{$userId}";
    }
}
