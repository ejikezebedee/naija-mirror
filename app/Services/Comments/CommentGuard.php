<?php

namespace App\Services\Comments;

use App\Models\Article;
use App\Models\Comment;
use App\Models\CommentBan;
use App\Support\CommentText;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Self-hosted defences for the reader comment form:
 *  - keyed one-way codes of email and network addresses (the addresses themselves are never stored);
 *  - a signed form token carrying the time the form was shown (too fast, expired, forged or reused = refused);
 *  - an optional proof-of-work puzzle solved by the browser (missing = held for moderation, not refused);
 *  - rate limits per network address and per email address;
 *  - bans, duplicate detection, link limits, word/pattern lists and personal-data detection.
 */
class CommentGuard
{
    public const TOKEN_OK = 'ok';

    public const TOKEN_FORGED = 'forged';

    public const TOKEN_TOO_FAST = 'too_fast';

    public const TOKEN_EXPIRED = 'expired';

    public const TOKEN_REUSED = 'reused';

    // ------------------------------------------------------------------ one-way codes

    public function emailHash(string $email): string
    {
        return hash_hmac('sha256', 'email|'.mb_strtolower(trim($email)), $this->key());
    }

    /** IPv6 addresses are grouped by their /64 network (one home or phone), like the other public limits. */
    public function ipHash(?string $ip): string
    {
        $ip = (string) $ip;
        $packed = str_contains($ip, ':') ? @inet_pton($ip) : false;
        $network = $packed !== false ? bin2hex(substr($packed, 0, 8)) : $ip;

        return hash_hmac('sha256', 'ip|'.$network, $this->key());
    }

    private function key(): string
    {
        $configured = (string) config('comments.hash_key');

        return $configured !== '' ? $configured : hash_hmac('sha256', 'reader-comments', (string) config('app.key'));
    }

    // ------------------------------------------------------------------ signed form token

    /** "<article>.<issued unix time>.<nonce>.<signature>"; also the proof-of-work challenge. */
    public function issueToken(Article $article): string
    {
        $payload = $article->id.'.'.now()->getTimestamp().'.'.bin2hex(random_bytes(12));

        return $payload.'.'.$this->sign($payload);
    }

    public function verifyToken(?string $token, Article $article): string
    {
        $parts = explode('.', (string) $token);
        if (count($parts) !== 4 || ! ctype_digit($parts[0]) || ! ctype_digit($parts[1]) || ! ctype_xdigit($parts[2])) {
            return self::TOKEN_FORGED;
        }
        [$articleId, $issued, $nonce, $signature] = $parts;
        if (! hash_equals($this->sign("$articleId.$issued.$nonce"), $signature) || (int) $articleId !== $article->id) {
            return self::TOKEN_FORGED;
        }

        $age = now()->getTimestamp() - (int) $issued;
        if ($age < (int) config('comments.token.min_seconds', 3)) {
            return self::TOKEN_TOO_FAST;
        }
        if ($age > 60 * (int) config('comments.token.max_age_minutes', 360)) {
            return self::TOKEN_EXPIRED;
        }

        return self::TOKEN_OK;
    }

    /** Each form can be accepted once; returns false when this token was already used. */
    public function consumeToken(string $token): bool
    {
        $nonce = explode('.', $token)[2] ?? '';

        return Cache::add('comments:token:'.$nonce, 1, 60 * ((int) config('comments.token.max_age_minutes', 360) + 5));
    }

    private function sign(string $payload): string
    {
        return hash_hmac('sha256', 'comment-form|'.$payload, $this->key());
    }

    // ------------------------------------------------------------------ proof of work

    public function powEnabled(): bool
    {
        return (bool) config('comments.pow.enabled', true);
    }

    public function powBits(): int
    {
        return max(1, min(24, (int) config('comments.pow.bits', 14)));
    }

    /** SHA-256("<token>:<solution>") must start with powBits() zero bits. */
    public function verifyPow(string $token, ?string $solution): bool
    {
        if ($solution === null || ! preg_match('/^\d{1,12}$/', $solution)) {
            return false;
        }
        $hash = hash('sha256', $token.':'.$solution, true);
        $bits = $this->powBits();
        $fullBytes = intdiv($bits, 8);
        for ($i = 0; $i < $fullBytes; $i++) {
            if ($hash[$i] !== "\0") {
                return false;
            }
        }
        $rest = $bits % 8;

        return $rest === 0 || (ord($hash[$fullBytes]) >> (8 - $rest)) === 0;
    }

    // ------------------------------------------------------------------ bans and rate limits

    public function isBanned(string $emailHash, string $ipHash): bool
    {
        return CommentBan::query()->active()->where(fn ($q) => $q
            ->where(fn ($q) => $q->where('type', 'email')->where('value_hash', $emailHash))
            ->orWhere(fn ($q) => $q->where('type', 'ip')->where('value_hash', $ipHash)))->exists();
    }

    /** Seconds the commenter must wait, or 0 when a comment may be sent now. */
    public function secondsUntilAllowed(string $emailHash, string $ipHash): int
    {
        $wait = 0;
        foreach ($this->limits($emailHash, $ipHash) as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $wait = max($wait, RateLimiter::availableIn($key));
            }
        }

        return $wait;
    }

    public function recordAttempt(string $emailHash, string $ipHash): void
    {
        foreach ($this->limits($emailHash, $ipHash) as [$key, , $decay]) {
            RateLimiter::hit($key, $decay);
        }
    }

    /** @return list<array{0: string, 1: int, 2: int}> key, max attempts, decay seconds */
    private function limits(string $emailHash, string $ipHash): array
    {
        $gap = max(1, (int) config('comments.rate.min_interval_seconds', 30));
        $hour = max(1, (int) config('comments.rate.per_hour', 10));
        $limits = [];
        foreach (['ip' => $ipHash, 'email' => $emailHash] as $type => $hash) {
            $limits[] = ["comment-gap:$type:$hash", 1, $gap];
            $limits[] = ["comment-hour:$type:$hash", $hour, 3600];
        }

        return $limits;
    }

    // ------------------------------------------------------------------ content

    public function isBlocked(string $text): bool
    {
        return $this->matchesAny($text, (array) config('comments.blocked_patterns', []));
    }

    /**
     * Reasons the comment must wait for a moderator (empty = it may appear at once).
     *
     * @return list<string>
     */
    public function holdReasons(string $body, string $displayName, string $emailHash, string $bodyHash, bool $powSolved): array
    {
        $reasons = [];
        $trusted = Comment::query()->where('email_hash', $emailHash)->where('status', Comment::APPROVED)->exists();
        if (! $trusted) {
            $reasons[] = 'first_comment';
        }
        if (CommentText::linkCount($body) > (int) config('comments.max_links', 1)) {
            $reasons[] = 'links';
        }
        if ($this->matchesAny($body.' '.$displayName, (array) config('comments.review_patterns', []))) {
            $reasons[] = 'review_words';
        }
        if (CommentText::looksLikePersonalData($body)) {
            $reasons[] = 'personal_data';
        }
        $copied = Comment::query()->where('body_hash', $bodyHash)->where('email_hash', '!=', $emailHash)
            ->where('created_at', '>', now()->subHours((int) config('comments.duplicate_hours', 24)))->exists();
        if ($copied) {
            $reasons[] = 'duplicate';
        }
        if ($this->powEnabled() && ! $powSolved) {
            $reasons[] = 'no_pow';
        }

        return $reasons;
    }

    /** The same person already posted these words recently (on any article). */
    public function isRepeat(string $bodyHash, string $emailHash, string $ipHash): bool
    {
        return Comment::query()->where('body_hash', $bodyHash)
            ->where(fn ($q) => $q->where('email_hash', $emailHash)->orWhere('ip_hash', $ipHash))
            ->where('created_at', '>', now()->subHours((int) config('comments.duplicate_hours', 24)))->exists();
    }

    /** @param array<int, string> $patterns */
    private function matchesAny(string $text, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (@preg_match('~'.str_replace('~', '\~', $pattern).'~iu', $text) === 1) {
                return true;
            }
        }

        return false;
    }
}
