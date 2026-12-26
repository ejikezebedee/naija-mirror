<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductReview;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Services\Shop\ShopFigures;
use App\Support\ShopSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Often bought together, popular this week, what buyers say, what this browser looked at, comparing and sharing. */
class ShopDiscoverTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, Product> */
    private array $all = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 900000]]);
        foreach (['Aso', 'Bamboo', 'Cedar', 'Dune', 'Ebony', 'Fern', 'Gold', 'Hazel', 'Iroko'] as $i => $name) {
            $this->all[$i] = Product::query()->create(['name' => $name.' shirt', 'slug' => Str::lower($name), 'type' => 'clothing', 'price_minor' => 850000, 'currency' => 'NGN', 'options' => ['M' => 50], 'colour' => $i < 3 ? 'Green' : 'Colour '.$name, 'published' => true]);
        }
    }

    /** @param  list<int>  $which */
    private function order(array $which, string $status = ShopOrder::PAID, int $daysAgo = 1, int $minor = 850000): void
    {
        $order = ShopOrder::query()->create(['uuid' => (string) Str::uuid(), 'email' => 'ada@example.com', 'email_hash' => Str::random(8), 'status' => $status, 'currency' => 'NGN', 'items_minor' => $minor, 'amount_minor' => $minor, 'delivery_minor' => 0, 'provider' => 'paystack', 'provider_reference' => Str::random(12)]);
        $order->forceFill(['paid_at' => $status === ShopOrder::PAID ? now()->subDays($daysAgo) : null])->save();
        foreach ($which as $n) {
            $order->items()->create(['product_id' => $this->all[$n]->id, 'name' => $this->all[$n]->name, 'option' => 'M', 'quantity' => 1, 'unit_minor' => $minor]);
        }
    }

    public function test_often_bought_together_needs_three_real_orders(): void
    {
        $this->order([0, 5]);
        $this->order([0, 5]);
        $this->order([0, 5], ShopOrder::PENDING);
        $this->order([0, 5], ShopOrder::PAID, 1, 0);
        $this->get('/shop/aso')->assertOk()->assertDontSee('Often bought together');
        $this->order([0, 5, 6]);
        $this->assertSame([$this->all[5]->id], app(ShopFigures::class)->boughtWith($this->all[0]->id));
        $page = $this->get('/shop/aso')->assertSee('Often bought together');
        $this->assertSame(['Fern shirt'], $page->viewData('together')->pluck('name')->all());
        $this->assertNotContains('Fern shirt', $page->viewData('others')->pluck('name')->all(), 'not twice on one page');
        Setting::put(ShopSwitch::Discover->key(), false);
        $this->get('/shop/aso')->assertDontSee('Often bought together')->assertDontSee('Compare with others');
    }

    public function test_popular_this_week_shows_only_what_is_not_a_bestseller_already(): void
    {
        foreach ([0, 1, 2, 3] as $n) {
            $this->order([$n], ShopOrder::PAID, 30);
            $this->order([$n], ShopOrder::PAID, 30);
        }
        $this->get('/shop')->assertSee('Bestsellers')->assertDontSee('Popular this week');
        foreach ([4, 5, 6, 7] as $n) {
            $this->order([$n]);
        }
        $front = $this->get('/shop')->assertSee('Popular this week')->viewData('front');
        $this->assertEqualsCanonicalizing(['Ebony shirt', 'Fern shirt', 'Gold shirt', 'Hazel shirt'], $front['week']->pluck('name')->all());
    }

    public function test_the_newest_approved_reviews_stand_in_the_shop_good_or_bad(): void
    {
        $this->get('/shop')->assertDontSee('What buyers say');
        foreach ([['Five good words here', 5, 'approved'], ['Not what I hoped for', 2, 'approved'], ['Nobody read this yet', 5, 'waiting']] as $i => [$text, $stars, $status]) {
            ProductReview::query()->create(['product_id' => $this->all[$i]->id, 'email_hash' => 'reader'.$i, 'name' => 'Ada', 'stars' => $stars, 'text' => $text, 'status' => $status]);
        }
        $this->get('/shop')->assertSeeInOrder(['What buyers say', 'Not what I hoped for', 'Five good words here'])->assertDontSee('Nobody read this yet');
        $this->all[1]->update(['published' => false]);
        $this->get('/shop')->assertDontSee('Not what I hoped for');
    }

    public function test_a_product_page_brings_what_this_browser_looked_at_and_what_is_like_it(): void
    {
        $this->get('/shop/aso')->assertSee('data-seen="'.route('shop.seen', ['not' => 'aso']).'"', false)->assertDontSee('You looked at');
        $this->get('/shop/bamboo');
        $page = $this->get('/shop/seen?not=bamboo')->assertOk()->assertSee('You looked at')->assertSee('Like what you looked at');
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        $this->assertSame(['Aso shirt'], $page->viewData('looked')->pluck('name')->all());
        $this->assertSame('Cedar shirt', $page->viewData('like')->first()->name, 'the same colour stands first');
        $this->flushSession();
        $this->get('/shop/seen?not=bamboo')->assertOk()->assertDontSee('You looked at')->assertDontSee('Like what');
        Setting::put(ShopSwitch::Looked->key(), false);
        $this->get('/shop/seen')->assertNotFound();
        $this->get('/shop/aso')->assertDontSee('data-seen', false);
    }

    public function test_products_are_compared_side_by_side(): void
    {
        $this->all[0]->update(['specs' => ['material' => 'Linen']]);
        $this->all[1]->update(['options' => ['M' => 0, 'L' => 2]]);
        $this->get('/shop/compare')->assertOk()->assertSee('Choose the first product')->assertSee('noindex', false);
        $page = $this->get(route('shop.compare', ['p' => ['aso', 'bamboo', 'aso', 'missing']]))->assertOk()->assertSeeInOrder(['Aso shirt', 'Bamboo shirt', 'Price', '₦8,500', 'Material', 'Linen']);
        $this->assertCount(2, $page->viewData('chosen'));
        $this->assertCount(4, $this->get(route('shop.compare', ['p' => ['aso', 'bamboo', 'cedar', 'dune', 'ebony']]))->viewData('chosen'));
        $this->get('/shop/compare?p=aso')->assertOk();
        $this->get('/shop/compare?p[][x]=1')->assertOk();
        $this->all[0]->update(['published' => false]);
        $this->get(route('shop.compare', ['p' => ['aso']]))->assertDontSee('Aso shirt');
        Setting::put(ShopSwitch::Discover->key(), false);
        $this->get('/shop/compare')->assertNotFound();
    }

    public function test_a_product_can_be_shared_without_anything_from_other_sites_on_the_page(): void
    {
        $page = $this->get('/shop/aso?utm_source=x')->assertSee('https://wa.me/?text=Aso%20shirt%0A'.rawurlencode($this->all[0]->url()), false)->assertSee('data-copy-link="'.$this->all[0]->url().'"', false);
        $this->assertDoesNotMatchRegularExpression('/<(script|img|iframe)[^>]+(facebook|whatsapp|x\.com)/i', (string) $page->getContent());
    }

    public function test_the_shops_own_pages_never_become_the_address_of_a_product(): void
    {
        foreach (['Compare', 'Seen', 'Suggest'] as $name) {
            $this->assertNotSame(Str::lower($name), Product::freeSlug($name));
        }
    }

    public function test_brand_for_whom_and_limited_edition_show_only_what_the_owner_wrote(): void
    {
        $this->get('/shop')->assertDontSee('name="brand"', false)->assertDontSee('Limited edition');
        $this->all[0]->update(['specs' => ['brand' => 'Mirror Line', 'for' => 'Women', 'edition' => '50 pieces, numbered by hand']]);
        $this->all[1]->update(['specs' => ['brand' => 'Mirror Line', 'for' => 'Children']]);
        $this->get('/shop')->assertSee('name="brand"', false)->assertSee('name="for"', false)->assertSee('Limited edition');
        $this->assertCount(2, $this->get('/shop?brand=mirror-line')->viewData('products'));
        $this->assertSame(['Aso shirt'], $this->get('/shop?for=women')->viewData('products')->pluck('name')->all());
        $this->assertCount(2, $this->get('/shop?q=mirror+line')->viewData('products'));
        $this->get('/shop/aso')->assertSeeInOrder(['Limited edition', '50 pieces, numbered by hand'])->assertSee('"brand":{"@type":"Brand","name":"Mirror Line"}', false);
        $this->get('/shop/cedar')->assertSee('"brand":{"@type":"Brand","name":"'.config('app.name').'"}', false);
    }
}
