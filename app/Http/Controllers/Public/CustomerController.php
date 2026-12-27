<?php

namespace App\Http\Controllers\Public;

use App\Models\AffiliateCommission;
use App\Models\BasketReminder;
use App\Models\Comment;
use App\Models\CustomerAddress;
use App\Models\CustomerBasket;
use App\Models\Design;
use App\Models\DesignFile;
use App\Models\Membership;
use App\Models\MembershipOrder;
use App\Models\OrderArtwork;
use App\Models\Product;
use App\Models\PaymentAttempt;
use App\Models\ProductRecall;
use App\Models\ProductRecallNotice;
use App\Models\ProductReview;
use App\Models\Shipment;
use App\Models\ShopDocument;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\ShopPartner;
use App\Models\ShopRefund;
use App\Models\ShopWish;
use App\Services\Shop\BackInStock;
use App\Services\Shop\Care\CustomerFile;
use App\Services\Shop\Care\Tickets;
use App\Services\Shop\Customers;
use App\Services\Shop\Files\FileRights;
use App\Services\Shop\Devices;
use App\Services\Shop\Finance\Documents;
use App\Services\Shop\Loyalty;
use App\Services\Shop\Payments\Attempts;
use App\Services\Shop\Returns\Returns;
use App\Services\Shop\Shipping\Parcels;
use App\Services\Studio\Studio;
use App\Support\Cart;
use App\Support\Members;
use App\Support\Shop;
use App\Support\Tables;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/** "My account" for readers and buyers. Everything here belongs to the reader of this session; nothing takes an email address. */
final class CustomerController
{
    public function __construct(private readonly Customers $customers) {}

    public function rename(Request $request): RedirectResponse
    {
        $data = $request->validateWithBag('account', ['display_name' => ['required', 'string', 'max:'.config('comments.name_max'), 'not_regex:/[\x00-\x1F\x7F]/']], [], ['display_name' => 'name']);
        $name = trim($data['display_name']);
        DB::table('reader_profiles')->where('email_hash', $this->reader($request))->update(['display_name' => $name]);
        $request->session()->put('reader_name', $name);

        return $this->back('Your name was changed. Comments you already wrote keep the old one.');
    }

    public function addAddress(Request $request): RedirectResponse
    {
        $data = $request->validateWithBag('account', Customers::rules($request->input('country')), ['country.in' => 'Choose a country from the list.'], Customers::NAMES);
        if (! $this->customers->keep($this->reader($request), Customers::clean($data), $request->boolean('default'))) {
            throw ValidationException::withMessages(['street' => 'You can keep '.CustomerAddress::MOST.' addresses. Delete one first.'])->errorBag('account')->redirectTo(route('reader'));
        }

        return $this->back('The address was saved.');
    }

    public function changeAddress(Request $request, int $address): RedirectResponse
    {
        $kept = $this->address($request, $address);
        $data = $request->validateWithBag('account', Customers::rules($request->input('country')), ['country.in' => 'Choose a country from the list.'], Customers::NAMES);
        $this->customers->change($kept, Customers::clean($data));

        return $this->back('The address was changed. Orders you already made keep the old one.');
    }

    public function endDevice(Request $request, int $device): RedirectResponse
    {
        abort_unless(Devices::end($this->reader($request), $device), 404);

        return $this->back('You are signed out there.');
    }

    public function useAddress(Request $request, int $address): RedirectResponse
    {
        $this->customers->makeDefault($this->address($request, $address));

        return $this->back('We fill in this address at the checkout now.');
    }

    public function forgetAddress(Request $request, int $address): RedirectResponse
    {
        $this->customers->forget($this->address($request, $address));

        return $this->back('The address was deleted.');
    }

    /** Puts what an order had into the cart, as far as it is still sold. The buyer sees today's prices there. */
    public function again(Request $request, ShopOrder $order): RedirectResponse
    {
        abort_unless(Shop::enabled() && hash_equals($order->email_hash, $this->reader($request)) && $order->status !== ShopOrder::PENDING, 404);
        $cart = new Cart($request->session());
        [$added, $missing] = [0, []];
        /** @var ShopOrderItem $item */
        foreach ($order->items()->with('product')->get() as $item) {
            $product = $item->product;
            // An own design comes along, never a plain shirt in its place.
            $artwork = $item->artwork_id ? $item->artwork : null;
            $sold = $product !== null && $product->published && $product->state() === Product::ON_SITE && $product->hasOption($item->option)
                && (! $item->artwork_id || ($artwork?->owner === Studio::owner($request->session()) && $artwork->fits($product)));
            $before = $sold ? $cart->count($product, $item->option, $artwork) : 0;
            $quantity = $sold ? min(max($before, $item->quantity), $product->most($item->option, $cart->heldOrder())) : 0;
            if (! $sold || $quantity === 0 || ($before === 0 && $cart->isFull())) {
                $missing[] = $item->label();

                continue;
            }
            $cart->put($product, $item->option, $quantity, $artwork);
            $added++;
        }
        if ($added === 0) {
            return $this->back('Nothing from this order is on sale now.');
        }

        return redirect()->route('shop.cart')->with('missing', $missing === [] ? null : 'Not on sale now: '.implode('; ', $missing).'.');
    }

    public function everywhere(Request $request): RedirectResponse
    {
        $reader = $this->reader($request);
        DB::table('reader_profiles')->where('email_hash', $reader)->increment('epoch');
        $request->session()->put('reader_epoch', (int) DB::table('reader_profiles')->where('email_hash', $reader)->value('epoch'));
        Devices::stopOthers($request->session(), $reader);
        $request->session()->regenerate(true);

        return $this->back('You are signed out on every other phone and computer.');
    }

    /** What belongs to this account, in a file. The page names what is not in it. */
    public function data(Request $request): Response
    {
        $reader = $this->reader($request);
        $when = fn ($date) => $date?->toAtomString();
        $profile = DB::table('reader_profiles')->where('email_hash', $reader)->first();
        $basket = Tables::ready('customer_baskets') ? CustomerBasket::query()->where('email_hash', $reader)->first() : null;
        $data = [
            'made' => now()->toAtomString(),
            'profile' => ['display_name' => $profile->display_name ?? null, 'since' => $profile->created_at ?? null],
            'signed_in_on' => Devices::all($request->session(), $reader)->map(fn (object $d) => ['name' => $d->name, 'last_used' => substr($d->seen_on, 0, 10)])->all(),
            'addresses' => $this->customers->addresses($reader)->map(fn (CustomerAddress $a) => $a->address)->all(),
            'basket' => $this->basket($basket->lines ?? []),
            'saved_for_later' => $this->basket($basket->saved ?? []),
            'orders' => ! Tables::ready('shop_orders') ? [] : ShopOrder::query()->with(Attempts::ready() ? ['items', 'refunds', 'attempts'] : ['items'])->where('email_hash', $reader)->orderBy('id')->get()->map(fn (ShopOrder $o) => [
                'number' => $o->number(), 'status' => $o->status, 'made' => $when($o->created_at), 'paid' => $when($o->paid_at), 'sent' => $when($o->sent_at), 'refunded' => $when($o->refunded_at),
                'email' => $o->email, 'delivery' => $o->delivery, 'collect_at' => $o->pickup, 'tracking' => $o->tracking, 'parcels' => ! Parcels::ready() ? [] : $o->shipments()->whereNotNull('sent_at')->get()->map(fn (Shipment $s) => ['number' => $s->number, 'status' => $s->status, 'sent' => $when($s->sent_at), 'delivered' => $when($s->delivered_at), 'carrier' => $s->carrier_name, 'tracking' => $s->tracking])->all(), 'currency' => $o->currency, 'total_in_smallest_unit' => $o->amount_minor,
                // All that the privacy page says we keep about each try. The reference stays out: it holds the order's secret address.
                'tries_to_pay' => Attempts::ready() ? $o->attempts->map(fn (PaymentAttempt $a) => ['on' => $when($a->paid_at ?? $a->created_at), 'result' => PaymentAttempt::STATES[$a->state] ?? $a->state, 'amount_in_smallest_unit' => $a->amount_minor, 'currency' => $a->currency, 'number_at_the_payment_company' => $a->provider_id, 'way' => $a->channel, 'fee_in_smallest_unit' => $a->fee_minor, 'questioned_by_your_bank' => $a->dispute !== null])->all() : [],
                'given_back' => Attempts::ready() ? $o->refunds->where('state', ShopRefund::DONE)->map(fn (ShopRefund $r) => ['on' => $when($r->done_at), 'amount_in_smallest_unit' => $r->amount_minor])->values()->all() : [],
                'papers' => ! Documents::ready() ? [] : ShopDocument::query()->where('order_id', $o->id)->orderBy('id')->get()->map(fn (ShopDocument $d) => ['kind' => $d->label(), 'number' => $d->number, 'made' => $d->issued_on->toDateString(), 'content' => ($c = $d->read()) === null ? null : array_diff_key($c, ['uuid' => 1])])->all(),
                'discount' => $o->discount_name, 'gift_message' => $o->gift_message, 'billing' => $o->billing, 'language' => $o->language,
                'you_agreed_to_get_the_download_at_once' => $o->download_wish === null ? null : ['words' => $o->download_wish, 'on' => $when($o->download_wish_at)],
                'recalls_we_told_you_about' => ! ProductRecall::ready() ? [] : ProductRecallNotice::query()->with('recall')->where('order_id', $o->id)->whereNotNull('sent_at')->orderBy('id')->get()->map(fn (ProductRecallNotice $n) => ['product' => $n->recall->product_name, 'kind' => $n->recall->kind, 'on' => $when($n->sent_at)])->all(),
                'items' => $o->items->map(fn (ShopOrderItem $i) => ['name' => $i->name, 'size' => $i->option, 'quantity' => $i->quantity, 'price_in_smallest_unit' => $i->unit_minor, 'file' => FileRights::exported($i)])->all(),
            ])->all(),
            'returns' => Returns::exported($reader),
            'messages_to_the_shop' => Tickets::exported($reader),
            'what_our_staff_noted' => CustomerFile::exported($reader),
            'company' => \App\Services\Shop\Wholesale\Companies::exported($reader),
            'wish_list' => ! Tables::ready('shop_wishes') ? [] : ShopWish::query()->with('product')->where('email_hash', $reader)->orderBy('id')->get()->map(fn (ShopWish $w) => ['name' => $w->product?->name, 'added' => $when($w->created_at)])->all(),
            'reviews' => ! Tables::ready('product_reviews') ? [] : ProductReview::query()->with('product')->where('email_hash', $reader)->orderBy('id')->get()->map(fn (ProductReview $r) => ['product' => $r->product?->name, 'name' => $r->name, 'stars' => $r->stars, 'text' => $r->text, 'status' => $r->status, 'written' => $when($r->created_at)])->all(),
            'cart_reminder' => ($reminder = BasketReminder::of($reader)) === null ? null : ['email' => $reminder->email, 'you_agreed_to' => $reminder->consent, 'on' => $when($reminder->consented_at), 'last_sent' => $when($reminder->reminded_at)],
            'tell_me_when_it_is_back' => BackInStock::exported($reader),
            'points' => Loyalty::book($reader, 1000)->map(fn ($e) => ['points' => (int) $e->points, 'why' => Loyalty::KINDS[$e->kind] ?? $e->kind, 'note' => $e->note, 'on' => $e->created_at])->all(),
            'partner' => ! Loyalty::ready() ? [] : ShopPartner::query()->where('email_hash', $reader)->get()->map(fn (ShopPartner $p) => ['kind' => $p->kind, 'code' => $p->code, 'name' => $p->name, 'email' => $p->email, 'about' => $p->about, 'status' => $p->status, 'link_opened' => $p->visits,
                'commissions' => $p->commissions->map(fn (AffiliateCommission $c) => ['amount_in_smallest_unit' => $c->amount_minor, 'currency' => $c->currency, 'status' => $c->status, 'made' => $when($c->created_at)])->all()])->all(),
            'membership' => ! Tables::ready('memberships') ? [] : Membership::query()->where('email_hash', $reader)->get()->map(fn (Membership $m) => ['until' => $when($m->ends_at), 'renews' => $m->renews])->all(),
            'membership_payments' => ! Tables::ready('membership_orders') ? [] : MembershipOrder::query()->where('email_hash', $reader)->orderBy('id')->get()->map(fn (MembershipOrder $o) => ['kind' => $o->kind, 'plan' => $o->plan, 'status' => $o->status, 'currency' => $o->currency, 'amount_in_smallest_unit' => $o->amount_minor, 'made' => $when($o->created_at), 'paid' => $when($o->paid_at)])->all(),
            'designs' => ! Tables::ready('designs') ? [] : Design::query()->where('owner', 'r'.$reader)->orderBy('id')->get()->map(fn (Design $d) => ['name' => $d->name, 'saved' => $when($d->updated_at), 'content' => $d->content])->all(),
            'design_pictures' => ! Tables::ready('designs') ? [] : DesignFile::query()->where('owner', 'r'.$reader)->orderBy('id')->get()->map(fn (DesignFile $f) => ['name' => $f->name, 'uploaded' => $when($f->created_at)])->all(),
            'approved_designs' => ! Tables::ready('designs') ? [] : OrderArtwork::query()->where('owner', 'r'.$reader)->orderBy('id')->get()->map(fn (OrderArtwork $a) => ['name' => $a->name, 'approved' => $when($a->approved_at), 'content' => $a->content])->all(),
            // Only the public ones: what a moderator holds back is asked for by hand, as the page says.
            'public_comments' => Comment::query()->where('email_hash', $reader)->where('status', 'approved')->orderBy('id')->get()->map(fn (Comment $c) => ['name' => $c->display_name, 'text' => $c->body, 'written' => $when($c->created_at)])->all(),
        ];

        return response()->streamDownload(function () use ($data): void {
            echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }, 'naija-mirror-my-data.json', ['Content-Type' => 'application/json', 'Cache-Control' => 'private, no-store']);
    }

    /** Removes the account and its addresses. Payment records stay, as the law asks; the page says so before. */
    public function destroy(Request $request, Studio $studio): RedirectResponse
    {
        $request->validateWithBag('account', ['sure' => ['accepted']], ['sure.*' => 'Tick the box to delete your account.']);
        $reader = $this->reader($request);
        if (Members::renewing()) {
            throw ValidationException::withMessages(['sure' => 'Stop the renewal of your membership first. Otherwise it would go on being charged.'])->errorBag('account')->redirectTo(route('reader'));
        }
        DB::transaction(function () use ($reader): void {
            CustomerAddress::query()->where('email_hash', $reader)->delete();
            DB::table('reader_profiles')->where('email_hash', $reader)->delete();
            if (Tables::ready('customer_baskets')) {
                CustomerBasket::query()->where('email_hash', $reader)->delete();
            }
            if (Loyalty::ready()) {
                ShopPartner::forget($reader);
            }
            foreach (['shop_wishes', 'product_reviews', 'loyalty_entries', 'basket_reminders', 'shop_restock_wishes'] as $table) {
                if (Tables::ready($table)) {
                    DB::table($table)->where('email_hash', $reader)->delete();
                }
            }
        });
        Devices::forget($reader);
        app(Returns::class)->forgetBuyer($reader);
        app(Tickets::class)->forgetBuyer($reader);
        CustomerFile::forget($reader);
        \App\Services\Shop\Rules\Rules::forget($reader);
        \App\Services\Shop\Wholesale\Companies::forgetBuyer($reader);
        if (Tables::ready('designs')) {
            $studio->forget($reader);
        }
        // Their reviews are gone from the product pages at once.
        app(\App\Services\ContentCache::class)->bump();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home')->withoutCookie(\App\Http\Middleware\KeepCart::COOKIE);
    }

    /**
     * @param  array<string, array{product: int, option: ?string, quantity?: int}>  $lines
     * @return list<array<string, mixed>>
     */
    private function basket(array $lines): array
    {
        $names = Product::query()->whereKey(array_column($lines, 'product'))->pluck('name', 'id');

        return array_values(array_map(fn (array $line) => ['name' => $names[$line['product']] ?? null, 'size' => $line['option']] + (isset($line['quantity']) ? ['quantity' => $line['quantity']] : []), $lines));
    }

    private function address(Request $request, int $id): CustomerAddress
    {
        return CustomerAddress::query()->where('email_hash', $this->reader($request))->findOrFail($id);
    }

    private function reader(Request $request): string
    {
        abort_unless(Customers::ready(), 404);
        $reader = $request->session()->get('reader_hash');

        return is_string($reader) ? $reader : throw new \Illuminate\Http\Exceptions\HttpResponseException(redirect()->route('reader'));
    }

    private function back(string $message): RedirectResponse
    {
        return redirect()->route('reader')->with('account', $message);
    }
}
