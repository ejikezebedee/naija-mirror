<?php

namespace App\Jobs;

use App\Mail\NewsletterIssue;
use App\Models\NewsletterCampaign;
use App\Models\NewsletterDelivery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Sends one issue to one subscriber, at most once: the delivery row is claimed atomically (queued → sending)
 * before mailing. Someone who unsubscribed in the meantime is skipped.
 */
class SendNewsletterDelivery implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public int $deliveryId) {}

    public function handle(): void
    {
        // Claim: only one worker can move this row out of "queued".
        if (DB::table('newsletter_deliveries')->where('id', $this->deliveryId)->where('status', 'queued')->update(['status' => 'sending', 'updated_at' => now()]) !== 1) {
            return;
        }
        $delivery = NewsletterDelivery::query()->with(['campaign', 'subscriber'])->findOrFail($this->deliveryId);
        $campaign = $delivery->campaign;

        if ($campaign->status !== 'sending' || $delivery->subscriber->status !== 'confirmed') {
            $delivery->forceFill(['status' => 'skipped'])->save();
            self::finishIfDone($campaign->id);

            return;
        }

        try {
            Mail::to($delivery->subscriber->email)->send(new NewsletterIssue($campaign, $delivery->subscriber));
            $delivery->forceFill(['status' => 'sent', 'sent_at' => now(), 'error' => null])->save();
            NewsletterCampaign::query()->whereKey($campaign->id)->increment('sent_count');
        } catch (Throwable $e) {
            // The address is not logged with the error (privacy); the delivery row says which subscriber.
            $delivery->forceFill(['status' => 'failed', 'error' => mb_substr(class_basename($e).': '.$e->getMessage(), 0, 300)])->save();
            NewsletterCampaign::query()->whereKey($campaign->id)->increment('failed_count');
        }
        self::finishIfDone($campaign->id);
    }

    /** Marks the campaign sent when nothing is left to deliver. */
    public static function finishIfDone(int $campaignId): void
    {
        $open = DB::table('newsletter_deliveries')->where('campaign_id', $campaignId)->whereIn('status', ['queued', 'sending'])->exists();
        if (! $open) {
            NewsletterCampaign::query()->whereKey($campaignId)->where('status', 'sending')->update(['status' => 'sent', 'finished_at' => now()]);
        }
    }
}
