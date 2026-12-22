<?php

namespace App\Services\Events;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Event pushes reach phones only between config('events.push_window_start') and push_window_end
 * (application time zone, Europe/Kyiv); outside it they wait for the next start (FR-011).
 */
class EventPushWindow
{
    /** When a push that arises at $at should reach the phone. */
    public static function deliveryTime(?CarbonInterface $at = null): CarbonInterface
    {
        $at = Carbon::instance($at ?? now());

        $start = $at->copy()->setTimeFromTimeString(config('events.push_window_start', '08:00'));
        $end = $at->copy()->setTimeFromTimeString(config('events.push_window_end', '22:00'));

        if ($at->lt($start)) {
            return $start;
        }

        if ($at->gte($end)) {
            return $start->addDay();
        }

        return $at;
    }
}
