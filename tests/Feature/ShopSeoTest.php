<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Media;
use App\Models\Product;
use App\Models\Setting;
use App\Support\ShopSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** What search engines, link previews and Google's shopping list read about the shop. The news keeps its own addresses. */
class ShopSeoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['site.indexable' => true, 'membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 900000]]);
    }

    private function picture(string $name, string $status = 'approved'): Media
    {
        return Media::query()->create(['uuid' => (string) Str::uuid(), 'status' => $status, 'original_name' => "$name.jpg", 'mime' => 'image/jpeg', 'size' => 1, 'width' => 900, 'height' => 900,
            'sha256' => hash('sha256', $name), 'alt' => 'x', 'credit' => 'Own', 'license' => 'Own', 'scan_status' => 'clean', 'uploaded_by' => $this->staff(Role::Owner)->id,
            'variants' => [['format' => 'jpeg', 'width' => 900, 'height' => 900, 'path' => "media/$name/900.jpg"]]]);
    }

    private function shirt(array $with = []): Product
    {
        return Product::query()->create($with + ['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'price_minor' => 1000000, 'currency' => 'NGN', 'options' => ['M' => 9, 'L' => 0], 'published' => true, 'media_id' => (Media::query()->first() ?? $this->picture('front'))->id]);
    }

    /** @return list<array<string, mixed>> every block of structured data on a page */
    private function schemas(string $url): array
    {
        preg_match_all('#<script type="application/ld\\+json"[^>]*>(.*?)</script>#s', (string) $this->get($url)->assertOk()->getContent(), $found);

        return array_map(fn (string $json) => json_decode($json, true, flags: JSON_THROW_ON_ERROR), $found[1]);
    }

    public function test_the_sitemap_lists_products_with_their_pictures_and_no_hidden_ones(): void
    {
        $shirt = $this->shirt();
        $this->shirt(['name' => 'Hidden shirt', 'slug' => 'hidden-shirt', 'published' => false]);
        $this->get('/sitemaps/pages.xml')->assertOk()->assertSee('<loc>'.$shirt->url().'</loc>', false)->assertSee('<image:loc>'.e($shirt->media->url(1200)).'</image:loc>', false)->assertDontSee('hidden-shirt');
        // The news keeps its sitemaps.
        $this->get('/sitemap.xml')->assertOk()->assertSee('/sitemaps/pages.xml');
        $this->get('/news-sitemap.xml')->assertOk()->assertDontSee('/shop');
        $this->get('/feed.xml')->assertOk()->assertDontSee('/shop/');
    }

    public function test_a_product_page_has_its_path_as_structured_data_and_shares_its_own_picture(): void
    {
        $shirt = $this->shirt();
        $path = collect($this->schemas('/shop/example-shirt'))->firstWhere('@type', 'BreadcrumbList');
        $this->assertSame([['Home', route('home')], ['Shop', route('shop')], ['Example shirt', $shirt->url()]], array_map(fn (array $i) => [$i['name'], $i['item']], $path['itemListElement']));
        $page = $this->get('/shop/example-shirt');
        $page->assertSee('<meta property="og:image" content="'.e($shirt->media->url(1200)).'">', false)->assertSee('<meta property="og:image:width"', false)->assertDontSee('brand/og-default.jpg');
        $shirt->update(['media_id' => null]);
        app(\App\Services\ContentCache::class)->bump();
        $this->get('/shop/example-shirt')->assertSee('brand/og-default.jpg');
    }

    public function test_filtered_lists_stay_out_of_search_engines_and_point_to_the_shop(): void
    {
        $this->shirt();
        $this->get('/shop')->assertSee('<meta name="robots" content="index', false);
        $this->get('/shop?type=clothing')->assertSee('noindex', false)->assertSee('<link rel="canonical" href="'.route('shop').'">', false);
        $this->get('/shop?q=shirt')->assertSee('noindex', false);
    }

    public function test_an_archived_product_leaves_the_site_the_sitemap_and_the_list(): void
    {
        $shirt = $this->shirt();
        $this->get('/shop/feed.xml')->assertSee('example-shirt');
        $this->signIn($this->staff(Role::Owner))->post('/admin/shop/'.$shirt->id.'/archive')->assertSessionHasNoErrors()->assertRedirect();
        auth()->logout();
        $this->flushSession();
        $this->get('/shop/example-shirt')->assertNotFound();
        $this->get('/sitemaps/pages.xml')->assertDontSee('example-shirt');
        $this->get('/shop/feed.xml')->assertDontSee('example-shirt');
    }

    public function test_the_list_for_google_shopping_has_only_real_products_at_the_pages_own_price(): void
    {
        $shirt = $this->shirt(['summary' => 'Example text & more']);
        $this->shirt(['name' => 'No picture', 'slug' => 'no-picture', 'media_id' => null]);
        $this->shirt(['name' => 'Only a design', 'slug' => 'only-a-design', 'design_preview' => true]);
        $this->shirt(['name' => 'Sold on another site', 'slug' => 'elsewhere', 'buy_url' => 'https://example.com/x']);
        $this->shirt(['name' => 'No price yet', 'slug' => 'no-price', 'price_minor' => null]);
        $response = $this->get('/shop/feed.xml')->assertOk();
        $this->assertStringStartsWith('application/xml', (string) $response->headers->get('Content-Type'));
        $xml = simplexml_load_string((string) $response->getContent());
        $items = $xml->channel->item;
        $this->assertCount(2, $items, 'one line for each size of the one real product');
        $of = fn (int $i) => $items[$i]->children('http://base.google.com/ns/1.0');
        $this->assertSame(['Example shirt', 'Example text & more', $shirt->url(), '10000.00 NGN', 'in_stock', 'M', 'new'], [(string) $of(0)->title, (string) $of(0)->description, (string) $of(0)->link, (string) $of(0)->price, (string) $of(0)->availability, (string) $of(0)->size, (string) $of(0)->condition]);
        $this->assertSame(['out_of_stock', 'L'], [(string) $of(1)->availability, (string) $of(1)->size]);
        $this->assertSame((string) $of(0)->item_group_id, (string) $of(1)->item_group_id);
        $this->assertNotSame((string) $of(0)->id, (string) $of(1)->id);
        $this->assertSame($shirt->media->url(1200), (string) $of(0)->image_link);
        $offer = collect($this->schemas('/shop/example-shirt'))->firstWhere('@type', 'Product')['offers'];
        $this->assertSame(['10000.00', 'NGN'], [$offer['price'], $offer['priceCurrency']]);
        Setting::put(ShopSwitch::Feed->key(), false);
        $this->get('/shop/feed.xml')->assertNotFound();
    }
}
