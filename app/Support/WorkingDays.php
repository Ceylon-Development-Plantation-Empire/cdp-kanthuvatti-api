<?php

namespace App\Support;

use App\Models\Setting;
use Carbon\Carbon;

/** Working days skip the weekend days of the settings. */
class WorkingDays
{
    /** How many working days have passed after $from, up to and including $to. Both are Y-m-d. */
    public static function between(string $from, string $to): int
    {
        $weekend = Setting::get('working.weekend_days');
        $count = 0;
        for ($day = Carbon::parse($from)->addDay(), $end = Carbon::parse($to); $day->lte($end); $day->addDay()) {
            $count += in_array($day->dayOfWeek, $weekend, true) ? 0 : 1;
        }

        return $count;
    }
}
