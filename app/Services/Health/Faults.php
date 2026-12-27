<?php

namespace App\Services\Health;

use App\Logging\WithoutAddresses;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Counts what is written to the log as an error: which kind of fault, where in our code, and how often. The words of a fault are
 * never kept, because they can repeat an address, a request or a secret. The numbers stay a day in the cache, not in the database:
 * a fault inside a transaction would lose its count, or make others wait.
 */
final class Faults
{
    /** So many of the same within an hour are "again and again". */
    public const OFTEN = 20;

    private const SLOT = 600;

    private const KEEP = 90000;

    /** Different faults that are listed for ten minutes. More than that is one big trouble, and the list would not help. */
    private const MOST = 60;

    private const ERRORS = ['error', 'critical', 'alert', 'emergency'];

    /** Never throws: the site has a fault already. */
    public function logged(MessageLogged $entry): void
    {
        if (! in_array($entry->level, self::ERRORS, true)) {
            return;
        }
        try {
            $e = $entry->context['exception'] ?? null;
            if ($e instanceof Throwable) {
                $what = self::name($e::class);
                $this->count($what, self::place($e), $what.'|'.self::place($e));
            } else {
                $message = (string) $entry->message;
                $this->count(preg_match('/^[a-z][a-z0-9_.]{2,59}$/', $message) === 1 ? $message : 'A sentence in the log', '', (string) preg_replace('/\d+/', '#', WithoutAddresses::text($message)));
            }
        } catch (Throwable) {
            // The cache is away too. The log has the fault itself.
        }
    }

    /**
     * @return list<array{what: string, where: string, times: int}> the most frequent first
     */
    public function since(int $minutes): array
    {
        $now = intdiv((int) now()->timestamp, self::SLOT);
        $slots = array_map(fn (int $back) => 'faults:'.($now - $back).':', range(0, max(0, intdiv($minutes * 60, self::SLOT) - 1)));
        $names = [];
        foreach (Cache::many(array_map(fn (string $slot) => $slot.'n', $slots)) as $key => $many) {
            for ($n = 1; $n <= min((int) $many, self::MOST); $n++) {
                $names[] = substr((string) $key, 0, -1).$n;
            }
        }
        $found = $names === [] ? [] : array_filter(Cache::many($names), is_array(...));
        $counts = $found === [] ? [] : Cache::many(array_column($found, 'count'));
        $faults = [];
        foreach ($found as $one) {
            $faults[$one['mark']] ??= ['what' => (string) $one['what'], 'where' => (string) $one['where'], 'times' => 0];
            $faults[$one['mark']]['times'] += (int) ($counts[$one['count']] ?? 0);
        }
        usort($faults, fn (array $a, array $b) => [$b['times'], $a['what']] <=> [$a['times'], $b['what']]);

        return $faults;
    }

    /** The name of a class as it stands in the code, for people: without its folders, and never the path a nameless one carries. */
    public static function name(string $class): string
    {
        $name = class_basename(strstr($class, "\0", true) ?: $class);

        return preg_match('/^[A-Za-z_][A-Za-z0-9_@]{0,79}$/', $name) === 1 ? $name : 'Unknown';
    }

    private function count(string $what, string $where, string $same): void
    {
        $slot = 'faults:'.intdiv((int) now()->timestamp, self::SLOT).':';
        $mark = sha1($same);
        if (Cache::add($slot.$mark, 0, self::KEEP)) {
            Cache::add($slot.'n', 0, self::KEEP);
            $n = (int) Cache::increment($slot.'n');
            if ($n <= self::MOST) {
                Cache::put($slot.$n, ['mark' => $mark, 'count' => $slot.$mark, 'what' => $what, 'where' => $where], self::KEEP);
            }
        }
        Cache::increment($slot.$mark);
    }

    /** The first line of our own code it went through; a line of the framework says little. */
    private static function place(Throwable $e): string
    {
        $own = app_path().DIRECTORY_SEPARATOR;
        foreach ([['file' => $e->getFile(), 'line' => $e->getLine()], ...$e->getTrace()] as $step) {
            if (str_starts_with($step['file'] ?? '', $own)) {
                return 'app/'.str_replace(DIRECTORY_SEPARATOR, '/', substr($step['file'], strlen($own))).':'.($step['line'] ?? 0);
            }
        }

        return '';
    }
}
