<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
 */
class Media extends Model
{
    public const STAGING = 'staging';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    protected $table = 'media';

    protected $fillable = [
        'uuid', 'status', 'original_name', 'mime', 'size', 'width', 'height', 'sha256', 'alt', 'caption', 'credit',
        'license', 'source_url', 'scan_status', 'scan_detail', 'variants', 'uploaded_by', 'approved_by',
        'approved_at', 'rejection_reason',
    ];

    protected function casts(): array
    {
        return ['variants' => 'array', 'approved_at' => 'datetime', 'size' => 'integer', 'width' => 'integer', 'height' => 'integer'];
    }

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
