<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Setting;
use App\Models\SizeChart;
use App\Services\Shop\Legal\SizeTable;
use App\Support\ShopSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Buying without leaving the list: the quick look, "Add to cart" on the list, and the cart that slides in. */
class ShopQuickTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 900000]]);
    }

    private function shirt(array $with = []): Product
    {
        return Product::query()->create($with + ['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'price_minor' => 850000, 'currency' => 'NGN', 'options' => ['M' => 5, 'XL' => 0], 'published' => true]);
    }

    public function test_a_product_without_sizes_can_be_added_from_the_list_and_one_with_sizes_opens_the_quick_look(): void
    {
        $this->shirt();
        $cap = $this->shirt(['name' => 'Plain cap', 'slug' => 'plain-cap', 'options' => null, 'stock' => 4]);
        $page = $this->get('/shop')->assertOk()->assertSee('data-quick="'.route('shop.quick', 'example-shirt').'"', false)->assertSee('Choose a size')->assertSee('assets/shop.js', false);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-add'), 'only the cap can be added at once');
        $page->assertSee('<input type="hidden" name="product" value="'.$cap->id.'"><button>Add to cart', false);
    }

    public function test_the_quick_look_is_a_piece_of_a_page_with_everything_needed_to_buy(): void
    {
        $this->shirt(['summary' => 'Soft and green.']);
        $this->get('/shop/example-shirt/quick')->assertOk()->assertHeader('X-Robots-Tag')->assertSee('Soft and green.')->assertSee('value="M" required', false)->assertSee('XL (sold out)')->assertSee('₦8,500')
            ->assertSee('data-add', false)->assertDontSee('<html', false);
        $this->shirt(['slug' => 'gone', 'options' => ['M' => 0]]);
        $this->get('/shop/gone/quick')->assertOk()->assertSee('Sold out')->assertDontSee('Add to cart');
        $this->shirt(['slug' => 'hidden', 'published' => false]);
        $this->get('/shop/hidden/quick')->assertNotFound();
    }

    public function test_the_quick_look_shows_the_size_table_of_the_product(): void
    {
        $shirt = $this->shirt();
        $chart = SizeChart::query()->create(['name' => 'Example sizes', 'measured' => 'garment'] + SizeTable::read("Size; Chest (cm)\nM; 96"));
        $shirt->label()->create(['size_chart_id' => $chart->id]);
        $this->get('/shop/example-shirt')->assertOk()->assertSee('Chest');
        $this->get('/shop/example-shirt/quick')->assertOk()->assertSee('Chest')->assertSee('96');
    }

    public function test_adding_with_the_script_answers_with_the_cart_that_slides_in(): void
    {
        $shirt = $this->shirt();
        $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json, text/html'];
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'M', 'quantity' => 2, 'drawer' => '1'], $ajax)->assertRedirect(route('shop.cart.drawer'));
        $page = $this->get('/cart/drawer', $ajax)->assertOk()->assertSee('Example shirt is in your cart.')->assertSee('Size M')->assertSee('₦17,000')->assertSee('data-count="2"', false)->assertDontSee('<html', false);
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        // What is wrong is said beside the button.
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'XL', 'drawer' => '1'], $ajax)->assertUnprocessable()->assertJsonPath('message', 'This size is sold out.');
    }

    public function test_the_address_of_the_drawer_leads_a_person_to_the_cart(): void
    {
        $this->get('/cart/drawer')->assertRedirect(route('shop.cart'));
    }

    public function test_the_switch_puts_everything_back_to_whole_pages(): void
    {
        Setting::put(ShopSwitch::Quick->key(), false);
        $shirt = $this->shirt();
        $this->get('/shop')->assertOk()->assertDontSee('data-quick', false)->assertDontSee('data-drawer', false);
        $this->get('/shop/example-shirt')->assertOk()->assertDontSee('data-add', false)->assertSee('Add to cart');
        $this->get('/shop/example-shirt/quick')->assertNotFound();
        $this->get('/cart/drawer')->assertNotFound();
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'M', 'drawer' => '1'])->assertRedirect(route('shop.cart'));
    }
}
