<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One issue to one subscriber. Unique per (campaign, subscriber): a subscriber never gets an issue twice.
 *
 * @property int $id
 * @property int $campaign_id
 * @property int $subscriber_id
 * @property string $status
 * @property string|null $error
 * @property Carbon|null $sent_at
 * @property-read NewsletterCampaign $campaign
 * @property-read NewsletterSubscriber $subscriber
 */
class NewsletterDelivery extends Model
{
    protected $fillable = ['campaign_id', 'subscriber_id', 'status', 'error', 'sent_at'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }

    /** @return BelongsTo<NewsletterCampaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(NewsletterCampaign::class, 'campaign_id');
    }

    /** @return BelongsTo<NewsletterSubscriber, $this> */
    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(NewsletterSubscriber::class, 'subscriber_id');
    }
}
