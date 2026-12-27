<?php

namespace App\Services\Shop\Returns;

use App\Mail\ReturnAlert;
use App\Mail\ReturnNews;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShopCareFile;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\ShopReturn;
use App\Models\ShopReturnItem;
use App\Models\StockHold;
use App\Models\User;
use App\Services\Comments\CommentGuard;
use App\Services\ContentCache;
use App\Services\Shop\Care\CareFiles;
use App\Services\Shop\Payments\Refunds;
use App\Services\Shop\Shipping\Parcels;
use App\Services\Shop\ShopCheckout;
use App\Support\Shop;
use App\Support\ShopOffice;
use App\Support\ShopSwitch;
use App\Support\Tables;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The one place returns are written. The order's row is always locked first, then the return, then the products (Parcels,
 * Stock). Each step has one state it starts from, so a second press or a second person finds it done. Emails leave after
 * everything is saved, and a failed one never undoes it. A step that cannot happen any more returns false.
 */
final class Returns
{
    /** How many requests an order can have, and how many withdrawals in a day: enough for every piece, and an end to a script. */
    private const MOST = 20;

    /** How often somebody who presses again gets the confirmation of the same withdrawal. */
    private const CONFIRMATIONS = 5;

    private const PENDING = 'An earlier refund for these pieces is not finished yet. Finish it or say no to it first.';

    public const NO_MONEY = ['refund_key' => null, 'money_order_id' => null, 'refund_minor' => null, 'value_minor' => null, 'extras_minor' => null, 'earlier_from' => null];

    public function __construct(private readonly CareFiles $files, private readonly Parcels $parcels, private readonly Refunds $refunds, private readonly ShopCheckout $shop) {}

    /** False between the start of a new release and its database change. */
    public static function ready(): bool
    {
        return Tables::ready('shop_return_events');
    }

    public static function isOpen(): bool
    {
        return ShopSwitch::Returns->isOn() && self::ready();
    }

    public static function canWithdraw(): bool
    {
        return ShopSwitch::Withdrawals->isOn() && self::ready();
    }

    /** For the foot of every page, once somebody ordered. Asked by news pages too, so a fault of the shop is reported and answered with no. */
    public static function inFooter(): bool
    {
        return rescue(fn () => Shop::enabled() && self::canWithdraw()
            && app(ContentCache::class)->remember('shop-has-orders', fn () => ShopOrder::query()->exists(), 60, 300), false);
    }

    /**
     * Requests for something else that can still become a withdrawal, and those that ended with new pieces.
     *
     * @return Collection<int, ShopReturn>
     */
    public static function covered(ShopOrder $order): Collection
    {
        return $order->returns()->with(['items.line', 'newOrder'])->get()->filter(fn (ShopReturn $r) => $r->canBecomeWithdrawal() || ($r->newOrder !== null && $r->withdrew_at === null))->values()->toBase();
    }

    /**
     * How many pieces of each line can still be asked for. One that was refused or taken back counts again.
     *
     * @return array<int, int> by order line, only those with pieces left
     */
    public static function left(ShopOrder $order, bool $lock = false): array
    {
        if (! $order->isPaid()) {
            return [];
        }
        $asked = ShopReturn::query()->where('order_id', $order->id)->whereNotIn('status', [ShopReturn::REFUSED, ShopReturn::CANCELLED])->when($lock, fn ($q) => $q->lockForUpdate())->pluck('id');
        $gone = ShopReturnItem::query()->whereIn('return_id', $asked)->when($lock, fn ($q) => $q->lockForUpdate())->get()->groupBy('order_item_id')->map(fn ($lines) => (int) $lines->sum('quantity'));

        return array_filter($order->items()->get()->mapWithKeys(fn (ShopOrderItem $line) => [$line->id => max(0, $line->quantity - ($gone[$line->id] ?? 0))])->all());
    }

    /**
     * @param  array<int, int>  $pieces  by order line; null for everything that is left
     * @param  array<int, string|null>  $sizes  by order line, when another size is wanted
     * @param  array{reason: string, wish: string, words?: string|null}  $said
     * @param  array<int, UploadedFile>  $photos
     * @param  string  $form  made with the form: the same one again asks once
     */
    public function ask(ShopOrder $order, ?array $pieces, array $sizes, array $said, array $photos, string $form, string $kind = ShopReturn::RETURN): ShopReturn
    {
        $files = $this->files->take($photos);
        try {
            $return = DB::transaction(function () use ($order, $pieces, $sizes, $said, $files, $form, $kind): ShopReturn {
                $locked = $this->lock($order->id);
                $same = ShopReturn::query()->where('form', $form)->lockForUpdate()->first();
                if ($same !== null) {
                    return $same->order_id === $locked->id ? $same : throw ValidationException::withMessages(['pieces' => 'Open the page again and try once more.']);
                }
                $return = $this->write($locked, $pieces, $sizes, $said, $form, $kind);
                $this->files->keep($files, ['return_id' => $return->id]);
                $return->note($kind === ShopReturn::WITHDRAWAL ? 'withdrew' : 'asked');

                return $return;
            }, 3);
        } catch (Throwable $e) {
            $this->files->discard($files);
            throw $e;
        }
        if (! $return->wasRecentlyCreated) {
            $this->files->discard($files);

            return $return;
        }
        if ($kind === ShopReturn::WITHDRAWAL) {
            $this->confirm($return);
        } else {
            $this->tell($return, 'asked');
        }
        $this->alert($return, $kind === ShopReturn::WITHDRAWAL ? 'A buyer withdrew from an order.' : 'A buyer wants to send something back.');

        return $return;
    }

    /**
     * Call it with the order locked.
     *
     * @param  array<int, int>|null  $pieces
     * @param  array<int, string|null>  $sizes
     * @param  array{reason: string, wish: string, words?: string|null}  $said
     */
    private function write(ShopOrder $locked, ?array $pieces, array $sizes, array $said, string $form, string $kind): ShopReturn
    {
        $left = self::left($locked, true);
        $pieces = array_filter($pieces ?? $left);
        if ($pieces === [] || collect($pieces)->contains(fn (int $many, int $line) => $many > ($left[$line] ?? 0)) || $locked->returns()->where('kind', $kind)->when($kind === ShopReturn::WITHDRAWAL, fn ($q) => $q->where('created_at', '>', now()->subDay()))->count() >= self::MOST) {
            throw ValidationException::withMessages(['pieces' => $pieces === [] ? 'Choose what it is about.' : 'That is more than you can still ask for in this order. Open the page again.']);
        }
        $fault = in_array($said['reason'], ShopReturn::FAULTS, true);
        $return = $locked->returns()->create(['uuid' => ShopReturn::newUuid(), 'form' => $form, 'number' => ShopReturn::freeNumber(), 'kind' => $kind, 'reason' => $said['reason'], 'wish' => $said['wish'], 'status' => ShopReturn::ASKED,
            'words' => ($said['words'] ?? null) ?: null, 'days' => ReturnRules::all()['days'], 'in_time' => ReturnRules::inTime($locked), 'pays' => ReturnRules::pays($fault), 'withdrew_at' => $kind === ShopReturn::WITHDRAWAL ? now() : null]);
        foreach ($pieces as $line => $many) {
            $return->items()->create(['order_item_id' => $line, 'quantity' => $many, 'wish_option' => $said['wish'] === 'size' ? $sizes[$line] ?? null : null]);
        }

        return $return;
    }

    /**
     * A withdrawal by somebody who has only the order's number and their email address. The caller says the same words
     * whatever comes back, so nobody finds out here who bought something. It is for the whole order: what nobody asked about
     * gets a withdrawal, and requests that are there become one.
     */
    public function withdraw(string $number, string $email, string $form): ?ShopReturn
    {
        $found = preg_match('/^[0-9a-f]{8}$/i', $number) === 1 ? ShopOrder::query()->where('uuid', 'like', strtolower($number).'-%')->where('email_hash', app(CommentGuard::class)->emailHash($email))->where('status', ShopOrder::PAID)->limit(2)->get() : collect();
        if ($found->count() !== 1) {
            return null;
        }

        return $this->withdrawAll($found->firstOrFail(), $form);
    }

    private function withdrawAll(ShopOrder $order, string $form): ?ShopReturn
    {
        $made = self::left($order) === [] ? null : $this->ask($order, null, [], ['reason' => 'withdraw', 'wish' => 'money'], [], $form, ShopReturn::WITHDRAWAL);
        foreach ($order->returns()->whereNotIn('status', [ShopReturn::REFUSED, ShopReturn::CANCELLED])->get()->reject(fn (ShopReturn $r) => $r->is($made)) as $return) {
            if ($return->newOrder !== null) {
                // What they have now are the new pieces.
                $made = $this->withdrawAll($return->newOrder, ShopReturn::newUuid()) ?? $made;
            } elseif (! $this->withdrawInstead($return) && $return->kind === ShopReturn::WITHDRAWAL && $return->isOpen() && $return->confirmations < self::CONFIRMATIONS && ($return->confirmed_at === null || $return->confirmed_at->lt(now()->subMinutes(10)))) {
                $this->confirm($return);
            }
            $made ??= $return;
        }

        return $made;
    }

    /**
     * They asked for something else before, and now they withdraw from the order. That always counts from this moment, also when
     * we solved it in another way or gave a part of the money back: then somebody decides again. What we wrote down about a fault
     * stays, because it is good for them.
     *
     * @return bool false when they withdrew before, or it is one that does not count any more
     */
    public function withdrawInstead(ShopReturn $return): bool
    {
        $done = $this->step($return, null, function (ShopReturn $locked, ShopOrder $order): bool {
            if (! $locked->canBecomeWithdrawal()) {
                return false;
            }
            $again = $locked->status === ShopReturn::DONE && ! $locked->refundFailed();
            $locked->update(['kind' => ShopReturn::WITHDRAWAL, 'wish' => 'money', 'withdrew_at' => now()]
                + ($locked->isFault() ? [] : ['reason' => 'withdraw', 'days' => ReturnRules::all()['days'], 'in_time' => ReturnRules::inTime($order)])
                + ($again ? $locked->withoutRefund() + ['closed_at' => null] + match (true) {
                    $locked->inspected_at !== null => ['status' => ShopReturn::INSPECTED],
                    $locked->received_at !== null => ['status' => ShopReturn::RECEIVED],
                    // Nobody accepted the withdrawal yet, and nobody said whether it has to come back.
                    default => ['status' => ShopReturn::ASKED, 'approved_at' => null, 'send_back' => null, 'sent_at' => null],
                } : []));
            Claims::openAgain($locked);
            $locked->note('withdrew');

            return true;
        });
        if ($done) {
            $this->confirm($return);
            $this->alert($return, 'A buyer withdrew from an order. Before, they had asked for something else.');
        }

        return $done;
    }

    /** The buyer does not want to give it back after all. */
    public function cancel(ShopReturn $return): bool
    {
        return $this->step($return, null, function (ShopReturn $locked): bool {
            if (! $locked->canBeTakenBack()) {
                return false;
            }
            $locked->update(['status' => ShopReturn::CANCELLED, 'closed_at' => now()]);
            $locked->note('cancelled');

            return true;
        });
    }

    /** Once after a no. */
    public function object(ShopReturn $return, string $words): bool
    {
        $done = $this->step($return, null, function (ShopReturn $locked, ShopOrder $order) use ($words): bool {
            if (! $locked->canObject()) {
                return false;
            }
            $left = self::left($order, true);
            if ($locked->items()->lockForUpdate()->get()->contains(fn (ShopReturnItem $item) => $item->quantity > ($left[$item->order_item_id] ?? 0))) {
                throw ValidationException::withMessages(['words' => 'You asked about the same pieces again later. We answer you there.']);
            }
            // The pieces went back to the buyer with the no, so somebody has to look at them again.
            $locked->items()->update(['back' => null, 'bad' => null, 'missing' => null, 'arrived' => null, 'condition' => null]);
            $locked->update(['status' => ShopReturn::OBJECTED, 'objection' => $words, 'objected_at' => now(), 'closed_at' => null, 'received_at' => null, 'inspected_at' => null]);
            $locked->note('objected');

            return true;
        });
        if ($done) {
            $this->tell($return, 'objected');
            $this->alert($return, 'A buyer asks you to look at a refused return again.');
        }

        return $done;
    }

    /** The buyer says that it is on its way. */
    public function track(ShopReturn $return, ?string $carrier, ?string $tracking): bool
    {
        return $this->step($return, null, function (ShopReturn $locked) use ($carrier, $tracking): bool {
            if ($locked->status !== ShopReturn::APPROVED || ! $locked->send_back) {
                return false;
            }
            $first = $locked->sent_at === null;
            $locked->update(['carrier_name' => $carrier, 'tracking' => $tracking, 'sent_at' => $locked->sent_at ?? now()]);
            if ($first) {
                $locked->note('sent');
            }

            return true;
        });
    }

    /**
     * Pieces that are not with the buyer are not sent any more, whatever is decided about the others.
     *
     * @param  bool  $sendBack  whether those the buyer has must come back
     */
    public function approve(ShopReturn $return, bool $sendBack, ?string $answer, User $user): bool
    {
        if ($sendBack && ReturnRules::all()['address'] === null) {
            throw ValidationException::withMessages(['send_back' => 'Write the address for returns first, on the page “Rules for returns”.']);
        }
        $done = $this->step($return, $user, function (ShopReturn $locked, ShopOrder $order) use ($sendBack, $answer, $user): bool {
            if (! in_array($locked->status, [ShopReturn::ASKED, ShopReturn::OBJECTED], true)) {
                return false;
            }
            $this->accept($locked, $order, $sendBack, $answer, $user);

            return true;
        }, true);
        if ($done) {
            $this->tell($return, 'approved');
        }

        return $done;
    }

    /** Call it with the order, the return and the products locked. */
    private function accept(ShopReturn $locked, ShopOrder $order, bool $sendBack, ?string $answer, User $user): void
    {
        $items = $locked->items()->lockForUpdate()->get();
        $theirs = Claims::free($locked, $order);
        if ($sendBack && $items->every(fn (ShopReturnItem $item) => min($theirs[$item->order_item_id] ?? 0, $item->quantity - (int) $item->stopped) <= 0)) {
            throw ValidationException::withMessages(['send_back' => 'None of these pieces is with the buyer: they never left, did not arrive, or are files. Choose “Nothing has to come back”.']);
        }
        // Something is wrong with it, or it has to come back: then it is about those they have, and only the rest is not sent.
        $about = $sendBack || $locked->isFault() ? $theirs : [];
        $stopped = $this->parcels->stop($order, array_filter($items->mapWithKeys(fn (ShopReturnItem $item) => [$item->order_item_id => max(0, $item->quantity - (int) $item->stopped - ($about[$item->order_item_id] ?? 0))])->all()), $user);
        if ($stopped === null) {
            throw ValidationException::withMessages(['send_back' => 'Some of these pieces are packed. Open the order and unpack that parcel first.']);
        }
        foreach ($items as $item) {
            $item->update(['stopped' => (int) $item->stopped + ($stopped[$item->order_item_id] ?? 0)]);
        }
        if (array_filter($stopped) !== []) {
            $locked->note('stopped', $user);
        }
        $locked->update(['status' => ShopReturn::APPROVED, 'send_back' => $sendBack, 'answer' => $answer, 'refusal' => null, 'approved_at' => now(), 'received_at' => null, 'inspected_at' => null, 'decided_by' => $user->id]);
        $locked->note('approved', $user);
    }

    /**
     * The shop cancels an order nobody sent yet: the same as a buyer's withdrawal that is accepted at once, so stock, papers and
     * books are those of a withdrawal. The money goes the usual way of the refunds. While those are switched off nobody can know
     * here whether it went, so the return waits until somebody gave it back and wrote that down. It waits too when all of the money
     * was asked for before: that refund can still be refused or fail.
     *
     * @param  string  $reason  one of ShopReturn::BY_SHOP
     * @param  string|null  $answer  what the buyer reads
     *
     * @throws DomainException with a sentence for the person at the screen
     */
    public function cancelOrder(ShopOrder $order, string $reason, ?string $answer, User $user): ShopReturn
    {
        $products = ShopOrderItem::query()->where('order_id', $order->id)->whereNotNull('product_id')->pluck('product_id')->unique()->all();
        $return = DB::transaction(function () use ($order, $reason, $answer, $user, $products): ShopReturn {
            $locked = $this->lock($order->id);
            $returns = Claims::lock($locked);
            Product::query()->whereKey($products)->orderBy('id')->lockForUpdate()->get();
            if ($no = self::whyNotCancel($locked, $returns->isNotEmpty())) {
                throw new DomainException($no);
            }
            $return = $this->write($locked, null, [], ['reason' => $reason, 'wish' => 'money'], ShopReturn::newUuid(), ShopReturn::WITHDRAWAL);
            $return->note('by_shop', $user);
            $this->accept($return, $locked, false, $answer, $user);
            $locked->note('cancelled', $user);

            return $return;
        }, 3);
        $this->confirm($return->refresh());

        $worth = Worth::of($return);
        if ($worth->order->amount_minor === 0) {
            $this->endUnpaid($return, $user);
            $this->step($return, $user, function (ShopReturn $locked) use ($user): bool {
                $locked->update(['status' => ShopReturn::DONE, 'closed_at' => now()]);
                $locked->note('closed', $user);

                return true;
            });
        } elseif (Refunds::on() && $worth->payment !== null && $worth->left > 0) {
            // It is cancelled in any case. When the refund cannot be written down, the return stays open for it.
            rescue(fn () => $this->giveBack($return, null, true, $answer, $user));
        }

        return $return->refresh();
    }

    /**
     * An order without money, paid with points or free, of which nothing was sent and nothing will be: it ends like one whose money
     * went back, so its points return to the buyer and its files close. It counts what all its finished returns stopped together.
     * Files are never sent, so an accepted return of them is enough.
     */
    private function endUnpaid(ShopReturn $return, User $user): void
    {
        $worth = Worth::of($return);
        $order = $worth->order;
        if (! $order->is($return->order) || $order->amount_minor !== 0) {
            return;
        }
        $ended = ShopReturnItem::query()->whereIn('return_id', $order->returns()->whereNotNull('approved_at')->whereNull('new_order_id')
            ->where(fn ($q) => $q->where('status', ShopReturn::DONE)->orWhere('id', $return->id))->select('id'))->get()->groupBy('order_item_id');
        if ($order->items()->with('product')->get()->every(fn (ShopOrderItem $line) => (int) ($ended->get($line->id)?->sum(ReturnRules::sort($line) === 'file' ? 'quantity' : 'stopped') ?? 0) >= $line->quantity)) {
            $this->refunds->byHand($worth->order, null, null, $user, false);
        }
    }

    /** Why the shop cannot cancel this order with one button, in words for the office; null when it can. */
    public static function whyNotCancel(ShopOrder $order, ?bool $hasReturn = null): ?string
    {
        $parcels = Tables::ready('shipments') ? $order->shipments()->whereIn('status', Shipment::HOLDS)->pluck('status') : collect();

        return match (true) {
            ! $order->isPaid() => 'This order is not paid, or its money went back already.',
            $order->replaces() !== null => 'These are new pieces for a return, so no money belongs to this order. Look at that return.',
            $hasReturn ?? $order->returns()->whereNotIn('status', [ShopReturn::REFUSED, ShopReturn::CANCELLED])->exists() => 'There is a return or a cancellation for this order already. Go on there.',
            ! $order->toSend() || $parcels->contains(fn (string $status) => $status !== Shipment::PACKING) => 'Something of this order was sent already, or it holds only files. Give the money back below, or wait for the return.',
            $parcels->isNotEmpty() => 'A parcel of this order is packed. Unpack it first.',
            default => null,
        };
    }

    /** With a reason the buyer reads. That it came late, or was made for them, never counts for a fault. */
    public function refuse(ShopReturn $return, string $refusal, string $answer, User $user): bool
    {
        $done = $this->step($return, $user, function (ShopReturn $locked, ShopOrder $order) use ($refusal, $answer, $user): bool {
            if (! in_array($locked->status, [ShopReturn::ASKED, ShopReturn::OBJECTED, ShopReturn::RECEIVED, ShopReturn::INSPECTED], true)) {
                return false;
            }
            if ($locked->items()->where('back', '>', 0)->exists()) {
                throw ValidationException::withMessages(['refusal' => 'Some of these pieces are back in your stock, so you cannot say no any more. Give money back or send new pieces.']);
            }
            if ($locked->hasStopped()) {
                throw ValidationException::withMessages(['refusal' => 'Some of these pieces were never sent, so you cannot say no any more. Give money back for them.']);
            }
            if (! in_array($refusal, self::refusals($locked), true)) {
                throw ValidationException::withMessages(['refusal' => $locked->isFault() ? 'The buyer says something is wrong with it. Then this reason does not count: look at the fault itself.' : 'This reason does not fit what the buyer asked for.']);
            }
            if ($locked->inspected_at !== null) {
                $this->parcels->giveAgain($order, $locked->items->mapWithKeys(fn (ShopReturnItem $item) => [$item->order_item_id => ['here' => (int) $item->arrived, 'bad' => (int) $item->bad]])->all(), $user);
            }
            $locked->update(['status' => ShopReturn::REFUSED, 'refusal' => $refusal, 'answer' => $answer, 'closed_at' => now(), 'decided_by' => $user->id]);
            $locked->note('refused', $user);

            return true;
        }, true);
        if ($done) {
            $this->tell($return, 'refused');
        }

        return $done;
    }

    /**
     * The reasons for a no that fit this return.
     *
     * @return list<string>
     */
    public static function refusals(ShopReturn $return): array
    {
        $sorts = $return->items()->with('line.product')->get()->map(fn (ShopReturnItem $i) => ReturnRules::sort($i->line));
        $not = $return->isFault() ? ['late', 'own', 'file'] : array_filter([$return->in_time === false ? null : 'late', $sorts->contains('own') ? null : 'own', $sorts->contains('file') ? null : 'file', 'nothing']);

        return array_values(array_diff(array_keys(ShopReturn::REFUSALS), $not));
    }

    public function received(ShopReturn $return, User $user): bool
    {
        $done = $this->step($return, $user, function (ShopReturn $locked) use ($user): bool {
            if ($locked->status !== ShopReturn::APPROVED || ! $locked->send_back) {
                return false;
            }
            $locked->update(['status' => ShopReturn::RECEIVED, 'received_at' => now()]);
            $locked->note('received', $user);

            return true;
        });
        if ($done) {
            $this->tell($return, 'received');
        }

        return $done;
    }

    /**
     * Somebody opened the parcel and looked. Good pieces go back into the stock now, and only now.
     *
     * @param  array<int, array{back: int, bad: int, missing: int, condition: string}>  $lines  by line of the return
     */
    public function inspect(ShopReturn $return, array $lines, User $user): bool
    {
        return $this->step($return, $user, function (ShopReturn $locked, ShopOrder $order) use ($lines, $user): bool {
            if ($locked->status !== ShopReturn::RECEIVED) {
                return false;
            }
            $pieces = [];
            foreach ($locked->items()->with('line.product')->lockForUpdate()->get() as $item) {
                if (($many = $item->comesBack()) === 0) {
                    continue;
                }
                $seen = $lines[$item->id] ?? throw ValidationException::withMessages(['lines' => 'Say something about every line.']);
                if ($seen['back'] + $seen['bad'] + $seen['missing'] > $many) {
                    throw ValidationException::withMessages(['lines' => 'The numbers of a line are more than the pieces that come back.']);
                }
                if ($seen['back'] > 0 && $item->line->artwork_id !== null) {
                    throw ValidationException::withMessages(['lines' => 'Something with the buyer’s own design never goes back for sale.']);
                }
                $item->update($seen);
                $pieces[$item->order_item_id] = ['here' => $many - $seen['missing'], 'back' => $seen['back'], 'bad' => $seen['bad']];
            }
            foreach ($this->parcels->comeBack($order, $pieces, $user) as $line => $many) {
                $locked->items()->where('order_item_id', $line)->update(['arrived' => $many]);
            }
            $locked->update(['status' => ShopReturn::INSPECTED, 'inspected_at' => now()]);
            $locked->note('inspected', $user);

            return true;
        }, true);
    }

    /**
     * Hands the money to the refunds. While they are switched off, somebody gave it back at the payment company and this
     * writes it down.
     *
     * @param  int|null  $amount  null for what is suggested
     * @param  bool|null  $extras  whether delivery and wrapping go back too; it has to be said when the whole order is back
     * @param  string|null  $answer  what the buyer reads; needed when it is less than suggested
     */
    public function giveBack(ShopReturn $return, ?int $amount, ?bool $extras, ?string $answer, User $user): bool
    {
        $worth = null;
        $done = $this->step($return, $user, function (ShopReturn $locked, ShopOrder $order) use ($amount, $extras, $answer, $user, &$worth): bool {
            if (! $locked->canBeSettled() || $locked->new_order_id !== null) {
                return false;
            }
            $worth = Worth::of($locked, true);
            if ($worth->extras > 0 && $extras === null) {
                throw ValidationException::withMessages(['extras' => 'Nothing of this order is left with the buyer. Say whether the delivery goes back too.']);
            }
            if ($worth->pending) {
                throw new DomainException(self::PENDING);
            }
            $suggested = $worth->suggested((bool) $extras);
            $amount ??= $suggested;
            if ($amount < 1 || $amount > $worth->left) {
                throw new DomainException($worth->left === 0 ? 'Everything of this order is given back already, or asked for.' : ($amount < 1 ? 'There is no money to give back for these pieces. Close the return instead.' : 'That is more than can still be given back.'));
            }
            if ($amount < $suggested && $answer === null) {
                throw ValidationException::withMessages(['answer' => 'It is less than the calculation. Write for the buyer why.']);
            }
            // Written down before anything is handed over, with the number the refund will have: a second press finds it.
            $locked->update(['refund_key' => ShopReturn::newUuid(), 'money_order_id' => $worth->order->id, 'refund_minor' => $amount, 'value_minor' => $worth->value, 'extras_minor' => $extras ? min($worth->extras, $amount) : 0, 'earlier_from' => $worth->from ?: null, 'answer' => $answer,
                'status' => ShopReturn::DONE, 'closed_at' => now(), 'decided_by' => $user->id] + $locked->withoutRefund());
            $locked->note('money', $user);

            return true;
        }, true);
        if (! $done || ! $worth instanceof Worth) {
            return $done;
        }
        $byHand = ! Refunds::on() || $worth->payment === null;
        try {
            if ($byHand) {
                $this->refunds->byHand($worth->order, $worth->payment, $return->refund_minor, $user, false, $return->refund_key) || throw new DomainException('The order is not paid any more, so nothing was written down.');
            } else {
                $this->refunds->ask($worth->payment, $return->refund_minor, 'Return '.$return->number, $user, false, (string) $return->refund_key);
            }
        } catch (DomainException $no) {
            // Nothing went anywhere, so the return waits for a decision again.
            $this->step($return, $user, fn (ShopReturn $locked): bool => $locked->update(($locked->earlier_refunds === null ? [] : ['money_order_id' => $locked->money_order_id]) + self::NO_MONEY + ['closed_at' => null, 'status' => $locked->inspected_at === null ? ShopReturn::APPROVED : ShopReturn::INSPECTED]));
            throw $no;
        }
        if ($byHand) {
            $this->tell($return, 'money');
        }

        return true;
    }

    /**
     * New pieces, in the same or another size, as an order that costs nothing. They are kept for it before it is written, so
     * nobody else buys the last one meanwhile.
     *
     * @param  array<int, string|null>  $sizes  by line of the return; the size the buyer asked for, or the same one, when it is not there
     */
    public function replace(ShopReturn $return, array $sizes, User $user): bool
    {
        $new = null;
        $done = $this->step($return, $user, function (ShopReturn $locked, ShopOrder $order, Collection $all) use ($sizes, $user, &$new): bool {
            if (! $locked->canBeSettled() || $locked->new_order_id !== null || ($locked->refund_key !== null && ! $locked->refundFailed())) {
                return false;
            }
            if ($locked->earlierPending()) {
                throw ValidationException::withMessages(['sizes' => self::PENDING]);
            }
            if ($all->contains(fn (ShopOrder $one) => ! $one->isPaid())) {
                throw ValidationException::withMessages(['sizes' => 'The money of this order is given back already, so new pieces would be a gift. Close the return instead.']);
            }
            if ($order->delivery === null) {
                throw ValidationException::withMessages(['sizes' => 'The buyer’s address was deleted, as the privacy page says. Give the money back, or let the buyer order again.']);
            }
            $items = $locked->items()->with('line')->get()->filter(fn (ShopReturnItem $i) => $i->counts() > 0)->sortBy('line.product_id')->values();
            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['sizes' => 'Nothing arrived, so there is nothing to replace. Close the return instead.']);
            }
            $products = Product::query()->whereKey($items->pluck('line.product_id')->filter()->unique()->values()->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $new = ShopOrder::query()->create(['uuid' => ShopReturn::newUuid(), 'currency' => $order->currency, 'items_minor' => 0, 'delivery_minor' => 0, 'amount_minor' => 0, 'email' => $order->email, 'email_hash' => $order->email_hash,
                'needs_delivery' => true, 'delivery' => $order->delivery, 'provider' => ShopCheckout::FREE] + ($order->pickup === null ? [] : ['pickup' => $order->pickup, 'delivery_method' => $order->delivery_method]) + ($order->language === null ? [] : ['language' => $order->language]));
            $taken = [];
            foreach ($items as $item) {
                $product = $products->get($item->line->product_id);
                $size = $sizes[$item->id] ?? $item->wish_option ?? $item->line->option;
                $many = $item->counts();
                if ($product === null || ! $product->isPosted() || ! $product->hasOption($size)) {
                    throw ValidationException::withMessages(['sizes' => $product?->isPosted() === false ? $item->line->name.' is a file. Correct the file; the buyer can download it again.' : $item->label().' is not there in this size any more.']);
                }
                $key = $product->id.'-'.$size;
                $taken[$key] = ($taken[$key] ?? 0) + $many;
                if ($product->room($size, $new->id)['now'] < $taken[$key]) {
                    throw ValidationException::withMessages(['sizes' => 'There are not enough of '.$product->name.($size === null ? '' : ', '.$size).'. Get more first, or give the money back.']);
                }
                $line = $new->items()->create(['product_id' => $product->id, 'name' => $item->line->name, 'option' => $size, 'sku' => $product->variants()->where('option', (string) $size)->value('sku'), 'quantity' => $many, 'unit_minor' => 0] + ($item->line->artwork_id === null ? [] : ['artwork_id' => $item->line->artwork_id]));
                $item->update(['new_item_id' => $line->id]);
                StockHold::query()->updateOrCreate(['order_id' => $new->id, 'product_id' => $product->id, 'option' => (string) $size], ['quantity' => $taken[$key], 'later' => 0, 'until' => now()->addMinutes(ShopCheckout::HOLD_MINUTES)]);
            }
            $new->note('placed', $user);
            $locked->update(['new_order_id' => $new->id, 'status' => ShopReturn::DONE, 'closed_at' => now(), 'decided_by' => $user->id] + $locked->withoutRefund());
            $locked->note('replaced', $user);

            return true;
        }, true);
        if ($done && $new instanceof ShopOrder) {
            $this->shop->markPaid($new, ShopCheckout::FREE.'-'.$new->uuid);
        }

        return $done;
    }

    /** Free orders whose last step was interrupted, and confirmations of a withdrawal that did not leave. Once an hour. */
    public function finish(): void
    {
        if (self::ready()) {
            ShopReturn::query()->where('kind', ShopReturn::WITHDRAWAL)->where('status', '!=', ShopReturn::CANCELLED)->whereNull('confirmed_at')->whereBetween('withdrew_at', [now()->subDays(14), now()->subMinutes(10)])->get()->each(fn (ShopReturn $return) => $this->confirm($return, true));
            ShopOrder::query()->where('status', ShopOrder::PENDING)->where('provider', ShopCheckout::FREE)->whereIn('id', ShopReturn::query()->whereNotNull('new_order_id')->select('new_order_id'))
                ->get()->each(fn (ShopOrder $order) => rescue(fn () => $this->shop->markPaid($order, ShopCheckout::FREE.'-'.$order->uuid)));
        }
    }

    /** Finished without money or new pieces, for example when it was solved in another way. The buyer reads how. */
    public function close(ShopReturn $return, string $answer, User $user): bool
    {
        $done = $this->step($return, $user, function (ShopReturn $locked) use ($answer, $user): bool {
            $again = $locked->status === ShopReturn::DONE && $locked->refundFailed();
            if (! $again && ! in_array($locked->status, [ShopReturn::APPROVED, ShopReturn::RECEIVED, ShopReturn::INSPECTED], true)) {
                return false;
            }
            if ($locked->earlierPending()) {
                throw ValidationException::withMessages(['answer' => self::PENDING]);
            }
            if ($locked->hasStopped() && Worth::of($locked, true)->suggested(false) > 0) {
                throw ValidationException::withMessages(['answer' => 'The buyer paid for pieces that are not sent any more. Give the money back or send new pieces.']);
            }
            $locked->update(['status' => ShopReturn::DONE, 'answer' => $answer, 'closed_at' => now(), 'decided_by' => $user->id] + ($again ? $locked->withoutRefund() : []));
            $locked->endWithEarlierRefund();
            $locked->note('closed', $user);

            return true;
        });
        if ($done) {
            $this->endUnpaid($return->load('items'), $user);
            $this->tell($return, 'closed');
        }

        return $done;
    }

    /**
     * The address on a free order goes with the one of the order that was paid, 13 months after the payment, and not later
     * because the new pieces were sent later. One that still has to be sent keeps it until then.
     */
    public static function pruneAddresses(): void
    {
        if (self::ready()) {
            $gone = ShopReturn::query()->whereNotNull('new_order_id')->whereIn('order_id', ShopOrder::query()->where('needs_delivery', true)->whereNull('delivery')->select('id'))->pluck('new_order_id')->all();
            foreach (array_chunk($gone, 500) as $some) {
                ShopOrder::query()->whereKey($some)->whereNotNull('delivery')->whereNotNull('sent_at')->update(['delivery' => null, 'tracking' => null]);
            }
        }
    }

    /** Words, photos and parcel numbers go 13 months after the end, like the address. Numbers and dates stay with the order. */
    public function prune(): void
    {
        if (self::ready()) {
            $this->forget(ShopReturn::query()->where(fn ($q) => $q->where('closed_at', '<', now()->subMonthsNoOverflow(13))->orWhere(fn ($old) => $old->whereNull('closed_at')->where('updated_at', '<', now()->subMonthsNoOverflow(25))))->pluck('id')->all());
        }
    }

    /** With their account: what a buyer wrote and showed us goes. The return itself belongs to the order. */
    public function forgetBuyer(string $emailHash): void
    {
        if (self::ready()) {
            $this->forget(ShopReturn::query()->whereIn('order_id', ShopOrder::query()->where('email_hash', $emailHash)->select('id'))->pluck('id')->all());
        }
    }

    /**
     * Everything we keep about their returns, for the download in their account.
     *
     * @return list<array<string, mixed>>
     */
    public static function exported(string $emailHash): array
    {
        $when = fn ($date) => $date?->toAtomString();

        return ! self::ready() ? [] : ShopReturn::query()->with(['order', 'items.line', 'photos'])->whereIn('order_id', ShopOrder::query()->where('email_hash', $emailHash)->select('id'))->orderBy('id')->get()->map(fn (ShopReturn $r) => [
            'number' => $r->number, 'order' => $r->order->number(), 'asked' => $when($r->created_at), 'why' => $r->reasonLabel(), 'you_wanted' => ShopReturn::WISHES[$r->wish] ?? $r->wish, 'you_wrote' => $r->words, 'we_answered' => $r->answer, 'you_wrote_again' => $r->objection,
            'status' => $r->status, 'carrier' => $r->carrier_name, 'tracking' => $r->tracking, 'finished' => $when($r->closed_at), 'given_back_in_smallest_unit' => array_sum([$r->refundFailed() ? 0 : (int) $r->refund_minor, ...array_column($r->earlierRefunds(), 'minor')]) ?: null, 'photos' => $r->photos->count(),
            'you_withdrew' => $when($r->withdrew_at), 'items' => $r->items->map(fn (ShopReturnItem $i) => ['name' => $i->line->name, 'size' => $i->line->option, 'quantity' => $i->quantity, 'instead' => $i->wish_option])->all(),
        ])->values()->all();
    }

    /** @param  list<int>  $returns */
    public function forget(array $returns): void
    {
        foreach (array_chunk($returns, 200) as $some) {
            $this->files->delete(ShopCareFile::query()->whereIn('return_id', $some)->get());
            ShopReturn::query()->whereKey($some)->where(fn ($q) => $q->whereNotNull('words')->orWhereNotNull('answer')->orWhereNotNull('objection')->orWhereNotNull('tracking')->orWhereNotNull('carrier_name'))
                ->toBase()->update(['words' => null, 'answer' => null, 'objection' => null, 'tracking' => null, 'carrier_name' => null]);
        }
    }

    /**
     * @param  callable(ShopReturn, ShopOrder, Collection<int, ShopOrder>): bool  $do  with the return, its order, and all orders it is about
     * @param  bool  $stock  when pieces move: the products are locked before anything is read without a lock, see Stock::record()
     */
    private function step(ShopReturn $return, ?User $user, callable $do, bool $stock = false): bool
    {
        // A replacement that comes back is about the money of the order it replaced, so both are locked. That one never changes.
        $orders = [$return->order_id];
        while (($from = ShopReturn::query()->where('new_order_id', end($orders))->value('order_id')) !== null) {
            $orders[] = (int) $from;
        }
        // All products of the order: Parcels locks them all, always in the same order.
        $products = $stock ? ShopOrderItem::query()->where('order_id', $return->order_id)->whereNotNull('product_id')->pluck('product_id')->unique()->all() : [];
        $done = DB::transaction(function () use ($return, $orders, $products, $do): bool {
            $locked = ShopOrder::query()->whereKey($orders)->orderBy('id')->lockForUpdate()->get();

            $order = $locked->firstOrFail('id', $return->order_id);
            Claims::lock($order);
            $row = ShopReturn::query()->whereKey($return->id)->lockForUpdate()->firstOrFail();
            if ($products !== []) {
                Product::query()->whereKey($products)->orderBy('id')->lockForUpdate()->get();
            }

            $done = $do($row, $order, $locked);
            $row->unsetRelation('items')->stopWaiting();

            return $done;
        }, 3);
        $return->refresh();

        return $done;
    }

    private function lock(int $order): ShopOrder
    {
        return ShopOrder::query()->whereKey($order)->lockForUpdate()->firstOrFail();
    }

    /** The law wants a withdrawal to be confirmed, so this one is tried again every hour until it leaves. */
    private function confirm(ShopReturn $return, bool $again = false): void
    {
        if ($this->tell($return, 'asked', $again)) {
            $return->update(['confirmed_at' => now(), 'confirmations' => (int) $return->confirmations + 1]);
        }
    }

    /** @param  bool  $again  one that did not leave before: only its success is news for the history */
    private function tell(ShopReturn $return, string $what, bool $again = false): bool
    {
        try {
            Mail::to($return->order->email)->send(new ReturnNews($return, $what));
            $return->note('told');

            return true;
        } catch (Throwable $e) {
            report($e);
            $again ?: $return->note('not_told');

            return false;
        }
    }

    private function alert(ShopReturn $return, string $what): void
    {
        $to = ShopOffice::email();
        if (is_string($to)) {
            rescue(fn () => Mail::to($to)->send(new ReturnAlert($return, $what)));
        }
    }
}
