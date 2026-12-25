<?php

namespace App\Services\Shop\Suppliers;

use App\Models\ProductionJob;
use App\Models\ProductMaking;
use App\Models\QualityCheck;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\SupplierFile;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderLine;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Printing and sewing, from waiting to checked. A job never holds anything about the buyer. */
final class Production
{
    public function __construct(private readonly AuditLogger $audit, private readonly SupplierFiles $files, private readonly SupplierOrders $orders) {}

    /**
     * Makes the jobs that are still missing for the chosen lines: one for each supplier who has pieces of a line, and one for
     * the owner's own workshop for the rest. Pressing twice makes nothing twice.
     *
     * @param  list<int>  $chosen
     */
    public function start(ShopOrder $order, array $chosen, User $user): int
    {
        return DB::transaction(function () use ($order, $chosen, $user): int {
            $locked = ShopOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! $locked->toSend()) {
                throw self::refuse('items', 'This order does not wait for a parcel any more.');
            }
            $made = 0;
            $items = $locked->items()->with('product')->whereKey($chosen)->get()->filter(fn (ShopOrderItem $item) => SupplierOrders::canBeSupplied($locked, $item));
            foreach ($items as $item) {
                $jobs = ProductionJob::query()->where('item_id', $item->id)->where('kind', 'order')->live()->get();
                $left = $item->quantity - (int) $jobs->sum('quantity');
                $how = ProductMaking::query()->where('product_id', $item->product_id)->first()?->only(ProductMaking::FIELDS) ?? [];
                $how['colour'] ??= $item->product?->colour;
                $about = $how + ['kind' => 'order', 'order_id' => $locked->id, 'item_id' => $item->id, 'product_id' => $item->product_id, 'artwork_id' => $item->artwork_id, 'option' => (string) $item->option, 'name' => $item->name, 'sku' => $item->sku, 'user_id' => $user->id];
                $lines = SupplierOrderLine::query()->with('supplierOrder')->where('item_id', $item->id)->whereNull('again_of')->whereHas('supplierOrder', fn ($q) => $q->whereNotIn('status', SupplierOrder::ENDED))->orderBy('id')->get()->groupBy('supplier_order_id');
                foreach ($lines as $id => $same) {
                    $pieces = min($left, (int) $same->sum('quantity') - (int) $jobs->where('supplier_order_id', $id)->sum('quantity'));
                    if ($pieces > 0) {
                        // What is made was part of the approval.
                        if (! $same->first()?->supplierOrder->isDraft() && ! Gate::forUser($user)->allows('shop.supply_approve')) {
                            throw self::refuse('items', 'The supplier order S-'.$id.' is approved already. Ask somebody who may approve supplier orders.');
                        }
                        $this->create($about + ['quantity' => $pieces, 'supplier_order_id' => $id, 'supplier_id' => $same->first()?->supplierOrder->supplier_id], $user);
                        $left -= $pieces;
                        $made++;
                    }
                }
                if ($left > 0) {
                    $this->create($about + ['quantity' => $left], $user);
                    $made++;
                }
            }

            return $made;
        }, 3);
    }

    /**
     * The same form sent twice makes one sample.
     *
     * @param  array<string, mixed>  $about
     */
    public function sample(array $about, User $user): ProductionJob
    {
        $how = ProductMaking::query()->where('product_id', $about['product_id'])->first()?->only(ProductMaking::FIELDS) ?? [];
        try {
            return DB::transaction(fn (): ProductionJob => $this->create(['kind' => 'sample', 'user_id' => $user->id] + $about + $how, $user));
        } catch (UniqueConstraintViolationException) {
            // The database let only the first one in, also when both came at the same moment.
            return ProductionJob::query()->where('form', $about['form'])->firstOrFail();
        }
    }

    /** @param  array<string, mixed>  $about */
    private function create(array $about, User $user): ProductionJob
    {
        $job = ProductionJob::query()->create($about);
        Supply::note($job, 'made', $user);

        return $job;
    }

    /** Bad pieces are made again, never more than were bad. At a supplier this waits for approval as a supplier order of its own. */
    public function again(ProductionJob $job, int $quantity, string $reason, User $user): ProductionJob
    {
        return DB::transaction(function () use ($job, $quantity, $reason, $user): ProductionJob {
            $now = $this->lock($job);
            $most = $now->toRepeat();
            if ($quantity < 1 || $quantity > $most) {
                throw self::refuse('quantity', $most === 0 ? 'Nothing of this has to be made again.' : 'Write 1 to '.$most.'.');
            }
            if ($now->supplierOrder !== null && in_array($now->supplierOrder->status, SupplierOrder::ENDED, true)) {
                throw self::refuse('quantity', 'This supplier order ended, and its pieces are free again. Choose who makes them on the order’s page.');
            }
            $this->mustBeWanted($now);
            $at = $now->supplierOrder !== null && $now->order !== null ? $this->orders->remake($now, $now->order, $quantity, $user)->id : null;
            $new = $this->create(['kind' => 'again', 'supplier_order_id' => $at, 'again_of' => $now->id, 'quantity' => $quantity, 'reason' => $reason, 'user_id' => $user->id]
                + $now->only(['order_id', 'item_id', 'supplier_id', 'product_id', 'artwork_id', 'option', 'name', 'sku', 'colour', 'method', 'blank', 'neck_label', 'packaging', 'positions', 'note']), $user);
            Supply::note($now, 'again', $user, $quantity.' as '.$new->number().': '.$reason);

            return $new;
        }, 3);
    }

    /** @param  array<string, mixed>  $data */
    public function change(ProductionJob $job, array $data, User $user): void
    {
        DB::transaction(function () use ($job, $data, $user): void {
            $now = $this->lock($job);
            abort_unless(in_array($now->status, ['waiting', 'making'], true), 409);
            if (array_key_exists('due_on', $data) && $data['due_on'] !== $now->due_on?->toDateString()) {
                $data['late_told_at'] = null;
            }
            $now->fill($data);
            // The day it must be ready is the shop's own note; everything else was approved.
            if ($now->isFixed() && array_diff(array_keys($now->getDirty()), ['due_on', 'late_told_at']) !== []) {
                throw self::refuse('job', 'The supplier order '.$now->supplierOrder?->number().' is approved, so this cannot change. Take the approval back first, or cancel the order.');
            }
            $now->save();
            if ($now->wasChanged()) {
                Supply::note($now, 'changed', $user);
            }
        }, 3);
        $job->refresh();
    }

    public function cost(ProductionJob $job, ?int $minor, ?string $currency, User $user): void
    {
        DB::transaction(function () use ($job, $minor, $currency, $user): void {
            $now = $this->lock($job);
            $now->update(['cost_minor' => $minor, 'currency' => $minor === null ? null : $currency]);
            Supply::note($now, 'cost', $user);
            $this->audit->record('shop.production_cost', $now, ['cost' => $minor, 'currency' => $currency]);
        }, 3);
        $job->refresh();
    }

    /** waiting, making, made, failed or cancelled. Only a check makes it "checked". */
    public function move(ProductionJob $job, string $to, ?string $why, User $user): void
    {
        $from = ['waiting' => ['making'], 'making' => ['waiting'], 'made' => ['waiting', 'making'], 'failed' => ['making', 'made'], 'cancelled' => ['waiting', 'making', 'failed']][$to];
        DB::transaction(function () use ($job, $to, $from, $why, $user): void {
            $now = $this->lock($job);
            abort_unless(in_array($now->status, $from, true), 409, 'This job was changed meanwhile. Open it again.');
            if (in_array($to, ['making', 'made'], true)) {
                $this->mustBeWanted($now);
                if (($why = $now->supplierObstacle()) !== null) {
                    throw self::refuse('job', $why);
                }
            }
            if ($to === 'cancelled' && ! $now->canBeCancelled()) {
                throw self::refuse('job', $now->supplier_order_id === null ? 'This is being made again already.' : 'Take it out of the supplier order S-'.$now->supplier_order_id.', or cancel that order.');
            }
            // A failed job made nothing good, so all of its pieces can be made again.
            $now->update(['status' => $to] + match ($to) {
                'made' => ['made_at' => now()],
                'failed' => ['good' => 0, 'bad' => $now->quantity, 'checked_at' => now()],
                default => [],
            });
            Supply::note($now, $to === 'made' ? 'finished' : $to, $user, $why);
        }, 3);
        $job->refresh();
    }

    /** @param  array<int, \Illuminate\Http\UploadedFile>  $photos */
    public function check(ProductionJob $job, int $good, int $bad, ?string $note, array $photos, User $user): void
    {
        // Looked at and drawn anew before the job is locked, for this takes a while.
        $kept = [];
        try {
            foreach ($photos as $photo) {
                $kept[] = $this->files->photo($photo, $user);
            }
            DB::transaction(function () use ($job, $good, $bad, $note, $kept, $user): void {
                $now = $this->lock($job);
                abort_unless($now->status === 'made', 409, 'This job was changed meanwhile. Open it again.');
                if ($good + $bad !== $now->quantity) {
                    throw self::refuse('good', 'Good and bad together must be '.$now->quantity.'.');
                }
                $check = QualityCheck::query()->create(['job_id' => $now->id, 'user_id' => $user->id, 'good' => $good, 'bad' => $bad, 'note' => $note]);
                foreach ($kept as $file) {
                    $file->check_id = $check->id;
                    $file->save();
                }
                $now->update(['status' => 'checked', 'good' => $good, 'bad' => $bad, 'checked_at' => now()]);
                Supply::note($now, 'checked', $user, $good.' good, '.$bad.' bad');
            }, 3);
        } catch (\Throwable $e) {
            array_walk($kept, fn (SupplierFile $file) => $this->files->discard($file));
            throw $e;
        }
        $job->refresh();
    }

    /**
     * Good pieces for each line of an order, for the order's page.
     *
     * @param  Collection<int, ShopOrderItem>  $items
     * @return array<int, int>
     */
    public static function good(Collection $items): array
    {
        return ProductionJob::query()->whereIn('item_id', $items->pluck('id'))->live()->whereNotNull('checked_at')->groupBy('item_id')->selectRaw('item_id, SUM(good) AS good')->pluck('good', 'item_id')->map(fn ($n) => (int) $n)->all();
    }

    /** Pieces a supplier still has to make for us. */
    public static function openPieces(int $supplier): int
    {
        return (int) ProductionJob::query()->where('supplier_id', $supplier)->whereIn('status', ['waiting', 'making'])->sum('quantity');
    }

    private function mustBeWanted(ProductionJob $job): void
    {
        if (($why = $job->obstacle()) !== null) {
            throw self::refuse('job', $why);
        }
    }

    /** The customer's order first, like SupplierOrders: so nothing is approved or refunded meanwhile. */
    private function lock(ProductionJob $job): ProductionJob
    {
        if ($job->order_id !== null) {
            ShopOrder::query()->whereKey($job->order_id)->lockForUpdate()->firstOrFail();
        }

        return ProductionJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();
    }

    private static function refuse(string $field, string $message): ValidationException
    {
        return ValidationException::withMessages([$field => $message]);
    }
}
