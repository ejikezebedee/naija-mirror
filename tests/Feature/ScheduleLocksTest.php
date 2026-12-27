<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

/** A job that was killed cannot take its lock away. The lock must end by itself soon, or the job stands still for a day. */
class ScheduleLocksTest extends TestCase
{
    public function test_every_lock_of_a_regular_job_ends_soon(): void
    {
        $locked = collect(app(Schedule::class)->events())->filter(fn (Event $event) => $event->withoutOverlapping);
        $this->assertGreaterThan(15, $locked->count());
        $often = 0;
        foreach ($locked as $event) {
            // "*" and "*/5" in the place of the minutes: several times an hour.
            $isOften = str_starts_with($event->expression, '*');
            $often += (int) $isOften;
            $this->assertLessThanOrEqual($isOften ? 15 : 180, $event->expiresAt, $event->command.' ('.$event->expression.')');
        }
        $this->assertGreaterThanOrEqual(6, $often);
    }

    public function test_a_killed_job_runs_again_the_same_day(): void
    {
        foreach (['shop:rules' => 16, 'shop:publish-due' => 16, 'shop:reconcile' => 121] as $name => $minutes) {
            $event = collect(app(Schedule::class)->events())->first(fn (Event $event) => preg_match('/\b'.$name.'"?$/', (string) $event->command) === 1);
            $this->assertNotNull($event, $name);
            // It began and was killed: nobody takes the lock away.
            $this->assertFalse($event->shouldSkipDueToOverlapping(), $name);
            $this->assertTrue($event->shouldSkipDueToOverlapping(), $name.' does not run twice at once');
            $this->travel($minutes)->minutes();
            $this->assertFalse($event->shouldSkipDueToOverlapping(), $name.' runs again');
            $this->travelBack();
        }
    }
}
