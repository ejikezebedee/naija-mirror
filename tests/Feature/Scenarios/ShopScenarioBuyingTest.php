<?php

namespace Tests\Feature\Scenarios;

use App\Http\Middleware\KeepCart;
use App\Mail\ShopFileNews;
use App\Mail\ShopOrderAlert;
use App\Mail\ShopOrderSent;
use App\Mail\ShopReceipt;
use App\Models\ShopOrder;
use App\Models\StockHold;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\PlaysShop;
use Tests\TestCase;

/** Section 41, buying: each scenario from the first page to the books. SIMULATION: see Tests\Support\PlaysShop. */
class ShopScenarioBuyingTest extends TestCase
{
    use PlaysShop, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->opensShop();
    }

    public function test_e2e_001_a_guest_buys_a_t_shirt(): void
    {
        $shirt = $this->sellsShirt();
        $this->buyer()->get('/shop/example-shirt')->assertOk()->assertSee('Example shirt')->assertSee('₦9,000');
        $order = $this->buysNow($shirt, 'M', 2);
        $this->assertSame([1800000, 200000, 2000000, 'NGN', 'pending'], [$order->items_minor, $order->delivery_minor, $order->amount_minor, $order->currency, $order->status]);
        $this->assertSame(5, $this->left($shirt), 'nothing leaves the stock before it is paid');

        $this->pays($order);
        $this->assertSame(['paid', 3, 5], [$order->status, $this->left($shirt), $this->left($shirt, 'L')]);
        $this->assertMails(1, ShopReceipt::class, 'ada@example.com');
        $this->assertMails(1, ShopOrderAlert::class, 'office@example.org');
        $this->get('/shop/order/'.$order->uuid)->assertOk()->assertSee('Thank you')->assertSee('₦20,000')->assertDontSee(route('shop.pay', $order->uuid));
        $this->get('/cart')->assertSee('Your cart is empty');

        $this->hour();
        $this->assertSame(['invoice'], $this->papers($order));
        $this->assertSame(['delivery_income' => -200000, 'fees' => 14500, 'paystack' => 1985500, 'sales' => -1800000], $this->books());

        $this->office(\App\Enums\Role::WarehouseManager)->get(route('admin.shop.orders'))->assertOk()->assertSee($order->number());
        $this->post(route('admin.shop.order.sent', $order), ['tracking' => 'EX-1'])->assertSessionHasNoErrors();
        $this->assertMails(1, ShopOrderSent::class, 'ada@example.com');
        $this->buyer()->get('/shop/order/'.$order->uuid)->assertOk()->assertSee('EX-1');

        // The server looks at everything again and does nothing twice.
        $this->hour();
        $this->night();
        $this->assertSame([3, 1, ['invoice']], [$this->left($shirt), $order->shipments()->count(), $this->papers($order)]);
        $this->assertMails(1, ShopReceipt::class);
        $this->assertMails(1, ShopOrderSent::class);
        $this->assertSame(1985500, $this->books()['paystack']);
    }

    public function test_e2e_002_a_registered_customer_buys_a_product(): void
    {
        $shirt = $this->sellsShirt();
        $this->buyer()->signsIn();
        $order = $this->buysNow($shirt, 'L', 1, ['keep_address' => '1']);
        $this->pays($order);
        $this->hour();

        // The order and the address are in the account, on another device too, and for nobody else.
        $this->buyer('ada on her phone')->signsIn();
        $this->get('/reader')->assertOk()->assertSee('/shop/order/'.$order->uuid, false)->assertSee('1 Example Street');
        $this->puts($shirt, 'M')->assertSessionHasNoErrors();
        $this->get('/cart')->assertOk()->assertSee('1 Example Street');
        $this->buyer('eve')->signsIn('eve@example.com');
        $this->get('/reader')->assertOk()->assertDontSee($order->uuid)->assertDontSee('1 Example Street');

        $this->assertSame(['paid', 1100000, 4, 5], [$order->status, $order->amount_minor, $this->left($shirt, 'L'), $this->left($shirt)]);
        $this->assertSame([1, ['invoice'], 1085500], [ShopOrder::query()->count(), $this->papers($order), $this->books()['paystack']]);
        $this->assertMails(1, ShopReceipt::class, 'ada@example.com');
    }

    public function test_e2e_003_a_buyer_makes_a_design_and_buys_a_shirt_with_it(): void
    {
        $shirt = $this->sellsShirt();
        $this->opensStudio($shirt);
        $this->buyer()->get('/shop/example-shirt/design')->assertOk();
        $artwork = $this->approves($this->draws($shirt));
        $this->puts($shirt, 'M', 2, ['artwork' => $artwork])->assertSessionHasNoErrors();
        $this->get('/cart')->assertOk()->assertSee('Your own design')->assertSee('₦20,000');
        $this->orders()->assertSessionHasNoErrors();
        $order = ShopOrder::query()->sole();
        $item = $order->items()->sole();
        $this->assertSame([1000000, 2, 2200000], [$item->unit_minor, $item->quantity, $order->amount_minor], 'the shirt and one printed side, twice, and delivery');
        $this->assertFalse($item->artwork->hasPrints(), 'nothing is made for the printer before it is paid');

        $this->pays($order);
        $this->hour();
        $this->assertSame(['paid', 3, 2185500, ['invoice']], [$order->status, $this->left($shirt), $this->books()['paystack'], $this->papers($order)]);
        $this->assertTrue($item->artwork->refresh()->hasPrints());
        $this->get("/shop/order/{$order->uuid}/design/{$item->id}/front")->assertOk()->assertHeader('Content-Type', 'image/png');

        // The office gives it to production, and the printer's file is the design that was approved.
        $this->office()->post(route('admin.shop.order.production', $order), ['items' => [$item->id]])->assertSessionHasNoErrors();
        $job = \App\Models\ProductionJob::query()->sole();
        $this->assertSame([2, $item->artwork_id], [$job->quantity, $job->artwork_id]);
        $this->get(route('admin.shop.production.show', $job))->assertOk()->assertSee('60 × 80 mm');

        // What the buyer changes in the studio later does not change what was bought.
        $this->buyer()->draws($shirt, 'Other');
        $this->assertSame($artwork, $item->refresh()->artwork->uuid);
        $this->buyer('eve')->puts($shirt, 'M', 1, ['artwork' => $artwork])->assertSessionHasErrors('artwork');
    }

    /**
     * The buttons "Essential only" and "Accept analytics" work in the browser (public/assets/site.js), so pressing them is
     * not proven here: what is proven is that the shop never needs the answer, and that the server loads and sets nothing optional.
     */
    public function test_e2e_019_a_buyer_who_wants_only_what_is_necessary_can_buy_everything(): void
    {
        config(['services.ga4_measurement_id' => 'G-EXAMPLE1']);
        $shirt = $this->sellsShirt();
        $this->buyer();
        $order = null;
        $cookies = [];
        $visit = function (\Illuminate\Testing\TestResponse $page) use (&$cookies): \Illuminate\Testing\TestResponse {
            foreach ($page->headers->getCookies() as $cookie) {
                $cookies[$cookie->getName()] = true;
            }

            return $page;
        };
        $visit($this->get('/shop/example-shirt'))->assertOk()->assertSee('Essential only')->assertDontSee('<script src="https://', false)->assertDontSee('googletagmanager.com/gtag', false);
        $visit($this->puts($shirt, 'M'))->assertSessionHasNoErrors();
        $visit($this->get('/cart'))->assertOk()->assertSee('Essential only');
        $visit($this->orders())->assertSessionHasNoErrors();
        $order = ShopOrder::query()->sole();
        $visit($this->get('/shop/order/'.$order->uuid))->assertOk()->assertDontSee('googletagmanager.com/gtag', false);
        $this->pays($order);
        $visit($this->get('/shop/order/'.$order->uuid))->assertSee('Thank you');

        $this->assertSame(['paid', 4], [$order->status, $this->left($shirt)]);
        $this->assertMails(1, ShopReceipt::class, 'ada@example.com');
        // The sign-in of the visit, the protection of its forms, and the cart. The cookie page names each of them.
        $this->assertEqualsCanonicalizing([config('session.cookie'), 'XSRF-TOKEN', KeepCart::COOKIE], array_keys($cookies));
        $told = $this->get('/cookies')->assertOk();
        foreach (array_keys($cookies) as $name) {
            $told->assertSee($name);
        }
    }

    public function test_e2e_027_a_buyer_changes_the_country_of_the_parcel(): void
    {
        $shirt = $this->sellsShirt('M: 1');
        $this->buyer();
        $first = $this->buysNow($shirt, 'M');
        $this->assertSame(1100000, $first->amount_minor);
        $this->leaves($first);
        $this->assertSame([$first->id], StockHold::query()->pluck('order_id')->all());

        // Back from the payment page: the last shirt is still theirs, and the parcel goes to Germany now.
        $this->puts($shirt, 'M')->assertSessionHasNoErrors();
        $this->orders(['country' => 'DE', 'city' => 'Berlin', 'region' => '', 'postcode' => '10115'])->assertSessionHasNoErrors();
        $second = ShopOrder::query()->latest('id')->firstOrFail();
        $this->assertFalse($second->is($first));
        $this->assertSame([900000, 900000, 1800000, 'DE'], [$second->items_minor, $second->delivery_minor, $second->amount_minor, $second->delivery['country']]);
        $this->pays($second);
        $this->assertSame([], StockHold::query()->pluck('order_id')->all());
        $this->opens($first)->assertRedirect('/shop/order/'.$first->uuid)->assertSessionHas('payment');

        $this->hour();
        $this->assertSame(['pending', 'paid', 0], [$first->refresh()->status, $second->status, $this->left($shirt)]);
        $this->assertSame([['invoice'], []], [$this->papers($second), $this->papers($first)]);
        $this->assertSame(['delivery_income' => -900000, 'fees' => 14500, 'paystack' => 1785500, 'sales' => -900000], $this->books());
        $this->office()->get(route('admin.shop.order', $second))->assertOk()->assertSee('Germany')->assertSee('Berlin');
        $this->assertMails(1, ShopReceipt::class);

        // Where the shop does not deliver, nothing is ordered and nothing is charged.
        $book = $this->sellsShirt('M: 1', ['name' => 'Second shirt']);
        $this->buyer()->puts($book, 'M')->assertSessionHasNoErrors();
        $this->orders(['country' => 'XX'])->assertSessionHasErrors('country');
        $this->assertSame(2, ShopOrder::query()->count());
    }

    public function test_e2e_031_a_buyer_buys_a_digital_book(): void
    {
        $book = $this->sellsBook();
        $this->buyer()->puts($book)->assertSessionHasNoErrors();
        $this->orders(['downloads' => null])->assertSessionHasErrors('downloads');
        $this->assertSame(0, ShopOrder::query()->count(), 'nothing is sold to somebody who did not ask for the download at once');
        $order = $this->buysNow($book);
        $item = $order->items()->sole();
        $file = "/shop/download/{$order->uuid}/{$item->id}";
        $this->assertSame([300000, 0, null], [$order->amount_minor, $order->delivery_minor, $order->delivery]);
        $this->assertNotSame(200, $this->get($file)->getStatusCode(), 'not before it is paid');

        $this->pays($order);
        $this->get('/shop/order/'.$order->uuid)->assertOk()->assertSee($file, false);
        $this->assertSame('%PDF-1.4 first', $this->get($file)->assertOk()->streamedContent());
        $this->assertMails(1, ShopReceipt::class, 'ada@example.com');
        $this->hour();
        $this->assertSame([['receipt'], ['fees' => 14500, 'paystack' => 285500, 'sales' => -300000]], [$this->papers($order), $this->books()]);
        $this->office()->get(route('admin.shop.order', $order))->assertOk()->assertSee('Example book')->assertDontSee('Send the parcel');

        // The money goes back, and with it the right to the file.
        $this->refunds($order);
        $this->hour();
        $this->assertNotSame(200, $this->buyer()->get($file)->getStatusCode());
        $this->assertSame(['refunded', ['receipt', 'refund_note']], [$order->refresh()->status, $this->papers($order)]);
    }

    public function test_e2e_032_a_buyer_gets_the_new_version_of_a_book(): void
    {
        $book = $this->sellsBook();
        $this->put(route('admin.shop.files', $book), ['updates' => '1'])->assertSessionHasNoErrors();
        $orders = [];
        foreach (['ada', 'ben'] as $name) {
            $this->buyer($name);
            $orders[$name] = $this->pays($this->buysNow($book, null, 1, ['email' => $name.'@example.com']));
        }
        $item = $orders['ada']->items()->sole();
        $this->buyer()->post("/shop/order/{$orders['ada']->uuid}/files/{$item->id}/news", ['tell' => '1'])->assertSessionHasNoErrors();

        $this->office()->post(route('admin.shop.files.add', $book), ['file_token' => $this->uploads('book-2.pdf', '%PDF-1.4 second'), 'note' => 'One chapter is new.', 'tell' => '1'])->assertSessionHasNoErrors();
        $this->hour();
        $this->hour();
        // Ada asked for the news; Ben did not, and still gets the new file on his page.
        $this->assertMails(1, ShopFileNews::class, 'ada@example.com');
        $this->assertMails(1, ShopFileNews::class);
        foreach ($orders as $name => $order) {
            $at = "/shop/download/{$order->uuid}/{$order->items()->sole()->id}";
            $this->assertSame('%PDF-1.4 second', $this->buyer($name)->get($at)->assertOk()->streamedContent());
        }
        $this->get('/shop/order/'.$orders['ben']->uuid)->assertOk()->assertSee('One chapter is new.');
        $this->assertSame([2, 571000], [ShopOrder::query()->count(), $this->books()['paystack']], 'an update costs nothing');
        $this->assertCount(2, Storage::disk('local')->allFiles('shop-files'), 'the first file is kept for whoever may still need it');
    }

    public function test_e2e_033_the_cart_of_a_guest_joins_the_cart_of_the_account(): void
    {
        $shirt = $this->sellsShirt("S: 5\nM: 5\nL: 5");
        $this->buyer('ada at home')->signsIn();
        $this->puts($shirt, 'M', 1)->assertSessionHasNoErrors();
        $this->puts($shirt, 'S', 1)->assertSessionHasNoErrors();

        // On the phone she is a guest first. The same size counts once, with the larger number.
        $this->buyer('ada on her phone')->puts($shirt, 'M', 2)->assertSessionHasNoErrors();
        $this->puts($shirt, 'L', 1)->assertSessionHasNoErrors();
        $this->signsIn();
        $this->get('/cart')->assertOk()->assertSee('data-cart-count="4"', false);
        $this->orders()->assertSessionHasNoErrors();
        $order = ShopOrder::query()->sole();
        $this->assertEquals(['S' => 1, 'M' => 2, 'L' => 1], $order->items()->pluck('quantity', 'option')->all());
        $this->assertSame(3800000, $order->amount_minor);
        $this->pays($order);

        // At home nothing of it is offered again.
        $this->buyer('ada at home')->get('/cart')->assertOk()->assertSee('Your cart is empty');
        $this->buyer('eve')->get('/cart')->assertSee('Your cart is empty');
        $this->hour();
        $this->assertSame([4, 3, 4, 3785500], [$this->left($shirt, 'S'), $this->left($shirt), $this->left($shirt, 'L'), $this->books()['paystack']]);
        $this->assertMails(1, ShopReceipt::class, 'ada@example.com');
    }
}
