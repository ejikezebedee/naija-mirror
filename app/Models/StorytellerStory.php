<?php

namespace App\Models;

use App\Support\ArticleSlug;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;

/**
 * One personal story. Kept apart from articles on purpose: it is never news, so no news list, feed or search reads this
 * table. The text is plain text; it is escaped when shown and never makes a link.
 *
 * @property int $id
 * @property ?int $storyteller_id
 * @property ?string $name
 * @property ?string $place
 * @property string $title
 * @property ?string $slug
 * @property ?string $summary
 * @property ?string $body
 * @property string $kind
 * @property string $language
 * @property ?string $picture_path
 * @property ?int $picture_media_id
 * @property ?int $picture_by
 * @property ?string $picture_alt
 * @property ?string $picture_credit
 * @property ?string $youtube_id
 * @property string $status
 * @property bool $from_reader
 * @property ?string $email
 * @property ?string $email_hash
 * @property ?int $decided_by
 * @property ?string $gone_key
 * @property \Illuminate\Support\Carbon|null $published_at
 * @property \Illuminate\Support\Carbon|null $agreed_at
 * @property \Illuminate\Support\Carbon|null $adult_at
 * @property \Illuminate\Support\Carbon|null $decided_at
 * @property \Illuminate\Support\Carbon|null $off_since
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property ?Storyteller $storyteller
 * @property ?Media $picture
 */
class StorytellerStory extends Model
{
    public const DRAFT = 'draft';

    public const WAITING = 'waiting';

    public const PUBLISHED = 'published';

    public const REFUSED = 'refused';

    public const REMOVED = 'removed';

    /** @var array<string, string> waiting ones first, as the office list shows them */
    public const STATUSES = [self::WAITING => 'Waiting for you', self::DRAFT => 'Not on the site', self::PUBLISHED => 'On the site', self::REFUSED => 'Refused'];

    /** @var array<string, string> */
    public const KINDS = ['memory' => 'Memory', 'folktale' => 'Folktale', 'history' => 'Family or village history', 'life' => 'Life experience'];

    /** @var array<string, string> */
    public const LANGUAGES = ['en' => 'English', 'pcm' => 'Nigerian Pidgin', 'ig' => 'Igbo', 'yo' => 'Yoruba', 'ha' => 'Hausa', 'fr' => 'French'];

    /** The longest story. */
    public const MOST = 20000;

    public const UNKNOWN_SENDER = 'We no longer have the sender’s email address, so stories by the same person under another name cannot be listed. Look for them yourself.';

    protected $fillable = ['storyteller_id', 'name', 'place', 'title', 'summary', 'body', 'kind', 'language', 'picture_path', 'picture_alt', 'picture_credit',
        'youtube_id', 'status', 'from_reader', 'email', 'email_hash', 'agreed_at', 'adult_at'];

    protected $hidden = ['email', 'email_hash', 'picture_path'];

    /** Whether a reader sent it and the address went by the retention rule: the site cannot say any more what else they sent. */
    public function senderUnknown(): bool
    {
        return $this->from_reader && $this->email_hash === null;
    }

    protected function casts(): array
    {
        return ['email' => 'encrypted', 'from_reader' => 'boolean', 'published_at' => 'datetime', 'agreed_at' => 'datetime', 'adult_at' => 'datetime', 'decided_at' => 'datetime', 'off_since' => 'datetime'];
    }

    /** @return BelongsTo<Storyteller, $this> */
    public function storyteller(): BelongsTo
    {
        return $this->belongsTo(Storyteller::class);
    }

    /** @return BelongsTo<Media, $this> */
    public function picture(): BelongsTo
    {
        return $this->belongsTo(Media::class, 'picture_media_id');
    }

    /** @return Builder<StorytellerStory> what readers can see, newest first */
    public static function visible(): Builder
    {
        return self::query()->where('status', self::PUBLISHED)->where('published_at', '<=', now())->whereNull('picture_path')
            ->whereHas('storyteller', fn (Builder $q) => $q->where('status', Storyteller::SHOWN))
            ->with(['storyteller.portrait', 'picture'])->orderByDesc('published_at')->orderByDesc('id');
    }

    /** Whether the office wants readers to open it. */
    public function isMeantForReaders(): bool
    {
        return $this->status === self::PUBLISHED && $this->storyteller?->status === Storyteller::SHOWN;
    }

    /** Whether readers can open it (while the room is switched on). It appears when its picture is ready, never without it. */
    public function onSite(): bool
    {
        return $this->isMeantForReaders() && $this->picture_path === null;
    }

    /** Where it is, in the office's words. */
    public function placeLabel(): string
    {
        return match (true) {
            $this->status !== self::PUBLISHED || $this->onSite() => self::STATUSES[$this->status] ?? $this->status,
            $this->isMeantForReaders() => 'Not on the site yet: the picture is not ready',
            default => 'Hidden with the person',
        };
    }

    /** When the daily clean-up deletes it, if nobody does anything (StoryDesk::due). Only what readers sent is ever deleted by itself. */
    public function deletedOn(): ?Carbon
    {
        [$from, $days] = match (true) {
            ! $this->from_reader => [null, ''],
            $this->status === self::WAITING => [$this->created_at, 'waiting'],
            $this->status === self::REFUSED => [$this->decided_at, 'refused'],
            default => [$this->off_since, 'unpublished'],
        };

        return $from?->copy()->addDays((int) config('site.storytellers_'.$days.'_days'));
    }

    public function url(): string
    {
        return route('storytellers.story', [$this->storyteller->slug ?? '-', $this->slug ?? '-']);
    }

    public function teller(): string
    {
        return (string) ($this->storyteller->name ?? $this->name);
    }

    public function tellerPlace(): string
    {
        return (string) ($this->storyteller_id !== null ? $this->storyteller?->place : $this->place);
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? self::KINDS['life'];
    }

    /** What every story says at its top, so nobody takes it for our reporting. */
    public function label(): string
    {
        return $this->kindLabel().', told by '.$this->teller().'. This is a personal story, not news reporting by '.config('app.name').'.';
    }

    /** One or two lines about it: the summary, else how the story begins. */
    public function teaser(int $length = 180): string
    {
        return filled($this->summary) ? (string) $this->summary : self::shorten((string) $this->body, $length);
    }

    /** Whole words only. Not Str::limit, which takes "<3" for the start of a tag and drops what follows. The result is plain text: escape it. */
    public static function shorten(string $text, int $length): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($text) <= $length) {
            return $text;
        }
        $cut = mb_substr($text, 0, $length);
        if (mb_substr($text, $length, 1) !== ' ' && ($space = mb_strrpos($cut, ' ')) !== false) {
            $cut = mb_substr($cut, 0, $space);
        }

        return rtrim($cut).'…';
    }

    /** The text as paragraphs. Everything is escaped and an address stays plain words. */
    public function html(): HtmlString
    {
        $paragraphs = array_filter(array_map('trim', preg_split('/\n\s*\n/u', str_replace("\r\n", "\n", (string) $this->body)) ?: []), fn (string $p) => $p !== '');

        return new HtmlString(implode("\n", array_map(fn (string $p) => '<p dir="auto">'.nl2br(e($p), false).'</p>', $paragraphs)));
    }

    /** The picture, once somebody in the office approved it. */
    public function photo(): ?Media
    {
        return $this->picture?->isPublic() ? $this->picture : null;
    }

    /** A code of everything the office reads and sees before it approves; a portrait only while publishing would show it. */
    public function fingerprint(): string
    {
        return hash('sha256', (string) json_encode([$this->title, $this->summary, $this->body, $this->kind, $this->language, $this->youtube_id, $this->storyteller_id,
            $this->teller(), $this->tellerPlace(), $this->picture_path, $this->picture_media_id, $this->picture_alt, $this->picture_credit, $this->storyteller?->portrait_path]));
    }

    /** @return list<string> what is still needed before readers can see it */
    public function missing(): array
    {
        return array_values(array_filter([
            $this->teller() === '' ? 'who tells it' : null,
            $this->title === '' ? 'a title' : null,
            blank($this->body) ? 'the story' : null,
            ($this->picture_path !== null || $this->picture_media_id !== null) && blank($this->picture_alt) ? 'what the picture shows' : null,
        ]));
    }

    /** A free address among this person's stories. */
    public function freeSlug(): string
    {
        $base = ArticleSlug::fromTitle($this->title);
        for ($n = 1; ; $n++) {
            $slug = $n === 1 ? $base : $base.'-'.$n;
            if (! self::query()->where('storyteller_id', $this->storyteller_id)->where('slug', $slug)->whereKeyNot($this->id)->exists()) {
                return $slug;
            }
        }
    }

    public static function goneKey(string $person, string $story): string
    {
        return hash_hmac('sha256', 'storytellers/'.$person.'/'.$story, (string) config('app.key'));
    }
}
