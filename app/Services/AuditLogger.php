<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Records security and editorial events into a hash chain:
 *   hash = sha256(prev_hash | event | subject | user | context | created_at)
 * A cache lock serialises writers so the chain stays linear under concurrency.
 */
class AuditLogger
{
    /** Events that are also written to the security log channel for alerting. */
    private const SECURITY_EVENTS = [
        'auth.failed', 'auth.locked', 'auth.mfa_failed', 'auth.recovery_code_used', 'staff.role_changed',
        'staff.deactivated', 'staff.sessions_revoked', 'mfa.reset', 'integration.connected', 'integration.disconnected',
    ];

    /**
     * @param  bool  $withIp  false for events caused by readers (for example a comment hidden by readers' reports):
     *                        their network address must not be stored.
     */
    public function record(string $event, Model|string|null $subject = null, array $context = [], ?User $actor = null, bool $withIp = true): AuditLog
    {
        $actor ??= auth()->user();
        [$subjectLabel, $subjectType, $subjectId] = $this->describe($subject);
        $request = app()->runningInConsole() || ! $withIp ? null : request();

        $context = self::normalise(array_filter($context, fn ($value) => $value !== null));

        if (in_array($event, self::SECURITY_EVENTS, true)) {
            Log::channel(config('logging.security_channel', 'stack'))->warning('security.'.$event, [
                'user_id' => $actor?->id,
                'subject' => $subjectLabel,
                'ip' => $request?->ip(),
            ] + $context);
        }

        return Cache::lock('audit-chain', 10)->block(5, function () use ($event, $subjectLabel, $subjectType, $subjectId, $context, $actor, $request) {
            return DB::transaction(function () use ($event, $subjectLabel, $subjectType, $subjectId, $context, $actor, $request) {
                $previous = AuditLog::query()->latest('id')->value('hash');
                $createdAt = now()->utc()->format('Y-m-d H:i:s');

                $log = new AuditLog([
                    'user_id' => $actor?->id,
                    'event' => $event,
                    'subject' => mb_substr($subjectLabel, 0, 160),
                    'subject_type' => $subjectType,
                    'subject_id' => $subjectId,
                    'ip' => $request?->ip(),
                    'context' => $context ?: null,
                    'prev_hash' => $previous,
                ]);
                $log->created_at = $createdAt;
                $log->updated_at = $createdAt;
                $log->hash = self::hashFor($log, $previous);
                $log->save();

                return $log;
            });
        });
    }

    public static function hashFor(AuditLog $log, ?string $previous): string
    {
        $createdAt = $log->created_at instanceof \DateTimeInterface ? $log->created_at->format('Y-m-d H:i:s') : (string) $log->created_at;

        return hash('sha256', implode('|', [
            $previous ?? 'genesis',
            $log->event,
            $log->subject,
            (string) $log->user_id,
            json_encode(self::normalise($log->context ?? []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $createdAt,
        ]));
    }

    /**
     * Walk the chain and return the first broken record id, or null when intact.
     * Rows written before hashing was introduced (hash = null) are skipped.
     */
    public function verify(): ?int
    {
        $previous = null;
        foreach (AuditLog::query()->whereNotNull('hash')->orderBy('id')->cursor() as $log) {
            if ($log->prev_hash !== $previous || ! hash_equals($log->hash, self::hashFor($log, $previous))) {
                return $log->id;
            }
            $previous = $log->hash;
        }

        return null;
    }

    /**
     * Canonical form for hashing: keys sorted recursively and scalars stringified,
     * because MySQL's JSON type reorders keys and may reformat numbers.
     */
    private static function normalise(array $value): array
    {
        ksort($value);
        foreach ($value as $key => $item) {
            $value[$key] = is_array($item) ? self::normalise($item) : (is_bool($item) || is_null($item) ? $item : (string) $item);
        }

        return $value;
    }

    /** @return array{0:string,1:?string,2:?int} */
    private function describe(Model|string|null $subject): array
    {
        if ($subject instanceof Model) {
            $type = class_basename($subject);

            return [$type.' #'.$subject->getKey(), $type, (int) $subject->getKey()];
        }

        return [(string) $subject, null, null];
    }
}
