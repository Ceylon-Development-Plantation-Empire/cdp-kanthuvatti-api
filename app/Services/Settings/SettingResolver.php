<?php

namespace App\Services\Settings;

use App\Enums\Settings\SettingScopeType;
use App\Models\Settings\Setting;
use Illuminate\Support\Facades\Cache;

class SettingResolver
{
    public const CACHE_KEY = 'settings.global';

    /** Branch code, year and sequence are all needed, or two records could get the same number. */
    private const NUMBER_PATTERN = ['string', 'max:60', 'regex:/^(?=.*\{BRANCHCODE\})(?=.*\{(YY|YYYY)\})(?=.*\{SEQ\d\}).+$/'];

    /**
     * Every setting: [default, validation rules]. Add a business value here, never in code that uses it.
     *
     * @return array<string, array{0: mixed, 1: list<string>, 2?: list<string>}> default, rules, rules per list item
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
            'loan.creator_may_disburse' => [false, ['boolean']],
            'leadership.roles' => [['leader', 'deputy'], ['array', 'min:1'], ['string', 'max:30', 'distinct']],
            'working.weekend_days' => [['saturday', 'sunday'], ['array', 'max:6'], ['in:sunday,monday,tuesday,wednesday,thursday,friday,saturday', 'distinct']],
            'collection.entry_window_working_days' => [5, ['integer', 'min:0', 'max:60']],
            'repayment_record.watch_covered_weeks' => [1, ['integer', 'min:1']],
            'repayment_record.high_risk_covered_percent' => [25, ['numeric', 'min:0', 'max:100']],
            'loan.require_risk_acknowledgement' => [true, ['boolean']],
            'dashboard.cache_seconds' => [60, ['integer', 'min:0', 'max:3600']],
            'dashboard.week_starts_on' => ['monday', ['in:sunday,monday,tuesday,wednesday,thursday,friday,saturday']],
            'dashboard.trend_weeks' => [12, ['integer', 'min:1', 'max:52']],
            'dashboard.maturity_weeks' => [4, ['integer', 'min:1', 'max:52']],
            'dashboard.leader_change_days' => [30, ['integer', 'min:1', 'max:365']],
            'dashboard.security_days' => [7, ['integer', 'min:1', 'max:90']],
            'import.max_rows' => [5000, ['integer', 'min:1', 'max:50000']],
            'backup.run_hour' => [1, ['integer', 'min:0', 'max:23']],
            'backup.keep_daily' => [14, ['integer', 'min:1', 'max:365']],
            'backup.keep_monthly' => [12, ['integer', 'min:0', 'max:120']],
            'backup.restore_test_day' => [1, ['integer', 'min:1', 'max:28']],
            'notifications.emails' => [[], ['array'], ['email', 'distinct']],
            'notifications.mail_language' => ['both', ['in:en,ta,both']],
            'notifications.run_hour' => [8, ['integer', 'min:0', 'max:23']],
            'notifications.lookback_days' => [45, ['integer', 'min:7', 'max:365']],
            'loan.payout_modes' => [['cash', 'bank', 'upi'], ['array', 'min:1'], ['string', 'max:30', 'distinct']],
            'numbering.loan' => ['L-{BRANCHCODE}-{YY}-{SEQ6}', self::NUMBER_PATTERN],
            'numbering.group_loan' => ['GL-{BRANCHCODE}-{YY}-{SEQ6}', self::NUMBER_PATTERN],
            'numbering.group_loan_member' => ['{GROUPLOANNO}-{NN}', ['string', 'max:60', 'regex:/\{GROUPLOANNO\}.*\{NN\}/']],
            'numbering.document' => ['D-{BRANCHCODE}-{YY}-{SEQ6}', self::NUMBER_PATTERN],
            'numbering.collection_sheet' => ['CS-{BRANCHCODE}-{YY}-{SEQ6}', self::NUMBER_PATTERN],
            'numbering.receipt' => ['R-{BRANCHCODE}-{YY}-{SEQ6}', self::NUMBER_PATTERN],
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
