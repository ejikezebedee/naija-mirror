<?php

namespace App\Services\Comments;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * OPTIONAL Cloudflare Turnstile check for the comment form. OFF by default (config comments.turnstile):
 * when switched on, the reader's browser loads Cloudflare's script and this server sends the answer and the
 * reader's network address to Cloudflare. Needs the owner's approval and a privacy-notice update first.
 * A failed or unreachable check never refuses a comment on its own: the comment waits for a moderator.
 */
class TurnstileVerifier
{
    private const ENDPOINT = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    public function enabled(): bool
    {
        return (bool) config('comments.turnstile.enabled') && filled(config('comments.turnstile.site_key')) && filled(config('comments.turnstile.secret_key'));
    }

    public function verify(?string $response, ?string $ip): bool
    {
        if (blank($response)) {
            return false;
        }

        try {
            return (bool) Http::asForm()->timeout(5)->post(self::ENDPOINT, [
                'secret' => (string) config('comments.turnstile.secret_key'),
                'response' => $response,
                'remoteip' => $ip,
            ])->json('success', false);
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
