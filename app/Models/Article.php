<?php

namespace App\Models;

use App\Enums\ArticleKind;
use App\Enums\ArticleStatus;
use App\Services\Newsroom\DrawnCovers;
use App\Support\PhotoFocus;
use App\Support\TransferMirror;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property int $user_id
 * @property int $category_id
 * @property ArticleKind $kind
 * @property ArticleStatus $status
 * @property int $revision
 * @property int $word_count
 * @property bool $featured
 * @property \Illuminate\Support\Carbon|null $featured_at
 * @property bool $indexable
 * @property bool $comments_enabled
 * @property \Illuminate\Support\Carbon|null $publish_at
 * @property \Illuminate\Support\Carbon|null $content_updated_at
 * @property \Illuminate\Support\Carbon|null $embargo_until
 * @property \Illuminate\Support\Carbon|null $first_published_at
 * @property \Illuminate\Support\Carbon|null $archived_at
 * @property \Illuminate\Support\Carbon|null $live_ended_at
 * @property-read Category $category
 * @property-read User $author
 * @property-read Media|null $leadMedia
 * @property-read PodcastAudio|null $audio
 * @property int|null $audio_id
 * @property int|null $episode_number
 * @property int|null $season_number
 * @property bool $explicit
 * @property bool|null $members_only
 * @property \Illuminate\Support\Carbon|null $members_until
 * @property bool $ai_generated
 * @property string|null $provenance
 * @property string|null $provenance_source
 * @property string|null $football_format
 * @property string|null $transfer_status
 * @property string|null $transfer_deal
 * @property-read FactCheck|null $factCheck
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Tag> $tags
 * @property-read \Illuminate\Database\Eloquent\Collection<int, LiveUpdate> $liveUpdates
 *
 * @method static Builder<static> visible()
 * @method static Builder<static> indexable()
 * @method static Builder<static> bylined()
 */
class Article extends Model
{
    /** Fields whose change alters what readers see; approvals are bound to a hash of these. */
    public const CONTENT_FIELDS = ['category_id', 'title', 'excerpt', 'body', 'body_format', 'sources', 'kind', 'lead_media_id', 'seo_title', 'seo_description', 'illustration', 'video_url', 'sponsor', 'affiliate_links', 'audio_id', 'episode_number', 'season_number', 'explicit', 'ai_generated', 'provenance', 'provenance_source', 'football_format', 'transfer_status', 'transfer_deal'];

    /**
     * Where a story's copy came from, for its reader label (audit brief 2026-12-13, P0): our own reporting, or copy from a
     * named news agency or partner. Null (every story written before the column) shows no label. Stories by the automated
     * newsroom ignore this field. There is no AI value: readers see no AI wording (owner decision of 2026-12-13).
     */
    public const PROVENANCE_STAFF = 'staff';

    public const PROVENANCE_AGENCY = 'agency';

    /** @var array<string, string> value => label in the editing form */
    public const PROVENANCES = [
        self::PROVENANCE_STAFF => 'Our own reporting (staff)',
        self::PROVENANCE_AGENCY => 'Copy from a news agency or partner',
    ];

    /** Optional content fields hashed only when set, so adding them did not change any existing story's hash. */
    public const OPTIONAL_HASH_FIELDS = ['ai_generated', 'provenance', 'provenance_source', 'football_format', 'transfer_status', 'transfer_deal'];

    /**
     * Podcast fields are hashed only when set, so adding them did not change the content hash (and so did not
     * invalidate approvals) of articles that have none.
     */
    public const PODCAST_FIELDS = ['audio_id', 'episode_number', 'season_number', 'explicit'];

    /** Fields restored by a revision rollback (never status, slug or publication time). */
    public const RESTORABLE_FIELDS = ['category_id', 'title', 'excerpt', 'body', 'body_format', 'sources', 'kind', 'seo_title', 'seo_description', 'illustration', 'lead_media_id', 'video_url', 'sponsor', 'affiliate_links', 'audio_id', 'episode_number', 'season_number', 'explicit', 'provenance', 'provenance_source', 'football_format', 'transfer_status', 'transfer_deal'];

    /** @var array<string, list<string>> cover colour => sections (self::coverTone) */
    private const COVER_TONES = [
        'igbo' => ['igbo', 'south-east'],
        'movements' => ['autonomist-movements'],
        'africa' => ['africa', 'african-politics'],
        'world' => ['world', 'asia', 'americas', 'european-politics', 'international-politics', 'geopolitics'],
        'work' => ['business', 'technology', 'science', 'health', 'education'],
        'arts' => ['culture', 'entertainment', 'opinion'],
        'football' => ['transfer-mirror'],
        'sport' => ['sports'],
    ];

    public const ILLUSTRATIONS = ['governance', 'city', 'innovation', 'education'];

    /**
     * Any change to a story record, from any code path (workflow, newsroom jobs, scripts), starts a new generation of
     * the public caches, the server-side page cache included (audit brief P1 item 9: editorial invalidation). The
     * publishing workflow bumps too; this is the safety net for writes that do not go through it.
     */
    protected static function booted(): void
    {
        static::saved(fn () => app(\App\Services\ContentCache::class)->bump());
        static::deleted(fn () => app(\App\Services\ContentCache::class)->bump());
    }

    protected $fillable = [
        'category_id', 'user_id', 'title', 'slug', 'excerpt', 'body', 'body_format', 'sources', 'correction', 'kind',
        'status', 'seo_title', 'seo_description', 'illustration', 'featured', 'featured_at', 'indexable', 'publish_at',
        'content_updated_at', 'revision', 'embargo_until', 'first_published_at', 'archived_at', 'live_ended_at',
        'word_count', 'comments_enabled', 'lead_media_id', 'video_url', 'sponsor', 'affiliate_links',
        'audio_id', 'episode_number', 'season_number', 'explicit', 'ai_generated', 'provenance', 'provenance_source', 'members_only', 'members_until',
        'football_format', 'transfer_status', 'transfer_deal',
    ];

    protected $attributes = ['body_format' => 'text', 'revision' => 1, 'kind' => 'analysis', 'status' => 'draft'];

    protected function casts(): array
    {
        return [
            'kind' => ArticleKind::class,
            'status' => ArticleStatus::class,
            'revision' => 'integer',
            'word_count' => 'integer',
            'featured' => 'boolean',
            'featured_at' => 'datetime',
            'indexable' => 'boolean',
            'comments_enabled' => 'boolean',
            'affiliate_links' => 'boolean',
            'explicit' => 'boolean',
            'members_only' => 'boolean',
            'members_until' => 'datetime',
            'ai_generated' => 'boolean',
            'audio_id' => 'integer',
            'episode_number' => 'integer',
            'season_number' => 'integer',
            'publish_at' => 'datetime',
            'content_updated_at' => 'datetime',
            'embargo_until' => 'datetime',
            'first_published_at' => 'datetime',
            'archived_at' => 'datetime',
            'live_ended_at' => 'datetime',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function leadMedia(): BelongsTo
    {
        return $this->belongsTo(Media::class, 'lead_media_id');
    }

    /** The lead picture; a paid post has none when it may be used for news only (what staff chose stays in lead_media_id). */
    public function getLeadMediaAttribute(): ?Media
    {
        $media = $this->getRelationValue('leadMedia');

        return $this->kind === ArticleKind::Sponsored ? Media::forSaleOnly($media) : $media;
    }

    public function audio(): BelongsTo
    {
        return $this->belongsTo(PodcastAudio::class, 'audio_id');
    }

    public function isPodcast(): bool
    {
        return $this->kind === ArticleKind::Podcast;
    }

    /**
     * Paid content carries no journalist's byline: it is credited to its sponsor ("Paid for by X"), never linked to an
     * author page, never listed under a journalist and never described as a Person in schema.
     */
    public function isSponsored(): bool
    {
        return $this->kind === ArticleKind::Sponsored;
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class);
    }

    public function corrections(): HasMany
    {
        return $this->hasMany(Correction::class)->orderBy('published_at');
    }

    /** @return HasMany<ArticleSource, $this> */
    public function sourceRecords(): HasMany
    {
        return $this->hasMany(ArticleSource::class)->orderBy('position')->orderBy('id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(ArticleRevision::class);
    }

    /** Revision events that change what readers see even when the article's content hash stays the same. */
    public const CONTENT_EVENTS = ['source_added', 'source_removed', 'source_marked_movement_site', 'source_unmarked_movement_site', 'live_update'];

    /**
     * True for an AI story whose content a person (an account that is not a system account) has saved since: a revision
     * by such a person that changed the content hash, or added or removed a source or posted a live update. Status-only
     * changes (archiving, scheduling, featuring) and marking a story as AI-written do not count. Drives the reader
     * notice "later edited by our staff" and stops the automated newsroom from unpublishing or restoring the story
     * (ArticleWorkflow::update, NewsroomController staff_edited); corrections stay possible.
     */
    /** A person (not the system account) has published a note on this story: a correction, an update, a retraction. */
    public function correctedByStaff(): bool
    {
        return $this->corrections()->whereNotIn('user_id', User::query()->where('is_system', true)->select('id'))->exists();
    }

    public function editedByStaff(): bool
    {
        if (! $this->ai_generated) {
            return false;
        }
        $revisions = ArticleRevision::query()->where('article_id', $this->id)->orderBy('id')->get(['user_id', 'event', 'snapshot']);
        $system = User::query()->whereIn('id', $revisions->pluck('user_id')->unique()->values())->where('is_system', true)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        $previous = null;
        foreach ($revisions as $revision) {
            $hash = $revision->snapshot['_content_hash'] ?? self::fieldsHash($revision->snapshot ?? []);
            $byPerson = ! in_array((int) $revision->user_id, $system, true);
            $changed = $previous !== null && $hash !== $previous && $revision->event !== 'marked_ai_generated';
            if ($byPerson && ($changed || in_array($revision->event, self::CONTENT_EVENTS, true))) {
                return true;
            }
            $previous = $hash;
        }

        return false;
    }

    /**
     * True when this story was published (or sent to review) by the automated newsroom API, so it passed the server's
     * gates G1-G8. Stories marked ai_generated by `newsroom:account --convert` (written by the old unattended runs) were
     * never checked by those gates.
     */
    public function passedNewsroomGates(): bool
    {
        return $this->ai_generated && NewsroomPackage::query()->where('article_id', $this->id)
            ->whereIn('status', [NewsroomPackage::PUBLISHED, NewsroomPackage::REVIEW])->exists();
    }

    /**
     * An opinion piece by the automated newsroom is a house editorial (headline starting with the configured prefix,
     * "Editorial:"): the view of The Naija Mirror, not of an individual author.
     */
    public function isHouseEditorial(): bool
    {
        $prefix = (string) config('newsroom_api.opinion_headline_prefix');

        return $this->ai_generated && $this->kind === ArticleKind::Opinion && $prefix !== '' && str_starts_with(trim((string) $this->title), $prefix);
    }

    /** The sign that stands wherever this headline stands (TransferMirror::SIGNS); null for a story that tells of no transfer. */
    public function transferSign(): ?string
    {
        $sign = \App\Support\TransferMirror::sign($this->football_format, $this->transfer_status);

        // A story there that speaks of a transfer and does not say how far it is: readers are told that it is a report.
        return $sign ?? (\App\Support\TransferMirror::speaksOfTransfer($this->title.' | '.$this->excerpt, $this->deal())
            && \App\Support\TransferMirror::covers($this->category) ? \App\Support\TransferMirror::REPORT : null);
    }

    /** The facts of the transfer this story tells of (Transfer Mirror), only those that were sent. @return array<string, string|int> */
    public function deal(): array
    {
        return \App\Support\TransferMirror::decode($this->transfer_deal);
    }

    /** deal() as readers may see it: a fact that names an address we do not show, perhaps marked after publication, is left out. @return array<string, string|int> */
    public function shownDeal(): array
    {
        $facts = $this->deal();
        $reader = $facts === [] ? null : \App\Services\Newsroom\ReaderText::forSources($this->sourceRecords);

        return array_filter($facts, fn (string|int $value) => $reader?->shown((string) $value) !== null);
    }

    /** The reader note under the byline: the kind's note, or the house-editorial note for an AI editorial. */
    public function kindNote(): string
    {
        return $this->isHouseEditorial() ? 'Editorial: the view of The Naija Mirror.' : $this->kind->readerNote();
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(ArticleApproval::class)->latest('id');
    }

    public function liveUpdates(): HasMany
    {
        return $this->hasMany(LiveUpdate::class)->orderByDesc('pinned')->orderByDesc('posted_at');
    }

    public function factCheck(): HasOne
    {
        return $this->hasOne(FactCheck::class);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    /** Publicly visible: published/scheduled, due, and past any embargo. Evaluated at request time. */
    public function scopeVisible(Builder $query): Builder
    {
        $now = now();

        return $query->whereIn('status', [ArticleStatus::Published->value, ArticleStatus::Scheduled->value])
            ->whereNotNull('publish_at')
            ->where('publish_at', '<=', $now)
            ->where(fn (Builder $q) => $q->whereNull('embargo_until')->orWhere('embargo_until', '<=', $now));
    }

    /** Stories that carry a staff byline (everything except paid content): the ones author pages and lists may name. */
    public function scopeBylined(Builder $query): Builder
    {
        return $query->where('kind', '!=', ArticleKind::Sponsored->value);
    }

    public function scopeIndexable(Builder $query): Builder
    {
        return $query->visible()->where('indexable', true);
    }

    public function isVisible(): bool
    {
        return $this->status->isPublicState()
            && $this->publish_at !== null
            && $this->publish_at->lte(now())
            && ($this->embargo_until === null || $this->embargo_until->lte(now()));
    }

    public function isLive(): bool
    {
        return $this->kind === ArticleKind::Live && $this->live_ended_at === null;
    }

    /**
     * Hash of everything readers see, used to bind approvals to exactly what was reviewed:
     * the content fields plus the attached tags and source records.
     *
     * @param  list<int>|null  $tagIds  candidate tag ids (null = the article's current tags)
     */
    public function currentContentHash(?array $tagIds = null, ?array $attributes = null): string
    {
        $fields = self::fieldsHash(($attributes ?? $this->getAttributes()) + ['kind' => $this->kind]);
        if ($tagIds === null) {
            $tagIds = $this->exists ? $this->tags()->pluck('tags.id')->map(fn ($id) => (int) $id)->all() : [];
        }
        sort($tagIds);
        $sources = $this->exists
            ? ArticleSource::query()->where('article_id', $this->id)->orderBy('id')->get(['id', 'title', 'url', 'publisher', 'source_type', 'outlet', 'public_url'])
                // The carrying outlet and the public copy are shown to readers too; added only when present, so the hash
                // of a story without them is the one it had before these fields existed.
                ->map(function (ArticleSource $s) {
                    $shown = array_filter(['outlet' => $s->outlet, 'public_url' => $s->public_url], fn ($v) => filled($v));

                    return [$s->id, $s->title, $s->url, $s->publisher, $s->source_type, ...($shown === [] ? [] : [$shown])];
                })->all()
            : [];
        // Live updates written before publication go live with the article, so they are part of what is approved.
        $updates = $this->exists
            ? LiveUpdate::query()->where('article_id', $this->id)->orderBy('id')->get(['id', 'headline', 'body', 'pinned'])
                ->map(fn ($u) => [$u->id, $u->headline, $u->body, (bool) $u->pinned])->all()
            : [];

        return hash('sha256', $fields.'|'.implode(',', array_unique($tagIds)).'|'.json_encode([$sources, $updates], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Hash of the content columns only (also used to detect which revisions changed content). */
    public static function fieldsHash(array $attributes): string
    {
        $normalised = [];
        foreach (self::CONTENT_FIELDS as $field) {
            $value = $attributes[$field] ?? null;
            if ($value instanceof \BackedEnum) {
                $value = $value->value;
            }
            // Boolean content flags arrive as true/false from forms but as 0/1 or "0"/"1" from the
            // database: compare them as booleans, with "off" hashed like an empty field.
            if ($field === 'affiliate_links' || $field === 'explicit' || $field === 'ai_generated') {
                $value = $value ? '1' : null;
            }
            if (is_string($value)) {
                $value = str_replace("\r\n", "\n", trim($value));
            }
            $value = ($value === null || $value === '') ? null : (string) $value;
            // Like the podcast fields, the AI flag is hashed only when set, so stories without it keep their hash.
            if ($value === null && (in_array($field, self::OPTIONAL_HASH_FIELDS, true) || in_array($field, self::PODCAST_FIELDS, true))) {
                continue;
            }
            $normalised[$field] = $value;
        }

        return hash('sha256', json_encode($normalised, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function readingMinutes(): int
    {
        $words = $this->word_count ?: self::countWords((string) $this->body);

        return max(1, (int) ceil($words / 220));
    }

    public static function countWords(string $text): int
    {
        return preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\'’-]*/u', $text);
    }

    public function url(): string
    {
        return route('article', $this->slug);
    }

    /** When the story was first published: the date the page, its structured data and the news sitemap show. */
    public function publishedAt(): ?\Illuminate\Support\Carbon
    {
        return $this->first_published_at ?? $this->publish_at;
    }

    /**
     * When the published story last changed: its last content change, but never earlier than its first publication.
     * A story written today and scheduled for tomorrow was last edited before it went out; search engines are told it
     * changed when it was published, not before (the rule SchemaBuilder's dateModified already follows).
     */
    public function modifiedAt(): ?\Illuminate\Support\Carbon
    {
        $published = $this->publishedAt();
        if ($published === null) {
            return $this->content_updated_at;
        }

        return $this->content_updated_at && $this->content_updated_at->gt($published) ? $this->content_updated_at : $published;
    }

    /** modifiedAt() as SQL, for the sitemap's per-shard dates (portable: SQLite, MariaDB, MySQL). */
    public const MODIFIED_AT_SQL = 'CASE WHEN content_updated_at IS NOT NULL AND content_updated_at > COALESCE(first_published_at, publish_at)'
        .' THEN content_updated_at ELSE COALESCE(first_published_at, publish_at) END';

    /**
     * Image for the image slots of cards and the story page: the story's own image (ownImageUrl), or, when it has
     * none, its section card (brandCardUrl: text and brand only, saying there is no photograph; owner 2026-12-12).
     * Social metadata and structured data use only ownImageUrl, so a card is never offered as the story's picture.
     */
    public function imageUrl(int $width = 1200): ?string
    {
        return $this->ownImageUrl($width) ?? $this->brandCardUrl();
    }

    /**
     * The story's photograph, or null. Our own drawn cover (StoryCover) is the headline as a picture: right for a link
     * preview, but on a page it would say the headline twice, so there it does not count as a photograph.
     */
    public function photo(): ?Media
    {
        $media = $this->leadMedia;

        return $media && $media->isPublic() && ! DrawnCovers::isOurs($media) ? $media : null;
    }

    /**
     * The classes of the box around the picture of a football story, wherever it stands (transfer-mirror.css): upright photos
     * keep the whole head, and our own graphics, which hold words, are never cut. Null for other news: nothing changes there.
     */
    public function pictureBox(): ?string
    {
        $media = $this->leadMedia;
        if (! $media?->isPublic() || ! TransferMirror::covers($this->category)) {
            return null;
        }

        return 'tm-pic '.(DrawnCovers::isGraphic($media) || DrawnCovers::isOurs($media) ? 'tm-whole' : PhotoFocus::box(PhotoFocus::read($media->focus), $media->width, $media->height));
    }

    /**
     * The headline, or another title of the story, for places that show nothing else (feeds, the API, newsletters, a shared
     * link, Google News): a transfer that is not finished has its sign before it, in words.
     */
    public function titleWithSign(?string $title = null): string
    {
        $sign = $this->transferSign();

        return ($sign === null || in_array($sign, TransferMirror::FINISHED, true) ? '' : TransferMirror::SIGNS[$sign][0].': ').($title ?: $this->title);
    }

    /** A story on a page has a picture of its own: a photograph or an older illustration. Without one it is a cover (coverTone). */
    public function hasPicture(): bool
    {
        return $this->photo() !== null || (! $this->leadMedia?->isPublic() && $this->ownImageUrl() !== null);
    }

    /** The colour of the cover of a story without a photograph (network.css, .tone-…): by its section, else its parent section. */
    public function coverTone(): string
    {
        /** @var Category|null $parent */
        $parent = $this->category->parent;
        foreach ([$this->category->slug, $parent?->slug] as $slug) {
            foreach (self::COVER_TONES as $tone => $sections) {
                if (in_array($slug, $sections, true)) {
                    return $tone;
                }
            }
        }

        return 'nigeria';
    }

    /** The story's own image: approved media first, then legacy illustrations; null when it has neither. */
    public function ownImageUrl(int $width = 1200): ?string
    {
        if ($this->leadMedia && $this->leadMedia->isPublic()) {
            return $this->leadMedia->url($width);
        }

        return in_array($this->illustration, self::ILLUSTRATIONS, true) ? asset('assets/'.$this->illustration.'.svg') : null;
    }

    /** True when the image slots show the section card because the story has no image of its own. */
    public function usesBrandCard(): bool
    {
        return $this->ownImageUrl() === null && $this->brandCardUrl() !== null;
    }

    /** The section card (BrandCardController) for this story's section, or null without a usable section. */
    public function brandCardUrl(): ?string
    {
        $slug = (string) $this->category->slug;

        return preg_match('/^[a-z0-9-]{1,60}$/', $slug) === 1 ? route('brand-card', $slug) : null;
    }

    /** Featured YouTube video id, when one is set (always re-validated from the stored URL). */
    /**
     * Readable by members only at this moment: marked so, and not yet past the day it opens for everyone. Its headline,
     * summary and picture stay public. Whether this reader may read it: App\Support\Members::mayRead.
     */
    public function isForMembers(): bool
    {
        return (bool) $this->members_only && ($this->members_until === null || $this->members_until->isFuture());
    }

    public function videoId(): ?string
    {
        return \App\Support\YouTube::id($this->video_url);
    }

    /** Featured video on YouTube or TikTok (platform, id, address), when one is set; re-validated from the stored URL. */
    public function featuredVideo(): ?\App\Support\VideoLink
    {
        return \App\Support\VideoLink::fromUrl($this->video_url);
    }

    public function imageAlt(): string
    {
        return $this->leadMedia && $this->leadMedia->isPublic() ? (string) $this->leadMedia->alt : '';
    }

    /** Legacy plain-text paragraphs (body_format = text). */
    public function paragraphs(): array
    {
        return preg_split('/\R\s*\R/u', trim((string) $this->body), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
