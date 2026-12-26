<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\ProductChange;
use App\Models\ProductRecall;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Shows the products whose time has come. */
class PublishDueProducts extends Command
{
    protected $signature = 'shop:publish-due';

    protected $description = 'Show products in the shop whose chosen time has come';

    public function handle(AuditLogger $audit, ContentCache $cache): int
    {
        if (! Product::hasCatalogue()) {
            return self::SUCCESS;
        }
        $due = fn () => Product::query()->where('publish_at', '<=', now())->whereNull('archived_at');
        foreach ($due()->pluck('id') as $id) {
            DB::transaction(function () use ($due, $id, $audit, $cache): void {
                // The owner may have changed the time meanwhile, so the product is read again under a lock.
                $before = $due()->whereKey($id)->lockForUpdate()->first();
                if ($before === null || $before->waitsFor() !== [] || ProductRecall::unsafe($before) !== []) {
                    return; // it appears once the pictures the owner wants first are there
                }
                $after = clone $before;
                $after->update(['published' => true, 'publish_at' => null]);
                ProductChange::remember($before, $after, null);
                $audit->record('shop.product_appeared', $after, ['name' => $after->name]);
                $cache->bump(); // once this is really saved
                $this->info($after->name.' is in the shop now.');
            });
        }

        return self::SUCCESS;
    }
}
