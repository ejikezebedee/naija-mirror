<?php

namespace Tests\Support;

use App\Enums\Role;
use App\Models\OrderArtwork;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\ShopOrder;
use App\Models\ShopReturn;
use App\Services\Comments\CommentGuard;
use App\Services\Shop\Returns\ReturnRules;
use App\Services\Shop\Shipping\Parcels;
use App\Services\Shop\ShopCheckout;
use App\Services\Shop\Stock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Example orders and their returns. No payment company is asked: an order is marked as paid here. */
trait TakesReturns
{
    private function shirt(array $with = []): Product
    {
        $shirt = Product::query()->create($with + ['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'price_minor' => 1000, 'currency' => 'USD', 'options' => ['M' => 10, 'L' => 10], 'published' => true]);
        DB::transaction(fn () => app(Stock::class)->record($shirt, 'opening'));

        return $shirt;
    }

    /** @param  array<string, int>  $sizes  size => pieces; paid with a payment that is written down */
    private function bought(Product $shirt, array $sizes, array $with = []): ShopOrder
    {
        $items = 1000 * array_sum($sizes);
        $email = $with['email'] ?? 'ada@example.com';
        $order = ShopOrder::query()->forceCreate($with + ['uuid' => (string) Str::uuid(), 'provider' => 'paystack', 'email_hash' => app(CommentGuard::class)->emailHash($email), 'email' => $email, 'currency' => 'USD',
            'items_minor' => $items, 'delivery_minor' => 500, 'amount_minor' => $items + 500, 'needs_delivery' => true,
            'delivery' => ['name' => 'Ada Obi', 'country' => 'NG', 'street' => '1 Example Street', 'city' => 'Enugu', 'region' => '', 'postcode' => '', 'phone' => '+234 800']]);
        foreach ($sizes as $size => $many) {
            $order->items()->create(['product_id' => $shirt->id, 'name' => $shirt->name, 'option' => $size, 'quantity' => $many, 'unit_minor' => 1000]);
        }
        app(ShopCheckout::class)->markPaid($order, 'nms-'.$order->uuid);

        return $order->refresh();
    }

    /**
     * The buyer's own design is on these lines. Only that there is one matters here, not what it shows.
     *
     * @param  \Illuminate\Database\Eloquent\Relations\HasMany<\App\Models\ShopOrderItem, ShopOrder>  $lines
     */
    private function withOwnDesign(\Illuminate\Database\Eloquent\Relations\HasMany $lines): void
    {
        $design = OrderArtwork::query()->create(['uuid' => (string) Str::uuid(), 'owner' => 'example', 'product_id' => $lines->value('product_id'), 'name' => 'Example design',
            'content' => ['sides' => []], 'areas' => [], 'files' => [], 'sha256' => str_repeat('0', 64), 'approved_at' => now()]);
        $lines->update(['artwork_id' => $design->id]);
    }

    /** Sent and delivered, today unless said otherwise. */
    private function delivered(ShopOrder $order, ?\DateTimeInterface $on = null): ShopOrder
    {
        app(Parcels::class)->sendRest($order, null);
        $parcel = $order->shipments()->firstOrFail();
        app(Parcels::class)->move($parcel, Shipment::DELIVERED, null, false, [], null);
        $on === null ?: $parcel->update(['delivered_at' => $on]);

        return $order->refresh();
    }

    /** @param  array<int, int>  $pieces  by order line; all of them when empty */
    private function ask(ShopOrder $order, array $pieces = [], array $with = []): TestResponse
    {
        return $this->post('/shop/order/'.$order->uuid.'/return', $with + ['pieces' => $pieces ?: $order->items->pluck('quantity', 'id')->all(), 'reason' => 'mind', 'wish' => 'money', 'words' => 'Example words of the buyer.', 'form' => (string) Str::uuid()]);
    }

    private function returned(ShopOrder $order, array $pieces = [], array $with = []): ShopReturn
    {
        $this->ask($order, $pieces, $with)->assertSessionHasNoErrors()->assertRedirect();

        return ShopReturn::query()->latest('id')->firstOrFail();
    }

    private function rules(array $with = []): void
    {
        Setting::put(ReturnRules::KEY, $with + ['days' => null, 'pays' => null, 'pays_fault' => null, 'address' => "Example Shop\n2 Example Road\nLagos", 'own' => null, 'files' => null]);
    }

    private function step(ShopReturn $return, string $step, array $with = [], Role $role = Role::Owner): TestResponse
    {
        return $this->signIn($this->staff($role))->post(route('admin.shop.returns.step', [$return, $step]), $with);
    }

    /** Approved, received and looked at: every piece is good and goes back to the stock. */
    private function inspected(ShopReturn $return, array $with = []): ShopReturn
    {
        $this->step($return, 'approve', ['send_back' => '1'])->assertSessionHasNoErrors();
        $this->step($return, 'received')->assertSessionHasNoErrors();
        $this->step($return, 'inspect', ['lines' => $return->items->mapWithKeys(fn ($line) => [$line->id => $with + ['back' => $line->quantity, 'bad' => 0, 'missing' => 0, 'condition' => 'new']])->all()])->assertSessionHasNoErrors();

        return $return->refresh();
    }

    private function left(Product $shirt, string $size = 'M'): int
    {
        return (int) $shirt->refresh()->options[$size];
    }
}
