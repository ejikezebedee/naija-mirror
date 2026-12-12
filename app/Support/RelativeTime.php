<?php

namespace App\Support;

use Carbon\CarbonInterface;

/**
 * Story times as readers say them on a front page: "Just now", "9 mins ago", "2 hrs ago", "3 days ago"; from a week
 * on, the date ("12 Dec 2026", in the site's display time zone). Always shown inside <time datetime="…">.
 */
final class RelativeTime
{
    public static function format(CarbonInterface $time, ?CarbonInterface $now = null): string
    {
        $now ??= now();
        $seconds = max(0, $now->getTimestamp() - $time->getTimestamp());
        if ($seconds < 60) {
            return 'Just now';
        }
        if ($seconds < 3600) {
            $n = intdiv($seconds, 60);

            return $n.' '.($n === 1 ? 'min' : 'mins').' ago';
        }
        if ($seconds < 86400) {
            $n = intdiv($seconds, 3600);

            return $n.' '.($n === 1 ? 'hr' : 'hrs').' ago';
        }
        if ($seconds < 7 * 86400) {
            $n = intdiv($seconds, 86400);

            return $n.' '.($n === 1 ? 'day' : 'days').' ago';
        }

        return $time->copy()->setTimezone((string) config('site.display_timezone'))->format('j M Y');
    }
}
