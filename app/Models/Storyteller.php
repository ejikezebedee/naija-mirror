<?php

namespace App\Models;

use App\Support\StoryRoom;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A person who tells stories in the Storytellers room. Not a member of staff and not a reporter.
 *
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property ?string $place
 * @property ?string $about
 * @property ?int $portrait_media_id
 * @property ?string $portrait_path
 * @property ?int $portrait_by
 * @property string $status
 * @property bool $from_reader
 * @property ?Media $portrait
 * @property \Illuminate\Support\Carbon|null $empty_since
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class Storyteller extends Model
{
    public const SHOWN = 'shown';

    public const HIDDEN = 'hidden';

    protected $fillable = ['name', 'slug', 'place', 'about', 'status'];

    protected $hidden = ['portrait_path'];

    protected function casts(): array
    {
        return ['from_reader' => 'boolean', 'empty_since' => 'datetime'];
    }

    /** @return BelongsTo<Media, $this> */
    public function portrait(): BelongsTo
    {
        return $this->belongsTo(Media::class, 'portrait_media_id');
    }

    /** @return HasMany<StorytellerStory, $this> */
    public function stories(): HasMany
    {
        return $this->hasMany(StorytellerStory::class);
    }

    /** @return Builder<Storyteller> people readers can meet: shown, with at least one published story */
    public static function visible(): Builder
    {
        return self::query()->where('status', self::SHOWN)->with('portrait')
            ->whereHas('stories', fn (Builder $q) => $q->where('status', StorytellerStory::PUBLISHED)->where('published_at', '<=', now())->whereNull('picture_path'));
    }

    /** When the clean-up deletes a person who has no story, unless the office gives them one before. */
    public function deletedOn(): ?Carbon
    {
        return $this->empty_since?->copy()->addDays((int) config('site.storytellers_empty_days'));
    }

    public function url(): string
    {
        return route('storytellers.person', $this->slug);
    }

    /** The person's own words in one or two lines, else who it is. */
    public function summary(): string
    {
        return filled($this->about) ? StorytellerStory::shorten((string) $this->about, 180) : 'Personal stories told by '.$this->name.($this->place ? ', '.$this->place : '').'.';
    }

    /** A free web address for this name; never the address of the form. */
    public static function freeSlug(string $name, ?int $except = null): string
    {
        $base = trim(substr(Str::slug($name), 0, 80), '-') ?: 'storyteller';
        for ($n = 1; ; $n++) {
            $slug = $n === 1 ? $base : $base.'-'.$n;
            if ($slug !== StoryRoom::FORM_SLUG && ! self::query()->where('slug', $slug)->when($except, fn ($q) => $q->whereKeyNot($except))->exists()) {
                return $slug;
            }
        }
    }

    /** Readers can open the page, but its portrait still waits on the private disk: making it ready failed. */
    public function portraitFailed(): bool
    {
        return $this->portrait_path !== null && self::visible()->whereKey($this->id)->exists();
    }
}
