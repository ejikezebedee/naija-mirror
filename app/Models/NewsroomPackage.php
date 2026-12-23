<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A candidate story sent by the automated newsroom (docs/newsroom/ARCHITECTURE.md §5): the text, sources, claim map,
 * quotes, image and neutrality checklist, with the server's gate report.
 *
 * Status: submitted (gates G1-G5, G7 passed; waiting for verification), refused (a gate failed, or the verifier's
 * verdict was fail; final), verified (independent verification G6 passed), held (a publish attempt was held by the
 * switch, pause or limits; may be retried), review (sent to human editors because independent approval is on),
 * published, withdrawn (the submitting token took it back before publication; final, never a duplicate).
 *
 * @property int $id
 * @property int $newsroom_token_id
 * @property int|null $verified_by_token_id the token that sent the verification (never the submitting token)
 * @property string $status
 * @property string $content_hash
 * @property array<string, mixed> $payload
 * @property array<string, mixed>|null $gate_report
 * @property string|null $reason
 * @property int|null $article_id
 * @property int|null $changes_article_id the live story this package updates or corrects; null for a new story
 * @property Carbon|null $published_at
 * @property Carbon|null $created_at
 * @property-read NewsroomToken $token
 * @property-read Article|null $article
 */
class NewsroomPackage extends Model
{
    public const SUBMITTED = 'submitted';

    public const REFUSED = 'refused';

    public const VERIFIED = 'verified';

    public const HELD = 'held';

    public const REVIEW = 'review';

    public const PUBLISHED = 'published';

    public const WITHDRAWN = 'withdrawn';

    /** The statuses a package may be withdrawn from: not yet published, sent to review, refused or withdrawn. */
    public const WITHDRAWABLE = [self::SUBMITTED, self::VERIFIED, self::HELD];

    protected $fillable = ['newsroom_token_id', 'verified_by_token_id', 'status', 'content_hash', 'payload', 'gate_report', 'reason', 'article_id', 'changes_article_id', 'published_at'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'gate_report' => 'array', 'published_at' => 'datetime', 'newsroom_token_id' => 'integer', 'verified_by_token_id' => 'integer', 'changes_article_id' => 'integer'];
    }

    /**
     * The canonical hash of a package's content: what the verifier must have read. Keys are sorted recursively so the
     * same content always gives the same hash, whatever order the JSON arrived in.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function hashPayload(array $payload): string
    {
        return hash('sha256', json_encode(self::canonical($payload), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn ($item) => self::canonical($item), $value);
    }

    /** @return BelongsTo<NewsroomToken, $this> */
    public function token(): BelongsTo
    {
        return $this->belongsTo(NewsroomToken::class, 'newsroom_token_id');
    }

    /** @return BelongsTo<Article, $this> */
    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    /** @return HasMany<NewsroomVerification, $this> */
    public function verifications(): HasMany
    {
        return $this->hasMany(NewsroomVerification::class)->latest('id');
    }

    /** The headline, for lists. */
    public function headline(): string
    {
        return (string) ($this->payload['headline'] ?? '');
    }
}
