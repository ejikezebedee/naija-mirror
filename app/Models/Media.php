<?php

namespace App\Models;

use App\Support\PhotoFocus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Uploaded image. Originals stay on the private disk; only approved, re-encoded
 * derivatives (metadata stripped) are copied to the public disk.
 *
 * variants: list of ['format' => 'webp'|'avif'|'jpeg', 'width' => int, 'height' => int, 'path' => string]
 *
 * @property int $id
 * @property string $uuid
 * @property string $status
 * @property int $width
 * @property int $height
 * @property list<array{format: string, width: int, height: int, path: string}>|null $variants
 * @property \Illuminate\Support\Carbon|null $approved_at
 * @property string|null $focus the point that stays in view (App\Support\PhotoFocus)
 * @property bool|null $news_only true: never in the shop, in adverts or in paid posts
 * @property string|null $licence_url
 * @property int|null $taken_year
 * @property int|null $made_from_id the photo in this graphic (App\Services\Newsroom\DrawnCovers)
 */
class Media extends Model
{
    /** Added in December 2026 (photo_facts, photo_of_a_graphic). A release starts the new image before it migrates, so ready() is asked first. */
    public const PHOTO_FACTS = ['focus', 'news_only', 'licence_url', 'taken_year', 'made_from_id'];

    /** The format of the cut-out for link previews among the variants; no page shows it. */
    public const SHARE = 'share';

    private static bool $ready = false;

    public const STAGING = 'staging';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    protected $table = 'media';

    protected $fillable = [
        'uuid', 'status', 'original_name', 'mime', 'size', 'width', 'height', 'sha256', 'alt', 'caption', 'credit',
        'license', 'source_url', 'scan_status', 'scan_detail', 'variants', 'uploaded_by', 'approved_by',
        'approved_at', 'rejection_reason', ...self::PHOTO_FACTS,
    ];

    protected function casts(): array
    {
        return ['variants' => 'array', 'approved_at' => 'datetime', 'size' => 'integer', 'width' => 'integer', 'height' => 'integer', 'news_only' => 'boolean', 'taken_year' => 'integer', 'made_from_id' => 'integer'];
    }

    public static function ready(): bool
    {
        return self::$ready = self::$ready || Schema::hasColumns('media', self::PHOTO_FACTS);
    }

    /** For tests that take the columns away. */
    public static function forgetReady(): void
    {
        self::$ready = false;
    }

    /** The classes that keep the photo's point in view on a card; null when no point is known. */
    public function focusClasses(): ?string
    {
        $point = PhotoFocus::read($this->focus);

        return $point === null ? null : PhotoFocus::classes($point, $this->width, $this->height);
    }

    /**
     * This picture where something is sold (adverts, the shop, paid posts); null when it may be used for news only. Asks the
     * database nothing: the mark stands on every copy of the file (App\Services\Media\NewsOnly).
     */
    public static function forSaleOnly(?self $picture): ?self
    {
        return $picture?->news_only === true ? null : $picture;
    }

    /** Whether staff must not choose this picture for something that is sold: it, or the same file under another number, is for news only. */
    public function isNewsOnly(): bool
    {
        return $this->news_only === true || (self::ready() && filled($this->sha256) && self::query()->where('sha256', $this->sha256)->where('news_only', true)->exists());
    }

    /** Pictures the shop and adverts may choose from. @param  Builder<self>  $query */
    public function scopeForSale(Builder $query): void
    {
        $query->when(self::ready(), fn (Builder $q) => $q->where(fn (Builder $free) => $free->whereNull('news_only')->orWhere('news_only', false)));
    }

    public const NEWS_ONLY = 'This photo may be used for news only: the person on it has rights in his or her picture. Choose another one for the shop, adverts and paid posts.';

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function isPublic(): bool
    {
        return $this->status === self::APPROVED && ! empty($this->variants);
    }

    /** @return list<array{format:string,width:int,height:int,path:string}> */
    public function variantsFor(string $format): array
    {
        $list = array_values(array_filter($this->variants ?? [], fn (array $v) => $v['format'] === $format));
        usort($list, fn ($a, $b) => $a['width'] <=> $b['width']);

        return $list;
    }

    /** Public URL of the closest derivative at or above the requested width (falls back to the largest). */
    public function url(int $width = 1200, string $format = 'jpeg'): ?string
    {
        if (! $this->isPublic()) {
            return null;
        }
        $variants = $this->variantsFor($format) ?: $this->variantsFor('webp');
        if ($variants === []) {
            return null;
        }
        $chosen = end($variants);
        foreach ($variants as $variant) {
            if ($variant['width'] >= $width) {
                $chosen = $variant;
                break;
            }
        }

        return Storage::disk('public')->url($chosen['path']);
    }

    /** @param  int|null  $maxWidth  leave out wider files (a small slot never needs them, even on a 3x screen) */
    public function srcset(string $format, ?int $maxWidth = null): string
    {
        $variants = collect($this->variantsFor($format));
        if ($maxWidth !== null) {
            $within = $variants->filter(fn (array $v) => $v['width'] <= $maxWidth);
            $variants = $within->isNotEmpty() ? $within : $variants->take(1);
        }

        return $variants
            ->map(fn (array $v) => Storage::disk('public')->url($v['path']).' '.$v['width'].'w')
            ->implode(', ');
    }

    /** Height for a given width, preserving the aspect ratio (prevents layout shift). */
    public function heightFor(int $width): int
    {
        return $this->width > 0 ? (int) round($width * $this->height / $this->width) : $width;
    }

    public function stagingPath(): string
    {
        return 'media-staging/'.$this->uuid;
    }

    public function canBeApproved(): bool
    {
        $scanOk = $this->scan_status === 'clean'
            || ($this->scan_status === 'unavailable' && config('media.allow_unscanned'));

        return $this->status === self::STAGING && $scanOk && filled($this->alt) && filled($this->credit) && filled($this->license) && ! empty($this->variants);
    }
}
