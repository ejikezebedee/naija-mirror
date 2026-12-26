<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Models\ShopTicket;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Services\Shop\OrderDesk;
use App\Services\Shop\ShopCheckout;
use App\Support\ShopSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** The page that says what the shop needs today. Every number is counted from what is there. All data here is example data. */
class ShopTodayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
    }

    private function shirt(array $with = []): Product
    {
        return Product::query()->create($with + ['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'price_minor' => 1000000, 'currency' => 'NGN', 'options' => ['M' => 100], 'published' => true]);
    }

    private function order(Product $shirt, array $with = []): ShopOrder
    {
        $order = ShopOrder::query()->forceCreate($with + ['uuid' => (string) \Str::uuid(), 'provider' => 'paystack', 'email_hash' => str_repeat('a', 64), 'email' => 'ada@example.com', 'currency' => 'NGN', 'amount_minor' => 1200000, 'items_minor' => 1000000, 'delivery_minor' => 200000,
            'needs_delivery' => true, 'delivery' => ['name' => 'Ada Obi', 'country' => 'NG', 'street' => '1 Example Street', 'city' => 'Enugu', 'region' => '', 'postcode' => '', 'phone' => '+234 800']]);
        $order->items()->create(['product_id' => $shirt->id, 'name' => $shirt->name, 'option' => 'M', 'quantity' => 1, 'unit_minor' => 1000000]);
        app(ShopCheckout::class)->markPaid($order, 'nms-'.$order->uuid);

        return $order->refresh();
    }

    public function test_an_empty_shop_says_so_and_shows_no_numbers_it_does_not_have(): void
    {
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.today'))->assertOk()->assertSee('Nothing waits for you.')->assertDontSee('₦')->assertSee('Nothing sold yet today');
    }

    public function test_it_counts_what_waits(): void
    {
        $shirt = $this->shirt();
        [$a, $b, $c] = [$this->order($shirt), $this->order($shirt), $this->order($shirt)];
        $a->update(['paid_at' => now()->subDays(6)]);
        app(OrderDesk::class)->hold($b, 'address', null);
        $practice = $this->order($shirt, ['provider' => 'practice']);
        app(ShopCheckout::class)->markSent($practice, null);
        ProductReview::query()->create(['product_id' => $shirt->id, 'order_id' => $a->id, 'email_hash' => str_repeat('a', 64), 'name' => 'Ada', 'stars' => 5, 'text' => 'Example words']);
        SupplierOrder::query()->create(['order_id' => $c->id, 'supplier_id' => Supplier::query()->create(['name' => 'Example Prints'])->id, 'currency' => 'NGN']);
        $this->shirt(['name' => 'Coming shirt', 'slug' => 'coming', 'published' => false, 'publish_at' => now()->addDays(2)]);
        $this->shirt(['name' => 'Bare shirt', 'slug' => 'bare', 'price_minor' => null]);

        $page = $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.today'))->assertOk();
        foreach (['2 parcels to send', '1 of them waits longer than 3 days', '1 order on hold', '1 review to read', '1 supplier order waits for a yes', 'Coming shirt', 'cannot be bought yet'] as $words) {
            $page->assertSee($words);
        }
        // Two sales today: the practice order moved no money, and one was paid six days ago.
        $page->assertSee('₦24,000')->assertSee('₦36,000')->assertDontSee('₦48,000');
        $page->assertSee(route('admin.shop.orders', ['show' => 'held']));
    }

    public function test_everybody_sees_only_what_they_work_on(): void
    {
        $shirt = $this->shirt();
        $order = $this->order($shirt);
        ShopTicket::query()->create(['number' => 'M-EXAMPLE', 'uuid' => (string) \Str::uuid(), 'order_id' => $order->id, 'email_hash' => str_repeat('a', 64), 'email' => 'ada@example.com', 'subject' => 'Example question', 'source' => 'order', 'opened_at' => now(), 'status' => 'new', 'priority' => 'normal', 'last_message_at' => now()]);
        $this->signIn($this->staff(Role::WarehouseManager))->get(route('admin.shop.today'))->assertOk()->assertSee('1 parcel to send')->assertDontSee('₦')->assertDontSee('message');
        $this->signIn($this->staff(Role::CustomerSupport))->get(route('admin.shop.today'))->assertOk()->assertSee('1 message waits for an answer')->assertDontSee('ada@example.com')->assertDontSee('What colleagues did');
        app(\App\Services\AuditLogger::class)->record('shop.order_sent', $order);
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.today'))->assertSee('What colleagues did')->assertSee('Order sent');
        $this->signIn($this->staff(Role::Author))->get(route('admin.shop.today'))->assertForbidden();
        $this->signIn($this->staff(Role::ProductManager))->get(route('admin.shop.today'))->assertOk()->assertDontSee('to send');
    }

    public function test_it_can_be_switched_off(): void
    {
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop'))->assertSee(route('admin.shop.today'));
        Setting::put(ShopSwitch::Today->key(), false);
        $this->get(route('admin.shop.today'))->assertNotFound();
        $this->get(route('admin.shop'))->assertOk()->assertDontSee(route('admin.shop.today'));
    }
}
