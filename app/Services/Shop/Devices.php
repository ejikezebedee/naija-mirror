<?php

namespace App\Services\Shop;

use App\Services\Analytics\UserAgentInfo;
use App\Support\Tables;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Where a reader is signed in, so they can end one of them. A session holds a mark; here is only its fingerprint, never an address. */
final class Devices
{
    public const MARK = 'reader_device';

    public static function ready(): bool
    {
        return Tables::ready('reader_devices');
    }

    /** Made of the site's own words only, so nobody can write something into it. */
    public static function name(?string $browser): string
    {
        [$app, $system] = [UserAgentInfo::browser((string) $browser), UserAgentInfo::os((string) $browser)];

        return ($app === 'Other' ? 'A browser' : $app).($system === 'Other' ? '' : ' on '.$system);
    }

    public static function start(Session $session, string $reader): void
    {
        if (self::ready()) {
            $session->put(self::MARK, $mark = $reader.':'.Str::random(40));
            DB::table('reader_devices')->insert(['email_hash' => $reader, 'token' => self::print($mark), 'name' => self::name(request()->userAgent()), 'created_at' => now(), 'seen_on' => now()->toDateString()]);
        }
    }

    /** False when somebody ended this one. A session from before this list joins it. */
    public static function isOn(Session $session, string $reader): bool
    {
        if (! self::ready()) {
            return true;
        }
        $mark = $session->get(self::MARK);
        // The mark names its reader, so one of somebody else never counts for this one.
        if (! is_string($mark) || ! str_starts_with($mark, $reader.':')) {
            self::start($session, $reader);

            return true;
        }
        $seen = self::of($reader)->where('token', self::print($mark))->value('seen_on');
        if ($seen !== null && ! str_starts_with((string) $seen, now()->toDateString())) {
            self::of($reader)->where('token', self::print($mark))->update(['seen_on' => now()->toDateString()]);
        }

        return $seen !== null;
    }

    public static function stop(Session $session): void
    {
        $mark = $session->pull(self::MARK);
        if (is_string($mark) && self::ready()) {
            DB::table('reader_devices')->where('token', self::print($mark))->delete();
        }
    }

    public static function stopOthers(Session $session, string $reader): void
    {
        if (self::ready()) {
            self::of($reader)->where('token', '!=', self::print((string) $session->get(self::MARK)))->delete();
        }
    }

    /** @return Collection<int, object{id: int, name: string, seen_on: string, here: bool}&\stdClass> this one first, then the last used */
    public static function all(Session $session, string $reader): Collection
    {
        $here = self::print((string) $session->get(self::MARK));

        return ! self::ready() ? collect() : self::of($reader)->orderByDesc('seen_on')->orderByDesc('id')->get()
            ->map(fn (object $d) => (object) ['id' => (int) $d->id, 'name' => (string) $d->name, 'seen_on' => (string) $d->seen_on, 'here' => $d->token === $here])->sortByDesc('here')->values();
    }

    public static function end(string $reader, int $id): bool
    {
        return self::ready() && self::of($reader)->where('id', $id)->delete() > 0;
    }

    /** With no reader: only those whose session ended long ago. */
    public static function forget(?string $reader = null): void
    {
        if (self::ready()) {
            $reader !== null ? self::of($reader)->delete() : DB::table('reader_devices')->where('seen_on', '<', now()->subMinutes((int) config('session.lifetime'))->subDays(2)->toDateString())->delete();
        }
    }

    private static function of(string $reader): Builder
    {
        return DB::table('reader_devices')->where('email_hash', $reader);
    }

    private static function print(string $mark): string
    {
        return hash('sha256', $mark);
    }
}
