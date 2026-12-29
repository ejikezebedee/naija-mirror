<?php

namespace App\Http\Middleware;

use App\Models\NewsroomToken;
use App\Services\AuditLogger;
use App\Services\NewsEngine\NewsEngine;
use App\Services\Newsroom\NewsroomAccount;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer-token authentication for the automated newsroom API (/api/newsroom/v1).
 *
 * - the token is looked up by the sha256 of what was presented (never stored in clear) and confirmed with hash_equals;
 * - revoked and expired tokens, and tokens whose scopes combine separate duties, are refused; usage (time, address)
 *   is recorded;
 * - `newsroom.token:<scope>` requires that scope; a route without a scope accepts any valid token;
 * - a token whose name fits both engines (NewsEngine::unclear, a mistake in the server's settings) may read and nothing else;
 * - 60 requests a minute per token (config newsroom_api.rate_limit_per_minute); failed authentications are counted per
 *   address (20 a minute). The token is checked first: a valid token is never refused by the failure limit, and only an
 *   invalid token from an address over the limit gets 429 (so failures from a shared address cannot lock out the newsroom);
 * - a refused known token (revoked, expired, mixed duties) is audited as `newsroom.auth_refused` (token id, reason,
 *   address; never the secret), at most once per token every AUTH_REFUSED_AUDIT_SECONDS so the chain cannot be flooded;
 *   an unknown secret writes a security-log line (address only), at most once per address per minute. Both reach the
 *   security log channel (AuditLogger::SECURITY_EVENTS) for alerting;
 * - the request then acts as the newsroom system account (role ai_desk), so the editorial workflow, policies and audit
 *   log see that account,  never a person (the session guard is not touched: the API has no session). The token is available as the request attribute "newsroom_token".
 */
class AuthenticateNewsroomToken
{
    public const AUTH_REFUSED_AUDIT_SECONDS = 600;

    public function __construct(private readonly NewsroomAccount $account, private readonly AuditLogger $audit) {}

    public function handle(Request $request, Closure $next, ?string $scope = null): Response
    {
        // Errors from here on (validation, authorisation) are answered as JSON, whatever the client asked for.
        $request->headers->set('Accept', 'application/json');
        $secret = (string) $request->bearerToken();
        $token = $secret === '' ? null : NewsroomToken::findBySecret($secret);
        if ($token === null) {
            if ($secret !== '') {
                $this->noteUnknownSecret($request);
            }

            return $this->failed($request, 'A valid newsroom token is required.');
        }
        if (($refusal = $token->refusal()) !== null) {
            $this->auditRefusedToken($request, $token, $refusal);

            return $this->failed($request, 'This token cannot be used: '.$refusal.'.');
        }

        $key = 'newsroom-token:'.$token->id;
        $limit = (int) config('newsroom_api.rate_limit_per_minute');
        if (RateLimiter::tooManyAttempts($key, $limit)) {
            return self::error(429, 'rate_limited', 'Too many requests for this token.')->header('Retry-After', (string) RateLimiter::availableIn($key));
        }
        RateLimiter::hit($key, 60);

        if ($scope !== null && ! $token->hasScope($scope)) {
            $this->audit->record('newsroom.scope_refused', 'Newsroom token #'.$token->id, ['scope' => $scope, 'route' => (string) $request->route()?->getName()], $this->account->find());

            return self::error(403, 'forbidden', 'This token does not have the "'.$scope.'" scope.');
        }

        if (! $request->isMethod('GET') && NewsEngine::unclear($token->name)) {
            $this->audit->record('newsroom.forbidden', 'Newsroom token #'.$token->id, ['token' => $token->id, 'route' => (string) $request->route()?->getName(), 'reason' => 'engine_unclear'], $this->account->find());

            return self::error(403, 'engine_unclear', 'On this server the name of this token stands for both engines, so it may do nothing. The owner must correct NEWS_ENGINE_TOKEN_NAME or NEWS_ENGINE_FOOTBALL_TOKEN_PREFIX.');
        }

        $desk = $this->account->find();
        if ($desk === null || ! $desk->is_active) {
            return self::error(503, 'no_account', 'The newsroom system account is missing or switched off. The owner must run php artisan newsroom:account.');
        }

        $token->forceFill(['last_used_at' => now(), 'last_used_ip' => $request->ip()])->saveQuietly();
        $request->attributes->set('newsroom_token', $token);
        $request->setUserResolver(fn () => $desk);

        return $next($request);
    }

    /**
     * A known token presented after it was revoked or expired (or one that mixes duties): audited, so the owner learns a
     * withdrawn credential is still in use and from which address. Throttled per token.
     */
    private function auditRefusedToken(Request $request, NewsroomToken $token, string $refusal): void
    {
        if (! Cache::add('newsroom-auth-refused:'.$token->id, 1, self::AUTH_REFUSED_AUDIT_SECONDS)) {
            return;
        }
        try {
            $this->audit->record('newsroom.auth_refused', 'Newsroom token #'.$token->id, ['token' => $token->id, 'name' => $token->name, 'reason' => $refusal]);
        } catch (\Throwable $e) {
            // Auditing must not turn a 401 into a 500.
            report($e);
        }
    }

    /** An unknown secret: a security-log line with the address only (never the secret), once per address per minute. */
    private function noteUnknownSecret(Request $request): void
    {
        if (Cache::add('newsroom-auth-unknown:'.$request->ip(), 1, 60)) {
            Log::channel(config('logging.security_channel', 'stack'))->warning('security.newsroom.auth_unknown_token', ['ip' => $request->ip()]);
        }
    }

    /** A failed authentication: counted per address; 429 once the address is over the limit, otherwise 401. */
    private function failed(Request $request, string $message): JsonResponse
    {
        $failures = 'newsroom-auth-failed:'.$request->ip();
        if (RateLimiter::tooManyAttempts($failures, 20)) {
            return self::error(429, 'rate_limited', 'Too many failed authentications from this address.')->header('Retry-After', (string) RateLimiter::availableIn($failures));
        }
        RateLimiter::hit($failures, 60);

        return self::error(401, 'unauthenticated', $message);
    }

    public static function error(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }
}
