<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Product;
use App\Models\ProductParcel;
use App\Models\Setting;
use App\Models\ShopDiscount;
use App\Models\ShopOrder;
use App\Support\Shop;
use App\Support\ShopSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Commerce milestone 13: delivery zones, prices by weight, places we do not deliver to, and collecting an order. All numbers are examples. */
class ShopDeliveryZonesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 900000]]);
        Http::preventStrayRequests();
    }

    private function shirt(array $with = []): Product
    {
        return Product::query()->create($with + ['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'price_minor' => 1000000, 'currency' => 'NGN', 'published' => true]);
    }

    private function add(Product $product, int $quantity = 1): void
    {
        $this->post('/cart', ['product' => $product->id, 'quantity' => $quantity])->assertSessionHasNoErrors();
    }

    private function checkout(array $with = []): TestResponse
    {
        return $this->post('/cart/checkout', $with + ['currency' => 'NGN', 'email' => 'ada@example.com', 'name' => 'Ada Obi', 'country' => 'NG', 'street' => '1 Example Street', 'city' => 'Enugu', 'phone' => '+234 800 000 0000']);
    }

    private function order(array $with = []): ShopOrder
    {
        $this->checkout($with)->assertSessionHasNoErrors();

        return ShopOrder::query()->latest('id')->firstOrFail();
    }

    /** @param  array<string, mixed>  $with */
    private function zone(array $with = []): void
    {
        $zones = Setting::get('shop.zones', []);
        $zones[] = $with + ['id' => 'zone'.count($zones), 'name' => 'Example zone', 'countries' => ['GH'], 'states' => [], 'blocked' => false,
            'methods' => [['id' => 'way1', 'name' => 'Example post', 'days' => null, 'free_from' => [], 'steps' => [['up_to' => null, 'prices' => ['NGN' => 500000]]]]]];
        Setting::put('shop.zones', $zones);
    }

    /** @return array<string, mixed> */
    private function form(array $with = []): array
    {
        return $with + ['name' => 'Ghana', 'countries' => ['GH'], 'states' => [], 'methods' => [
            ['name' => 'Example post', 'days' => 'In the words of the owner', 'free_from' => ['NGN' => '30,000'], 'steps' => [['up_to' => '0,5', 'prices' => ['NGN' => '4,000']], ['up_to' => '2', 'prices' => ['NGN' => '6000', 'USD' => '12.50']], ['up_to' => '', 'prices' => ['NGN' => '']]]],
            ['name' => '', 'steps' => [['up_to' => '', 'prices' => ['NGN' => '']]]],
        ]];
    }

    public function test_without_zones_buyers_see_and_pay_what_they_did(): void
    {
        $this->add($this->shirt());
        $this->get('/cart')->assertOk()->assertSee('Delivery in Nigeria')->assertSee('₦2,000')->assertSee('₦9,000')->assertDontSee('name="collect"', false)->assertDontSee('id="co-states"', false);
        $this->assertSame([200000, null], [$this->order()->delivery_minor, ShopOrder::query()->latest('id')->first()->delivery_method]);
        $this->assertSame(900000, $this->order(['country' => 'GH'])->delivery_minor);
    }

    public function test_the_owner_makes_a_zone_and_its_buyers_pay_its_price(): void
    {
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->get(route('admin.shop.delivery'))->assertOk()->assertSee('A new zone');
        $this->signIn($owner)->get(route('admin.shop.delivery.zone.new'))->assertOk()->assertSee('Ghana');
        $this->signIn($owner)->post(route('admin.shop.delivery.zone.store'), $this->form())->assertSessionHasNoErrors()->assertRedirect();
        $zone = Setting::get('shop.zones')[0];
        $this->assertSame([['up_to' => 500, 'prices' => ['NGN' => 400000]], ['up_to' => 2000, 'prices' => ['USD' => 1250, 'NGN' => 600000]]], array_map(fn ($s) => ['up_to' => $s['up_to'], 'prices' => array_replace(array_intersect_key(['USD' => 0, 'NGN' => 0], $s['prices']), $s['prices'])], $zone['methods'][0]['steps']));
        $this->assertSame(['NGN' => 3000000], $zone['methods'][0]['free_from']);
        $this->assertCount(1, $zone['methods']);
        $this->signIn($owner)->get(route('admin.shop.delivery.zone', $zone['id']))->assertOk()->assertSee('Example post')->assertSee('value="0.5"', false);
        $this->assertDatabaseHas('audit_logs', ['event' => 'shop.settings_changed']);

        auth()->logout();
        $shirt = $this->shirt();
        ProductParcel::query()->create(['product_id' => $shirt->id, 'weight_grams' => 300]);
        $this->add($shirt);
        $order = $this->order(['country' => 'GH']);
        $this->assertSame([400000, 'Example post', 'In the words of the owner'], [$order->delivery_minor, $order->delivery_method, $order->delivery_days]);
        $this->assertSame(200000, $this->order()->delivery_minor);
        $this->assertSame(900000, $this->order(['country' => 'DE', 'postcode' => '10115'])->delivery_minor);
    }

    public function test_the_price_follows_the_weight_and_a_parcel_too_heavy_or_unknown_is_not_offered(): void
    {
        $this->zone(['methods' => [['id' => 'way1', 'name' => 'Example post', 'days' => null, 'free_from' => [], 'steps' => [['up_to' => 500, 'prices' => ['NGN' => 100]], ['up_to' => 1000, 'prices' => ['NGN' => 200]]]]]]);
        $shirt = $this->shirt();
        $this->add($shirt);
        $this->checkout(['country' => 'GH'])->assertSessionHasErrors('country');
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.delivery'))->assertSee('Without a weight')->assertSee('Example shirt');
        auth()->logout();
        ProductParcel::query()->create(['product_id' => $shirt->id, 'weight_grams' => 250]);
        $this->assertSame(100, $this->order(['country' => 'GH'])->delivery_minor);
        $this->put('/cart', ['quantity' => [array_key_first(session('shop.cart')) => 3]]);
        $this->assertSame(200, $this->order(['country' => 'GH'])->delivery_minor);
        $this->put('/cart', ['quantity' => [array_key_first(session('shop.cart')) => 5]]);
        $this->checkout(['country' => 'GH'])->assertSessionHasErrors('country');
    }

    public function test_a_large_light_parcel_counts_by_its_size_only_when_the_owner_entered_the_number(): void
    {
        $this->zone(['methods' => [['id' => 'way1', 'name' => 'Example post', 'days' => null, 'free_from' => [], 'steps' => [['up_to' => 500, 'prices' => ['NGN' => 100]], ['up_to' => 5000, 'prices' => ['NGN' => 200]]]]]]);
        $shirt = $this->shirt();
        // 30 × 20 × 10 cm is 6,000 cm³; divided by 5,000 that is 1.2 kg.
        ProductParcel::query()->create(['product_id' => $shirt->id, 'weight_grams' => 250, 'length_mm' => 300, 'width_mm' => 200, 'height_mm' => 100]);
        $this->add($shirt);
        $this->assertSame(100, $this->order(['country' => 'GH'])->delivery_minor);
        Setting::put('shop.volume_divisor', 5000);
        $this->assertSame(200, $this->order(['country' => 'GH'])->delivery_minor);
    }

    public function test_a_state_of_nigeria_has_its_own_price_and_must_be_known(): void
    {
        $this->zone(['name' => 'Lagos', 'countries' => [], 'states' => ['LA'], 'methods' => [['id' => 'way1', 'name' => 'Example rider', 'days' => null, 'free_from' => [], 'steps' => [['up_to' => null, 'prices' => ['NGN' => 70000]]]]]]);
        $this->add($this->shirt());
        $this->get('/cart')->assertSee('id="co-states"', false);
        $this->checkout()->assertSessionHasErrors('region');
        $this->checkout(['region' => 'Atlantis'])->assertSessionHasErrors('region');
        foreach (['Lagos', 'lagos state', ' LAGOS '] as $state) {
            $this->assertSame(70000, $this->order(['region' => $state])->delivery_minor);
        }
        $this->assertSame(200000, $this->order(['region' => 'Enugu'])->delivery_minor);
        $this->assertSame(200000, $this->order(['region' => 'Abuja'])->delivery_minor);
        $this->assertSame(900000, $this->order(['country' => 'GH', 'region' => ''])->delivery_minor);
    }

    public function test_the_cart_shows_the_price_of_the_chosen_place(): void
    {
        $this->zone(['name' => 'Ghana', 'methods' => [
            ['id' => 'way1', 'name' => 'Example post', 'days' => 'Slow example', 'free_from' => [], 'steps' => [['up_to' => null, 'prices' => ['NGN' => 500000]]]],
            ['id' => 'way2', 'name' => 'Example express', 'days' => null, 'free_from' => [], 'steps' => [['up_to' => null, 'prices' => ['NGN' => 800000]]]]]]);
        $this->add($this->shirt());
        $this->get('/cart')->assertSee('own delivery price')->assertDontSee('Example express');
        $this->put('/cart', ['choices' => 1, 'country' => 'GH'])->assertSessionHasNoErrors();
        $this->get('/cart')->assertSee('Delivery to Ghana')->assertSee('₦5,000')->assertSee('Example express')->assertDontSee('Delivery to other countries');
        $this->put('/cart', ['choices' => 1, 'country' => 'GH', 'method' => ['zzone0' => 'way2']])->assertSessionHasNoErrors();
        $this->get('/cart')->assertSee('₦18,000');
        $order = $this->order(['country' => 'GH', 'method' => ['zzone0' => 'way2']]);
        $this->assertSame([800000, 'Example express'], [$order->delivery_minor, $order->delivery_method]);
        $this->checkout(['country' => 'GH', 'method' => ['zzone0' => 'gone']])->assertSessionHasErrors('method');
        $this->put('/cart', ['choices' => 1, 'country' => 'NG']);
        $this->get('/cart')->assertSee('Delivery in Nigeria')->assertDontSee('Delivery to Ghana');
    }

    public function test_free_delivery_and_a_free_delivery_code_count_in_a_zone(): void
    {
        $this->zone(['methods' => [
            ['id' => 'way1', 'name' => 'Example post', 'days' => null, 'free_from' => ['NGN' => 1500000], 'steps' => [['up_to' => null, 'prices' => ['NGN' => 500000]]]],
            ['id' => 'way2', 'name' => 'Example express', 'days' => null, 'free_from' => [], 'steps' => [['up_to' => null, 'prices' => ['NGN' => 800000]]]]]]);
        $shirt = $this->shirt();
        $this->add($shirt);
        $this->assertSame(500000, $this->order(['country' => 'GH'])->delivery_minor);
        ShopDiscount::query()->create(['name' => 'Example', 'code' => 'POST', 'kind' => 'delivery', 'active' => true]);
        $this->assertSame(0, $this->order(['country' => 'GH', 'code' => 'POST'])->delivery_minor);
        $this->checkout(['country' => 'GH', 'code' => 'POST', 'method' => ['zzone0' => 'way2']])->assertSessionHasErrors('code');
        $this->add($shirt);
        $this->assertSame(0, $this->order(['country' => 'GH', 'code' => ''])->delivery_minor);
        $this->assertSame(800000, $this->order(['country' => 'GH', 'code' => '', 'method' => ['zzone0' => 'way2']])->delivery_minor);
    }

    public function test_we_do_not_deliver_to_a_closed_zone(): void
    {
        $this->zone(['blocked' => true, 'methods' => []]);
        $this->zone(['name' => 'Closed state', 'countries' => [], 'states' => ['BO'], 'blocked' => true, 'methods' => []]);
        $this->add($this->shirt());
        $this->assertArrayNotHasKey('GH', Shop::countries());
        $this->checkout(['country' => 'GH'])->assertSessionHasErrors('country');
        $this->checkout(['region' => 'Borno'])->assertSessionHasErrors('region');
        $this->put('/cart', ['choices' => 1, 'country' => 'NG', 'region' => 'Borno']);
        $this->get('/cart')->assertOk()->assertSee('We do not deliver there');
        $this->assertSame(0, ShopOrder::query()->count());
        $this->assertSame(200000, $this->order(['region' => 'Enugu'])->delivery_minor);
    }

    public function test_a_zone_alone_makes_the_shop_deliver_and_only_in_the_currencies_entered(): void
    {
        Setting::put('shop.delivery', []);
        $shirt = $this->shirt(['other_prices' => ['USD' => 2500]]);
        $this->assertSame(Product::SOON, $shirt->state());
        $this->zone(['methods' => [['id' => 'way1', 'name' => 'Example post', 'days' => null, 'free_from' => [], 'steps' => [['up_to' => null, 'prices' => ['USD' => 1200]]]]]]);
        $this->assertSame(Product::SOON, $shirt->refresh()->state(), 'dollars cannot be charged yet');
        Setting::put('membership.charge_usd', true);
        $this->assertSame(Product::ON_SITE, $shirt->refresh()->state());
        $this->assertSame(['GH'], array_keys(Shop::countries()));
        $this->get('/shop/example-shirt')->assertOk()->assertSee('Delivery to Example zone')->assertSee('$12');
        $this->add($shirt);
        $order = $this->order(['country' => 'GH']);
        $this->assertSame(['USD', 1200, 3700], [$order->currency, $order->delivery_minor, $order->amount_minor]);
    }

    /** @param  array<string, array<string, int>>  $ways  name => prices */
    private function lagos(array $ways): void
    {
        Setting::put('shop.zones', []);
        $this->zone(['name' => 'Lagos', 'countries' => [], 'states' => ['LA'], 'methods' => array_map(fn (string $name) => ['id' => strtolower($name), 'name' => $name, 'days' => null, 'free_from' => [], 'steps' => [['up_to' => null, 'prices' => $ways[$name]]]], array_keys($ways))]);
    }

    public function test_the_ticked_way_the_shown_price_and_the_charged_price_are_the_same(): void
    {
        Setting::put('membership.charge_usd', true);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000, 'USD' => 700]]);
        $this->add($this->shirt(['other_prices' => ['USD' => 2500]]));
        $lagos = ['country' => 'NG', 'region' => 'Lagos'];
        $cases = [
            'the first way only in dollars' => [['Alpha' => ['USD' => 111], 'Bravo' => ['USD' => 222, 'NGN' => 33300], 'Charlie' => ['USD' => 444, 'NGN' => 55500]], 'Bravo'],
            'the first way only in naira' => [['Alpha' => ['NGN' => 11100], 'Bravo' => ['USD' => 222, 'NGN' => 33300], 'Charlie' => ['USD' => 444, 'NGN' => 55500]], 'Bravo'],
            'no way in both' => [['Alpha' => ['USD' => 111], 'Delta' => ['USD' => 999], 'Bravo' => ['NGN' => 33300], 'Echo' => ['NGN' => 77700]], null],
        ];
        foreach ($cases as $name => [$ways, $ticked]) {
            $this->lagos($ways);
            // Chosen earlier, when it was offered; it must not count unseen.
            $this->put('/cart', ['choices' => 1, 'method' => ['zzone0' => $ticked === null ? 'delta' : 'alpha']] + $lagos)->assertSessionHasNoErrors();
            $page = $this->get('/cart')->assertOk();
            $radio = preg_match('/value="(\w+)" data-choice\s+checked/', $page->getContent(), $m) === 1 ? $m[1] : null;
            $this->assertSame($ticked === null ? null : strtolower($ticked), $radio, $name);
            foreach (['USD', 'NGN'] as $currency) {
                $shown = $page->viewData('quotes')[$currency]['zzone0'];
                $to = $this->checkout(['currency' => $currency, 'region' => 'Lagos'] + ($radio === null ? [] : ['method' => ['zzone0' => $radio]]))->assertSessionHasNoErrors()->headers->get('Location');
                $this->assertSame(1, preg_match('/[0-9a-f]{8}-[0-9a-f-]{27}/', $to, $uuid));
                $order = ShopOrder::query()->where('uuid', $uuid[0])->sole();
                $this->assertSame([$currency, $shown->method, $shown->delivery, $shown->total()], [$order->currency, $order->delivery_method, $order->delivery_minor, $order->amount_minor], $name.', '.$currency);
                $this->assertSame($ways[$order->delivery_method][$currency], $order->delivery_minor);
            }
        }
        // The page of the product names the same price as the cart.
        $this->lagos($cases['the first way only in dollars'][0]);
        $this->get('/shop/example-shirt')->assertSee('$2.22')->assertDontSee('$1.11');
    }

    public function test_an_extra_way_priced_in_one_currency_only_does_not_count_unseen(): void
    {
        Setting::put('membership.charge_usd', true);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000, 'USD' => 700]]);
        Setting::put('shop.methods', [['id' => 'fast', 'zone' => 'home', 'name' => 'Example rider', 'days' => null, 'prices' => ['NGN' => 500000]]]);
        $this->add($this->shirt(['other_prices' => ['USD' => 2500]]));
        $this->put('/cart', ['choices' => 1, 'method' => ['home' => 'fast']])->assertSessionHasNoErrors();
        $page = $this->get('/cart')->assertDontSee('Example rider');
        $this->assertSame([200000, null], [$page->viewData('quotes')['NGN']['home']->delivery, $page->viewData('quotes')['NGN']['home']->method]);
        $this->assertSame(200000, $this->order()->delivery_minor);
        $this->checkout(['method' => ['home' => 'fast']])->assertSessionHasErrors('method');
    }

    public function test_a_closed_zone_that_kept_its_prices_is_not_offered(): void
    {
        $this->zone(['blocked' => true]);
        $this->assertFalse(Shop::delivers('zzone0'));
        $this->assertArrayNotHasKey('GH', Shop::countries());
        $this->add($this->shirt());
        $this->assertArrayNotHasKey('GH', $this->get('/cart')->assertOk()->viewData('countries'));
        $this->checkout(['country' => 'GH'])->assertSessionHasErrors('country');
        Setting::put('shop.delivery', []);
        $this->assertFalse(Shop::delivers());
    }

    public function test_a_checkout_with_lists_in_place_of_words_is_refused_and_does_not_break(): void
    {
        $this->add($this->shirt());
        foreach (['collect', 'method', 'country', 'region', 'currency', 'code'] as $field) {
            $this->assertSame(302, $this->checkout([$field => ['x' => ['y']]])->assertSessionHasErrors()->getStatusCode(), $field);
        }
        $this->put('/cart', ['collect' => ['x']])->assertSessionHasErrors('collect');
        $this->assertSame(0, ShopOrder::query()->count());
    }

    public function test_the_form_refuses_what_could_mean_two_prices(): void
    {
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->post(route('admin.shop.delivery.zone.store'), $this->form())->assertSessionHasNoErrors();
        $id = Setting::get('shop.zones')[0]['id'];
        $this->signIn($owner)->post(route('admin.shop.delivery.zone.store'), $this->form(['name' => 'Twice']))->assertSessionHasErrors('countries');
        $this->signIn($owner)->post(route('admin.shop.delivery.zone.store'), $this->form(['name' => 'Mixed', 'countries' => ['NG', 'DE']]))->assertSessionHasErrors('countries');
        $this->signIn($owner)->post(route('admin.shop.delivery.zone.store'), $this->form(['name' => 'Mixed', 'countries' => ['DE'], 'states' => ['LA']]))->assertSessionHasErrors('countries');
        $this->signIn($owner)->post(route('admin.shop.delivery.zone.store'), $this->form(['name' => 'Nowhere', 'countries' => []]))->assertSessionHasErrors('countries');
        $this->signIn($owner)->post(route('admin.shop.delivery.zone.store'), $this->form(['name' => 'Odd', 'countries' => ['DE'], 'methods' => [['name' => 'X', 'steps' => [['up_to' => 'heavy', 'prices' => ['NGN' => '1']]]]]]))->assertSessionHasErrors();
        $this->signIn($owner)->post(route('admin.shop.delivery.zone.store'), $this->form(['name' => 'Same', 'countries' => ['DE'], 'methods' => [['name' => 'X', 'steps' => [['up_to' => '1', 'prices' => ['NGN' => '1']], ['up_to' => '1', 'prices' => ['NGN' => '2']]]]]]))->assertSessionHasErrors();
        $this->signIn($owner)->post(route('admin.shop.delivery.zone.store'), $this->form(['name' => 'Free text', 'countries' => ['DE'], 'methods' => [['name' => 'X', 'steps' => [['up_to' => '', 'prices' => ['NGN' => '']]]]]]))->assertSessionHasErrors();
        $this->assertCount(1, Setting::get('shop.zones'));
        $this->signIn($owner)->put(route('admin.shop.delivery.zone.update', $id), $this->form(['name' => 'Ghana and Togo', 'countries' => ['GH', 'TG']]))->assertSessionHasNoErrors();
        $this->assertSame(['GH', 'TG'], Setting::get('shop.zones')[0]['countries']);
        $this->signIn($owner)->delete(route('admin.shop.delivery.zone.destroy', $id))->assertSessionHasNoErrors();
        $this->assertSame([], Setting::get('shop.zones'));
        $this->signIn($owner)->get(route('admin.shop.delivery.zone', $id))->assertNotFound();
        $this->signIn($this->staff('store_manager'))->get(route('admin.shop.delivery'))->assertForbidden();
        $this->signIn($this->staff('store_manager'))->post(route('admin.shop.delivery.zone.store'), $this->form())->assertForbidden();
        $this->signIn($this->staff('store_manager'))->put(route('admin.shop.delivery.update'), [])->assertForbidden();
    }

    public function test_switched_off_every_zone_has_the_usual_price_again(): void
    {
        $this->zone();
        $this->add($this->shirt());
        $this->assertSame(500000, $this->order(['country' => 'GH'])->delivery_minor);
        Setting::put(ShopSwitch::Zones->key(), false);
        $this->assertSame(900000, $this->order(['country' => 'GH'])->delivery_minor);
    }

    public function test_a_buyer_collects_the_order_and_gives_no_address(): void
    {
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->put(route('admin.shop.delivery.update'), ['pickups' => [['name' => 'Example desk', 'country' => 'NG', 'address' => "2 Example Road\nEnugu", 'hours' => 'Example hours', 'prices' => ['NGN' => '0']], ['name' => '']]])->assertSessionHasNoErrors();
        $point = Setting::get('shop.pickups')[0];
        $this->signIn($owner)->get(route('admin.shop.delivery'))->assertSee('Example desk');
        auth()->logout();
        $this->add($this->shirt());
        $this->get('/cart')->assertSee('Example desk')->assertSee('id="co-street"', false);
        $this->put('/cart', ['collect' => 'p'.$point['id']])->assertSessionHasNoErrors();
        $this->get('/cart')->assertSee('2 Example Road')->assertSee('Example hours')->assertDontSee('id="co-street"', false)->assertDontSee('id="co-country"', false)->assertSee('name="collect" value="p'.$point['id'].'"', false);
        $this->post('/cart/checkout', ['currency' => 'NGN', 'email' => 'ada@example.com', 'name' => 'Ada Obi', 'phone' => '+234 800', 'collect' => 'p'.$point['id']])->assertSessionHasNoErrors();
        $order = ShopOrder::query()->sole();
        $this->assertSame([0, 1000000, true, 'Collect it: Example desk'], [$order->delivery_minor, $order->amount_minor, $order->needs_delivery, $order->delivery_method]);
        $this->assertSame(['name' => 'Example desk', 'address' => "2 Example Road\nEnugu", 'hours' => 'Example hours'], $order->pickup);
        $this->assertSame('', $order->delivery['street']);
        $this->get('/shop/order/'.$order->uuid)->assertOk()->assertSee('2 Example Road')->assertSee('Example hours');
        $this->signIn($owner)->get(route('admin.shop.order', $order))->assertOk()->assertSee('Example desk');
        auth()->logout();
        // Back to an address, and a place that is gone.
        $this->put('/cart', ['collect' => 'home']);
        $this->get('/cart')->assertSee('id="co-street"', false);
        $this->put('/cart', ['collect' => 'p'.$point['id']]);
        Setting::put('shop.pickups', []);
        $this->get('/cart')->assertSee('id="co-street"', false);
        $this->put('/cart', ['collect' => 'pnothing'])->assertSessionHasErrors('collect');
    }

    public function test_a_collecting_point_alone_opens_the_shop_and_a_price_is_needed(): void
    {
        Setting::put('shop.delivery', []);
        $shirt = $this->shirt();
        Setting::put('shop.pickups', [['id' => 'desk', 'name' => 'Example desk', 'country' => 'NG', 'address' => 'Example', 'hours' => null, 'prices' => []]]);
        $this->assertSame(Product::SOON, $shirt->state());
        Setting::put('shop.pickups', [['id' => 'desk', 'name' => 'Example desk', 'country' => 'NG', 'address' => 'Example', 'hours' => null, 'prices' => ['NGN' => 5000]]]);
        $this->assertSame(Product::ON_SITE, $shirt->state());
        $this->add($shirt);
        // Nothing is sent, so the cart opens on collecting.
        $this->get('/cart')->assertOk()->assertDontSee('id="co-street"', false)->assertSee('₦10,050');
        Setting::put(ShopSwitch::Pickups->key(), false);
        $this->assertSame(Product::SOON, $shirt->refresh()->state());
    }

    public function test_without_javascript_a_buyer_who_collects_can_still_see_the_new_total(): void
    {
        Setting::put('shop.pickups', [['id' => 'one', 'name' => 'Example Hall', 'address' => '2 Example Road', 'hours' => null, 'country' => 'NG', 'prices' => ['NGN' => 0]]]);
        $this->add($this->shirt());
        $at = array_key_first(\App\Services\Shop\Shipping\Zones::points());
        $this->assertNotNull($at);
        $this->put('/cart', ['collect' => $at])->assertSessionHasNoErrors();
        $this->put('/cart', ['choices' => '1', 'collect' => $at, 'wrap' => '1'])->assertSessionHasNoErrors();
        $choices = session()->get('shop.choices');
        $this->assertSame([$at, true], [$choices['collect'], $choices['wrap']]);
    }
}
