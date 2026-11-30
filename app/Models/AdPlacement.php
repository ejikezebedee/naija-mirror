<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * First-party (house or direct-sold) placements only. Third-party ad networks are
 * not integrated and require separate owner approval and a consent review.
 */
class AdPlacement extends Model
{
    public const KEYS = [
        'home-leaderboard' => 'Homepage, below the lead story',
        'home-mid' => 'Homepage, between section blocks',
        'article-inline' => 'Article page, after the body',
        'listing-inline' => 'Section listings, after the stories',
    ];

    protected $fillable = ['key', 'label', 'enabled', 'media_id', 'link_url', 'sponsor'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }

    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class);
    }
}
