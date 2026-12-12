<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A proposed cover photo for a live AI story that has none (App\Services\Newsroom\NewsroomCovers). Three tokens, three
 * duties: the research token proposes it (submitted), a different token records the independent check bound to
 * content_hash (verified or refused), and a third token, neither of the other two, attaches it (attached).
 *
 * content_hash binds the story revision, the library image (id and file sha256), and the alt text, caption and source
 * address readers see with it (hashFor): the cover is attached only while all of them are still exactly what was checked.
 *
 * @property int $id
 * @property int $article_id
 * @property int $media_id
 * @property int $newsroom_token_id the proposing (research) token
 * @property int|null $verified_by_token_id
 * @property int|null $attached_by_token_id
 * @property string $status
 * @property string $content_hash
 * @property int $story_revision
 * @property array<string, mixed>|null $gate_report
 * @property string|null $reason
 * @property Carbon|null $verified_at
 * @property Carbon|null $attached_at
 * @property Carbon|null $created_at
 * @property-read Media $media
 * @property-read Article $article
 */
class NewsroomCoverProposal extends Model
{
    public const SUBMITTED = 'submitted';

    public const VERIFIED = 'verified';

    public const REFUSED = 'refused';

    public const ATTACHED = 'attached';

    /** Proposals that still hold their image's text (CommonsImporter::retext refuses to change it), while not expired. */
    public const OPEN = [self::SUBMITTED, self::VERIFIED];

    /** A proposal not attached within this many hours expires: it can no longer be attached and no longer holds its image's text. */
    public const EXPIRES_AFTER_HOURS = 48;

    protected $fillable = ['article_id', 'media_id', 'newsroom_token_id', 'verified_by_token_id', 'attached_by_token_id', 'status', 'content_hash',
        'story_revision', 'gate_report', 'reason', 'verified_at', 'attached_at'];

    protected function casts(): array
    {
        return [
            'gate_report' => 'array', 'verified_at' => 'datetime', 'attached_at' => 'datetime', 'article_id' => 'integer', 'media_id' => 'integer',
            'newsroom_token_id' => 'integer', 'verified_by_token_id' => 'integer', 'attached_by_token_id' => 'integer', 'story_revision' => 'integer',
        ];
    }

    /** The hash of what the checker must have seen: the story revision, the image file and the text shown with it. */
    public static function hashFor(int $articleId, int $storyRevision, Media $media): string
    {
        return hash('sha256', (string) json_encode([
            'article_id' => $articleId,
            'story_revision' => $storyRevision,
            'media_id' => (int) $media->id,
            'media_sha256' => (string) $media->sha256,
            'alt' => (string) $media->alt,
            'caption' => filled($media->caption) ? (string) $media->caption : null,
            'source_url' => (string) $media->source_url,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public function expired(): bool
    {
        return $this->created_at !== null && $this->created_at->lt(now()->subHours(self::EXPIRES_AFTER_HOURS));
    }

    /** @return BelongsTo<Media, $this> */
    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class);
    }

    /** @return BelongsTo<Article, $this> */
    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }
}
