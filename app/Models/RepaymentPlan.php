<?php

namespace App\Models;

use App\Exceptions\RuleException;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One row is one version of a plan. Only a DRAFT row can be edited or deleted; after that only its
 * status and the approval stamps move. is_active is worked out from status, by the database too.
 */
class RepaymentPlan extends Model
{
    public const DRAFT = 'DRAFT';

    public const APPROVED = 'APPROVED';

    public const ACTIVE = 'ACTIVE';

    public const ARCHIVED = 'ARCHIVED';

    public const STATUSES = [self::DRAFT, self::APPROVED, self::ACTIVE, self::ARCHIVED];

    public const LOAN_TYPES = ['individual', 'group', 'both'];

    public const FREQUENCIES = ['weekly', 'fortnightly', 'monthly'];

    /** Plans round to whole rupees only. The calculation engine can still work to a smaller unit. */
    public const ROUNDING_UNITS = ['1'];

    /** One weekly interest for every stage, or one for each stage. */
    public const INTEREST_MODES = ['SAME', 'PER_STAGE'];

    public const FEE_TYPES = ['percentage', 'fixed'];

    public const GST_TREATMENTS = ['DISABLED', 'ADDED_ON_TOP', 'INCLUDED'];

    private const NEXT = [
        self::DRAFT => [self::APPROVED],
        self::APPROVED => [self::ACTIVE, self::ARCHIVED],
        self::ACTIVE => [self::ARCHIVED],
        self::ARCHIVED => [],
    ];

    private const STAMPS = ['status', 'approved_by', 'approved_at', 'activated_by', 'activated_at', 'updated_at', 'updated_by'];

    /** status, version and the approval stamps are not fillable: only the plan actions set them. */
    protected $fillable = ['code', 'name', 'description', 'loan_type', 'frequency', 'currency', 'reference_amount', 'total_duration',
        'interest_rate_default', 'interest_mode', 'weekly_interest', 'min_amount', 'max_amount', 'amount_increment', 'rounding_unit',
        'fee_type', 'fee_rate_min', 'fee_rate_default', 'fee_rate_max', 'fee_amount', 'fee_min_amount', 'fee_max_amount',
        'gst_treatment', 'gst_rate', 'effective_from', 'effective_to'];

    protected $attributes = ['version' => 1, 'status' => self::DRAFT, 'currency' => 'INR', 'amount_increment' => 1,
        'rounding_unit' => 1, 'fee_type' => 'percentage', 'gst_treatment' => 'DISABLED'];

    protected $hidden = ['active_code'];

    protected $appends = ['is_active'];

    protected $casts = [
        'version' => 'integer',
        'total_duration' => 'integer',
        'effective_from' => 'date:Y-m-d',
        'effective_to' => 'date:Y-m-d',
        'approved_at' => 'datetime',
        'activated_at' => 'datetime',
        'min_amount' => 'decimal:2',
        'max_amount' => 'decimal:2',
        'reference_amount' => 'decimal:2',
        'amount_increment' => 'decimal:2',
        'rounding_unit' => 'decimal:2',
        'fee_amount' => 'decimal:2',
        'fee_min_amount' => 'decimal:2',
        'fee_max_amount' => 'decimal:2',
        'gst_rate' => 'decimal:2',
        'interest_rate_default' => 'decimal:6',
        'weekly_interest' => 'decimal:2',
        'fee_rate_min' => 'decimal:6',
        'fee_rate_default' => 'decimal:6',
        'fee_rate_max' => 'decimal:6',
    ];

    protected static function booted(): void
    {
        // Columns kept from before until they are dropped. Nothing reads them; MySQL still wants a value.
        static::saving(function (self $plan) {
            if ($plan->status === self::DRAFT) {
                $plan->forceFill(['entry_mode' => 'amount', 'fee_collect' => 'deduct', 'fee_round_to' => $plan->rounding_unit,
                    'interest_rate_default' => $plan->interest_rate_default ?? 0, 'interest_rate_min' => $plan->interest_rate_default ?? 0, 'interest_rate_max' => $plan->interest_rate_default ?? 0]);
            }
        });
        static::updating(function (self $plan) {
            $was = $plan->getOriginal('status');
            if ($was !== self::DRAFT && array_diff(array_keys($plan->getDirty()), self::STAMPS)) {
                throw new RuleException('This version can no longer be edited. Make a new version.');
            }
            if ($plan->isDirty('status') && ! in_array($plan->status, self::NEXT[$was], true)) {
                throw new RuleException("A {$was} plan cannot become {$plan->status}.");
            }
        });
        static::deleting(function (self $plan) {
            if ($plan->getOriginal('status') !== self::DRAFT) {
                throw new RuleException('Only a draft version can be deleted.');
            }
        });
    }

    protected function getIsActiveAttribute(): bool
    {
        return $this->status === self::ACTIVE;
    }

    /** Which document types a loan on this plan must (required) or may (optional) carry. */
    public function documentRules()
    {
        return $this->hasMany(RepaymentPlanDocumentType::class);
    }

    public function stages()
    {
        return $this->hasMany(RepaymentPlanStage::class)->orderBy('stage_no');
    }

    public function scopeActiveOn(Builder $query, string $date): Builder
    {
        return $query->where('status', self::ACTIVE)
            ->where(fn (Builder $q) => $q->whereNull('effective_from')->orWhereDate('effective_from', '<=', $date))
            ->where(fn (Builder $q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date));
    }

    /**
     * The weekly interest, in rupees, typed for a stage: the shared figure, or the stage's own. Null when the plan
     * is an old one that still works on stored rates, or the figure is missing.
     */
    public static function weeklyInterest(?string $mode, mixed $shared, mixed $own): ?BigDecimal
    {
        $value = match ($mode) {
            'SAME' => $shared,
            'PER_STAGE' => $own,
            default => null,
        };

        return $value === null || $value === '' ? null : BigDecimal::of((string) $value);
    }

    /** Stage interest rate in percent: weekly interest x weeks / B x 100, as an exact fraction. */
    public static function stageRate(BigDecimal $weekly, int $weeks, BigDecimal $basis): BigRational
    {
        return BigRational::of($weekly)->multipliedBy($weeks)->multipliedBy(100)->dividedBy($basis);
    }

    /**
     * Numbers the stages as sent in, works out the weeks each covers and the stage rate, which is never typed.
     *
     * @param  list<array<string, mixed>>  $stages
     * @return list<array<string, mixed>>
     */
    public static function numbered(array $stages, ?string $mode = null, mixed $shared = null): array
    {
        $next = 1;
        $basis = static::basisOf($stages);
        $mode ??= 'PER_STAGE';

        return array_map(function (array $stage, int $i) use (&$next, $basis, $mode, $shared) {
            $from = $next;
            $weeks = (int) $stage['duration'];
            $next += $weeks;
            $typed = static::weeklyInterest($mode, $shared, $stage['interest_value'] ?? null);
            // In "same" mode the stage keeps what was typed for it before, so switching back finds it again.
            $own = ($stage['interest_value'] ?? null) !== null && $stage['interest_value'] !== '' ? (string) $stage['interest_value'] : ($typed?->__toString() ?? '0');
            $rate = $typed !== null && $basis->isPositive() && $weeks > 0 ? (string) static::stageRate($typed, $weeks, $basis)->toScale(6, RoundingMode::HALF_UP) : (string) ($stage['stage_interest_rate'] ?? '0');

            return ['stage_no' => $i + 1, 'name' => ($stage['name'] ?? null) ?: 'Stage '.($i + 1), 'duration' => $weeks,
                'from_period' => $from, 'to_period' => $next - 1, 'stage_interest_rate' => $rate,
                'principal_value' => (string) $stage['principal_value'], 'interest_value' => $own];
        }, array_values($stages), array_keys(array_values($stages)));
    }

    /**
     * What is stored with a plan that is saved: the stages, and the total rate, which is the sum of the exact
     * stage rates and is never typed.
     *
     * @param  array<string, mixed>  $data  interest_mode, weekly_interest and stages, already validated
     * @return array{plan: array<string, string>, stages: list<array<string, mixed>>}
     */
    public static function derive(array $data): array
    {
        $stages = array_values($data['stages']);
        $basis = static::basisOf($stages);
        $total = BigRational::zero();
        foreach ($stages as $stage) {
            $typed = static::weeklyInterest($data['interest_mode'] ?? null, $data['weekly_interest'] ?? null, $stage['interest_value'] ?? null);
            $total = $total->plus(static::stageRate($typed ?? BigDecimal::zero(), (int) $stage['duration'], $basis));
        }

        return ['plan' => ['interest_rate_default' => (string) $total->toScale(6, RoundingMode::HALF_UP)],
            'stages' => static::numbered($stages, $data['interest_mode'] ?? null, $data['weekly_interest'] ?? null)];
    }

    /** B: the sum of weeks x principal each of the stages as sent in. */
    public static function basisOf(array $stages): BigDecimal
    {
        return array_reduce($stages, fn (BigDecimal $sum, array $s) => $sum->plus(BigDecimal::of((string) ($s['principal_value'] ?? 0))->multipliedBy((int) ($s['duration'] ?? 0))), BigDecimal::zero());
    }

    /** @return list<array<string, mixed>> the stored stages, for partial updates and for copying */
    public function stageRows(): array
    {
        return $this->stages()->get()
            ->map(fn (RepaymentPlanStage $s) => $s->only('stage_no', 'name', 'duration', 'from_period', 'to_period', 'stage_interest_rate', 'principal_value', 'interest_value'))
            ->all();
    }
}
