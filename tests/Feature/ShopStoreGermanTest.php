<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ReadsPhrases;
use Tests\TestCase;

/** The pieces of the shop that come while somebody shops are in our own German words too, like its pages (ShopGermanTest). */
class ShopStoreGermanTest extends TestCase
{
    use ReadsPhrases, RefreshDatabase;

    /** @var array<string, string> */
    private array $missing = [];

    /** @param  list<string>  $names  what the owner or a buyer wrote */
    private function look(string $page, array $names = [], string $inside = '//body'): void
    {
        $html = (string) $this->get($page, ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->getContent();
        foreach ($this->sentences($html, $inside) as $sentence) {
            if (preg_match('/[a-z]{3}/i', str_replace(['Example shirt', 'Example words', ...$names], '', $sentence)) === 1 && $this->phrase('de', $sentence) === null) {
                $this->missing[$sentence] = $page;
            }
        }
    }

    /** What shop.js writes itself. */
    private function script(): void
    {
        preg_match_all("/(?:NM\.say\([a-z.]+, |NM\.dialog\('[a-z-]+', |textContent = |button\()'([^']{3,})'/i", (string) file_get_contents(public_path('assets/shop.js')), $found);
        $this->assertNotEmpty($found[1]);
        foreach ($found[1] as $sentence) {
            if ($this->phrase('de', $sentence) === null) {
                $this->missing[$sentence] = 'shop.js';
            }
        }
    }

    public function test_every_piece_is_there_in_german(): void
    {
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['USD' => 500, 'NGN' => 200000], 'abroad' => ['USD' => 2500, 'NGN' => 2500000]]);
        $shirt = Product::query()->create(['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'price_minor' => 1000, 'currency' => 'USD', 'other_prices' => ['NGN' => 850000], 'options' => ['M' => 5, 'L' => 2, 'XL' => 0], 'summary' => 'Example words', 'published' => true]);
        Product::query()->create(['name' => 'Example shirt', 'slug' => 'gone', 'type' => 'clothing', 'price_minor' => 1000, 'currency' => 'USD', 'options' => ['M' => 0], 'published' => true]);
        $picture = \App\Models\Media::query()->create(['uuid' => (string) \Str::uuid(), 'status' => 'approved', 'original_name' => 'a.jpg', 'mime' => 'image/jpeg', 'size' => 1, 'width' => 900, 'height' => 900, 'sha256' => hash('sha256', 'a'), 'alt' => 'x', 'credit' => 'Own', 'license' => 'Own', 'scan_status' => 'clean', 'uploaded_by' => $this->staff(\App\Enums\Role::Owner)->id]);
        $views = array_fill_keys(array_keys(array_slice(Product::VIEWS, 1)), $picture->id);
        Product::query()->create(['name' => 'Example shirt', 'slug' => 'drawn', 'type' => 'clothing', 'price_minor' => 1000, 'currency' => 'USD', 'options' => ['M' => 5], 'published' => true, 'design_preview' => true, 'media_id' => $picture->id, 'pictures' => $views]);
        $this->look('/shop/drawn', [], '//main');
        $this->look('/shop/drawn/quick');
        $this->look('/shop/example-shirt/quick');
        $this->look('/shop/gone/quick');
        $this->look('/cart/drawer');
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'M', 'quantity' => 2, 'drawer' => '1']);
        $this->look('/cart/drawer');
        // Suggestions, offers, stars and the newest filters.
        \App\Models\ProductReview::query()->create(['product_id' => $shirt->id, 'email_hash' => 'x', 'name' => 'Example words', 'stars' => 4, 'text' => 'Example words', 'status' => 'approved']);
        foreach ([['percent', ['percent' => 10, 'first_order' => true, 'once' => true, 'products' => [$shirt->id]]], ['amount', ['amounts' => ['NGN' => 50000], 'minimum' => ['NGN' => 1000000], 'min_pieces' => 2]], ['delivery', ['zone' => 'home']],
            ['buy_get', ['buy_pieces' => 2, 'get_pieces' => 1, 'zone' => 'abroad']], ['buy_get', ['buy_pieces' => 2, 'get_pieces' => 1, 'percent' => 50, 'ends_at' => now()->addDays(2)]]] as [$kind, $more]) {
            \App\Models\ShopDiscount::query()->create($more + ['name' => 'Example words', 'kind' => $kind, 'active' => true]);
        }
        foreach (range(1, 7) as $n) {
            Product::query()->create(['name' => 'Example shirt', 'slug' => 'more-'.$n, 'type' => 'clothing', 'price_minor' => 1000, 'currency' => 'USD', 'options' => ['M' => 9], 'published' => true]);
        }
        $this->look('/shop/suggest?q=example');
        $this->look('/shop/suggest?q=zzzz');
        $this->look('/shop', [], '//main');
        $this->look('/shop?offer=1', [], '//main');
        $this->look('/shop/example-shirt', [], '//main');
        $this->look('/shop/compare', [], '//main');
        $this->look('/shop/compare?p[]=example-shirt', [], '//main');
        $this->look('/shop/compare?p[]=example-shirt&p[]=gone', [], '//main');
        $this->get('/shop/more-1');
        $this->look('/shop/seen?not=more-1');
        $this->script();
        if (($list = getenv('PHRASES_TO')) !== false) {
            file_put_contents($list, json_encode($this->missing, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        $this->assertSame([], $this->missing, 'not in public/assets/phrases/de.json');
    }
}
