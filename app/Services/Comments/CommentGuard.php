<?php

namespace App\Services\Comments;

use App\Models\Article;
use App\Models\Comment;
use App\Models\CommentBan;
use App\Support\CommentText;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Self-hosted defences for the reader comment form:
 *  - keyed one-way codes of email and network addresses (the addresses themselves are never stored);
 *  - a signed form token carrying the time the form was shown (too fast, expired, forged or reused = refused);
 *  - an optional proof-of-work puzzle solved by the browser (missing = held for moderation, not refused);
 *  - rate limits reserved atomically (counted before the work is done, so parallel requests cannot all pass):
 *    strict per email address, generous per network address (many readers share one mobile-carrier address),
 *    where going over the soft network limit holds a comment and only far above it refuses;
 *  - caps on held comments per wider network and a "new commenters paused" mode when the queue is full;
 *  - bans, duplicate detection, link limits, word/pattern lists and personal-data detection, all run on a
 *    normalised copy of the text (CommentText::forChecks).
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
        return hash_hmac('sha256', 'ip|'.self::network($ip, 8), $this->key());
    }

    /**
     * Wider network: IPv6 /48 (what one customer or tunnel user can easily hold), IPv4 the address itself.
     * Used for report counting, caps on held comments and "wider network" bans.
     */
    public function netHash(?string $ip): string
    {
        return hash_hmac('sha256', 'net|'.self::network($ip, 6), $this->key());
    }

    /**
     * Keyed code of the reporter's network for readers' reports: IPv4 /24 (the first three numbers), IPv6 /48.
     * Wider than the comment codes on purpose: a few addresses next to each other count as one reporter, so that
     * reports from neighbouring addresses cannot add up to hide a comment.
     */
    public function reporterHash(?string $ip): string
    {
        $network = self::network($ip, 6);
        if (filter_var($network, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $network = implode('.', array_slice(explode('.', $network), 0, 3)).'.0/24';
        }

        return hash_hmac('sha256', 'report|'.$network, $this->key());
    }

    /**
     * The address itself for IPv4, also when written in IPv6 form (::ffff:a.b.c.d, ::a.b.c.d) or behind a carrier's
     * NAT64 prefix (64:ff9b::a.b.c.d), which must not all fall into one shared IPv6 network; the first $v6Bytes
     * bytes (hex) for other IPv6 addresses.
     */
    public static function network(?string $ip, int $v6Bytes = 8): string
    {
        $ip = (string) $ip;
        $packed = str_contains($ip, ':') ? @inet_pton($ip) : false;
        if ($packed === false || strlen($packed) !== 16) {
            return $ip;
        }
        $prefix = substr($packed, 0, 12);
        if ($prefix === str_repeat("\x00", 10)."\xff\xff" || $prefix === str_repeat("\x00", 12) || $prefix === "\x00\x64\xff\x9b".str_repeat("\x00", 8)) {
            return (string) inet_ntop(substr($packed, 12));
        }

        return bin2hex(substr($packed, 0, $v6Bytes));
    }

    private function key(): string
    {
        $configured = (string) config('comments.hash_key');

        return $configured !== '' ? $configured : hash_hmac('sha256', 'reader-comments', (string) config('app.key'));
    }

    // ------------------------------------------------------------------ signed form token

    /**
     * Tokens issued while building the current page, token => article id: the page cache (CacheAnonymousPages) cuts
     * them out of a stored page and issues fresh ones for each reader.
     *
     * @var array<string, int>
     */
    private static array $issued = [];

    /** "<article>.<issued unix time>.<nonce>.<signature>"; also the proof-of-work challenge. */
    public function issueToken(Article $article): string
    {
        $token = $this->issueTokenForArticle((int) $article->id);
        self::$issued[$token] = (int) $article->id;

        return $token;
    }

    /** The same token, for a story known only by its id (the page cache filling in a stored page). */
    public function issueTokenForArticle(int $articleId): string
    {
        $payload = $articleId.'.'.now()->getTimestamp().'.'.bin2hex(random_bytes(12));

        return $payload.'.'.$this->sign($payload);
    }

    /** @return array<string, int> */
    public static function issued(): array
    {
        return self::$issued;
    }

    public static function forgetIssued(): void
    {
        self::$issued = [];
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
        // public/assets/comments.js gives up after 2^(bits+4) tries; keep both sides within what a phone can do.
        return max(1, min(20, (int) config('comments.pow.bits', 14)));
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

    /** Seconds a request waits for the counting lock, and the wait suggested to the reader when it is busy. */
    public const LOCK_WAIT = 3;

    private const BUSY_WAIT = 10;

    public function isBanned(string $emailHash, string $ipHash, string $netHash): bool
    {
        return CommentBan::query()->active()->where(fn ($q) => $q
            ->where(fn ($q) => $q->where('type', 'email')->where('value_hash', $emailHash))
            ->orWhere(fn ($q) => $q->where('type', 'ip')->where('value_hash', $ipHash))
            ->orWhere(fn ($q) => $q->where('type', 'network')->where('value_hash', $netHash)))->exists();
    }

    /**
     * Count this attempt against every limit at once (atomic increments) and say what follows: wait N seconds
     * (refused), hold for a moderator (busy shared address), or go ahead. Counting happens before the comment is
     * checked and stored, so requests sent in parallel cannot all pass.
     *
     * @return array{wait: int, hold: bool}
     */
    public function reserve(string $emailHash, string $ipHash): array
    {
        return $this->counting(fn () => $this->reserveNow($emailHash, $ipHash)) ?? ['wait' => self::BUSY_WAIT, 'hold' => false];
    }

    /** @return array{wait: int, hold: bool} */
    private function reserveNow(string $emailHash, string $ipHash): array
    {
        $gap = max(1, (int) config('comments.rate.min_interval_seconds', 30));
        $perHour = max(1, (int) config('comments.rate.per_hour', 10));
        $networkSoft = max(1, (int) config('comments.rate.network_per_hour', 30));
        $networkHard = max($networkSoft, (int) config('comments.rate.network_max_per_hour', 120));

        $wait = 0;
        foreach ([["comment-gap:email:$emailHash", 1, $gap], ["comment-hour:email:$emailHash", $perHour, 3600]] as [$key, $max, $decay]) {
            if (RateLimiter::increment($key, $decay) > $max) {
                $wait = max($wait, RateLimiter::availableIn($key));
            }
        }
        $networkKey = "comment-hour:ip:$ipHash";
        $networkHits = RateLimiter::increment($networkKey, 3600);
        if ($networkHits > $networkHard) {
            $wait = max($wait, RateLimiter::availableIn($networkKey));
        }

        return ['wait' => $wait, 'hold' => $networkHits > $networkSoft];
    }

    /**
     * False when this wider network may not add another held comment: it already has per_network_pending comments
     * waiting for a moderator (however long ago they were sent), or it would go over the hourly cap. The first rule
     * stops one network from filling the queue over many hours and so pausing new commenters for everyone.
     */
    public function queueAllows(string $netHash): bool
    {
        $waiting = Comment::query()->where('net_hash', $netHash)->where('status', Comment::PENDING)->count();
        if ($waiting >= max(1, (int) config('comments.queue.per_network_pending', 10))) {
            return false;
        }

        return (bool) $this->counting(fn () => RateLimiter::increment("comment-queue:net:$netHash", 3600) <= max(1, (int) config('comments.queue.per_network_hour', 30)));
    }

    /** True when so many comments are waiting that comments from new commenters are paused. */
    public function queueIsFull(): bool
    {
        $threshold = (int) config('comments.queue.strict_threshold', 300);

        return $threshold > 0 && Comment::query()->where('status', Comment::PENDING)->count() >= $threshold;
    }

    /**
     * A report counts towards hiding a comment at most once per page view: the page's form token is claimed here.
     * Without this, one solved browser check would make every report on that story count for six hours.
     */
    public function claimReportToken(string $token): bool
    {
        $nonce = explode('.', $token)[2] ?? '';

        return $nonce !== '' && Cache::add('comments:report-token:'.$nonce, 1, 60 * ((int) config('comments.token.max_age_minutes', 360) + 5));
    }

    /** False when this wider network already sent its share of reports today (the report is kept, not counted). */
    public function reportCounts(string $netHash): bool
    {
        return (bool) $this->counting(fn () => RateLimiter::increment("comment-report:net:$netHash", 86400) <= max(1, (int) config('comments.report_daily_per_network', 10)));
    }

    /**
     * Run counter updates under one short cache lock. The file cache's increment is a read-then-write, so without
     * the lock two requests at the same moment could both read the old count. Returns null when the lock could not
     * be had in time (the caller then refuses or does not count, never lets the request through uncounted).
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T|null
     */
    private function counting(callable $work): mixed
    {
        try {
            return Cache::lock('comments:limits', 10)->block(self::LOCK_WAIT, $work);
        } catch (LockTimeoutException) {
            return null;
        }
    }

    // ------------------------------------------------------------------ content

    public function isBlocked(string $text): bool
    {
        return $this->matchesAny(CommentText::forChecks($text), (array) config('comments.blocked_patterns', []));
    }

    /**
     * A commenter is trusted when an earlier comment with the same email address AND the same display name was
     * published. Knowing someone's email address alone does not let a stranger skip moderation.
     */
    public function isTrusted(string $emailHash, string $displayName): bool
    {
        // Compared in PHP: SQLite's LOWER() only folds ASCII letters.
        $name = mb_strtolower(trim($displayName));

        return Comment::query()->where('email_hash', $emailHash)->where('status', Comment::APPROVED)
            ->distinct()->limit(50)->pluck('display_name')
            ->contains(fn ($known) => mb_strtolower(trim((string) $known)) === $name);
    }

    /**
     * Reasons the comment must wait for a moderator (empty = it may appear at once).
     *
     * @return list<string>
     */
    public function holdReasons(string $body, string $displayName, string $emailHash, string $bodyHash, bool $powSolved): array
    {
        $checked = CommentText::forChecks($body);
        $reasons = [];
        if (! $this->isTrusted($emailHash, $displayName)) {
            $reasons[] = 'first_comment';
        }
        if (CommentText::linkCount($checked) > (int) config('comments.max_links', 1)) {
            $reasons[] = 'links';
        }
        if ($this->matchesAny($checked.' '.CommentText::forChecks($displayName), (array) config('comments.review_patterns', []))) {
            $reasons[] = 'review_words';
        }
        if (CommentText::looksLikePersonalData($checked)) {
            $reasons[] = 'personal_data';
        }
        $copied = Comment::query()->where('body_hash', $bodyHash)->where(fn ($q) => $q->where('email_hash', '!=', $emailHash)->orWhereNull('email_hash'))
            ->where('created_at', '>', now()->subHours((int) config('comments.duplicate_hours', 24)))->exists();
        if ($copied) {
            $reasons[] = 'duplicate';
        }
        if ($this->powEnabled() && ! $powSolved) {
            $reasons[] = 'no_pow';
        }

        return $reasons;
    }

    /**
     * When the same person (same email address) last sent these words, if within duplicate_hours, on any story.
     * Readers who only share a network address are not "the same person": their copies are held instead
     * (holdReasons). Looks at stored comments and at the claim made by claimBody(), so that a comment that was
     * accepted but not stored (a banned sender) answers a repeat exactly like a stored one.
     */
    public function repeatedAt(string $bodyHash, string $emailHash): ?CarbonInterface
    {
        $stored = Comment::query()->where('body_hash', $bodyHash)->where('email_hash', $emailHash)
            ->where('created_at', '>', now()->subHours((int) config('comments.duplicate_hours', 24)))->latest('id')->value('created_at');
        $times = array_filter([
            $stored !== null ? Carbon::parse($stored) : null,
            // Claims hold the time they were made (older claims held 1: treated as long ago).
            is_numeric($claimed = Cache::get("comments:body:$emailHash:$bodyHash")) ? Carbon::createFromTimestamp((int) $claimed) : null,
        ]);

        return $times === [] ? null : max($times);
    }

    /** Atomically claim these words for this email address, so that two parallel sends cannot both be stored. */
    public function claimBody(string $emailHash, string $bodyHash): bool
    {
        return Cache::add("comments:body:$emailHash:$bodyHash", now()->getTimestamp(), 3600 * max(1, (int) config('comments.duplicate_hours', 24)));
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
