<?php

namespace App\Http\Middleware;

use App\Models\NewsroomIdempotencyKey;
use App\Models\NewsroomToken;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Idempotency-Key for every POST of the automated newsroom API (runs after AuthenticateNewsroomToken).
 *
 * - the header is required (1-128 characters: letters, digits, "-", "_", ".", ":");
 * - the first request with a key claims it by inserting a row (unique per token and key): a concurrent duplicate cannot
 *   insert the same row and gets 409 "in progress"; this database constraint is the lock, so it holds across processes;
 * - a claim older than ABANDONED_AFTER_MINUTES (5) that never stored an answer belongs to a request that died; the same
 *   request (same route and body) may take it over, atomically (one conditional UPDATE), and run again;
 * - only a success (2xx) or a gate refusal (422) is stored, for `idempotency_days` (7) days; the same key with the same
 *   route and body gets that stored response again (header Idempotent-Replayed: true); the same key with a different
 *   route or body gets 409;
 * - every other answer (400, 401, 403, 404, 409, 423, 429, 5xx) or an exception releases the key, so the same call can
 *   be retried later with it and gets a fresh answer.
 */
class NewsroomIdempotency
{
    public const ABANDONED_AFTER_MINUTES = 5;

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('POST')) {
            return $next($request);
        }
        /** @var NewsroomToken $token */
        $token = $request->attributes->get('newsroom_token');
        $key = (string) $request->header('Idempotency-Key', '');
        if (preg_match('/^[A-Za-z0-9._:-]{1,128}$/', $key) !== 1) {
            return AuthenticateNewsroomToken::error(400, 'idempotency_key_required', 'Every POST needs an Idempotency-Key header (1-128 letters, digits, "-", "_", ".", ":").');
        }
        $route = $request->method().' '.$request->path();
        $hash = hash('sha256', $route."\n".$request->getContent());

        $existing = NewsroomIdempotencyKey::query()->where('newsroom_token_id', $token->id)->where('idempotency_key', $key)->first();
        if ($existing !== null && $existing->expires_at->isPast()) {
            $existing->delete();
            $existing = null;
        }
        if ($existing !== null && ! $this->takeOver($existing, $route, $hash)) {
            return $this->answerFor($existing, $route, $hash);
        }

        if ($existing !== null) {
            $claim = $existing;
        } else {
            try {
                $claim = NewsroomIdempotencyKey::query()->create([
                    'newsroom_token_id' => $token->id,
                    'idempotency_key' => $key,
                    'route' => $route,
                    'request_hash' => $hash,
                    'expires_at' => now()->addDays((int) config('newsroom_api.idempotency_days')),
                ]);
            } catch (UniqueConstraintViolationException) {
                $other = NewsroomIdempotencyKey::query()->where('newsroom_token_id', $token->id)->where('idempotency_key', $key)->first();

                return $other !== null ? $this->answerFor($other, $route, $hash)
                    : AuthenticateNewsroomToken::error(409, 'idempotency_in_progress', 'A request with this Idempotency-Key is still running.');
            }
        }

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            $claim->delete();
            throw $e;
        }

        $status = $response->getStatusCode();
        if (! (($status >= 200 && $status < 300) || $status === 422)) {
            $claim->delete();

            return $response;
        }
        $claim->forceFill(['status_code' => $response->getStatusCode(), 'response_body' => (string) $response->getContent()])->save();

        return $response;
    }

    /**
     * Claims an abandoned key (no stored answer, older than ABANDONED_AFTER_MINUTES) for the same request. The update is
     * conditional, so of two retries racing for the same abandoned key only one wins; the other sees "in progress".
     */
    private function takeOver(NewsroomIdempotencyKey $row, string $route, string $hash): bool
    {
        $cutoff = now()->subMinutes(self::ABANDONED_AFTER_MINUTES);
        if ($row->status_code !== null || $row->created_at === null || $row->created_at->gte($cutoff)
            || $row->route !== $route || ! hash_equals($row->request_hash, $hash)) {
            return false;
        }

        return NewsroomIdempotencyKey::query()->whereKey($row->id)->whereNull('status_code')->where('created_at', '<', $cutoff)
            ->update(['created_at' => now()]) === 1;
    }

    private function answerFor(NewsroomIdempotencyKey $row, string $route, string $hash): Response
    {
        if ($row->route !== $route || ! hash_equals($row->request_hash, $hash)) {
            return AuthenticateNewsroomToken::error(409, 'idempotency_key_reused', 'This Idempotency-Key was already used for a different request.');
        }
        if ($row->status_code === null) {
            return AuthenticateNewsroomToken::error(409, 'idempotency_in_progress', 'A request with this Idempotency-Key is still running.');
        }

        return response((string) $row->response_body, $row->status_code, ['Content-Type' => 'application/json', 'Idempotent-Replayed' => 'true']);
    }
}
