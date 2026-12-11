<?php

namespace App\Services;

use App\Models\Territory\Holiday;
use App\Services\Settings\SettingResolver;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/** Working days skip the weekend days from settings and the holidays of the branch (or of every branch). */
class WorkingDays
{
    private const NAMES = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

    public function __construct(private SettingResolver $settings) {}

    public function isWorking(CarbonInterface $date, ?int $branchId = null): bool
    {
        return ! in_array(self::NAMES[$date->dayOfWeek], $this->weekend($branchId), true)
            && ! isset($this->holidays($date, $date, $branchId)[$date->toDateString()]);
    }

    /** The date that is $days working days after $from. */
    public function add(CarbonInterface $from, int $days, ?int $branchId = null): Carbon
    {
        $date = Carbon::parse($from->toDateString());
        while ($days > 0) {
            if ($this->isWorking($date->addDay(), $branchId)) {
                $days--;
            }
        }

        return $date;
    }

    /** How many working days have passed after $from, up to and including $to. */
    public function between(CarbonInterface $from, CarbonInterface $to, ?int $branchId = null): int
    {
        $date = Carbon::parse($from->toDateString())->addDay();
        $end = Carbon::parse($to->toDateString());
        if ($date->gt($end)) {
            return 0;
        }
        $holidays = $this->holidays($date, $end, $branchId);
        $weekend = $this->weekend($branchId);
        for ($count = 0; $date->lte($end); $date->addDay()) {
            if (! in_array(self::NAMES[$date->dayOfWeek], $weekend, true) && ! isset($holidays[$date->toDateString()])) {
                $count++;
            }
        }

        return $count;
    }

    /** @return list<string> */
    private function weekend(?int $branchId): array
    {
        return $this->settings->get('working.weekend_days', ['branch_id' => $branchId]);
    }

    /** @return array<string, true> */
    private function holidays(CarbonInterface $from, CarbonInterface $to, ?int $branchId): array
    {
        return Holiday::query()
            ->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString())
            ->where(fn ($q) => $q->whereNull('branch_id')->when($branchId, fn ($w) => $w->orWhere('branch_id', $branchId)))
            ->pluck('date')->mapWithKeys(fn ($d) => [Carbon::parse($d)->toDateString() => true])->all();
    }
}
