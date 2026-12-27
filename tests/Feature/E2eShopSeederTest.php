<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Models\User;
use Database\Seeders\E2eShopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/** The pretend shop of the browser checks can never reach the live site. */
class E2eShopSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_does_nothing_on_a_live_or_staging_site(): void
    {
        $users = User::query()->count();
        foreach (['production', 'staging'] as $where) {
            app()->detectEnvironment(fn () => $where);
            try {
                app(E2eShopSeeder::class)->run();
                $this->fail('The pretend shop was made on '.$where.'.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('only for local or testing', $e->getMessage());
            }
        }
        $this->assertSame([0, 0, $users], [Product::query()->count(), ShopOrder::query()->count(), User::query()->count()]);
        $this->assertNull(Setting::get('shop.delivery'));
    }

    public function test_it_never_touches_a_shop_that_has_products(): void
    {
        Storage::fake('local');
        Product::query()->create(['name' => 'Something real', 'slug' => 'something-real', 'type' => 'clothing', 'price_minor' => 1000, 'currency' => 'USD', 'published' => true]);
        $this->expectExceptionMessage('There are products already.');
        app(E2eShopSeeder::class)->run();
    }
}
