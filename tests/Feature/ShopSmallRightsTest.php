<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\ReaderCode;
use App\Models\NewsletterSubscriber;
use App\Models\Product;
use App\Models\ShopOrder;
use App\Services\Shop\ShopCheckout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** What the security review of the finished shop found. All data here is example data. */
class ShopSmallRightsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function order(): ShopOrder
    {
        $shirt = Product::query()->create(['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'price_minor' => 1000000, 'currency' => 'NGN', 'options' => ['M' => 10], 'published' => true]);
        $order = ShopOrder::query()->forceCreate(['uuid' => (string) \Str::uuid(), 'provider' => 'paystack', 'email_hash' => str_repeat('a', 64), 'email' => 'ada@example.com', 'currency' => 'NGN', 'amount_minor' => 1200000, 'items_minor' => 1000000, 'delivery_minor' => 200000,
            'needs_delivery' => true, 'delivery' => ['name' => 'Ada Obi', 'country' => 'NG', 'street' => '1 Example Street', 'city' => 'Enugu', 'region' => '', 'postcode' => '', 'phone' => '+234 800']]);
        $order->items()->create(['product_id' => $shirt->id, 'name' => $shirt->name, 'option' => 'M', 'quantity' => 1, 'unit_minor' => 1000000]);
        app(ShopCheckout::class)->markPaid($order, 'nms-'.$order->uuid);

        return $order->refresh();
    }

    public function test_an_account_that_only_reads_changes_nothing_on_an_order(): void
    {
        $order = $this->order();
        $all = route('admin.shop.orders.together');
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.order.tag', $order), ['tag' => 'look twice'])->assertSessionHasNoErrors();
        $this->signIn($this->staff(Role::Auditor));
        $this->post(route('admin.shop.order.tag', $order), ['tag' => 'refunded'])->assertForbidden();
        $this->delete(route('admin.shop.order.untag', $order), ['tag' => 'look twice'])->assertForbidden();
        $this->post(route('admin.shop.order.assign', $order), ['user' => ''])->assertForbidden();
        $this->post(route('admin.shop.order.prints', $order))->assertForbidden();
        foreach (['tag', 'untag', 'assign'] as $do) {
            $this->post($all, ['do' => $do, 'tag' => 'refunded', 'orders' => [$order->id]])->assertForbidden();
        }
        $this->assertSame(['look twice'], DB::table('shop_order_tags')->pluck('tag')->all());

        // Reading stays: the tag, the list and the packing list, without buttons that would only say no.
        $this->post($all, ['do' => 'pick', 'orders' => [$order->id]])->assertRedirect(route('admin.shop.orders.pick', ['orders' => $order->id]));
        $this->get(route('admin.shop.order', $order))->assertOk()->assertSee('look twice')->assertDontSee('New tag')->assertDontSee('Take the tag');
        $this->get(route('admin.shop.orders'))->assertOk()->assertSee('Packing list for all of them')->assertDontSee('Add the tag')->assertDontSee('Give them to this colleague');
    }

    public function test_everybody_who_works_on_orders_still_marks_them(): void
    {
        $order = $this->order();
        foreach ([Role::StoreManager, Role::WarehouseManager, Role::ProductionManager, Role::CustomerSupport, Role::FinanceManager] as $role) {
            $this->signIn($this->staff($role))->post(route('admin.shop.order.tag', $order), ['tag' => $role->value])->assertRedirect();
            $this->get(route('admin.shop.order', $order))->assertSee('New tag');
        }
        $this->assertSame(5, DB::table('shop_order_tags')->count());
    }

    private function ask(string $ip, string $address = 'reader@example.com'): \Illuminate\Testing\TestResponse
    {
        $this->flushSession();

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/reader/code', ['address' => $address]);
    }

    public function test_a_stranger_cannot_keep_somebody_from_signing_in(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->ask('198.51.100.7');
            $this->travel(61)->seconds();
        }
        Mail::assertSent(ReaderCode::class, 5); // the stranger's sixth is refused
        $this->ask('198.51.100.7');
        $this->ask('203.0.113.9')->assertSessionHasNoErrors(); // the reader asks at the same moment, from their own place
        Mail::assertSent(ReaderCode::class, 6);
        $this->ask('203.0.113.9')->assertSessionHasErrors('address', null, 'reader');
    }

    public function test_one_address_never_gets_more_than_twenty_codes_an_hour_from_everybody_together(): void
    {
        for ($i = 1; $i <= 22; $i++) {
            $this->ask('203.0.113.'.$i);
        }
        Mail::assertSent(ReaderCode::class, 20);
        $this->travel(61)->minutes();
        $this->ask('203.0.113.99')->assertSessionHasNoErrors();
    }

    public function test_an_email_address_is_never_a_formula_in_the_list_of_subscribers(): void
    {
        NewsletterSubscriber::query()->forceCreate(['email' => '=1+1|x@example.com', 'status' => 'confirmed', 'confirmed_at' => now(), 'source' => 'site', 'consent_text' => 'x']);
        $list = $this->signIn($this->staff(Role::Owner))->get(route('admin.newsletter.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString("'=1+1|x@example.com", $list);
    }
}
