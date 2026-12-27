<?php

namespace Tests\Feature;

use App\Models\Setting;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/** The settings are fetched once for a page or a job, and nobody ever works with an old one after a change. */
class SettingMemoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_page_fetches_the_settings_from_the_cache_once(): void
    {
        Setting::put('example.words', 'first');
        Setting::get('example.words');
        $this->app->forgetScopedInstances(); // a new request
        $asked = 0;
        foreach ([CacheHit::class, CacheMissed::class] as $event) {
            Event::listen($event, function (CacheHit|CacheMissed $e) use (&$asked): void {
                $asked += $e->key === 'settings:all' ? 1 : 0;
            });
        }
        for ($i = 0; $i < 50; $i++) {
            $this->assertSame('first', Setting::get('example.words'));
        }
        $this->assertSame(1, $asked);
    }

    public function test_a_change_counts_at_once_here_and_for_everybody_else(): void
    {
        Setting::put('example.words', 'first');
        $this->assertSame('first', Setting::get('example.words'));
        Setting::put('example.words', 'second');
        $this->assertSame('second', Setting::get('example.words'));
        $this->assertSame('second', Cache::get('settings:all')['example.words']);
    }

    public function test_a_worker_that_runs_for_hours_sees_a_change_with_its_next_job(): void
    {
        Setting::put('example.words', 'first');
        dispatch(static function (): void {
            $seen = [Setting::get('example.words')];
            // What the office does meanwhile, in another process: this one's memory is not told.
            DB::table('settings')->where('key', 'example.words')->update(['value' => json_encode('second')]);
            Cache::store()->forget('settings:all');
            Cache::store()->forever('seen', $seen);
        })->onConnection('database');
        dispatch(static function (): void {
            Cache::store()->forever('seen', [...Cache::get('seen'), Setting::get('example.words')]);
        })->onConnection('database');

        // The memory is that of all tests before this one, so the worker's usual 128 MB would end it here (exit code 12).
        $this->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--memory' => 2048])->assertSuccessful();

        $this->assertSame(['first', 'second'], Cache::get('seen'));
    }
}
