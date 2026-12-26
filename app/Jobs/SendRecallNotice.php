<?php

namespace App\Jobs;

use App\Mail\RecallNews;
use App\Models\ProductRecallNotice;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** One email about a recall, after somebody pressed the button. Whoever takes the notice first sends it; nobody sends it again. */
class SendRecallNotice implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 55;

    public function __construct(public readonly int $notice) {}

    public function handle(): void
    {
        if (ProductRecallNotice::query()->whereKey($this->notice)->where('status', 'waiting')->update(['status' => 'sending']) !== 1) {
            return;
        }
        $notice = ProductRecallNotice::query()->with(['recall', 'order'])->findOrFail($this->notice);
        if ($notice->recall?->status !== 'published' || $notice->order === null) {
            $notice->update(['status' => 'failed']);

            return;
        }
        try {
            Mail::to($notice->order->email)->send(new RecallNews($notice->recall, $notice->order));
        } catch (Throwable $e) {
            // A mail error can name the buyer's address, also in the errors behind it, so the exception itself is never logged.
            // The notice says which order it was.
            $message = (string) preg_replace('/[^\s<>"\'@]+@[^\s<>"\']+/u', '[address]', $e->getMessage());
            Log::error('shop.recall_notice_failed', ['notice' => $notice->id, 'error' => class_basename($e), 'message' => mb_substr($message, 0, 300)]);
            $notice->update(['status' => 'failed']);

            return;
        }
        // Outside the try: a fault here must not make a sent email look like one that did not go out.
        $notice->update(['status' => 'sent', 'sent_at' => now()]);
        $notice->order->note('recall_told');
    }
}
