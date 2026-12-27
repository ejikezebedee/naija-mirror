<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\Setting;
use App\Models\ShopDiscount;
use App\Services\Shop\SearchWords;
use App\Support\ShopSwitch;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/** Suggestions while somebody searches, the owner's other words, counted searches, and the filters for stars, offers and countries. */
class ShopSuggestTest extends TestCase
{
    use RefreshDatabase;

    private Product $green;

    private Product $black;

    private Product $song;

    protected function setUp(): void
    {
        parent::setUp();
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 900000]]);
        $this->green = $this->product('Emerald Orbit', ['colour' => 'Emerald Green']);
        $this->black = $this->product('Night Orbit', ['colour' => 'Black']);
        $this->song = $this->product('Harbour Song', ['type' => 'music', 'options' => null, 'file_path' => 'shop/x.mp3', 'file_name' => 'x.mp3']);
    }

    private function product(string $name, array $with = []): Product
    {
        return Product::query()->create($with + ['name' => $name, 'slug' => \Illuminate\Support\Str::slug($name), 'type' => 'clothing', 'price_minor' => 850000, 'currency' => 'NGN', 'options' => ['M' => 5], 'published' => true]);
    }

    /** @return list<string> */
    private function found(array $query): array
    {
        return $this->withHeader('User-Agent', 'Mozilla/5.0 (Example)')->get(route('shop', $query))->assertOk()->viewData('products')->pluck('name')->all();
    }

    public function test_products_are_suggested_while_somebody_types(): void
    {
        $this->get('/shop/suggest?q=orb')->assertOk()->assertHeader('X-Robots-Tag')->assertSee('Emerald Orbit')->assertSee('Night Orbit')->assertDontSee('Harbour Song')->assertSee('₦8,500')->assertDontSee('<html', false);
        $this->get('/shop/suggest?q=zzzz')->assertOk()->assertSee('Nothing in the shop fits');
        $this->get('/shop/suggest')->assertOk()->assertDontSee('Emerald Orbit');
        $this->get('/shop')->assertSee('data-suggest="'.route('shop.suggest').'"', false);
        $this->assertSame(0, DB::table('shop_searches')->count(), 'typing is not counted, only a search');
        Setting::put(ShopSwitch::Suggest->key(), false);
        $this->get('/shop/suggest?q=orb')->assertNotFound();
        $this->get('/shop')->assertDontSee('data-suggest', false);
    }

    /** A screen reader reads an option as one thing: a link inside it would be a second one that nobody can reach. */
    public function test_a_suggestion_is_the_link_itself_and_holds_nothing_else_to_press(): void
    {
        $page = $this->get('/shop/suggest?q=orb')->assertOk()->getContent();
        $this->assertSame(2, preg_match_all('/<a role="option" aria-selected="false" [^>]*tabindex="-1"/', (string) $page));
        $this->assertStringNotContainsString('<li role="option"', (string) $page);
    }

    /** Every letter asks for suggestions. Counted together with the orders, twenty letters would close the checkout for a minute. */
    public function test_typing_in_the_search_and_changing_the_cart_never_close_the_checkout(): void
    {
        for ($i = 0; $i < 61; $i++) {
            $this->get('/shop/suggest?q=orb')->assertOk();
        }
        for ($i = 0; $i < 20; $i++) {
            $this->post('/cart', ['product' => $this->green->id, 'option' => 'M'])->assertRedirect();
        }
        // Each keeps its own limit. A test has a new session every time, so this is the wider limit of one network.
        for ($i = 0; $i < 60; $i++) {
            $this->post('/cart/checkout')->assertRedirect();
        }
        $this->post('/cart/checkout')->assertTooManyRequests();
        $this->post('/cart', ['product' => $this->green->id, 'option' => 'M'])->assertRedirect();
    }

    public function test_words_of_other_languages_and_the_owners_own_words_find_the_same_thing(): void
    {
        $this->assertSame(['Emerald Orbit'], $this->found(['q' => 'grün']));
        $this->assertSame(['Night Orbit'], $this->found(['q' => 'negra']));
        $this->assertSame(['Harbour Song'], $this->found(['q' => 'Lieder']));
        $this->assertSame([], $this->found(['q' => 'agbada']));
        $owner = $this->signIn($this->staff(Role::Owner))->withSession(['mfa.verified_at' => now()->timestamp]);
        $owner->put(route('admin.shop.search.update'), ['words' => "agbada = emerald orbit\n\nNightwear=night"])->assertSessionHasNoErrors()->assertRedirect(route('admin.shop.search'));
        $this->assertSame(['Emerald Orbit'], $this->found(['q' => 'agbada']), 'every word of the meaning must fit');
        $this->assertSame(['Night Orbit'], $this->found(['q' => 'nightwear']));
        $this->put(route('admin.shop.search.update'), ['words' => 'two words = shirt'])->assertSessionHasErrors('words');
        $this->assertSame(2, count(SearchWords::own()));
    }

    /** A search by somebody at this address, always in a new session. */
    private function search(string $words, int $person = 1): void
    {
        $this->flushSession();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.'.$person.'.7']);
        $this->found(['q' => $words]);
    }

    public function test_searches_are_counted_by_people_and_without_anything_about_them(): void
    {
        foreach ([1, 1, 1, 2] as $person) {
            $this->search(' Orbit ', $person);
            $this->search('orbit', $person);
        }
        $this->search('spaceship');
        $this->search('ada@example.com');
        $this->search('0801 234 5678');
        $rows = DB::table('shop_searches')->orderBy('words')->get();
        $this->assertSame(['orbit', 'spaceship'], $rows->pluck('words')->all(), 'no address and no phone number');
        $this->assertSame(2, (int) $rows[0]->times, 'two people, however often they press and however many sessions they start');
        $this->assertEqualsCanonicalizing(['id', 'day', 'words', 'times', 'found', 'exact'], array_keys((array) $rows[0]));
        $this->signIn($this->staff(Role::Owner))->withSession(['mfa.verified_at' => now()->timestamp])->get(route('admin.shop.search'))->assertOk()->assertSeeInOrder(['Found nothing', 'spaceship', 'Found something', 'orbit']);
    }

    public function test_one_address_cannot_fill_the_list(): void
    {
        foreach (range(1, SearchWords::MOST_A_PERSON + 5) as $n) {
            $this->search('word'.$n);
        }
        $this->assertSame(SearchWords::MOST_A_PERSON, DB::table('shop_searches')->count());
    }

    public function test_signs_and_accents_do_not_make_one_person_count_twice(): void
    {
        foreach (['orbit', 'orbit!', '"Orbit"', 'orbit ...', 'Órbit', '- orbit -'] as $words) {
            $this->search($words);
        }
        $this->search('orbit?', 2);
        $this->search('!!!');
        $this->search('(0801) 234-5678');
        $this->assertSame([['orbit', 2]], DB::table('shop_searches')->get()->map(fn (object $r) => [$r->words, (int) $r->times])->all());
    }

    public function test_somebody_over_the_limit_writes_nothing_more(): void
    {
        foreach (range(1, SearchWords::MOST_A_PERSON) as $n) {
            $this->search('word'.$n);
        }
        $written = [];
        Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$written) {
            if (str_contains($event->key, 'shop:searched')) {
                $written[] = $event->key;
            }
        });
        $this->search('one word more');
        $this->assertSame([], $written);
        $this->search('somebody else', 2);
        $this->assertNotSame([], $written, 'the check above would see it');
    }

    public function test_what_visitors_typed_never_appears_however_often(): void
    {
        foreach (['orbit', 'orbit rubbish', 'night', 'www.example.com'] as $words) {
            DB::table('shop_searches')->insert(['day' => now()->toDateString(), 'words' => $words, 'times' => 500, 'found' => 2, 'exact' => true]);
        }
        $this->get('/shop/suggest')->assertOk()->assertDontSee('suggest-words', false);
        $this->get('/shop')->assertOk()->assertDontSee('rubbish');
    }

    public function test_the_owner_chooses_the_words_shown_first(): void
    {
        $this->signIn($this->staff(Role::Owner))->withSession(['mfa.verified_at' => now()->timestamp]);
        $this->put(route('admin.shop.search.first'), ['first' => " Orbit \n\nblack   shirt\norbit\nNothing like this"])->assertRedirect(route('admin.shop.search'));
        $this->assertSame(['Orbit', 'black shirt', 'Nothing like this'], SearchWords::first());
        $this->get(route('admin.shop.search'))->assertSee('Words shown first')->assertSee('Nothing like this');
        $this->get('/shop/suggest')->assertSeeInOrder(['Orbit', 'black shirt'])->assertDontSee('Nothing like this');
        $this->get('/shop/suggest?q=night')->assertDontSee('black shirt');
        $this->put(route('admin.shop.search.first'), ['first' => implode("\n", range(1, SearchWords::MOST_FIRST + 1))])->assertSessionHasErrors('first');
        $this->put(route('admin.shop.search.first'), ['first' => ''])->assertSessionHasNoErrors();
        $this->assertSame([], SearchWords::first());
        $this->signIn($this->staff(Role::Author))->withSession(['mfa.verified_at' => now()->timestamp])->put(route('admin.shop.search.first'), ['first' => 'Orbit'])->assertForbidden();
    }

    public function test_programs_are_not_counted(): void
    {
        $this->withHeader('User-Agent', 'Googlebot/2.1')->get(route('shop', ['q' => 'night']));
        $this->assertSame(0, DB::table('shop_searches')->count());
    }

    public function test_old_counts_are_deleted(): void
    {
        DB::table('shop_searches')->insert([['day' => now()->subDays(91)->toDateString(), 'words' => 'old'], ['day' => now()->subDays(89)->toDateString(), 'words' => 'new']]);
        $this->artisan('shop:marketing')->assertSuccessful();
        $this->assertSame(['new'], DB::table('shop_searches')->pluck('words')->all());
    }

    public function test_only_people_who_market_the_shop_see_the_searches(): void
    {
        $this->signIn($this->staff(Role::Correspondent))->withSession(['mfa.verified_at' => now()->timestamp])->get(route('admin.shop.search'))->assertForbidden();
    }

    public function test_filter_by_stars_counts_approved_reviews_only(): void
    {
        $this->get('/shop')->assertDontSee('4 stars or more');
        foreach ([[$this->green, 5, 'approved'], [$this->green, 4, 'approved'], [$this->black, 3, 'approved'], [$this->song, 5, 'waiting']] as $i => [$product, $stars, $status]) {
            ProductReview::query()->create(['product_id' => $product->id, 'email_hash' => 'reader'.$i, 'name' => 'Ada', 'stars' => $stars, 'text' => 'Example words', 'status' => $status]);
        }
        $this->get('/shop')->assertSee('4 stars or more')->assertSee('4.5 out of 5');
        $this->assertSame(['Emerald Orbit'], $this->found(['stars' => '4']));
        $this->assertEqualsCanonicalizing(['Emerald Orbit', 'Night Orbit'], $this->found(['stars' => '3']));
    }

    public function test_an_offer_is_told_with_all_its_conditions_and_one_with_a_code_never(): void
    {
        $offer = ShopDiscount::query()->create(['name' => 'Green week', 'code' => null, 'kind' => 'percent', 'percent' => 10, 'products' => [$this->green->id], 'minimum' => ['NGN' => 1000000], 'once' => true, 'active' => true, 'ends_at' => now()->addDays(3)]);
        ShopDiscount::query()->create(['name' => 'Secret one', 'code' => 'SECRET', 'kind' => 'percent', 'percent' => 50, 'active' => true]);
        $until = $offer->ends_at->copy()->setTimezone(config('site.display_timezone'))->format('j F Y');
        $text = '10% less. For orders from ₦10,000. Once for each customer. For some products only. Until '.$until.'.';
        $this->get('/shop')->assertSee('Offers now')->assertSeeText($text)->assertDontSee('Secret one')->assertDontSee('SECRET');
        $this->get('/shop/emerald-orbit')->assertSeeText($text);
        $this->get('/shop/night-orbit')->assertDontSee('Green week');
        $this->assertSame(['Emerald Orbit'], $this->found(['offer' => '1']));
        $offer->update(['ends_at' => now()->subMinute()]);
        $this->get('/shop')->assertDontSee('Green week');
        $offer->update(['ends_at' => null]);
        Setting::put(ShopSwitch::Offers->key(), false);
        $this->get('/shop')->assertDontSee('Green week');
    }

    public function test_a_country_the_shop_sends_nothing_to_leaves_what_can_be_downloaded(): void
    {
        $this->get('/shop')->assertDontSee('Send it to');
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000]]);
        $this->get('/shop')->assertSee('Send it to');
        $this->assertSame(['Harbour Song'], $this->found(['to' => 'GH']));
        $this->assertCount(3, $this->found(['to' => 'NG']));
    }
}
