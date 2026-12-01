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
            $message = (string) preg_replace('/[^\s<>"\'@]+@[^\s<>"\']+/u', '[address]', $e->getMessage());
            $delivery->forceFill(['status' => 'failed', 'error' => mb_substr(class_basename($e).': '.$message, 0, 300)])->save();
            NewsletterCampaign::query()->whereKey($campaign->id)->increment('failed_count');
        }
        self::finishIfDone($campaign->id);
    }

    /**
     * Recovery after a crashed worker: deliveries stuck in "sending" for 15 minutes are marked failed (they may or
     * may not have gone out; never resent), and queued deliveries of a sending issue that nobody picked up for
     * 30 minutes get a new job (the atomic claim prevents doubles). Run every ten minutes by the scheduler.
     *
     * @return array{stuck: int, requeued: int}
     */
    public static function recover(): array
    {
        $stuck = DB::table('newsletter_deliveries')->where('status', 'sending')->where('updated_at', '<', now()->subMinutes(15))
            ->update(['status' => 'failed', 'error' => 'Interrupted while sending (not retried, to avoid a duplicate).', 'updated_at' => now()]);
        $requeued = 0;
        $sending = DB::table('newsletter_campaigns')->where('status', 'sending')->pluck('id');
        foreach (DB::table('newsletter_deliveries')->whereIn('campaign_id', $sending)->where('status', 'queued')
            ->where('updated_at', '<', now()->subMinutes(30))->orderBy('id')->limit(500)->pluck('id') as $i => $id) {
            DB::table('newsletter_deliveries')->where('id', $id)->update(['updated_at' => now()]);
            self::dispatch((int) $id)->delay(now()->addSeconds(intdiv($i, NewsletterCampaign::PER_MINUTE) * 60));
            $requeued++;
        }
        foreach ($sending as $campaignId) {
            self::finishIfDone((int) $campaignId);
        }
        if ($stuck > 0) {
            NewsletterCampaign::query()->whereIn('id', $sending)->each(fn (NewsletterCampaign $c) => $c->forceFill([
                'failed_count' => DB::table('newsletter_deliveries')->where('campaign_id', $c->id)->where('status', 'failed')->count(),
            ])->save());
        }

        return ['stuck' => $stuck, 'requeued' => $requeued];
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
