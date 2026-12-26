<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\ShopCompanyNews;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopCompany;
use App\Models\ShopCompanyPerson;
use App\Models\ShopDiscount;
use App\Models\ShopOrder;
use App\Models\ShopPriceList;
use App\Models\ShopQuote;
use App\Models\ShopRule;
use App\Services\Comments\CommentGuard;
use App\Services\Shop\ShopCheckout;
use App\Services\Shop\Stock;
use App\Services\Shop\Wholesale\Companies;
use App\Services\Shop\Wholesale\Pieces;
use App\Support\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakePaystackShop;
use Tests\Support\ReadsPhrases;
use Tests\TestCase;

/** Companies that buy many pieces: they ask, the owner accepts, and only the owner's typed prices count. SIMULATION: Paystack is pretended. */
class ShopWholesaleTest extends TestCase
{
    use FakePaystackShop, ReadsPhrases, RefreshDatabase;

    private const ASK = ['company' => 'Example Ltd', 'registration_number' => 'EX-1', 'tax_number' => 'TAX 1', 'street' => '2 Example Road', 'city' => 'Lagos', 'region' => 'Lagos', 'postcode' => '', 'country' => 'NG',
        'name' => 'Ada Obi', 'email' => 'ada@example.com', 'phone' => '+234 800', 'words' => 'Example words about uniforms.'];

    private const TO = ['name' => 'Ada Obi', 'country' => 'NG', 'street' => '1 Example Street', 'city' => 'Enugu', 'region' => 'Enugu', 'postcode' => '', 'phone' => '+234 800'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakePaystack();
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 900000]]);
        Setting::put('shop.wholesale.words', 'Example words for companies.');
    }

    private function hash(string $email): string
    {
        return app(CommentGuard::class)->emailHash($email);
    }

    private function as(string $email): static
    {
        return $this->withReader($this->hash($email));
    }

    /** @param  array<string, mixed>  $with */
    private function shirt(array $with = []): Product
    {
        $shirt = Product::query()->create($with + ['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'price_minor' => 1000000, 'currency' => 'NGN', 'options' => ['M' => null, 'L' => 30], 'published' => true, 'image_path' => 'shop/example.jpg']);
        DB::transaction(fn () => app(Stock::class)->record($shirt, 'opening'));

        return $shirt;
    }

    /**
     * An accepted company with prices from 10 and from 50 pieces, as an owner could type them.
     *
     * @param  array<string, mixed>  $list
     */
    private function company(Product $shirt, array $list = []): ShopCompany
    {
        $prices = ShopPriceList::query()->create($list + ['name' => 'Example prices']);
        $prices->lines()->createMany([['product_id' => $shirt->id, 'currency' => 'NGN', 'from_quantity' => 10, 'unit_minor' => 800000], ['product_id' => $shirt->id, 'currency' => 'NGN', 'from_quantity' => 50, 'unit_minor' => 600000]]);
        $company = ShopCompany::query()->create(['name' => 'Example Ltd', 'status' => ShopCompany::ACCEPTED, 'price_list_id' => $prices->id,
            'details' => ['tax_number' => 'TAX1', 'street' => '2 Example Road', 'city' => 'Lagos', 'country' => 'NG']]);
        $company->people()->create(['email_hash' => $this->hash('ada@example.com'), 'email' => 'ada@example.com', 'name' => 'Ada Obi', 'is_main' => true, 'may_order' => true]);

        return $company;
    }

    /**
     * @param  array<string, int>  $sizes
     * @return array<int, array<string, int>>
     */
    private function pieces(Product $shirt, array $sizes): array
    {
        $pieces = [];
        foreach ($sizes as $size => $many) {
            $pieces[$shirt->id][Pieces::key($size)] = $many;
        }

        return $pieces;
    }

    /**
     * @param  array<string, int>  $sizes
     * @param  array<string, mixed>  $with
     */
    private function orders(Product $shirt, array $sizes, array $with = []): TestResponse
    {
        return $this->post('/wholesale/order', $with + ['currency' => 'NGN', 'pieces' => $this->pieces($shirt, $sizes), 'po_number' => 'PO-77'] + self::TO);
    }

    public function test_an_address_of_a_company_follows_the_rules_of_its_country_and_a_closed_country_gets_nothing(): void
    {
        $shirt = $this->shirt();
        $this->company($shirt);
        $this->as('ada@example.com');
        $there = ['country' => 'DE', 'city' => 'Berlin', 'region' => ''];
        $this->get('/wholesale/order')->assertOk()->assertSee('data-address=', false);
        $this->orders($shirt, ['M' => 10], $there)->assertSessionHasErrors('postcode');
        Setting::put(Shop::CLOSED, ['DE']);
        $this->orders($shirt, ['M' => 10], ['postcode' => '10115'] + $there)->assertSessionHasErrors('country');
        Setting::put(Shop::CLOSED, []);
        $this->orders($shirt, ['M' => 10], ['postcode' => '10115'] + $there)->assertSessionHasNoErrors();
    }

    public function test_companies_see_nothing_before_the_owner_wrote_the_words_for_them(): void
    {
        Setting::put('shop.wholesale.words', null);
        $this->as('ada@example.com')->get('/wholesale')->assertNotFound();
        $this->post('/wholesale', self::ASK)->assertNotFound();
        $this->get('/reader')->assertOk()->assertDontSee('/wholesale');
        Setting::put('shop.wholesale.words', 'Example words for companies.');
        $this->get('/wholesale')->assertOk()->assertSee('Example words for companies.')->assertHeader('Cache-Control', 'no-store, private');
        $this->get('/reader')->assertSee('/wholesale');
        Setting::put('shop.switch.wholesale', false);
        $this->get('/wholesale')->assertNotFound();
    }

    public function test_a_company_asks_and_the_owner_accepts_or_refuses(): void
    {
        $this->get('/wholesale')->assertOk()->assertSee('Sign in');
        $this->post('/wholesale', self::ASK)->assertRedirect('/reader');
        $this->as('ada@example.com')->post('/wholesale', ['email' => 'eve@example.com'] + self::ASK)->assertSessionHasErrors('email');
        $this->post('/wholesale', self::ASK)->assertSessionHasNoErrors()->assertRedirect('/wholesale');
        $this->post('/wholesale', self::ASK);
        $company = ShopCompany::query()->sole();
        foreach ([DB::table('shop_company_people')->value('email'), DB::table('shop_companies')->value('details')] as $kept) {
            $this->assertStringNotContainsString('Example', str_replace('ada@example.com', 'Example', (string) $kept), 'encrypted');
        }
        $this->get('/wholesale')->assertSee('We look at it');
        $this->get('/wholesale/order')->assertNotFound();
        $list = ShopPriceList::query()->create(['name' => 'Example prices']);

        $this->signIn($this->staff(Role::StoreManager))->get('/admin/shop/wholesale')->assertForbidden();
        $this->put('/admin/shop/wholesale/companies/'.$company->id, ['do' => 'accept', 'price_list' => $list->id])->assertForbidden();
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->get('/admin/shop/wholesale')->assertOk()->assertSee('Example Ltd');
        $this->get('/admin/shop/wholesale/companies/'.$company->id)->assertOk()->assertSee('ada@example.com')->assertSee('EX-1')->assertSee('Example words about uniforms.');
        $this->put('/admin/shop/wholesale/companies/'.$company->id, ['do' => 'accept'])->assertSessionHasErrors('price_list');
        $this->put('/admin/shop/wholesale/companies/'.$company->id, ['do' => 'accept', 'price_list' => $list->id, 'manager' => $owner->id, 'answer' => 'Example answer.'])->assertSessionHasNoErrors();
        $this->assertTrue($company->refresh()->isOpen());
        Mail::assertSent(ShopCompanyNews::class, fn (ShopCompanyNews $mail) => $mail->hasTo('ada@example.com') && str_contains($mail->render(), 'Example answer.'));
        $this->assertDatabaseHas('audit_logs', ['event' => 'shop.company']);
        $this->as('ada@example.com')->get('/wholesale')->assertSee('Example Ltd')->assertSee($owner->name);
        $this->get('/wholesale/order')->assertOk();
        $this->signIn($owner)->put('/admin/shop/wholesale/companies/'.$company->id, ['do' => 'close', 'answer' => 'Example goodbye.'])->assertSessionHasNoErrors();
        $this->as('ada@example.com')->get('/wholesale/order')->assertNotFound();
        $this->get('/wholesale')->assertOk()->assertSee('Example goodbye.');
    }

    public function test_only_prices_the_owner_typed_count_and_more_pieces_get_the_price_for_more(): void
    {
        $shirt = $this->shirt();
        $this->company($shirt);
        ShopDiscount::query()->create(['name' => 'Ten off', 'kind' => 'percent', 'percent' => 10, 'active' => true]);
        Setting::put('shop.minimum', ['NGN' => 9900000000]);
        $this->as('ada@example.com')->get('/wholesale/order')->assertOk()->assertSee('₦8,000')->assertSee('₦6,000')->assertSee('From 10 pieces');
        $this->orders($shirt, ['M' => 5, 'L' => 4])->assertSessionHasErrors('pieces');
        $this->orders($shirt, ['M' => 25, 'L' => 5])->assertSessionHasNoErrors();
        $order = ShopOrder::query()->sole();
        $this->assertSame([30 * 800000, 200000, 30 * 800000 + 200000, 'ada@example.com'], [$order->items_minor, $order->delivery_minor, $order->amount_minor, $order->email], 'no discount of the shop on top, and its smallest order is for other buyers');
        $this->orders($shirt, ['M' => 25, 'L' => 5])->assertRedirect('/shop/order/'.$order->uuid);
        $this->assertSame(1, ShopOrder::query()->count(), 'pressed twice');
        $this->orders($shirt, ['M' => 45, 'L' => 5]);
        $this->assertSame(50 * 600000, ShopOrder::query()->latest('id')->firstOrFail()->items_minor);
        $this->assertSame(1000000, $shirt->refresh()->price_minor, 'the price in the shop stays');
        $this->assertSame(['PO-77', 'PO-77'], DB::table('shop_company_orders')->pluck('po_number')->all());
        // The way to the payment page is the one of every order, also for more pieces than a cart takes.
        $this->get('/shop/pay/'.$order->uuid)->assertRedirectContains('checkout.paystack.com');
        $this->assertSame(['company' => 'Example Ltd', 'tax_number' => 'TAX1', 'street' => '2 Example Road', 'city' => 'Lagos', 'country' => 'NG'], $order->billing);
        // The shop itself still sells twenty at most.
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'M', 'quantity' => 21])->assertSessionHasErrors();
    }

    public function test_nobody_orders_more_than_is_there_or_below_the_smallest_amount(): void
    {
        $shirt = $this->shirt();
        $this->company($shirt, ['least' => ['NGN' => 20000000]]);
        $this->as('ada@example.com');
        $this->orders($shirt, ['L' => 31])->assertSessionHasErrors('pieces');
        $this->orders($shirt, ['M' => 10])->assertSessionHasErrors('pieces');
        $this->orders($shirt, ['M' => 25], ['currency' => 'USD'])->assertSessionHasErrors('currency');
        $this->orders($shirt, [])->assertSessionHasErrors('pieces');
        $this->post('/wholesale/order', ['currency' => 'NGN', 'pieces' => [$shirt->id => ['x' => 25]]] + self::TO)->assertSessionHasErrors('pieces');
        $this->assertSame(0, ShopOrder::query()->count());
        $this->orders($shirt, ['M' => 25])->assertSessionHasNoErrors();
        $this->assertSame(1, ShopOrder::query()->count());
        $shirt->update(['published' => false]);
        $this->orders($shirt, ['M' => 26])->assertSessionHasErrors('pieces');
    }

    public function test_a_company_order_earns_no_points_and_shows_in_the_statement(): void
    {
        Setting::put('shop.loyalty', ['every' => ['NGN' => 100000], 'worth' => ['NGN' => 100], 'least' => 1, 'months' => null, 'since' => null]);
        $shirt = $this->shirt();
        $this->company($shirt);
        $this->as('ada@example.com');
        $this->orders($shirt, ['M' => 10], ['po_number' => '=1+1']);
        $order = ShopOrder::query()->sole();
        app(ShopCheckout::class)->markPaid($order, 'nms-'.$order->uuid);
        $this->assertSame(0, DB::table('loyalty_entries')->count());
        $this->get('/wholesale')->assertSee($order->number())->assertSee('=1+1');
        $csv = $this->get('/wholesale/statement')->assertOk()->streamedContent();
        $this->assertStringContainsString($order->number(), $csv);
        $this->assertStringContainsString('82000.00', $csv);
        $this->assertStringContainsString(",'=1+1,", $csv, 'nothing runs as a formula in a spreadsheet program');
        $this->get('/wholesale/order?again='.$order->id)->assertOk()->assertSee('value="10"', false);
        $this->as('eve@example.com')->get('/wholesale/statement')->assertNotFound();
        // The same buyer collects points in the shop as before.
        $own = $this->as('ada@example.com')->buys($this->song());
        app(ShopCheckout::class)->markPaid($own, 'nms-'.$own->uuid);
        $this->assertSame(1, DB::table('loyalty_entries')->count());
    }

    public function test_colleagues_see_and_order_only_as_they_may(): void
    {
        $shirt = $this->shirt();
        $company = $this->company($shirt);
        $this->as('ben@example.com')->get('/wholesale/order')->assertNotFound();
        $this->as('ada@example.com')->post('/wholesale/people', ['name' => 'Ben', 'email' => 'ben@example.com'])->assertSessionHasNoErrors();
        $ben = ShopCompanyPerson::query()->where('email_hash', $this->hash('ben@example.com'))->sole();
        $this->assertFalse($ben->may_order);
        $this->as('ben@example.com')->get('/wholesale/order')->assertOk();
        $this->orders($shirt, ['M' => 10])->assertForbidden();
        $this->post('/wholesale/people', ['name' => 'Eve', 'email' => 'eve@example.com'])->assertForbidden();
        $this->as('ada@example.com')->put('/wholesale/people/'.$ben->id, ['may_order' => 1])->assertSessionHasNoErrors();
        $this->as('ben@example.com')->orders($shirt, ['M' => 10])->assertSessionHasNoErrors();
        $order = ShopOrder::query()->sole();
        $this->assertSame('ben@example.com', $order->email);
        $other = ShopCompany::query()->create(['name' => 'Other Ltd', 'status' => ShopCompany::ACCEPTED, 'price_list_id' => $company->price_list_id]);
        $eve = $other->people()->create(['email_hash' => $this->hash('eve@example.com'), 'email' => 'eve@example.com', 'name' => 'Eve', 'is_main' => true, 'may_order' => true]);
        $this->as('ada@example.com')->delete('/wholesale/people/'.$eve->id)->assertNotFound();
        $this->post('/wholesale/people', ['name' => 'Eve', 'email' => 'eve@example.com'])->assertSessionHasErrors('email');
        // The main person cannot leave the company without anybody.
        $this->delete('/wholesale/people/'.$company->people()->where('is_main', true)->value('id'))->assertForbidden();
        $this->as('eve@example.com')->get('/wholesale/order?again='.$order->id)->assertOk()->assertDontSee('value="10"', false);
        $this->get('/wholesale')->assertDontSee($order->number());
        // Nobody stays in a company against their will.
        $this->as('ben@example.com')->delete('/wholesale/people/'.$ben->id)->assertSessionHasNoErrors();
        $this->get('/wholesale/order')->assertNotFound();
    }

    public function test_a_company_asks_for_a_price_and_orders_at_the_price_the_owner_typed(): void
    {
        $shirt = $this->shirt();
        $this->company($shirt);
        $this->as('ada@example.com')->post('/wholesale/quotes', ['pieces' => $this->pieces($shirt, ['M' => 200]), 'currency' => 'NGN', 'words' => 'With our logo, please.'])->assertSessionHasNoErrors();
        $quote = ShopQuote::query()->sole();
        $at = '/wholesale/quotes/'.$quote->uuid;
        $this->get($at)->assertOk()->assertSee('We look at it');
        $this->post($at, self::TO)->assertSessionHasErrors('quote');
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->get('/admin/shop/wholesale/quotes/'.$quote->id)->assertOk()->assertSee('With our logo, please.');
        $line = $quote->lines()->sole();
        $offer = ['do' => 'offer', 'prices' => [$line->id => '4500.50'], 'valid_until' => now()->addDays(10)->toDateString(), 'answer' => 'Example offer.'];
        $this->put('/admin/shop/wholesale/quotes/'.$quote->id, ['prices' => [$line->id => '']] + $offer)->assertSessionHasErrors();
        $this->put('/admin/shop/wholesale/quotes/'.$quote->id, $offer)->assertSessionHasNoErrors();
        Mail::assertSent(ShopCompanyNews::class, fn (ShopCompanyNews $mail) => str_contains($mail->render(), $at));
        $this->as('eve@example.com')->get($at)->assertNotFound();
        $this->as('ada@example.com')->get($at)->assertSee('₦4,500.50')->assertSee('Example offer.');
        $this->travel(12)->days();
        $this->as('ada@example.com')->post($at, self::TO)->assertSessionHasErrors('quote');
        $this->travelBack();
        $this->as('ada@example.com')->post($at, self::TO + ['po_number' => 'PO-78'])->assertSessionHasNoErrors();
        $order = ShopOrder::query()->sole();
        $this->assertSame(200 * 450050, $order->items_minor);
        $this->assertSame(ShopQuote::ORDERED, $quote->refresh()->status);
        $this->post($at, ['street' => '9 Other Street'] + self::TO + ['po_number' => 'PO-78'])->assertRedirect('/shop/order/'.$order->uuid);
        $this->assertSame(1, ShopOrder::query()->count(), 'an offer is ordered once');
        // What was offered and ordered does not change any more.
        $this->signIn($owner)->put('/admin/shop/wholesale/quotes/'.$quote->id, ['prices' => [$line->id => '1']] + $offer)->assertSessionHasErrors('do');
        $this->assertSame(450050, $line->refresh()->unit_minor);
    }

    /** An offer the owner typed for this company, good for 20 days. */
    private function offered(ShopCompany $company, Product $shirt): ShopQuote
    {
        $quote = ShopQuote::query()->create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'company_id' => $company->id, 'person_id' => $company->people()->value('id'), 'currency' => 'NGN', 'status' => ShopQuote::OFFERED, 'valid_until' => now()->addDays(20)]);
        $quote->lines()->create(['product_id' => $shirt->id, 'name' => 'Example shirt', 'option' => 'M', 'quantity' => 200, 'unit_minor' => 450000]);

        return $quote;
    }

    public function test_an_offer_whose_order_nobody_paid_in_time_can_be_ordered_again(): void
    {
        $shirt = $this->shirt();
        $quote = $this->offered($this->company($shirt), $shirt);
        $at = '/wholesale/quotes/'.$quote->uuid;
        $this->as('ada@example.com')->post($at, self::TO)->assertSessionHasNoErrors();
        $first = ShopOrder::query()->sole();
        $this->get($at)->assertSee('Open the order')->assertDontSee('Order now');
        $this->travel(26)->hours();
        $this->get('/wholesale')->assertOk()->assertSee('You have an offer');
        $this->get($at)->assertOk()->assertSee('You have an offer')->assertSee('Order now')->assertDontSee('Open the order');
        $this->post($at, ['street' => '9 Right Street'] + self::TO)->assertSessionHasNoErrors();
        $second = ShopOrder::query()->latest('id')->firstOrFail();
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('9 Right Street', $second->delivery['street']);
        $this->assertSame([ShopQuote::ORDERED, $second->id], [$quote->refresh()->status, $quote->order_id]);
        $this->assertTrue($second->canBePaid());
    }

    public function test_an_offer_whose_first_order_was_paid_after_all_is_not_ordered_twice(): void
    {
        $shirt = $this->shirt();
        $quote = $this->offered($this->company($shirt), $shirt);
        $at = '/wholesale/quotes/'.$quote->uuid;
        $this->as('ada@example.com')->post($at, self::TO)->assertSessionHasNoErrors();
        $order = ShopOrder::query()->sole();
        $this->opens($order);
        $this->travel(26)->hours();
        // A bank transfer that arrived late, and Paystack's message about it did not reach us.
        $this->atPaystack($order->refresh());
        $this->as('ada@example.com')->post($at, self::TO)->assertRedirect('/shop/order/'.$order->uuid);
        $this->assertSame(1, ShopOrder::query()->count());
        $this->assertTrue($order->refresh()->isPaid());
    }

    public function test_without_an_answer_about_the_first_payment_there_is_no_second_order(): void
    {
        $shirt = $this->shirt();
        $quote = $this->offered($this->company($shirt), $shirt);
        $at = '/wholesale/quotes/'.$quote->uuid;
        $this->as('ada@example.com')->post($at, self::TO)->assertSessionHasNoErrors();
        $this->opens(ShopOrder::query()->sole());
        $this->travel(26)->hours();
        $this->down = true;
        $this->as('ada@example.com')->post($at, self::TO)->assertSessionHasErrors('quote');
        $this->assertSame(1, ShopOrder::query()->count());
        $this->down = false;
        $this->post($at, self::TO)->assertSessionHasNoErrors();
        $this->assertSame(2, ShopOrder::query()->count(), 'they know of no payment, so the offer is free');
    }

    public function test_the_owner_can_renew_an_offer_whose_order_nobody_paid(): void
    {
        $shirt = $this->shirt();
        $quote = $this->offered($this->company($shirt), $shirt);
        $at = '/wholesale/quotes/'.$quote->uuid;
        $this->as('ada@example.com')->post($at, self::TO)->assertSessionHasNoErrors();
        $this->travel(21)->days();
        $this->get($at)->assertSee('The offer is over');
        $office = '/admin/shop/wholesale/quotes/'.$quote->id;
        $this->signIn($this->staff(Role::Owner))->get($office)->assertOk()->assertSee('Nobody paid their order in time.')->assertSee('Send this offer');
        $this->put($office, ['do' => 'offer', 'prices' => [$quote->lines()->value('id') => '4600'], 'valid_until' => now()->addDays(5)->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame([ShopQuote::OFFERED, null], [$quote->refresh()->status, $quote->order_id]);
        $this->as('ada@example.com')->post($at, self::TO)->assertSessionHasNoErrors();
        $this->assertSame(200 * 460000, ShopOrder::query()->latest('id')->firstOrFail()->items_minor);
    }

    public function test_two_offers_or_two_numbers_are_two_orders(): void
    {
        $shirt = $this->shirt();
        $company = $this->company($shirt);
        foreach (['PO-1' => $this->offered($company, $shirt), 'PO-2' => $this->offered($company, $shirt)] as $number => $quote) {
            $this->as('ada@example.com')->post('/wholesale/quotes/'.$quote->uuid, self::TO + ['po_number' => $number])->assertSessionHasNoErrors();
        }
        $this->orders($shirt, ['M' => 10], ['po_number' => 'PO-3'])->assertSessionHasNoErrors();
        $this->orders($shirt, ['M' => 10], ['po_number' => 'PO-4'])->assertSessionHasNoErrors();
        $this->orders($shirt, ['M' => 10], ['po_number' => 'PO-4'])->assertSessionHasNoErrors();
        $this->assertSame(['PO-1', 'PO-2', 'PO-3', 'PO-4'], DB::table('shop_company_orders')->orderBy('order_id')->pluck('po_number')->all(), 'a second press makes no second order');
    }

    public function test_a_company_that_reads_german_gets_its_emails_in_german(): void
    {
        $shirt = $this->shirt();
        $quote = $this->offered($this->company($shirt), $shirt);
        foreach (['/wholesale/order', '/wholesale/quotes/'.$quote->uuid] as $page) {
            $this->as('ada@example.com')->get($page)->assertOk()->assertSee('name="language" value="" data-language', false);
        }
        $this->orders($shirt, ['M' => 10], ['language' => 'de'])->assertSessionHasNoErrors();
        $this->post('/wholesale/quotes/'.$quote->uuid, self::TO + ['language' => 'de'])->assertSessionHasNoErrors();
        $this->assertSame(['de', 'de'], ShopOrder::query()->pluck('language')->all());
    }

    public function test_what_a_company_told_us_goes_after_13_months_unless_it_still_buys_here(): void
    {
        $this->freezeSecond();
        $made = fn (string $name, string $status, ?\Illuminate\Support\Carbon $answered) => ShopCompany::query()->create(['name' => $name, 'status' => $status, 'answered_at' => $answered]);
        $made('Refused', ShopCompany::REFUSED, now());
        $made('Closed', ShopCompany::CLOSED, now());
        $made('Never answered', ShopCompany::ASKED, null);
        $made('Buys here', ShopCompany::ACCEPTED, now());
        $this->travelTo(now()->addMonthsNoOverflow(13));
        Companies::prune();
        $this->assertSame(4, ShopCompany::query()->count());
        $this->travel(1)->days();
        Companies::prune();
        $this->assertSame(['Buys here'], ShopCompany::query()->pluck('name')->all());
        $this->get('/privacy')->assertOk()->assertSee('13 months after we said no, closed your company’s account or got a request we never answered')->assertSee('Somebody in your company can add you with your name and email address.');
    }

    public function test_nobody_reads_that_a_request_arrived_when_it_did_not(): void
    {
        $this->as('ada@example.com')->post('/wholesale', self::ASK)->assertSessionHas('message', 'We got your request.');
        $this->flushSession();
        $this->as('ada@example.com')->post('/wholesale', ['company' => 'Other Ltd'] + self::ASK)->assertRedirect('/wholesale')->assertSessionMissing('message');
        ShopCompany::query()->sole()->update(['status' => ShopCompany::CLOSED]);
        $this->post('/wholesale', self::ASK)->assertSessionMissing('message');
        $this->get('/wholesale')->assertSee('Your company account is closed.');
    }

    public function test_the_owner_types_price_lists(): void
    {
        $shirt = $this->shirt();
        $this->signIn($this->staff(Role::Owner))->post('/admin/shop/wholesale/lists', ['name' => 'For schools'])->assertSessionHasNoErrors();
        $list = ShopPriceList::query()->sole();
        $at = '/admin/shop/wholesale/lists/'.$list->id;
        $this->get($at)->assertOk()->assertSee('Example shirt');
        $this->post($at, ['product' => $shirt->id, 'currency' => 'NGN', 'from_quantity' => 10, 'price' => '0'])->assertSessionHasErrors('price');
        $this->post($at, ['product' => $shirt->id, 'currency' => 'NGN', 'from_quantity' => 10, 'price' => '8,000.50'])->assertSessionHasNoErrors();
        $this->assertSame(800050, $list->lines()->sole()->unit_minor);
        $this->post($at, ['product' => $shirt->id, 'currency' => 'NGN', 'from_quantity' => 10, 'price' => '7000'])->assertSessionHasNoErrors();
        $line = $list->lines()->sole();
        $this->assertSame([10, 700000], [$line->from_quantity, $line->unit_minor], 'the same step again changes its price');
        $this->put($at, ['name' => 'For schools', 'least' => ['NGN' => '100000', 'USD' => '', 'EUR' => '']])->assertSessionHasNoErrors();
        $this->assertSame(['NGN' => 10000000], $list->refresh()->least);
        $this->delete($at.'/'.$line->id)->assertSessionHasNoErrors();
        $this->assertSame(0, $list->lines()->count());
        $this->signIn($this->staff(Role::CommercialManager))->post($at, ['product' => $shirt->id, 'currency' => 'NGN', 'from_quantity' => 1, 'price' => '1'])->assertForbidden();
        $this->company($shirt);
        $used = ShopCompany::query()->sole()->price_list_id;
        $this->signIn($this->staff(Role::Owner))->delete('/admin/shop/wholesale/lists/'.$used)->assertSessionHasErrors('list');
        $this->delete($at)->assertSessionHasNoErrors();
        $this->assertSame([$used], ShopPriceList::query()->pluck('id')->all());
    }

    public function test_a_rule_can_tell_the_office_about_companies(): void
    {
        ShopRule::query()->create(['name' => 'Companies', 'event' => 'company_asks', 'steps' => ['email'], 'is_on' => true, 'on_since' => now()->subMinute()]);
        Setting::put('shop.notify_email', 'office@example.com');
        $this->as('ada@example.com')->post('/wholesale', self::ASK);
        $this->artisan('shop:rules');
        Mail::assertSent(\App\Mail\ShopRuleNotice::class, 1);
    }

    public function test_a_person_who_deletes_their_account_is_forgotten_and_their_data_is_in_the_file(): void
    {
        $shirt = $this->shirt();
        $company = $this->company($shirt);
        $company->people()->create(['email_hash' => $this->hash('ben@example.com'), 'email' => 'ben@example.com', 'name' => 'Ben', 'may_order' => true]);
        $file = $this->as('ada@example.com')->get('/reader/data')->streamedContent();
        $this->assertStringContainsString('Example Ltd', $file);
        $company->update(['details' => ['phone' => '+234 800', 'words' => 'I am Ada.'] + $company->details]);
        $quote = ShopQuote::query()->create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'company_id' => $company->id, 'person_id' => $company->people->firstWhere('is_main', true)?->id, 'currency' => 'NGN', 'words' => 'Ada asks.']);
        $this->delete('/reader', ['sure' => 1])->assertRedirect('/');
        $this->assertTrue(ShopCompanyPerson::query()->sole()->is_main, 'somebody else looks after the company account');
        $this->assertSame(['tax_number' => 'TAX1', 'street' => '2 Example Road', 'city' => 'Lagos', 'country' => 'NG'], $company->refresh()->details, 'the company stays, what one person wrote goes');
        $this->assertNull($quote->refresh()->words);
        Companies::forgetBuyer($this->hash('ben@example.com'));
        $this->assertSame(0, ShopCompany::query()->count());
    }

    public function test_companies_read_all_of_it_in_german(): void
    {
        $shirt = $this->shirt();
        $pages = [(string) $this->get('/wholesale')->getContent(), (string) $this->as('ada@example.com')->get('/wholesale')->getContent()];
        $this->company($shirt, ['least' => ['NGN' => 100]]);
        $pages[] = $form = (string) $this->get('/wholesale/order')->assertOk()->getContent();
        $this->assertLessThan(strpos($form, 'formnovalidate'), strpos($form, '<button>Continue'), 'the Enter key orders and does not ask for a price');
        $this->orders($shirt, ['M' => 10])->assertSessionHasNoErrors();
        $this->post('/wholesale/quotes', ['pieces' => $this->pieces($shirt, ['M' => 200]), 'currency' => 'NGN']);
        $pages[] = (string) $this->get('/wholesale')->assertOk()->getContent();
        $quote = ShopQuote::query()->sole();
        $pages[] = (string) $this->get('/wholesale/quotes/'.$quote->uuid)->assertOk()->getContent();
        $quote->lines()->update(['unit_minor' => 5]);
        $quote->update(['status' => ShopQuote::OFFERED, 'valid_until' => now()->addDays(3)]);
        $pages[] = (string) $this->get('/wholesale/quotes/'.$quote->uuid)->assertOk()->getContent();
        $own = ['Example words for companies.', 'Example Ltd', 'Example shirt', 'Ada Obi', 'ada@example.com', 'PO-77', 'M', 'L'];
        $missing = [];
        foreach ($pages as $page) {
            foreach ($this->sentences($page) as $sentence) {
                if (! in_array($sentence, $own, true) && $this->phrase('de', $sentence) === null) {
                    $missing[$sentence] = true;
                }
            }
        }
        $this->assertSame([], array_keys($missing));
    }
}
