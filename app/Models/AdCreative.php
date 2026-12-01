<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One advert (an approved image from the media library in a standard size, and where it links to).
 *
 * @property int $id
 * @property int $campaign_id
 * @property string $name
 * @property string $size
 * @property int $media_id
 * @property string $click_url
 * @property string $status
 * @property int|null $created_by
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property string|null $rejection_reason
 * @property-read AdCampaign $campaign
 * @property-read Media $media
 */
class AdCreative extends Model
{
    /** Standard formats from the owner's plan (Master plan, advertising placements). */
    public const SIZES = [
        '728x90' => 'Desktop leaderboard (728 × 90)',
        '970x250' => 'Billboard (970 × 250)',
        '300x250' => 'Article rectangle (300 × 250)',
        '300x600' => 'Half page (300 × 600)',
        '320x50' => 'Mobile banner (320 × 50)',
        '336x280' => 'Mobile rectangle (336 × 280)',
    ];

    /** Which sizes each place on the site can show (mobile sizes are used on narrow screens). */
    public const SLOT_SIZES = [
        'home-leaderboard' => ['970x250', '728x90', '320x50'],
        'home-mid' => ['728x90', '300x250', '336x280', '320x50'],
        'article-inline' => ['300x250', '336x280', '728x90', '300x600'],
        'listing-inline' => ['728x90', '300x250', '336x280', '320x50'],
    ];

    protected $fillable = ['campaign_id', 'name', 'size', 'media_id', 'click_url', 'created_by'];

    /** @return BelongsTo<AdCampaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(AdCampaign::class, 'campaign_id');
    }

    /** @return BelongsTo<Media, $this> */
    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class);
    }

    /** @return array{0: int, 1: int} */
    public static function dimensions(string $size): array
    {
        [$w, $h] = array_map('intval', explode('x', $size)) + [0, 0];

        return [$w, $h];
    }

    /** The image must have the size's shape (within 2%) and be at least as large. Returns a problem, or null. */
    public static function imageProblem(Media $media, string $size): ?string
    {
        [$w, $h] = self::dimensions($size);
        if ($media->width < $w || $media->height < $h) {
            return "The image is {$media->width} × {$media->height}; this format needs at least {$w} × {$h}.";
        }
        if (abs(($media->width / max(1, $media->height)) - ($w / $h)) > 0.02 * ($w / $h)) {
            return "The image's shape ({$media->width} × {$media->height}) does not match {$w} × {$h}. Crop it to that shape.";
        }

        return null;
    }
}
