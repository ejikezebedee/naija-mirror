<?php

namespace App\Services\Health;

use App\Mail\SiteTrouble;
use App\Support\ShopOffice;
use App\Support\ShopSwitch;
use App\Support\Tables;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Throwable;

/**
 * Jobs that failed or wait, wrong sign-ins, and faults that come again and again: numbers for the office, and an email at most once
 * an hour for each kind. No address, no words of a visitor and no secret is in any of it. Whether the site answers at all, disk, mail
 * and certificates are watched from outside the application (docs/infrastructure/README.md, section 9). So is Redis: without it
 * neither the scheduler nor this class runs.
 */
final class SiteHealth
{
    /** So many jobs of one kind, and the first of them waiting longer than LONG_MINUTES. */
    public const MANY_JOBS = 20;

    public const LONG_MINUTES = 15;

    /** Wrong sign-ins of all staff together within SIGN_IN_MINUTES. One person who forgot the password stays below it. */
    public const MANY_SIGN_INS = 10;

    public const SIGN_IN_MINUTES = 15;

    private const FAILED_SHOWN = 300;

    public function __construct(private readonly Faults $faults) {}

    public static function ready(): bool
    {
        return Tables::ready('office_alerts');
    }

    /** Where the shop's other notices go too. */
    public static function address(): ?string
    {
        return ShopOffice::email() ?: null;
    }

    /**
     * @return array<string, list<string>> kind => sentences; a kind without trouble is not there
     */
    public function troubles(): array
    {
        $troubles = [];
        if (($failed = $this->failedSince(now()->subHour())) > 0) {
            $troubles['failed'] = [$failed === 1 ? '1 job failed in the last hour.' : $failed.' jobs failed in the last hour.'];
        }
        foreach ($this->waiting() as $queue) {
            if ($queue['waiting'] !== null && $queue['waiting'] >= self::MANY_JOBS && $queue['minutes'] !== null && $queue['minutes'] >= self::LONG_MINUTES) {
                $troubles['waiting'][] = $queue['label'].': '.$queue['waiting'].' wait, the first one for '.$queue['minutes'].' minutes.';
            }
        }
        $signIns = $this->signIns(self::SIGN_IN_MINUTES);
        if ($signIns['times'] >= self::MANY_SIGN_INS) {
            $troubles['signins'] = [$signIns['times'].' sign-ins failed in the last '.self::SIGN_IN_MINUTES.' minutes'.self::places($signIns['from']).'.'];
        }
        foreach (array_slice(array_filter($this->faults->since(60), fn (array $one) => $one['times'] >= Faults::OFTEN), 0, 5) as $one) {
            $troubles['faults'][] = $one['times'].' times in the last hour: '.$one['what'].($one['where'] === '' ? '' : ' in '.$one['where']).'.';
        }

        return $troubles;
    }

    /** @return int how many emails left */
    public function tell(): int
    {
        $to = self::address();
        if ($to === null || ! self::ready() || ! ShopSwitch::Health->isOn()) {
            return 0;
        }
        $sent = 0;
        foreach ($this->troubles() as $kind => $lines) {
            if (! $this->claim($kind)) {
                continue;
            }
            try {
                Mail::to($to)->send(new SiteTrouble($kind, $lines));
                $sent++;
            } catch (Throwable $e) {
                report($e);
                DB::table('office_alerts')->where('kind', $kind)->update(['told_at' => null]);
            }
        }

        return $sent;
    }

    /** Written down before the email leaves, so two runs at the same time send one. */
    private function claim(string $kind): bool
    {
        return DB::table('office_alerts')->insertOrIgnore(['kind' => $kind, 'told_at' => now()]) === 1
            || DB::table('office_alerts')->where('kind', $kind)->where(fn ($q) => $q->whereNull('told_at')->orWhere('told_at', '<=', now()->subHour()))->update(['told_at' => now()]) === 1;
    }

    /** @return array<string, Carbon> by kind */
    public function told(): array
    {
        return ! self::ready() ? [] : DB::table('office_alerts')->whereNotNull('told_at')->pluck('told_at', 'kind')->map(fn ($at) => Carbon::parse((string) $at))->all();
    }

    public function failedSince(?Carbon $since): int
    {
        return Tables::ready('failed_jobs') ? DB::table('failed_jobs')->when($since, fn ($q) => $q->where('failed_at', '>', $since))->count() : 0;
    }

    /**
     * The failed jobs of a day by their kind and the kind of fault. A job holds addresses and the words of a fault can too, so only
     * the two names are taken out of them.
     *
     * @return list<array{job: string, fault: string, times: int, last: Carbon}>
     */
    public function failed(): array
    {
        if (! Tables::ready('failed_jobs')) {
            return [];
        }
        $groups = [];
        foreach (DB::table('failed_jobs')->where('failed_at', '>', now()->subDay())->orderByDesc('id')->limit(self::FAILED_SHOWN)->selectRaw('payload, SUBSTR(exception, 1, 200) AS fault, failed_at')->get() as $row) {
            $payload = json_decode((string) $row->payload, true);
            $job = Str::ucfirst(Str::lower(Str::headline(Faults::name(is_array($payload) && is_string($payload['displayName'] ?? null) ? $payload['displayName'] : ''))));
            $fault = Faults::name((string) preg_replace('/[^A-Za-z0-9_\\\\].*$/s', '', (string) $row->fault));
            $groups[$job.'|'.$fault] ??= ['job' => $job, 'fault' => $fault, 'times' => 0, 'last' => Carbon::parse((string) $row->failed_at)];
            $groups[$job.'|'.$fault]['times']++;
        }

        return array_values($groups);
    }

    /** @return list<array{label: string, waiting: int|null, minutes: int|null}> null when the queue does not answer */
    public function waiting(): array
    {
        $found = [];
        foreach (['Ordinary jobs' => [config('queue.default'), null], 'Videos' => [config('media.video_queue'), 'video']] as $label => [$connection, $queue]) {
            [$waiting, $oldest] = rescue(function () use ($connection, $queue): array {
                $jobs = Queue::connection(is_string($connection) ? $connection : null);

                return [$jobs->pendingSize($queue), $jobs->creationTimeOfOldestPendingJob($queue)];
            }, [null, null]);
            $found[] = ['label' => $label, 'waiting' => $waiting, 'minutes' => $oldest === null ? null : max(0, intdiv((int) now()->timestamp - (int) $oldest, 60))];
        }

        return $found;
    }

    /** @return array{times: int, from: int} wrong passwords, codes and passkeys of staff, and from how many network addresses */
    public function signIns(int $minutes): array
    {
        $row = DB::table('audit_logs')->where('event', 'like', 'auth.%')->where(fn ($q) => $q->where('event', 'like', '%failed')->orWhere('event', 'like', '%locked'))
            ->where('created_at', '>', now()->utc()->subMinutes($minutes))->selectRaw('COUNT(*) AS times, COUNT(DISTINCT ip) AS places')->first();

        return ['times' => (int) ($row->times ?? 0), 'from' => (int) ($row->places ?? 0)];
    }

    public static function places(int $many): string
    {
        return match ($many) {
            0 => '',
            1 => ', from 1 network address',
            default => ', from '.$many.' different network addresses',
        };
    }
}
