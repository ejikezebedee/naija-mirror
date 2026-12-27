<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Product;
use App\Models\ProductCollection;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Services\Comments\CommentGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Commerce milestone 06: what the owner puts at the top of the shop (App\Services\Shop\ShopFront). */
class ShopFrontTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, Product> */
    private array $shirts = [];

    private function shirts(int $many): void
    {
        for ($n = 1; $n <= $many; $n++) {
            $this->shirts[$n] = Product::query()->create(['name' => "Shirt $n", 'slug' => "shirt-$n", 'type' => 'clothing', 'price_minor' => 1000, 'currency' => 'USD', 'published' => true, 'position' => $n]);
        }
    }

    private function choose(array $with, Role|string $role = Role::Owner): \Illuminate\Testing\TestResponse
    {
        return $this->signIn($this->staff($role))->put(route('admin.shop.front'), $with);
    }

    private function names(string $key): array
    {
        return collect($this->get(route('shop'))->assertOk()->viewData('front')[$key])->pluck('name')->all();
    }

    private function sold(Product $product, int $quantity, array $with = []): void
    {
        $order = ShopOrder::query()->forceCreate($with + ['uuid' => (string) Str::uuid(), 'provider' => 'paystack', 'email' => 'ada@example.com', 'email_hash' => app(CommentGuard::class)->emailHash('ada@example.com'), 'currency' => 'USD',
            'items_minor' => 1000, 'delivery_minor' => 0, 'amount_minor' => 1000, 'status' => ShopOrder::PAID, 'paid_at' => now(), 'needs_delivery' => false]);
        $order->items()->create(['product_id' => $product->id, 'name' => $product->name, 'quantity' => $quantity, 'unit_minor' => 1000]);
    }

    public function test_a_new_shop_shows_only_its_products(): void
    {
        $this->shirts(3);
        $this->get(route('shop'))->assertOk()->assertDontSee('Featured')->assertDontSee('New arrivals')->assertDontSee('Bestsellers')->assertDontSee('shop-banner', false);
    }

    public function test_featured_products_come_first_and_once(): void
    {
        $this->shirts(3);
        $this->choose(['featured' => [$this->shirts[3]->id]])->assertRedirect(route('admin.shop'))->assertSessionHasNoErrors();
        $page = $this->get(route('shop'))->assertSee('Featured')->assertSee('More products');
        $main = strstr((string) $page->getContent(), '<main');
        $this->assertSame(1, substr_count($main, '<a href="'.$this->shirts[3]->url().'" translate="no">Shirt 3</a>'));
        $this->assertLessThan(strpos($main, '>Shirt 1</a>'), strpos($main, '>Shirt 3</a>'));
        // Hidden products and searches never show the front.
        $this->shirts[3]->update(['published' => false]);
        $this->assertSame([], $this->names('featured'));
        $this->get(route('shop', ['q' => 'shirt']))->assertDontSee('Featured')->assertDontSee('Shirt 3');
        $this->choose(['featured' => []]);
        $this->assertSame([], Setting::get('shop.front')['featured']);
    }

    public function test_the_banner_is_shown_on_its_days_only_and_leads_somewhere_that_is_on_show(): void
    {
        $this->shirts(2);
        $this->travelTo('2026-12-24 12:00:00');
        $this->choose(['banner' => ['title' => 'Independence <Day>', 'text' => 'Three days only.', 'to' => 'product:'.$this->shirts[2]->id, 'from' => '2026-12-25T00:00', 'until' => '2026-12-27T00:00']])->assertSessionHasNoErrors();
        $this->get(route('shop'))->assertDontSee('Independence');
        $this->travelTo('2026-12-25 00:00:01');
        $this->get(route('shop'))->assertSee('Independence &lt;Day&gt;', false)->assertSee('Three days only.')->assertSee('class="shop-banner"', false);
        $this->assertSame($this->shirts[2]->url(), $this->get(route('shop'))->viewData('front')['banner']['url']);
        $this->shirts[2]->update(['published' => false]);
        $this->assertNull($this->get(route('shop'))->viewData('front')['banner']['url']);
        $this->travelTo('2026-12-27 00:00:01');
        $this->get(route('shop'))->assertDontSee('Independence');
    }

    public function test_a_banner_can_lead_to_a_collection(): void
    {
        $this->shirts(1);
        $collection = ProductCollection::query()->create(['name' => 'Signature', 'slug' => 'signature']);
        $this->choose(['banner' => ['title' => 'New', 'to' => 'collection:'.$collection->id]])->assertSessionHasNoErrors();
        $this->assertNull($this->get(route('shop'))->viewData('front')['banner']['url'], 'An empty collection has no page.');
        $this->shirts[1]->update(['collection_id' => $collection->id]);
        $this->assertSame($collection->url(), $this->get(route('shop'))->viewData('front')['banner']['url']);
    }

    public function test_wrong_choices_are_refused_and_change_nothing(): void
    {
        $this->shirts(1);
        foreach ([['featured' => [999]], ['banner' => ['title' => 'x', 'to' => 'https://example.com']], ['banner' => ['title' => 'x', 'to' => 'product:999']], ['banner' => ['title' => '', 'text' => 'Only a text']], ['banner' => ['title' => 'x', 'from' => '2026-12-27T00:00', 'until' => '2026-12-25T00:00']], ['banner' => ['title' => str_repeat('x', 81)]]] as $wrong) {
            $this->choose($wrong)->assertSessionHasErrors();
        }
        $this->assertNull(Setting::get('shop.front'));
        $this->choose(['featured' => []], 'warehouse_manager')->assertForbidden();
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop'))->assertOk()->assertSee('Front of the shop');
    }

    public function test_new_arrivals_appear_in_a_shop_with_enough_products_and_can_be_switched_off(): void
    {
        $this->shirts(7);
        $this->assertSame([], $this->names('arrivals'));
        $this->shirts[8] = Product::query()->create(['name' => 'Shirt 8', 'slug' => 'shirt-8', 'type' => 'clothing', 'published' => true, 'position' => 0]);
        $this->assertSame(['Shirt 8', 'Shirt 7', 'Shirt 6', 'Shirt 5'], $this->names('arrivals'));
        $this->signIn($this->staff(Role::Owner))->put(route('admin.shop.switches'), ['switches' => ['arrivals' => 0]])->assertSessionHasNoErrors();
        $this->assertSame([], $this->names('arrivals'));
    }

    public function test_bestsellers_are_counted_from_real_paid_orders_only(): void
    {
        $this->shirts(9);
        $this->sold($this->shirts[1], 1);
        $this->sold($this->shirts[2], 5);
        $this->sold($this->shirts[3], 3);
        $this->sold($this->shirts[4], 90, ['provider' => 'practice']);
        $this->sold($this->shirts[5], 90, ['status' => ShopOrder::PENDING, 'paid_at' => null]);
        $this->sold($this->shirts[6], 90, ['status' => ShopOrder::REFUNDED, 'refunded_at' => now()]);
        $this->sold($this->shirts[7], 90, ['paid_at' => now()->subDays(91)]);
        $this->assertSame([], $this->names('best'), 'Three products are not enough for a row that means something.');
        $this->sold($this->shirts[8], 2);
        $this->assertSame(['Shirt 2', 'Shirt 3', 'Shirt 8', 'Shirt 1'], $this->names('best'));
        $this->shirts[2]->update(['published' => false]);
        $this->assertSame([], $this->names('best'));
    }

    public function test_free_downloads_are_no_bestsellers(): void
    {
        $this->shirts(8);
        foreach ([1, 2, 3, 4] as $n) {
            $this->sold($this->shirts[$n], 1, ['provider' => 'free', 'amount_minor' => 0, 'items_minor' => 0]);
        }
        $this->assertSame([], $this->names('best'));
    }

    public function test_a_featured_product_is_not_repeated_in_the_rows_the_site_fills(): void
    {
        $this->shirts(9);
        foreach ([1, 2, 3, 4, 5] as $n) {
            $this->sold($this->shirts[$n], 10 - $n);
        }
        $this->choose(['featured' => [$this->shirts[9]->id, $this->shirts[1]->id]]);
        $this->assertSame(['Shirt 8', 'Shirt 7', 'Shirt 6', 'Shirt 5'], $this->names('arrivals'));
        $this->assertSame(['Shirt 2', 'Shirt 3', 'Shirt 4', 'Shirt 5'], $this->names('best'));
    }

    public function test_the_form_keeps_what_was_unticked_when_a_box_was_wrong(): void
    {
        $this->shirts(1);
        $this->choose(['featured' => [$this->shirts[1]->id]]);
        $ticked = 'name="featured[]" value="'.$this->shirts[1]->id.'" checked';
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop'))->assertSee($ticked, false);
        $this->from(route('admin.shop'))->followingRedirects()->put(route('admin.shop.front'), ['banner' => ['title' => '', 'text' => 'Only a text']])->assertOk()->assertSee('Only a text')->assertDontSee($ticked, false);
    }

    public function test_the_banner_can_always_be_removed_and_a_lost_place_is_told(): void
    {
        $this->shirts(1);
        $this->choose(['banner' => ['title' => 'Old news', 'to' => 'product:'.$this->shirts[1]->id]]);
        $this->shirts[1]->update(['archived_at' => now(), 'published' => false]);
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop'))->assertSee('Old news')->assertSee('The page this banner led to is gone.');
        $this->choose(['banner' => ['title' => '', 'text' => '', 'to' => '', 'from' => '', 'until' => '']])->assertSessionHasNoErrors();
        $this->get(route('shop'))->assertDontSee('Old news');
    }
}
