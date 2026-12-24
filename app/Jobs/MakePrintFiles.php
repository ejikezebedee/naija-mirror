<?php

namespace App\Jobs;

use App\Models\OrderArtwork;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Storage;
use LogicException;
use RuntimeException;
use Throwable;

/** The printer's files of an approved design, after the payment. Files that are there already are kept, so it can run again. */
class MakePrintFiles implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Seconds; below the queue's retry_after, so two workers never make the same file. */
    public int $timeout = 240;

    public int $tries = 3;

    public int $backoff = 60;

    /** Seconds in which the same design does not wait in the queue twice. */
    public int $uniqueFor = 3000;

    public function __construct(public readonly int $artworkId)
    {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return (string) $this->artworkId;
    }

    /** After the last try: staff see it with the order (OrderArtwork::hasFailed), and nothing tries it again by itself. */
    public function failed(?Throwable $e): void
    {
        $artwork = OrderArtwork::query()->find($this->artworkId);
        if ($artwork !== null && ! $artwork->hasPrints()) {
            Storage::disk('local')->put($artwork->failedPath(), now()->toAtomString());
        }
    }

    public function handle(): void
    {
        $artwork = OrderArtwork::query()->find($this->artworkId);
        if ($artwork === null) {
            return;
        }
        if (! $artwork->isIntact()) {
            throw new LogicException('This is not the design the customer approved: '.$artwork->uuid);
        }
        // A side of 30 × 40 cm at 300 dots per inch is larger than a page may use; the worker has room for it.
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit !== -1 && $limit < 600 * 1024 * 1024) {
            ini_set('memory_limit', '600M');
        }
        $disk = Storage::disk('local');
        foreach ($artwork->sides() as $side) {
            foreach (array_keys(OrderArtwork::TYPES) as $type) {
                $path = $artwork->printPath($side, $type);
                if ($disk->exists($path)) {
                    continue;
                }
                // Under its own name only when it is complete.
                if (! $disk->put($path.'.part', $artwork->printFile($side, $type)) || ! $disk->move($path.'.part', $path)) {
                    throw new RuntimeException('A print file could not be saved.');
                }
            }
        }
    }
}
