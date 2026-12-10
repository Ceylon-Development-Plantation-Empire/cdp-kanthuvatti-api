<?php

namespace App\Services\Access;

use App\Exceptions\BusinessException;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

final class AccessContext
{
    private static bool $systemMode = false;

    public static function system(): void
    {
        self::$systemMode = true;
    }

    public static function clearSystem(): void
    {
        self::$systemMode = false;
    }

    public static function isSystem(): bool
    {
        return self::$systemMode;
    }

    /**
     * Run a callback with system-level branch access, restoring the previous state afterwards.
     */
    public static function runAsSystem(callable $callback): mixed
    {
        $previous = self::$systemMode;
        self::$systemMode = true;

        try {
            return $callback();
        } finally {
            self::$systemMode = $previous;
        }
    }

    /**
     * @return list<int>
     */
    public static function branchIds(): array
    {
        if (self::$systemMode) {
            return Branch::query()->active()->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        $user = Auth::guard('api')->user() ?? Auth::user();
        if (! $user instanceof User) {
            return [];
        }

        return app(BranchAccessResolver::class)->branchIdsFor($user);
    }

    public static function canWrite(int $branchId): bool
    {
        if (! self::$systemMode && ! in_array($branchId, self::branchIds(), true)) {
            return false;
        }

        return Branch::query()
            ->whereKey($branchId)
            ->where('is_active', true)
            ->where('transactions_enabled', true)
            ->exists();
    }

    public static function assertWritable(int $branchId): void
    {
        if (! self::$systemMode && ! in_array($branchId, self::branchIds(), true)) {
            throw new BusinessException('You do not have access to this branch', 403);
        }

        $branch = Branch::query()->find($branchId);
        if (! $branch || ! $branch->is_active || ! $branch->transactions_enabled) {
            throw new BusinessException('Branch transactions are disabled', 423);
        }
    }
}
