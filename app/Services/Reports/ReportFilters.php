<?php

namespace App\Services\Reports;

use App\Models\Territory;
use App\Services\Backdate;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;

/** Territory, centre, group and date: the same four on every report and on the dashboard. */
final readonly class ReportFilters
{
    private function __construct(
        public string $from,
        public string $to,
        public ?int $territoryId,
        public ?int $centreId,
        public ?int $groupId,
        public ?int $categoryId,
        private ?array $territories,
    ) {}

    /** @param  array<string, mixed>  $input  validated. Without dates: this month, up to today. */
    public static function make(array $input): self
    {
        $to = $input['to'] ?? Backdate::today();
        $territory = isset($input['territory_id']) ? (int) $input['territory_id'] : null;

        return new self(
            $input['from'] ?? Carbon::parse($to)->startOfMonth()->toDateString(),
            $to,
            $territory,
            isset($input['centre_id']) ? (int) $input['centre_id'] : null,
            isset($input['member_group_id']) ? (int) $input['member_group_id'] : null,
            isset($input['member_group_category_id']) ? (int) $input['member_group_category_id'] : null,
            $territory ? self::below($territory) : null,
        );
    }

    /** Narrows a query that has member_groups as $group and centres as $centre. */
    public function apply(Builder $query, string $group = 'g', string $centre = 'c'): Builder
    {
        return $query
            ->when($this->territories, fn (Builder $q) => $q->whereIn("{$centre}.territory_id", $this->territories))
            ->when($this->centreId, fn (Builder $q) => $q->where("{$centre}.id", $this->centreId))
            ->when($this->groupId, fn (Builder $q) => $q->where("{$group}.id", $this->groupId))
            ->when($this->categoryId, fn (Builder $q) => $q->where("{$group}.category_id", $this->categoryId));
    }

    /** The first and last instant of the period in India, as the database stores times. */
    public function instants(): array
    {
        return [
            Carbon::parse($this->from, 'Asia/Kolkata')->startOfDay()->utc(),
            Carbon::parse($this->to, 'Asia/Kolkata')->endOfDay()->utc(),
        ];
    }

    public function toArray(): array
    {
        return [
            'from' => $this->from, 'to' => $this->to, 'territory_id' => $this->territoryId,
            'centre_id' => $this->centreId, 'member_group_id' => $this->groupId,
            'member_group_category_id' => $this->categoryId,
        ];
    }

    /** A territory and everything under it. */
    private static function below(int $id): array
    {
        $all = $level = [$id];
        while ($level = Territory::whereIn('parent_id', $level)->pluck('id')->all()) {
            $all = [...$all, ...$level];
        }

        return $all;
    }
}
