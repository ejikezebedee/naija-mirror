<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An advertiser's request for a sponsored article: their proposed title, text and link. It never becomes a page
 * by itself: an editor turns it into a draft of kind "Sponsored" through ArticleWorkflow, and the draft then
 * passes the same review, approval and publication gates as every other story, always labelled "Sponsored".
 *
 * @property int $id
 * @property int $advertiser_id
 * @property int|null $campaign_id
 * @property string $title
 * @property string $body
 * @property string|null $link_url
 * @property string|null $notes
 * @property string $status
 * @property int|null $article_id
 * @property string|null $decline_reason
 * @property int|null $submitted_by
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property Carbon $created_at
 * @property-read Advertiser $advertiser
 * @property-read AdCampaign|null $campaign
 * @property-read Article|null $article
 */
class SponsoredRequest extends Model
{
    public const STATUSES = [
        'submitted' => 'Waiting for the editors',
        'drafted' => 'Being edited by the newsroom',
        'declined' => 'Declined',
        'withdrawn' => 'Withdrawn',
    ];

    protected $fillable = ['advertiser_id', 'campaign_id', 'title', 'body', 'link_url', 'notes', 'submitted_by'];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }

    /** @return BelongsTo<Advertiser, $this> */
    public function advertiser(): BelongsTo
    {
        return $this->belongsTo(Advertiser::class);
    }

    /** @return BelongsTo<AdCampaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(AdCampaign::class, 'campaign_id');
    }

    /** @return BelongsTo<Article, $this> */
    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    /** What the advertiser is told: the editors' progress, or "Published" with the public address once it is live. */
    public function statusLabel(): string
    {
        if ($this->status === 'drafted' && $this->article !== null && $this->article->isVisible()) {
            return 'Published';
        }

        return self::STATUSES[$this->status] ?? $this->status;
    }
}
