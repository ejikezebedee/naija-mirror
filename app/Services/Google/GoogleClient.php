<?php

namespace App\Services\Google;

use App\Models\Integration;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Minimal OAuth 2.0 client for Google's read-only reporting APIs. Uses the authorisation
 * code flow with PKCE; only the refresh token is stored (encrypted) on the 'google' integration.
 */
class GoogleClient
{
    public const SCOPES = [
        'https://www.googleapis.com/auth/webmasters.readonly',
        'https://www.googleapis.com/auth/analytics.readonly',
    ];

    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';

    public function isConfigured(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
    }

    public function authorizationUrl(string $state, string $codeVerifier): string
    {
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');

        return self::AUTH_URL.'?'.http_build_query([
            'client_id' => config('services.google.client_id'),
            'redirect_uri' => config('services.google.redirect'),
            'response_type' => 'code',
            'scope' => implode(' ', self::SCOPES),
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'false',
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ]);
    }

    /** @return array{refresh_token: string, scope: string} */
    public function exchangeCode(string $code, string $codeVerifier): array
    {
        $response = Http::asForm()->timeout(20)->post(self::TOKEN_URL, [
            'code' => $code,
            'client_id' => config('services.google.client_id'),
            'client_secret' => config('services.google.client_secret'),
            'redirect_uri' => config('services.google.redirect'),
            'grant_type' => 'authorization_code',
            'code_verifier' => $codeVerifier,
        ]);

        if (! $response->successful() || blank($response->json('refresh_token'))) {
            throw new RuntimeException('Google did not return a refresh token (HTTP '.$response->status().').');
        }

        return ['refresh_token' => (string) $response->json('refresh_token'), 'scope' => (string) $response->json('scope')];
    }

    public function accessToken(Integration $google): string
    {
        $refresh = $google->credentials['refresh_token'] ?? null;
        if (! $refresh) {
            throw new RuntimeException('Google is not connected.');
        }

        // Cache the short-lived access token (never persisted to the database).
        return Cache::remember('google:access:'.hash('sha256', $refresh), 3000, function () use ($refresh) {
            $response = Http::asForm()->timeout(20)->post(self::TOKEN_URL, [
                'client_id' => config('services.google.client_id'),
                'client_secret' => config('services.google.client_secret'),
                'refresh_token' => $refresh,
                'grant_type' => 'refresh_token',
            ]);
            if (! $response->successful() || blank($response->json('access_token'))) {
                throw new RuntimeException('Could not refresh the Google access token (HTTP '.$response->status().').');
            }

            return (string) $response->json('access_token');
        });
    }

    public function api(Integration $google): PendingRequest
    {
        return Http::withToken($this->accessToken($google))
            ->acceptJson()
            ->timeout(60)
            ->retry(3, fn (int $attempt) => $attempt * 2000, fn ($exception) => in_array(optional($exception->response ?? null)->status(), [429, 500, 502, 503, 504], true), throw: false);
    }

    public function revoke(string $refreshToken): void
    {
        Http::asForm()->timeout(10)->post(self::REVOKE_URL, ['token' => $refreshToken]);
    }
}
