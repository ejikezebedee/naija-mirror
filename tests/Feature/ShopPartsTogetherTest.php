<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Logging\WithoutAddresses;
use App\Mail\ShopRuleNotice;
use App\Models\Media;
use App\Models\Product;
use App\Models\ProductRecall;
use App\Models\Setting;
use App\Models\ShopContent;
use App\Models\ShopOrder;
use App\Models\ShopRule;
use App\Models\ShopRuleRun;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Services\ContentCache;
use App\Services\Shop\OrderDesk;
use App\Services\Shop\OrderList;
use App\Services\Shop\ProductListing;
use App\Services\Shop\ShopFigures;
use App\Services\Shop\Wholesale\Companies;
use App\Support\ShopSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\TakesReturns;
use Tests\TestCase;

/** Parts of the shop that were built apart, where one has to know what the other did. */
class ShopPartsTogetherTest extends TestCase
{
    use RefreshDatabase, TakesReturns;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function photographed(): Product
    {
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000, 'USD' => 500], 'abroad' => ['NGN' => 900000, 'USD' => 900]]);
        $photo = Media::query()->create(['sha256' => hash('sha256', 'example'), 'uuid' => (string) Str::uuid(), 'status' => 'approved', 'original_name' => 'example.jpg', 'mime' => 'image/jpeg', 'size' => 1, 'width' => 900, 'height' => 900,
            'alt' => 'Example', 'credit' => 'Own', 'license' => 'Own', 'scan_status' => 'clean', 'variants' => [['format' => 'jpeg', 'width' => 900, 'height' => 900, 'path' => 'media/example/900.jpg']], 'uploaded_by' => $this->staff(Role::Owner)->id]);

        return $this->shirt(['media_id' => $photo->id, 'summary' => 'Example text', 'other_prices' => ['NGN' => 1000000]]);
    }

    /** @param  array<string, mixed>  $with */
    private function recall(Product $shirt, bool $stop, array $with = []): ProductRecall
    {
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.recalls.store'), ['product_id' => $shirt->id, 'kind' => 'recall'])->assertSessionHasNoErrors();
        $recall = ProductRecall::query()->latest('id')->firstOrFail();
        $this->put(route('admin.shop.recalls.update', $recall), $with + $this->notice())->assertSessionHasNoErrors();
        $this->post(route('admin.shop.recalls.publish', $recall), ['sure' => '1'] + ($stop ? ['stop' => '1'] : []))->assertSessionHasNoErrors();

        return $recall->refresh();
    }

    /** @return array<string, mixed> */
    private function notice(): array
    {
        return ['kind' => 'recall', 'identifier' => 'TS-1', 'hazard' => 'The print can burn your skin.', 'hazard_de' => 'Der Druck kann die Haut verbrennen.', 'todo' => 'Stop wearing it and write to us.', 'todo_de' => 'Nicht mehr tragen und uns schreiben.',
            'remedies' => ['replace', 'refund'], 'phone' => '+49 800 000000'];
    }

    public function test_orders_with_a_recalled_product_wait_until_somebody_decides(): void
    {
        $shirt = $this->shirt();
        [$waits, $other] = [$this->bought($shirt, ['M' => 1]), $this->bought($this->shirt(['slug' => 'other', 'name' => 'Other shirt']), ['M' => 1])];
        $gone = $this->delivered($this->bought($shirt, ['M' => 1]));

        $this->recall($shirt, true);

        $this->assertSame(['recall', null, null], [$waits->refresh()->held_reason, $other->refresh()->held_reason, $gone->refresh()->held_reason]);
        $this->get(route('admin.shop.order', $waits))->assertSee('There is a safety recall for something in it')->assertSee('A safety notice is about something in this order');
        $this->post(route('admin.shop.order.sent', $waits), []);
        $this->assertNull($waits->refresh()->sent_at, 'it does not leave by itself');
        $this->post(route('admin.shop.order.release', $waits))->assertSessionHasNoErrors();
        $this->post(route('admin.shop.order.sent', $waits), []);
        $this->assertNotNull($waits->refresh()->sent_at, 'a person may decide to send it, for example a new and safe one');
    }

    public function test_a_wider_recall_stops_only_the_orders_it_adds(): void
    {
        $shirt = $this->shirt();
        [$m, $l] = [$this->bought($shirt, ['M' => 1]), $this->bought($shirt, ['L' => 1])];
        $recall = $this->recall($shirt, false, ['sizes' => ['M']]);
        $this->assertSame(['recall', null], [$m->refresh()->held_reason, $l->refresh()->held_reason]);
        $this->post(route('admin.shop.order.release', $m));

        $this->put(route('admin.shop.recalls.update', $recall), $this->notice())->assertSessionHasNoErrors();

        $this->assertSame([null, 'recall'], [$m->refresh()->held_reason, $l->refresh()->held_reason]);
    }

    public function test_a_recalled_product_is_not_put_back_on_sale_in_passing(): void
    {
        $shirt = $this->photographed();
        $recall = $this->recall($shirt, true);
        foreach ([['do' => 'show'], ['do' => 'appear', 'publish_at' => now()->addDay()->format('Y-m-d\TH:i')]] as $do) {
            $this->post(route('admin.shop.products.together'), ['products' => [$shirt->id]] + $do)->assertSessionHas('message', fn (string $said) => str_contains($said, 'safety'));
            $this->assertSame([false, null], [$shirt->refresh()->published, $shirt->publish_at]);
        }
        Product::query()->whereKey($shirt->id)->update(['publish_at' => now()->subMinute()]);
        $this->artisan('shop:publish-due');
        $this->assertFalse($shirt->refresh()->published);
        Product::query()->whereKey($shirt->id)->update(['publish_at' => null]);
        $this->put(route('admin.shop.update', $shirt), ['name' => $shirt->name, 'type' => 'clothing', 'prices' => ['USD' => '10'], 'sizes' => "M: 10\nL: 10", 'published' => '1'])->assertSessionHasNoErrors()->assertSessionHas('message', fn (string $said) => str_contains($said, 'safety notice'));
        $this->assertFalse($shirt->refresh()->published);
        // Only what was sold until yesterday is unsafe: the new ones may be sold.
        $recall->update(['sold_until' => now()->subDay()]);
        $this->post(route('admin.shop.products.together'), ['products' => [$shirt->id], 'do' => 'show']);
        $this->assertTrue($shirt->refresh()->published);
    }

    public function test_other_sites_never_get_a_recalled_product(): void
    {
        $shirt = $this->photographed();
        $sizes = fn (): array => array_column(ProductListing::lines(), 'id');
        $this->assertCount(2, $sizes());
        $recall = $this->recall($shirt, false, ['sizes' => ['M']]);
        $this->assertTrue($shirt->refresh()->published, 'the owner left it on sale');
        $this->assertSame(['NM-'.$shirt->id.'-L'], $sizes());
        $recall->update(['sizes' => null]);
        $this->assertSame([], $sizes());
        $this->assertStringContainsString('safety', (string) ProductListing::why($shirt, 'USD'));
        $recall->update(['status' => 'ended']);
        $this->assertCount(2, $sizes());
    }

    #[TestWith(['buyer', 'sent', false])]
    #[TestWith(['buyer', 'arrived', false])]
    #[TestWith(['shop', 'sent', false])]
    #[TestWith(['shop', 'arrived', true])]
    #[TestWith(['shop', 'cancelled', true])]
    public function test_the_packing_list_leaves_out_what_a_supplier_has(string $to, string $status, bool $here): void
    {
        Setting::put(ShopSwitch::Supply->key(), true);
        Setting::put(ShopSwitch::DirectSupply->key(), true);
        $order = $this->bought($this->shirt(), ['M' => 2]);
        $item = $order->items()->sole();
        $asked = SupplierOrder::query()->create(['order_id' => $order->id, 'supplier_id' => Supplier::query()->create(['name' => 'Example supplier'])->id, 'currency' => 'USD', 'delivery_minor' => 0]);
        $asked->forceFill(['ship_to' => $to, 'status' => $status])->save();
        $asked->lines()->create(['item_id' => $item->id, 'product_id' => $item->product_id, 'option' => 'M', 'name' => 'Example shirt', 'quantity' => 2, 'unit_minor' => 100]);

        $page = $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.orders.pick', ['orders' => $order->id]))->assertOk();

        $here ? $page->assertSee('Take from the shelf')->assertDontSee('with a supplier') : $page->assertDontSee('Take from the shelf')->assertSee('with a supplier');
    }

    public function test_an_order_on_hold_is_not_late(): void
    {
        Setting::put('shop.notify_email', 'office@example.com');
        ShopRule::query()->create(['name' => 'Example', 'event' => 'not_sent', 'options' => ['days' => 2], 'steps' => ['email'], 'is_on' => true, 'on_since' => now()]);
        $this->travel(1)->minutes();
        $order = $this->bought($this->shirt(), ['M' => 1]);
        app(OrderDesk::class)->hold($order, 'buyer', null);
        $this->travel(3)->days();

        $this->artisan('shop:rules');

        $this->assertSame(0, ShopRuleRun::query()->count());
        $this->assertSame([0, 0, 0], [app(ShopFigures::class)->todo()['toSend'], app(ShopFigures::class)->todo()['late'], OrderList::count('to-send')]);
        app(OrderDesk::class)->release($order, null);
        $this->artisan('shop:rules');
        $this->assertSame(1, ShopRuleRun::query()->count(), 'once it waits for a parcel again, it is late');
        $this->assertSame(1, app(ShopFigures::class)->todo()['toSend']);
    }

    public function test_an_order_given_back_is_no_longer_on_hold(): void
    {
        $order = $this->bought($this->shirt(), ['M' => 1]);
        app(OrderDesk::class)->hold($order, 'address', null);
        $order->refresh()->update(['status' => ShopOrder::REFUNDED]);
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.order', $order))->assertOk()->assertDontSee('<strong>On hold</strong>', false);
    }

    public function test_a_rule_turned_off_never_does_its_old_work_later(): void
    {
        $rule = ShopRule::query()->create(['name' => 'Example', 'event' => 'paid', 'options' => [], 'steps' => ['email'], 'is_on' => true, 'on_since' => now()]);
        $this->travel(1)->minutes();
        $this->bought($this->shirt(), ['M' => 1]);
        $this->artisan('shop:rules'); // no address yet, so it waits to try again
        $this->signIn($this->staff(Role::Owner))->put("/admin/shop/rules/{$rule->id}/switch", ['on' => 0]);
        $this->assertSame(ShopRuleRun::ENDED, ShopRuleRun::query()->sole()->state);
        Setting::put('shop.notify_email', 'office@example.com');
        $this->travel(60)->days();
        $this->put("/admin/shop/rules/{$rule->id}/switch", ['on' => 1]);
        $this->artisan('shop:rules');
        Mail::assertNotSent(ShopRuleNotice::class);
    }

    public function test_every_page_the_office_makes_can_be_opened(): void
    {
        $this->signIn($this->staff(Role::Owner));
        foreach (['Quick', 'Design', 'Review'] as $title) {
            $this->post(route('admin.shop.content.pages'), ['title' => $title])->assertSessionHasNoErrors();
        }
        foreach (ShopContent::query()->where('spot', 'like', 'page-%')->get() as $page) {
            $page->update(['content' => ['title' => 'Example page', 'blocks' => [['kind' => 'text', 'title' => 'Example', 'text' => 'Example words']]]]);
            $this->post(route('admin.shop.content.publish', $page->spot))->assertSessionHasNoErrors();
            app(ContentCache::class)->bump();
            $this->get('/shop/page/'.substr($page->spot, 5))->assertOk()->assertSee('Example page');
        }
        $this->assertSame(3, ShopContent::query()->whereNotNull('published_at')->distinct()->count('spot'));
    }

    public function test_the_taste_of_one_buyer_is_no_advice(): void
    {
        [$a, $b] = [$this->shirt(), $this->shirt(['slug' => 'other', 'name' => 'Other shirt'])];
        $both = function (string $email) use ($a, $b): void {
            $this->bought($a, ['M' => 1], ['email' => $email])->items()->create(['product_id' => $b->id, 'name' => $b->name, 'option' => 'M', 'quantity' => 1, 'unit_minor' => 1000]);
        };
        foreach (range(1, 4) as $_) {
            $both('ada@example.com');
        }
        $both('eve@example.com');
        $this->assertSame([], app(ShopFigures::class)->boughtWith($a->id));
        $both('obi@example.com');
        $this->assertSame([$b->id], app(ShopFigures::class)->boughtWith($a->id));
    }

    public function test_the_copy_of_my_data_has_all_that_is_kept_with_an_order(): void
    {
        $order = $this->bought($this->shirt(), ['M' => 1], ['language' => 'de', 'download_wish' => 'Example wish.', 'download_wish_at' => '2026-12-20 10:00:00']);
        $item = $order->items()->firstOrFail();
        $recall = ProductRecall::query()->create(['product_id' => $item->product_id, 'product_name' => 'Example shirt', 'kind' => 'recall', 'status' => 'published', 'published_at' => now()]);
        $recall->notices()->create(['order_id' => $order->id, 'status' => 'sent', 'sent_at' => '2026-12-21 10:00:00']);
        \App\Models\ShopFileRight::query()->create(['uuid' => (string) Str::uuid(), 'order_item_id' => $item->id, 'most' => 3, 'licence' => 'Example licence', 'tell' => true]);
        \App\Models\ShopFileDownload::query()->create(['order_item_id' => $item->id]);
        $copy = $this->withReader($order->email_hash)->get('/reader/data')->json('orders.0');
        $this->assertSame('de', $copy['language']);
        $this->assertSame(['words' => 'Example wish.', 'on' => '2026-12-20T10:00:00+00:00'], $copy['you_agreed_to_get_the_download_at_once']);
        $this->assertSame([['product' => 'Example shirt', 'kind' => 'recall', 'on' => '2026-12-21T10:00:00+00:00']], $copy['recalls_we_told_you_about']);
        $file = $copy['items'][0]['file'];
        $this->assertSame([3, 'Example licence', true], [$file['downloads_allowed'], $file['licence'], $file['email_about_new_versions']]);
        $this->assertCount(1, $file['downloaded']);
    }

    public function test_the_privacy_page_says_what_is_kept_about_companies_and_downloads(): void
    {
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        $this->shirt();
        $this->get('/privacy')->assertOk()->assertDontSee('If you buy for a company');
        Setting::put(Companies::WORDS, 'Example words for companies.');
        app(ContentCache::class)->bump();
        $this->get('/privacy')->assertSee('If you buy for a company')->assertSee('13 months after we said no');
        $this->get('/privacy')->assertSee('when you downloaded it');
    }

    /** The ways programs write the @ sign. */
    #[TestWith(['to=ada%2540example.com'])]
    #[TestWith(['{"to":"ada\u0040example.com"}'])]
    #[TestWith(['ada&#64;example.com'])]
    #[TestWith(['ada=40example.com'])]
    #[TestWith(['"ada obi"@example.com'])]
    #[TestWith(['{"to":"\"ada obi\"@example.com"}'])]
    #[TestWith(['to=ada%2Bobi%40example.com'])]
    #[TestWith(["o'ada@example.com"])]
    #[TestWith(["'ada@example.com'"])]
    public function test_no_way_to_write_an_address_reaches_the_log(string $text): void
    {
        $clean = WithoutAddresses::text('before '.$text.' after');
        $this->assertDoesNotMatchRegularExpression("/ada|obi|example|o'/", $clean);
        $this->assertStringStartsWith('before ', $clean);
        $this->assertStringEndsWith(' after', $clean);
    }

    public function test_the_log_keeps_what_is_no_address_and_stays_quick(): void
    {
        foreach (['class@anonymous in Example.php:12', 'width=40 of 100%', 'nm@8.4 "a" and "b"', "Access denied for user 'nm'@'localhost'"] as $text) {
            $this->assertSame($text, WithoutAddresses::text($text));
        }
        $start = microtime(true);
        foreach (['a', 'a.', '"a', '%', '&#', 'a@a.', '\\u', '=4'] as $piece) {
            WithoutAddresses::text(str_repeat($piece, 60000));
        }
        $this->assertLessThan(3, microtime(true) - $start);
    }
}
