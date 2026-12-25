<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AffiliateCommission;
use App\Models\AffiliatePayout;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopDiscount;
use App\Models\ShopOrder;
use App\Models\ShopPartner;
use App\Services\Comments\CommentGuard;
use App\Services\Shop\Loyalty;
use App\Services\Shop\Partners;
use App\Services\Shop\Rewards;
use App\Services\Shop\ShopCheckout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Points, invitations and partners with a commission. Everything is closed until the owner types his numbers; these are examples. */
class ShopRewardsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 900000]]);
        Http::preventStrayRequests();
        Http::fake(['api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/abc', 'access_code' => 'abc', 'reference' => 'x']])]);
    }

    private function shirt(array $with = []): Product
    {
        return Product::query()->create($with + ['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'price_minor' => 1000000, 'currency' => 'NGN', 'options' => ['M' => 9, 'L' => 9], 'published' => true]);
    }

    private function discount(array $with = []): ShopDiscount
    {
        return ShopDiscount::query()->create($with + ['name' => 'Example discount', 'code' => 'EXAMPLE10', 'kind' => 'percent', 'percent' => 10, 'active' => true])->refresh();
    }

    private function add(Product $product, int $quantity = 1): void
    {
        $this->post('/cart', ['product' => $product->id, 'option' => $product->options ? 'M' : null, 'quantity' => $quantity])->assertSessionHasNoErrors();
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

    private function buy(Product $product, array $with = [], int $quantity = 1): ShopOrder
    {
        $this->add($product, $quantity);

        return $this->order($with);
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

    /** One point for each 1,000 naira; one point pays 50 naira. */
    private function points(array $with = []): void
    {
        Setting::put('shop.loyalty', $with + ['every' => ['NGN' => 100000], 'worth' => ['NGN' => 5000], 'least' => null, 'months' => null, 'since' => null]);
    }

    private function affiliate(string $email = 'partner@example.com', array $rules = []): ShopPartner
    {
        Setting::put('shop.affiliate', $rules + ['rate' => 1000, 'days' => 14, 'least' => [], 'discount' => null, 'terms' => null]);

        return ShopPartner::query()->create(['kind' => 'affiliate', 'email_hash' => $this->hash($email), 'email' => $email, 'name' => 'Example partner', 'code' => 'P-ABCDEF', 'status' => ShopPartner::ACTIVE]);
    }

    public function test_everything_is_closed_until_the_owner_types_his_numbers(): void
    {
        $this->reader();
        $order = $this->paid($this->buy($this->shirt()));
        $this->assertSame([0, 0, 0], [DB::table('loyalty_entries')->count(), ShopPartner::query()->count(), AffiliateCommission::query()->count()]);
        $this->get('/reader')->assertOk()->assertDontSee('My points')->assertDontSee('Invite a friend');
        $this->get('/partners')->assertNotFound();
        $this->get('/privacy')->assertDontSee('If you collect points')->assertDontSee('If you are our partner');
        $this->signIn($this->staff(Role::Owner))->get('/admin/shop/points')->assertOk()->assertSee('Closed');
        $this->get('/admin/shop/partners')->assertOk()->assertSee('Closed');
        $this->assertSame([0, null], [$order->points_used, $order->partner_id]);
    }

    public function test_an_account_collects_points_for_what_it_paid_for_products(): void
    {
        $this->points();
        $this->discount(['code' => null, 'percent' => 25]);
        $this->reader();
        $order = $this->paid($this->buy($this->shirt(), [], 2));
        $this->assertSame(1500000, $order->items_minor - $order->discount_minor);
        $this->assertSame(15, Loyalty::balance($this->hash()), 'not for delivery, not for the discount');
        Rewards::settle($order);
        Rewards::catchUp();
        $this->assertSame(15, Loyalty::balance($this->hash()), 'an order counts once');
        $this->get('/reader')->assertSee('My points')->assertSee('You have 15 points')->assertSee('1 point for every ₦1,000');
        app(ShopCheckout::class)->markRefunded($order, null);
        $this->assertSame(0, Loyalty::balance($this->hash()));
        Rewards::settle($order->refresh());
        $this->assertSame(['earned', 'taken_back'], DB::table('loyalty_entries')->orderBy('id')->pluck('kind')->all());
        // Somebody without an account collects nothing.
        $this->flushSession();
        $this->paid($this->buy($this->shirt(['slug' => 'example-two']), ['email' => 'guest@example.com']));
        $this->assertSame(0, Loyalty::balance($this->hash('guest@example.com')));
    }

    public function test_points_pay_for_products_and_never_more_than_they_cost(): void
    {
        $this->points();
        $this->reader();
        Loyalty::write($this->hash(), 'changed', 40);
        $this->add($this->shirt());
        $this->get('/cart')->assertSee('You have 40.')->assertSee('One point pays ₦50');
        $this->put('/cart', ['choices' => 1, 'points' => '1'])->assertSessionHasNoErrors();
        $this->get('/cart')->assertSee('40 of your points')->assertSee('−₦2,000');
        $order = $this->order(['points' => '1']);
        $this->assertSame([40, 200000, 1000000], [$order->points_used, $order->points_minor, $order->amount_minor]);
        $this->get('/shop/order/'.$order->uuid)->assertSee('40 of your points')->assertSee('−₦2,000');
        $this->assertSame(40, Loyalty::available($this->hash()), 'nothing is taken before the payment page opens');
        $this->pay($order)->assertRedirect('https://checkout.paystack.com/abc');
        $this->assertSame(0, Loyalty::available($this->hash()));
        $this->paid($order);
        $this->assertSame(8, Loyalty::balance($this->hash()), '40 used, 8 for the 8,000 naira paid');
        app(ShopCheckout::class)->markRefunded($order->refresh(), null);
        $this->assertSame(40, Loyalty::balance($this->hash()));
        Loyalty::write($this->hash(), 'changed', 10000);
        $this->add(Product::query()->sole());
        $free = $this->order(['points' => '1']);
        $this->assertSame([200, 1000000, 200000], [$free->points_used, $free->points_minor, $free->amount_minor], 'delivery is still paid');
    }

    public function test_points_cannot_be_used_twice_or_by_someone_else(): void
    {
        $this->points();
        Loyalty::write($this->hash(), 'changed', 40);
        DB::table('reader_profiles')->insertOrIgnore(['email_hash' => $this->hash(), 'created_at' => now()]);
        $shirt = $this->shirt();
        $this->add($shirt);
        $this->checkout(['points' => '1'])->assertSessionHasErrors(['email' => 'Sign in to use your points.']);
        $this->reader('eve@example.com')->checkout(['points' => '1'])->assertSessionHasErrors('email');
        $this->flushSession()->reader();
        $this->add($shirt);
        $first = $this->order(['points' => '1']);
        $this->flushSession()->reader();
        $this->add($shirt);
        $second = $this->order(['points' => '1', 'street' => '2 Example Street']);
        $this->assertSame([40, 40], [$first->points_used, $second->points_used]);
        $this->pay($first)->assertRedirect('https://checkout.paystack.com/abc');
        $this->pay($second)->assertRedirect(route('shop.order', $second->uuid))->assertSessionHas('payment');
        $this->pay($first)->assertRedirect('https://checkout.paystack.com/abc');
        $this->flushSession()->reader();
        $this->add($shirt);
        $this->get('/cart')->assertDontSee('Pay with my points');
        $this->checkout(['points' => '1', 'street' => '3 Example Street'])->assertSessionHasErrors('points');
        $this->travel(ShopCheckout::HOLD_MINUTES + 1)->minutes();
        $this->checkout(['points' => '1', 'street' => '3 Example Street'])->assertSessionHasErrors('points'); // the first page can still be paid
    }

    public function test_points_can_need_a_smallest_number_and_can_end(): void
    {
        $this->points(['least' => 50, 'months' => 12]);
        $this->reader();
        Loyalty::write($this->hash(), 'changed', 40);
        $this->add($this->shirt());
        $this->get('/cart')->assertDontSee('Pay with my points');
        $this->assertSame(0, $this->order(['points' => '1'])->points_used);
        $this->get('/reader')->assertSee('12 months');
        $this->travel(11)->months();
        $this->artisan('shop:marketing')->assertSuccessful();
        $this->assertSame(40, Loyalty::balance($this->hash()));
        $this->travel(2)->months();
        $this->artisan('shop:marketing');
        $this->artisan('shop:marketing');
        $this->assertSame([0, 1], [Loyalty::balance($this->hash()), DB::table('loyalty_entries')->where('kind', 'expired')->count()]);
    }

    public function test_the_owner_types_the_rules_and_changes_points_with_a_reason(): void
    {
        $owner = $this->staff(Role::Owner);
        $form = ['every' => ['NGN' => '1000', 'USD' => '', 'EUR' => ''], 'worth' => ['NGN' => '50'], 'least' => '', 'months' => '', 'friend_points' => '', 'friend_discount' => ''];
        $this->signIn($this->staff(Role::StoreManager))->get('/admin/shop/points')->assertForbidden();
        $this->signIn($this->staff(Role::StoreManager))->put('/admin/shop/points', $form)->assertForbidden();
        $this->signIn($owner)->put('/admin/shop/points', ['worth' => ['NGN' => '2000']] + $form)->assertSessionHasErrors('worth');
        $this->signIn($owner)->put('/admin/shop/points', $form)->assertSessionHasNoErrors();
        $this->assertTrue(Loyalty::open());
        $this->assertNotNull(Loyalty::rules()['since']);
        $this->post('/admin/shop/points/change', ['email' => 'nobody@example.com', 'points' => '5', 'note' => 'Example'])->assertSessionHasErrors('email');
        DB::table('reader_profiles')->insertOrIgnore(['email_hash' => $this->hash(), 'created_at' => now()]);
        $this->post('/admin/shop/points/change', ['email' => 'Ada@example.com', 'points' => '-5', 'note' => 'Example'])->assertSessionHasErrors('points');
        $this->post('/admin/shop/points/change', ['email' => 'Ada@example.com', 'points' => '5', 'note' => ''])->assertSessionHasErrors('note');
        $this->post('/admin/shop/points/change', ['email' => 'Ada@example.com', 'points' => '5', 'note' => 'Example reason'])->assertSessionHasNoErrors();
        $this->assertSame(5, Loyalty::balance($this->hash()));
        $this->assertDatabaseHas('audit_logs', ['event' => 'shop.points_changed']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'shop.points_rules']);
        auth()->logout();
        $this->flushSession()->reader()->get('/reader')->assertSee('Example reason');
    }

    public function test_a_customer_invites_a_friend_and_gets_points_for_the_first_order_only(): void
    {
        $this->points();
        $welcome = $this->discount(['code' => 'FRIENDSONLY', 'first_order' => true]);
        Setting::put('shop.friends', ['points' => 30, 'discount' => $welcome->id]);
        $this->reader()->get('/reader')->assertSee('Invite a friend')->assertSee('Get my link');
        $this->reader()->post('/reader/invite')->assertRedirect(route('reader'));
        $code = ShopPartner::query()->sole()->code;
        $this->assertMatchesRegularExpression(ShopPartner::CODE, $code);
        $this->reader()->get('/reader')->assertSee($code)->assertSee('/shop/with/'.$code);
        $shirt = $this->shirt();
        // Nobody invites themselves.
        $this->add($shirt);
        $this->checkout(['code' => $code])->assertSessionHasErrors(['code' => 'The code '.$code.' is yours. It is for other people.']);
        $this->flushSession();
        $this->get('/shop/with/'.$code)->assertRedirect(route('shop'));
        $this->add($shirt);
        $this->get('/cart')->assertSee('value="'.$code.'"', false)->assertSee('−₦1,000');
        $order = $this->paid($this->order(['email' => 'friend@example.com', 'code' => $code]));
        $this->assertSame([$code, 100000, ShopPartner::query()->sole()->id], [$order->discount_name, $order->discount_minor, $order->partner_id]);
        $this->assertSame(30, Loyalty::balance($this->hash()));
        $this->add($shirt);
        $again = $this->order(['email' => 'friend@example.com', 'code' => $code]);
        $this->assertSame(0, $again->discount_minor, 'only on a first order, and a code from a link never stops anybody');
        $this->paid($again);
        $this->assertSame(30, Loyalty::balance($this->hash()), 'only the first order counts');
        app(ShopCheckout::class)->markRefunded($order, null);
        $this->assertSame(0, Loyalty::balance($this->hash()));
    }

    public function test_someone_asks_to_be_a_partner_and_the_owner_decides(): void
    {
        Setting::put('shop.affiliate', ['rate' => 1000, 'days' => 14, 'least' => [], 'discount' => null, 'terms' => 'Example terms.']);
        $this->get('/partners')->assertOk()->assertSee('10%')->assertSee('Example terms.')->assertSee('Sign in');
        $form = ['name' => 'Example partner', 'email' => 'partner@example.com', 'about' => 'Example: my own page.', 'agree' => '1'];
        $this->post('/partners', $form)->assertRedirect(route('reader'));
        $this->reader('partner@example.com')->post('/partners', ['email' => 'other@example.com'] + $form)->assertSessionHasErrors('email');
        $this->post('/partners', ['agree' => ''] + $form)->assertSessionHasErrors('agree');
        $this->post('/partners', $form)->assertSessionHasNoErrors()->assertRedirect(route('shop.partners'));
        $partner = ShopPartner::query()->sole();
        $this->assertSame([ShopPartner::ASKED, 'partner@example.com'], [$partner->status, $partner->email]);
        $this->assertStringNotContainsString('partner@example.com', (string) DB::table('shop_partners')->value('email'));
        $this->get('/partners')->assertSee('We will look at it')->assertDontSee('/shop/with/');
        $this->get('/shop/with/'.$partner->code)->assertRedirect(route('shop'))->assertSessionMissing('shop.partner');
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->get('/admin/shop/partners')->assertSee('Example partner')->assertSee('partner@example.com');
        $this->signIn($this->staff(Role::StoreManager))->put('/admin/shop/partners/'.$partner->id, ['do' => 'active'])->assertForbidden();
        $this->signIn($owner)->put('/admin/shop/partners/'.$partner->id, ['do' => 'active'])->assertSessionHasNoErrors();
        auth()->logout();
        $this->flushSession()->reader('partner@example.com')->get('/partners')->assertSee('/shop/with/'.$partner->code);
    }

    public function test_a_commission_waits_is_approved_and_the_payment_is_only_written_down(): void
    {
        $partner = $this->affiliate();
        $this->get('/shop/with/P-ABCDEF')->assertRedirect(route('shop'))->assertSessionHas('shop.partner', 'P-ABCDEF');
        $this->get('/shop')->assertSee('They may earn from what you buy');
        $this->assertSame(1, $partner->refresh()->visits);
        $order = $this->paid($this->buy($this->shirt()));
        $commission = AffiliateCommission::query()->sole();
        $this->assertSame([$order->id, 1000000, 1000, 100000, 'waiting'], [$commission->order_id, $commission->base_minor, $commission->rate, $commission->amount_minor, $commission->status]);
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->put('/admin/shop/commissions/'.$commission->id, ['do' => 'approve'])->assertSessionHasErrors('do');
        $this->travel(15)->days();
        $this->signIn($owner)->put('/admin/shop/commissions/'.$commission->id, ['do' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame(['NGN' => 100000], $partner->owed());
        $this->post('/admin/shop/partners/'.$partner->id.'/paid', ['currency' => 'NGN', 'paid_on' => now()->toDateString()])->assertSessionHasErrors('sure');
        Http::fake();
        $this->post('/admin/shop/partners/'.$partner->id.'/paid', ['currency' => 'NGN', 'paid_on' => now()->toDateString(), 'note' => 'Example transfer', 'amount' => 100000, 'sure' => '1'])->assertSessionHasNoErrors();
        Http::assertNothingSent();
        $this->assertSame([100000, 'NGN'], [AffiliatePayout::query()->sole()->amount_minor, AffiliatePayout::query()->sole()->currency]);
        $this->assertSame(['paid', []], [$commission->refresh()->status, $partner->owed()]);
        $this->post('/admin/shop/partners/'.$partner->id.'/paid', ['currency' => 'NGN', 'paid_on' => now()->toDateString(), 'amount' => 100000, 'sure' => '1'])->assertSessionHasErrors('currency');
        $this->assertDatabaseHas('audit_logs', ['event' => 'shop.partner_paid']);
        // A refund after the payment comes off the next one.
        app(ShopCheckout::class)->markRefunded($order, null);
        $this->assertSame(['owed', ['NGN' => -100000]], [$commission->refresh()->status, $partner->owed()]);
        auth()->logout();
        $this->flushSession()->reader('partner@example.com')->get('/partners')->assertSee('₦1,000')->assertSee('Example transfer')->assertDontSee('ada@example.com')->assertDontSee($order->number());
    }

    public function test_a_refund_ends_a_commission_and_a_partner_earns_nothing_on_their_own_order(): void
    {
        $this->affiliate();
        $this->get('/shop/with/P-ABCDEF');
        $own = $this->paid($this->buy($this->shirt(), ['email' => 'partner@example.com']));
        $this->assertSame([null, 0], [$own->partner_id, AffiliateCommission::query()->count()]);
        $this->get('/shop/with/P-ABCDEF');
        $order = $this->paid($this->buy(Product::query()->sole()));
        app(ShopCheckout::class)->markRefunded($order, null);
        $this->assertSame('reversed', AffiliateCommission::query()->sole()->status);
        $this->travel(15)->days();
        $this->signIn($this->staff(Role::Owner))->put('/admin/shop/commissions/'.AffiliateCommission::query()->sole()->id, ['do' => 'approve'])->assertSessionHasErrors('do');
    }

    public function test_the_smallest_payment_and_the_rules_are_the_owners(): void
    {
        $partner = $this->affiliate(rules: ['days' => 0, 'least' => ['NGN' => 500000]]);
        $this->get('/shop/with/P-ABCDEF');
        $this->paid($this->buy($this->shirt()));
        $owner = $this->staff(Role::Owner);
        $this->travel(1)->minutes();
        $this->signIn($owner)->put('/admin/shop/commissions/'.AffiliateCommission::query()->sole()->id, ['do' => 'approve'])->assertSessionHasNoErrors();
        $this->post('/admin/shop/partners/'.$partner->id.'/paid', ['currency' => 'NGN', 'paid_on' => now()->toDateString(), 'amount' => 100000, 'sure' => '1'])->assertSessionHasErrors('currency');
        $this->put('/admin/shop/partners', ['rate' => '7.5', 'days' => '30', 'least' => ['NGN' => ''], 'discount' => '', 'terms' => 'Example'])->assertSessionHasNoErrors();
        $this->assertSame([750, 30, []], [Partners::affiliate()['rate'], Partners::affiliate()['days'], Partners::affiliate()['least']]);
        $this->put('/admin/shop/partners', ['rate' => '5', 'days' => '', 'terms' => ''])->assertSessionHasErrors('days');
        $this->put('/admin/shop/partners', ['rate' => '', 'days' => '', 'terms' => ''])->assertSessionHasNoErrors();
        $this->assertFalse(Partners::open('affiliate'));
    }

    public function test_the_account_file_and_deleting_the_account(): void
    {
        $this->points();
        $partner = $this->affiliate('ada@example.com');
        $partner->commissions()->create(['order_id' => $this->paid($this->buy($this->shirt(), ['email' => 'eve@example.com']))->id, 'currency' => 'NGN', 'base_minor' => 100, 'rate' => 1000, 'amount_minor' => 10, 'status' => 'approved', 'due_at' => now()]);
        Loyalty::write($this->hash(), 'changed', 40);
        $this->flushSession();
        $data = $this->reader()->get('/reader/data')->json();
        $this->assertSame([40, 'Example partner', 10], [$data['points'][0]['points'], $data['partner'][0]['name'], $data['partner'][0]['commissions'][0]['amount_in_smallest_unit']]);
        $this->reader()->delete('/reader', ['sure' => '1'])->assertRedirect(route('home'));
        $this->assertSame(0, DB::table('loyalty_entries')->count());
        $left = ShopPartner::query()->sole();
        $this->assertSame([null, null, null, 'stopped'], [$left->name, $left->email, $left->about, $left->status], 'the record of the money stays, the person does not');
        $this->assertNotSame($this->hash(), $left->email_hash);
    }

    public function test_the_checkout_works_before_the_new_tables_are_there(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Tables cannot be taken away inside a test there.');
        }
        \Illuminate\Support\Facades\Schema::drop('loyalty_entries');
        \Illuminate\Support\Facades\Schema::drop('affiliate_commissions');
        \Illuminate\Support\Facades\Schema::table('shop_orders', function ($table) {
            $table->dropIndex(['partner_id']);
            $table->dropColumn(['points_used', 'points_minor', 'partner_id']);
        });
        (new \ReflectionProperty(\App\Support\Tables::class, 'ready'))->setValue(null, []);
        $this->points();
        $this->reader();
        $order = $this->buy($this->shirt());
        $this->pay($order)->assertRedirect('https://checkout.paystack.com/abc');
        $this->paid($order);
        app(ShopCheckout::class)->markRefunded($order, null);
        $this->get('/reader')->assertOk();
        $this->get('/cart')->assertOk();
        $this->get('/reader/data')->assertOk();
        $this->get('/shop/with/P-ABCDEF')->assertRedirect(route('shop'));
        $this->reader()->delete('/reader', ['sure' => '1'])->assertRedirect(route('home'));
        (new \ReflectionProperty(\App\Support\Tables::class, 'ready'))->setValue(null, []);
    }

    public function test_when_a_part_of_the_money_goes_back_the_same_part_of_points_and_commission_goes_too(): void
    {
        $this->points();
        Setting::put('shop.affiliate', ['rate' => 1000, 'days' => 14, 'least' => [], 'discount' => null, 'terms' => null]);
        $partner = ShopPartner::query()->create(['email_hash' => str_repeat('b', 64), 'kind' => ShopPartner::AFFILIATE, 'code' => 'EXAMPLEP', 'status' => ShopPartner::ACTIVE]);
        $this->reader();
        $order = $this->paid($this->buy($this->shirt(['price_minor' => 1900000]), [], 2));
        $order->update(['partner_id' => $partner->id]);
        Rewards::settle($order);
        $this->assertSame([4000000, 38, 380000], [$order->amount_minor, Loyalty::balance($this->hash()), AffiliateCommission::query()->sole()->amount_minor]);
        $owner = $this->staff(Role::Owner);
        $back = fn (?string $amount) => $this->signIn($owner)->post(route('admin.shop.order.refunded', $order), ['sure' => '1'] + ($amount === null ? [] : ['amount' => $amount]))->assertSessionHasNoErrors();
        $back('10000');
        $this->assertTrue($order->refresh()->isPaid());
        $this->assertSame([28, 285000], [Loyalty::balance($this->hash()), AffiliateCommission::query()->sole()->amount_minor], 'a quarter went back');
        $back('10000');
        Rewards::catchUp();
        $this->assertSame([19, 190000], [Loyalty::balance($this->hash()), AffiliateCommission::query()->sole()->amount_minor], 'half went back, and doing it twice changes nothing');
        $back(null);
        $this->assertSame([ShopOrder::REFUNDED, 0], [$order->refresh()->status, Loyalty::balance($this->hash())]);
        $this->assertSame(AffiliateCommission::REVERSED, AffiliateCommission::query()->sole()->status);
    }
}
