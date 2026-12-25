<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AffiliateCommission;
use App\Models\AffiliatePayout;
use App\Models\Product;
use App\Models\ProductCollection;
use App\Models\ProductReview;
use App\Models\Setting;
use App\Models\ShopDiscount;
use App\Models\ShopOrder;
use App\Models\ShopPartner;
use App\Services\Comments\CommentGuard;
use App\Services\Shop\Loyalty;
use App\Services\Shop\Partners;
use App\Services\Shop\Rewards;
use App\Services\Shop\ShopCheckout;
use App\Services\Shop\Totals;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Support\BeforeMilestone16;
use Tests\TestCase;

/** What an independent review of milestone 16 found: ways to get points, discounts and rewards twice. All numbers are examples. */
class ShopRewardsSafetyTest extends TestCase
{
    use RefreshDatabase;

    /** What the pretended Paystack says about a payment that did not succeed. */
    private string $state = 'abandoned';

    private bool $opens = true;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 900000]]);
        Http::preventStrayRequests();
        Http::fake(['api.paystack.co/transaction/initialize' => fn () => $this->opens ? Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/abc', 'access_code' => 'abc', 'reference' => 'x']]) : Http::response(['status' => false], 500),
            'api.paystack.co/transaction/verify/*' => fn ($request) => Http::response(['status' => true, 'data' => ['status' => $this->state, 'reference' => basename($request->url()), 'amount' => 1, 'currency' => 'NGN']])]);
    }

    private function product(string $slug = 'example-shirt', array $with = []): Product
    {
        return Product::query()->create($with + ['name' => 'Example '.$slug, 'slug' => $slug, 'type' => 'clothing', 'price_minor' => 1000000, 'currency' => 'NGN', 'options' => ['M' => 9, 'L' => 9], 'published' => true]);
    }

    private function discount(array $with = []): ShopDiscount
    {
        return ShopDiscount::query()->create($with + ['name' => 'Example discount', 'code' => 'EXAMPLE10', 'kind' => 'percent', 'percent' => 10, 'active' => true])->refresh();
    }

    private function add(Product $product): void
    {
        $this->post('/cart', ['product' => $product->id, 'option' => 'M', 'quantity' => 1])->assertSessionHasNoErrors();
    }

    private function checkout(array $with = []): TestResponse
    {
        return $this->post('/cart/checkout', $with + ['currency' => 'NGN', 'email' => 'ada@example.com', 'name' => 'Ada Obi', 'country' => 'NG', 'street' => '1 Example Street', 'city' => 'Enugu', 'phone' => '+234 800 000 0000']);
    }

    private function buy(string $slug, array $with = []): ShopOrder
    {
        $this->add(Product::query()->where('slug', $slug)->first() ?? $this->product($slug));
        $this->checkout($with)->assertSessionHasNoErrors();

        return ShopOrder::query()->latest('id')->firstOrFail();
    }

    private function opened(ShopOrder $order): ShopOrder
    {
        $this->pay($order)->assertRedirect('https://checkout.paystack.com/abc');

        return $order->refresh();
    }

    private function refused(ShopOrder $order, string $why): void
    {
        $this->pay($order)->assertRedirect(route('shop.order', $order->uuid))->assertSessionHas('payment', fn (string $said) => str_contains($said, $why));
    }

    private function pay(ShopOrder $order): TestResponse
    {
        return $this->get('/shop/pay/'.$order->uuid);
    }

    private function paid(ShopOrder $order): ShopOrder
    {
        app(ShopCheckout::class)->markPaid($order, 'nms-'.$order->uuid);

        return $order->refresh();
    }

    private function hash(string $email = 'ada@example.com'): string
    {
        return app(CommentGuard::class)->emailHash($email);
    }

    private function reader(string $email = 'ada@example.com'): static
    {
        return $this->withReader($this->hash($email));
    }

    /** One point for each 1,000 naira; one point pays 50 naira. The customer has 100. */
    private function points(): void
    {
        Setting::put('shop.loyalty', ['every' => ['NGN' => 100000], 'worth' => ['NGN' => 5000], 'least' => null, 'months' => null, 'since' => null]);
        $this->reader();
        DB::table('reader_profiles')->insertOrIgnore(['email_hash' => $this->hash(), 'created_at' => now()]);
        Loyalty::write($this->hash(), 'changed', 100);
    }

    private function affiliate(array $rules = [], string $email = 'partner@example.com'): ShopPartner
    {
        Setting::put('shop.affiliate', $rules + ['rate' => 1000, 'days' => 14, 'least' => [], 'discount' => null, 'terms' => null]);

        return ShopPartner::query()->create(['kind' => 'affiliate', 'email_hash' => $this->hash($email), 'email' => $email, 'name' => 'Example partner', 'code' => 'P-ABCDEF', 'status' => ShopPartner::ACTIVE]);
    }

    private function friend(string $email = 'ada@example.com'): ShopPartner
    {
        Setting::put('shop.friends', ['points' => 50, 'discount' => null]);

        return Partners::invite($this->hash($email));
    }

    public function test_the_same_points_never_pay_for_two_orders(): void
    {
        $this->points();
        $one = $this->opened($this->buy('one', ['points' => 1]));
        $this->assertSame([100, 0], [$one->points_used, Loyalty::balance($this->hash())], 'they leave the book when the payment page opens');
        $this->opened($this->buy('two'));
        $this->assertSame(0, Loyalty::available($this->hash()), 'another order does not free them');
        $this->add($this->product('three'));
        $this->checkout(['points' => 1])->assertSessionHasErrors('points');
        $this->travel(31)->minutes();
        $this->checkout(['points' => 1])->assertSessionHasErrors('points');
        $this->travel(3)->days();
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        $this->assertSame(0, Loyalty::available($this->hash()), 'time does not free them, and a page left open can still be paid');
        $this->paid($one);
        $this->assertSame([-100, false], [(int) DB::table('loyalty_entries')->where('order_id', $one->id)->where('kind', 'used')->sum('points'), (bool) $one->points_short]);
        $this->assertSame(1, DB::table('loyalty_entries')->where('order_id', $one->id)->where('kind', 'used')->count());
    }

    public function test_points_come_back_when_paystack_says_the_payment_cannot_succeed(): void
    {
        $this->points();
        $one = $this->opened($this->buy('one', ['points' => 1]));
        $this->travel(ShopCheckout::HOLD_MINUTES + 1)->minutes();
        $this->state = 'failed';
        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->assertSame(100, Loyalty::balance($this->hash()));
        $two = $this->opened($this->buy('two', ['points' => 1]));
        $this->assertSame([100, 0], [$two->points_used, Loyalty::balance($this->hash())]);
        $this->refused($one, 'no longer valid');
        // The buyer still had the first page open and paid there after all.
        $this->paid($one);
        $this->assertTrue((bool) $one->points_short);
        $this->assertSame(5, Loyalty::balance($this->hash()), 'never below nothing: only what this payment earned');
        $this->paid($two);
        $this->assertFalse((bool) $two->points_short);
        $this->signIn($this->staff(Role::Owner))->get('/admin/shop/orders/'.$one->id)->assertOk()->assertSee('had used these points for another order');
        $this->get('/admin/shop/orders/'.$two->id)->assertOk()->assertDontSee('had used these points for another order');
    }

    public function test_the_same_order_can_be_paid_after_a_failed_try(): void
    {
        $this->points();
        $one = $this->opened($this->buy('one', ['points' => 1]));
        $this->travel(ShopCheckout::HOLD_MINUTES + 1)->minutes();
        $this->state = 'failed';
        $this->artisan('shop:reconcile');
        $this->opened($one);
        $this->assertSame(0, Loyalty::balance($this->hash()));
        $this->paid($one);
        app(ShopCheckout::class)->markRefunded($one, null);
        $this->assertSame(100, Loyalty::balance($this->hash()));
    }

    public function test_points_come_back_when_the_page_did_not_open_or_the_order_is_deleted(): void
    {
        $this->points();
        $this->opens = false;
        $one = $this->buy('one', ['points' => 1]);
        $this->pay($one)->assertSessionHas('payment');
        $this->assertSame(100, Loyalty::balance($this->hash()));
        // The server stopped between keeping the points and opening the page.
        app(ShopCheckout::class)->hold($one->refresh());
        $this->assertSame(0, Loyalty::balance($this->hash()));
        $this->travel(ShopCheckout::HOLD_MINUTES + 1)->minutes();
        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->assertSame(100, Loyalty::balance($this->hash()));
        $this->opens = true;
        $two = $this->opened($this->buy('two', ['points' => 1]));
        $this->travel(31)->days();
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        $this->assertNull(ShopOrder::query()->find($two->id));
        $this->assertSame(100, Loyalty::balance($this->hash()));
    }

    public function test_the_same_cart_with_points_gives_the_same_order_again(): void
    {
        $this->points();
        $one = $this->buy('one', ['points' => 1]);
        app(ShopCheckout::class)->hold($one);
        $this->checkout(['points' => 1])->assertSessionHasNoErrors()->assertRedirect(route('shop.order', $one->uuid));
        $this->assertSame(1, ShopOrder::query()->count());
    }

    public function test_a_once_only_code_never_pays_for_two_orders_of_one_buyer(): void
    {
        $this->discount(['once' => true]);
        $this->threeOrders();
    }

    public function test_a_first_order_code_never_pays_for_two_orders_of_one_buyer(): void
    {
        $this->discount(['code' => 'OTHER', 'first_order' => true]);
        $this->discount(['first_order' => true]);
        $this->threeOrders('OTHER');
    }

    private function threeOrders(string $code = 'EXAMPLE10'): void
    {
        $one = $this->opened($this->buy('one', ['code' => $code]));
        $this->opened($this->buy('two'));
        $three = $this->buy('three', ['code' => 'EXAMPLE10']);
        $this->refused($three, 'You opened the payment page of another order');
        $this->travel(31)->minutes();
        $this->refused($three, 'You opened the payment page of another order');
        $this->opened($one);
        $this->state = 'failed';
        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->refused($three, 'You opened the payment page of another order'); // they may be trying another card just now
        $this->travel(31)->minutes();
        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->opened($three);
        $this->refused($one, 'You opened the payment page of another order');
    }

    public function test_a_first_order_discount_without_a_code_stays_with_the_order_that_has_it(): void
    {
        $this->discount(['code' => null, 'first_order' => true]);
        $one = $this->opened($this->buy('one'));
        $two = $this->opened($this->buy('two'));
        $three = $this->opened($this->buy('three'));
        $this->assertSame([100000, 0, 0], [$one->discount_minor, $two->discount_minor, $three->discount_minor]);
        $this->add($this->product('four'));
        $this->get('/cart')->assertSee($one->number())->assertSee(route('shop.order', $one->uuid));
    }

    public function test_what_an_order_uses_is_read_before_the_lock(): void
    {
        $this->discount(['most' => 1, 'stacks' => true]);
        $order = $this->buy('one', ['code' => 'EXAMPLE10']);
        $inside = [];
        DB::listen(function ($query) use (&$inside): void {
            if (DB::transactionLevel() > 1 && str_starts_with($query->sql, 'select')) {
                $inside[] = str_replace('`', '"', $query->sql); // MariaDB quotes names its own way
            }
        });
        $this->opened($order);
        $this->assertNotEmpty($inside);
        $this->assertStringContainsString('from "shop_orders"', $inside[0], 'the first read inside is the lock');
        $this->assertStringContainsString('from "shop_discounts"', $inside[1]);
    }

    public function test_a_review_that_changed_while_it_was_read_is_not_approved(): void
    {
        $this->reader();
        $this->paid($this->buy('example-shirt'));
        $write = fn (string $text) => $this->post('/shop/example-shirt/review', ['stars' => 5, 'name' => 'Ada', 'text' => $text])->assertSessionHasNoErrors();
        $write('Example review, kind words.');
        $owner = $this->staff(Role::Owner);
        $page = (string) $this->signIn($owner)->get('/admin/shop/reviews')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="seen" value="([0-9a-f]{64})"/', $page, $seen));
        auth()->logout();
        $this->reader();
        $write('Example review, other words.');
        $review = ProductReview::query()->sole();
        $this->signIn($owner)->put('/admin/shop/reviews/'.$review->id, ['do' => 'approve', 'seen' => $seen[1]])->assertSessionHasErrors('seen');
        $this->put('/admin/shop/reviews/'.$review->id, ['do' => 'approve'])->assertSessionHasErrors('seen');
        $this->assertSame(ProductReview::WAITING, $review->refresh()->status);
        $this->put('/admin/shop/reviews/'.$review->id, ['do' => 'approve', 'seen' => $review->seen()])->assertSessionHasNoErrors();
        $this->assertSame(ProductReview::APPROVED, $review->refresh()->status);
    }

    public function test_nobody_invites_themselves_with_an_invented_address(): void
    {
        $this->points();
        $code = $this->friend()->code;
        Setting::put('shop.friends', ['points' => 50, 'discount' => $this->discount(['first_order' => true])->id]);
        $this->add($this->product());
        $this->checkout(['email' => 'made-up@example.com', 'code' => $code])->assertSessionHasErrors(['code' => 'The code '.$code.' is yours. It is for other people.']);
        // Through their own link, too.
        $this->get('/shop/with/'.$code);
        $order = $this->paid($this->buy('two', ['email' => 'made-up@example.com']));
        $this->assertSame([null, 100], [$order->partner_id, Loyalty::balance($this->hash())]);
    }

    public function test_a_partner_earns_nothing_while_signed_in_with_an_invented_address(): void
    {
        $this->affiliate();
        $this->get('/shop/with/P-ABCDEF'); // before they sign in
        $this->reader('partner@example.com');
        $order = $this->paid($this->buy('one', ['email' => 'made-up@example.com']));
        $this->assertSame([null, 0], [$order->partner_id, AffiliateCommission::query()->count()]);
    }

    public function test_points_for_an_invitation_wait_as_long_as_a_commission(): void
    {
        $this->points();
        $code = $this->friend()->code;
        Setting::put('shop.affiliate', ['rate' => 1000, 'days' => 14, 'least' => [], 'discount' => null, 'terms' => null]);
        $this->flushSession();
        $this->get('/shop/with/'.$code);
        $kept = $this->paid($this->buy('one', ['email' => 'friend@example.com']));
        $this->paid($this->buy('two', ['email' => 'friend@example.com']));
        $this->flushSession();
        $this->get('/shop/with/'.$code);
        $back = $this->paid($this->buy('three', ['email' => 'other@example.com']));
        $this->artisan('shop:marketing');
        $this->assertSame(100, Loyalty::balance($this->hash()));
        app(ShopCheckout::class)->markRefunded($back, null);
        $this->travel(15)->days();
        $this->artisan('shop:marketing')->assertSuccessful();
        $this->artisan('shop:marketing')->assertSuccessful();
        $this->assertSame(150, Loyalty::balance($this->hash()), 'once, for the first order that was not given back');
        $this->assertSame([$kept->id], DB::table('loyalty_entries')->where('kind', 'invited')->pluck('order_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_the_first_order_of_a_friend_is_checked_under_a_lock(): void
    {
        $order = $this->paid($this->buy('one'));
        $grammar = new \Illuminate\Database\Query\Grammars\MariaDbGrammar(DB::connection());
        $this->assertStringEndsWith('for update', $grammar->compileSelect(Partners::earlier($order)->toBase()));
    }

    public function test_the_release_before_reads_the_new_discounts_as_off(): void
    {
        $shirt = $this->product();
        $collection = ProductCollection::query()->create(['name' => 'Example collection', 'slug' => 'example-collection']);
        $lines = collect(['x' => ['product' => $shirt, 'option' => 'M', 'quantity' => 3, 'artwork' => null, 'later' => 0]]);
        $before = fn (?string $code = null) => app(BeforeMilestone16\Totals::class)->of($lines, 'NGN', 'home', ['code' => $code]);
        $rules = [['collections' => [$collection->id], 'percent' => 50], ['kind' => 'buy_get', 'percent' => null, 'buy_pieces' => 2, 'get_pieces' => 1], ['first_order' => true], ['min_pieces' => 2], ['zone' => 'home'], ['stacks' => true]];
        foreach ($rules as $rule) {
            foreach ([null, 'EXAMPLE10'] as $code) {
                ShopDiscount::query()->delete();
                $made = $this->discount($rule + ['code' => $code]);
                $this->assertTrue($made->active && $made->runs(), json_encode($rule));
                $this->assertSame(0, $before($code)->off, json_encode($rule));
                $this->assertSame($code !== null, $before($code)->problem !== null);
            }
            $this->assertSame(isset($rule['collections']) ? 0 : 1, (int) (app()->make(Totals::class)->of($lines, 'NGN', 'home', ['code' => 'EXAMPLE10'])->off > 0), json_encode($rule));
            $made->update(['active' => false]);
            $this->assertFalse($made->refresh()->runs());
        }
        // One that the release before knows works there as always, and one that becomes plain again does, too.
        $made->update(['active' => true, 'stacks' => false]);
        $this->assertSame([300000, 300000], [$before('EXAMPLE10')->off, app()->make(Totals::class)->of($lines, 'NGN', 'home', ['code' => 'EXAMPLE10'])->off]);
        $made->update(['code' => null, 'stacks' => true]);
        $this->assertSame([0, 300000], [$before()->off, app()->make(Totals::class)->of($lines, 'NGN', 'home')->off]);
        $this->signIn($this->staff(Role::Owner))->get('/admin/shop/discounts')->assertOk()->assertSee('<td>On</td>', false)->assertDontSee('<td>Off</td>', false);
    }

    public function test_the_points_of_a_deleted_account_stay_deleted(): void
    {
        $this->points();
        $order = $this->paid($this->buy('one', ['points' => 1]));
        $this->delete('/reader', ['sure' => '1'])->assertRedirect(route('home'));
        Rewards::catchUp();
        app(ShopCheckout::class)->markRefunded($order, null);
        Rewards::catchUp();
        $this->assertSame(0, DB::table('loyalty_entries')->count());
    }

    public function test_a_payment_to_a_partner_is_written_down_only_with_the_amount_that_was_shown(): void
    {
        $partner = $this->affiliate();
        $this->get('/shop/with/P-ABCDEF');
        $orders = [];
        foreach (['one', 'two'] as $slug) {
            $orders[] = $this->paid($this->opened($this->buy($slug)));
            $this->get('/shop/with/P-ABCDEF');
        }
        AffiliateCommission::query()->update(['status' => 'approved']);
        $this->signIn($this->staff(Role::Owner))->get('/admin/shop/partners')->assertSee('name="amount" value="200000"', false);
        app(ShopCheckout::class)->markRefunded($orders[1], null);
        $form = ['currency' => 'NGN', 'paid_on' => now()->toDateString(), 'sure' => 1];
        $this->post('/admin/shop/partners/'.$partner->id.'/paid', ['amount' => 200000] + $form)->assertSessionHasErrors('amount');
        $this->post('/admin/shop/partners/'.$partner->id.'/paid', $form)->assertSessionHasErrors('amount');
        $this->assertSame([0, 1], [AffiliatePayout::query()->count(), AffiliateCommission::query()->where('status', 'approved')->count()]);
        $this->post('/admin/shop/partners/'.$partner->id.'/paid', ['amount' => 100000] + $form)->assertSessionHasNoErrors();
        $this->assertSame([100000, $orders[0]->id], [AffiliatePayout::query()->sole()->amount_minor, (int) AffiliateCommission::query()->where('status', 'paid')->sole()->order_id]);
    }

    public function test_one_discount_never_counts_twice(): void
    {
        $discount = $this->discount(['stacks' => true]);
        $this->affiliate(['discount' => $discount->id]);
        $discount->update(['code' => null]); // now it counts for everybody, and still for the partner's buyers
        $this->get('/shop/with/P-ABCDEF');
        $order = $this->buy('one', ['code' => 'P-ABCDEF']);
        $this->assertSame([100000, 0], [$order->discount_minor, DB::table('shop_order_discounts')->count()]);
    }

    public function test_a_code_from_a_link_that_does_not_fit_never_stops_the_checkout(): void
    {
        $partner = $this->affiliate(['discount' => $this->discount(['first_order' => true])->id]);
        $this->paid($this->buy('one'));
        $this->get('/shop/with/P-ABCDEF');
        $order = $this->buy('two', ['code' => 'P-ABCDEF']);
        $this->assertSame([0, $partner->id], [$order->discount_minor, $order->partner_id]);
        $this->reader()->get('/cart')->assertOk()->assertDontSee('value="P-ABCDEF"', false);
    }

    public function test_a_link_of_a_partner_who_was_stopped_never_stops_the_checkout(): void
    {
        $partner = $this->affiliate(['discount' => $this->discount()->id]);
        $this->get('/shop/with/P-ABCDEF');
        $partner->update(['status' => ShopPartner::STOPPED]);
        $order = $this->buy('three', ['code' => 'P-ABCDEF', 'email' => 'new@example.com']);
        $this->assertSame([0, null], [$order->discount_minor, $order->partner_id]);
        // The same code, typed by somebody who did not come through the link, is still explained.
        $this->flushSession();
        $this->add($this->product('four'));
        $this->checkout(['code' => 'P-ABCDEF', 'email' => 'new@example.com'])->assertSessionHasErrors('code');
    }

    public function test_the_privacy_page_tells_what_is_still_kept_when_a_part_is_off(): void
    {
        $this->points();
        $partner = $this->affiliate();
        $said = ['If you use a wish list', 'If you write a review', 'If you ask for a reminder', 'If you collect points', 'If you come through a link', 'If you are our partner'];
        $product = $this->product();
        DB::table('shop_wishes')->insert(['email_hash' => $this->hash(), 'product_id' => $product->id, 'created_at' => now()]);
        ProductReview::query()->create(['product_id' => $product->id, 'email_hash' => $this->hash(), 'name' => 'Ada', 'stars' => 5, 'text' => 'Example words.']);
        DB::table('basket_reminders')->insert(['email_hash' => $this->hash(), 'uuid' => (string) \Illuminate\Support\Str::uuid(), 'email' => encrypt('ada@example.com'), 'consent' => 'Example', 'created_at' => now()]);
        ShopOrder::query()->whereKey($this->buy('one')->id)->update(['partner_id' => $partner->id]);
        foreach (['wishes', 'reviews', 'reminders', 'points', 'invites', 'partners'] as $switch) {
            Setting::put('shop.switch.'.$switch, false);
        }
        $page = $this->get('/privacy')->assertOk();
        foreach ($said as $words) {
            $page->assertSee($words);
        }
        foreach (['shop_wishes', 'product_reviews', 'basket_reminders', 'loyalty_entries', 'shop_partners'] as $table) {
            DB::table($table)->delete();
        }
        ShopOrder::query()->update(['partner_id' => null]);
        app(\App\Services\ContentCache::class)->bump();
        $page = $this->get('/privacy')->assertOk();
        foreach ($said as $words) {
            $page->assertDontSee($words);
        }
    }

    public function test_a_country_rule_looks_at_the_country_and_not_at_a_delivery_zone(): void
    {
        $lines = collect(['x' => ['product' => $this->product(), 'option' => 'M', 'quantity' => 1, 'artwork' => null, 'later' => 0]]);
        Setting::put('shop.zones', array_map(fn (array $one) => ['id' => $one[0], 'name' => 'Example zone', 'countries' => [$one[1]], 'states' => [], 'blocked' => false,
            'methods' => [['id' => 'way1', 'name' => 'Example post', 'days' => null, 'free_from' => [], 'steps' => [['up_to' => null, 'prices' => ['NGN' => 500000]]]]]], [['zone7', 'NG'], ['zone8', 'GH']]));
        $off = fn (string $rule, string $zone, ?string $country) => (function () use ($rule, $zone, $country, $lines) {
            ShopDiscount::query()->delete();
            $this->discount(['zone' => $rule]);

            return app()->make(Totals::class)->of($lines, 'NGN', $zone, ['code' => 'EXAMPLE10'], country: $country)->off;
        })();
        $this->assertSame(100000, $off('home', 'zzone7', 'NG'), 'a zone the owner made inside Nigeria');
        $this->assertSame(0, $off('abroad', 'zzone7', 'NG'));
        $this->assertSame(100000, $off('abroad', 'zzone8', 'GH'));
        $this->assertSame(0, $off('home', 'zzone8', 'GH'));
        $this->assertSame(0, $off('home', 'home', 'GH'), 'the country counts, whatever the zone is called');
    }

    public function test_without_new_tries_a_declined_payment_gives_the_points_back_at_once(): void
    {
        $this->points();
        Setting::put('shop.switch.retries', false);
        $one = $this->opened($this->buy('one', ['points' => 1]));
        $this->assertSame(0, Loyalty::balance($this->hash()));
        $this->state = 'failed';
        app(ShopCheckout::class)->confirm($one);
        $this->assertSame(100, Loyalty::balance($this->hash()));
        $this->assertSame(100, $this->buy('two', ['points' => 1])->points_used);
    }

    public function test_the_daily_check_finds_a_part_refund_of_an_old_order(): void
    {
        $this->points();
        $one = $this->paid($this->buy('one'));
        $earned = Loyalty::balance($this->hash());
        $this->travel(10)->days();
        $try = \App\Models\PaymentAttempt::query()->where('order_id', $one->id)->firstOrFail();
        \App\Models\ShopRefund::query()->create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'order_id' => $one->id, 'attempt_id' => $try->id, 'amount_minor' => intdiv($one->amount_minor, 2), 'currency' => 'NGN',
            'state' => \App\Models\ShopRefund::DONE, 'extra' => false, 'by_hand' => true, 'put_back' => false, 'done_at' => now()]);
        \App\Services\Shop\Rewards::catchUp();
        $this->assertLessThan($earned, Loyalty::balance($this->hash()));
    }

    public function test_points_follow_the_order_as_it_is_now_and_not_an_old_copy_of_it(): void
    {
        $this->points();
        $old = $this->paid($this->buy('one'));
        $before = Loyalty::balance($this->hash());
        app(ShopCheckout::class)->markRefunded(ShopOrder::query()->findOrFail($old->id), null);
        $after = Loyalty::balance($this->hash());
        $this->assertLessThan($before, $after);
        DB::table('loyalty_entries')->where('order_id', $old->id)->whereIn('kind', ['taken_back'])->delete();
        \App\Services\Shop\Rewards::settle($old);
        $this->assertSame($after, Loyalty::balance($this->hash()));
    }
}
