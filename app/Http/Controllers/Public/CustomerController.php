<?php

namespace App\Http\Controllers\Public;

use App\Models\Comment;
use App\Models\CustomerAddress;
use App\Models\CustomerBasket;
use App\Models\Design;
use App\Models\DesignFile;
use App\Models\Membership;
use App\Models\MembershipOrder;
use App\Models\OrderArtwork;
use App\Models\Product;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Services\Shop\Customers;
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
        $data = $request->validateWithBag('account', Customers::rules(), ['country.in' => 'Choose a country from the list.'], Customers::NAMES);
        if (! $this->customers->keep($this->reader($request), Customers::clean($data), $request->boolean('default'))) {
            throw ValidationException::withMessages(['street' => 'You can keep '.CustomerAddress::MOST.' addresses. Delete one first.'])->errorBag('account')->redirectTo(route('reader'));
        }

        return $this->back('The address was saved.');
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
            'addresses' => $this->customers->addresses($reader)->map(fn (CustomerAddress $a) => $a->address)->all(),
            'basket' => $this->basket($basket->lines ?? []),
            'saved_for_later' => $this->basket($basket->saved ?? []),
            'orders' => ! Tables::ready('shop_orders') ? [] : ShopOrder::query()->with('items')->where('email_hash', $reader)->orderBy('id')->get()->map(fn (ShopOrder $o) => [
                'number' => $o->number(), 'status' => $o->status, 'made' => $when($o->created_at), 'paid' => $when($o->paid_at), 'sent' => $when($o->sent_at), 'refunded' => $when($o->refunded_at),
                'email' => $o->email, 'delivery' => $o->delivery, 'tracking' => $o->tracking, 'currency' => $o->currency, 'total_in_smallest_unit' => $o->amount_minor,
                'discount' => $o->discount_name, 'gift_message' => $o->gift_message, 'billing' => $o->billing,
                'items' => $o->items->map(fn (ShopOrderItem $i) => ['name' => $i->name, 'size' => $i->option, 'quantity' => $i->quantity, 'price_in_smallest_unit' => $i->unit_minor])->all(),
            ])->all(),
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
        });
        if (Tables::ready('designs')) {
            $studio->forget($reader);
        }
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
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
