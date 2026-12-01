<?php

namespace App\Jobs;

use App\Models\NewsletterCampaign;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * Fans a campaign out: one delivery row per confirmed subscriber (insert-ignore, so running it twice never
 * duplicates), then one job per delivery, paced at NewsletterCampaign::PER_MINUTE.
 */
class SendNewsletterCampaign implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public int $campaignId) {}

    public function handle(): void
    {
        $campaign = NewsletterCampaign::query()->find($this->campaignId);
        if ($campaign === null || $campaign->status !== 'sending') {
            return;
        }

        DB::table('newsletter_subscribers')->where('status', 'confirmed')->orderBy('id')->select('id')
            ->chunkById(500, function ($rows) use ($campaign) {
                DB::table('newsletter_deliveries')->insertOrIgnore($rows->map(fn ($r) => [
                    'campaign_id' => $campaign->id, 'subscriber_id' => $r->id, 'status' => 'queued', 'created_at' => now(), 'updated_at' => now(),
                ])->all());
            });

        $campaign->forceFill(['recipients' => DB::table('newsletter_deliveries')->where('campaign_id', $campaign->id)->count()])->save();

        $i = 0;
        foreach (DB::table('newsletter_deliveries')->where('campaign_id', $campaign->id)->where('status', 'queued')->orderBy('id')->pluck('id') as $deliveryId) {
            SendNewsletterDelivery::dispatch((int) $deliveryId)->delay(now()->addSeconds(intdiv($i, NewsletterCampaign::PER_MINUTE) * 60));
            $i++;
        }
        if ($i === 0) {
            SendNewsletterDelivery::finishIfDone($campaign->id);
        }
    }
}
