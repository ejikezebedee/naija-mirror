<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductReview;
use App\Models\Setting;
use App\Models\ProductCollection;
use App\Models\ShopOrder;
use App\Services\Comments\CommentGuard;
use App\Services\Shop\ShopCheckout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\ReadsPhrases;
use Tests\TestCase;

/** The names the owner gave to products and collections stay as they are in every language: no machine may translate them. */
class ShopNamesStayTest extends TestCase
{
    use ReadsPhrases, RefreshDatabase;

    private const NAMES = ['Example After Dark', 'Example Pulse Club', 'Ada Example'];

    /** @var array<string, string> what a machine would get to see, with the page it stands on */
    private array $seen = [];

    private function look(string $page, string $inside = '//body'): void
    {
        $html = (string) $this->get($page, ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->getContent();
        $this->assertStringContainsString('Example', $html, $page);
        preg_match('~<title([^>]*)>(.*?)</title>~s', $html, $title);
        if (isset($title[2]) && ! str_contains($title[1], 'translate="no"')) {
            $html .= '<p>'.$title[2].'</p>';
        }
        foreach ($this->sentences($html, $inside) as $sentence) {
            // Our own sentences with a gap for the name leave it alone.
            if (str_replace(self::NAMES, '', $sentence) !== $sentence && $this->phrase('de', $sentence) === null) {
                $this->seen[$sentence] = $page;
            }
        }
    }

    public function test_names_of_products_and_collections_are_never_translated(): void
    {
        Mail::fake();
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 2500000]]);
        $club = ProductCollection::query()->create(['name' => 'Example Pulse Club', 'slug' => 'example-club', 'published' => true]);
        $one = null;
        foreach (['dark' => ['M' => 5, 'L' => 0], 'more' => ['M' => 5], 'gone' => ['M' => 0], 'plain' => null] as $slug => $sizes) {
            $product = Product::query()->create(['name' => 'Example After Dark', 'slug' => $slug, 'type' => 'clothing', 'price_minor' => 850000, 'currency' => 'NGN', 'options' => $sizes, 'stock' => $sizes === null ? 5 : null, 'published' => true, 'design_preview' => true, 'collection_id' => $club->id]);
            $one ??= $product;
        }
        ProductReview::query()->create(['product_id' => $one->id, 'email_hash' => 'x', 'name' => 'Ada Example', 'stars' => 4, 'text' => 'Good', 'status' => 'approved']);
        foreach (['/shop', '/shop/dark', '/shop/gone', '/shop/dark/quick', '/shop/compare?p[]=dark&p[]=more', $club->url(), '/shop/suggest?q=example', '/shop/dark'] as $page) {
            $this->look($page);
        }
        $this->look('/shop/seen?not=more');
        $this->post('/cart', ['product' => $one->id, 'option' => 'M', 'quantity' => 2, 'drawer' => '1']);
        $this->look('/cart/drawer');
        $this->look('/cart');

        $hash = app(CommentGuard::class)->emailHash('ada@example.com');
        $order = ShopOrder::query()->forceCreate(['uuid' => (string) \Str::uuid(), 'provider' => 'paystack', 'email_hash' => $hash, 'email' => 'ada@example.com', 'currency' => 'NGN', 'amount_minor' => 1050000, 'items_minor' => 850000, 'delivery_minor' => 200000,
            'needs_delivery' => true, 'delivery' => ['name' => 'Ada Obi', 'country' => 'NG', 'street' => '1 Example Street', 'city' => 'Enugu', 'region' => '', 'postcode' => '', 'phone' => '+234 800']]);
        $order->items()->create(['product_id' => $one->id, 'name' => $one->name, 'option' => 'M', 'quantity' => 2, 'unit_minor' => 425000]);
        app(ShopCheckout::class)->markPaid($order, 'nms-'.$order->uuid);
        app(ShopCheckout::class)->markSent($order->refresh(), null);
        $this->look('/shop/order/'.$order->uuid);
        $this->look('/shop/order/'.$order->uuid.'/return');
        $this->look('/shop/order/'.$order->uuid.'/withdraw');
        $this->withReader($hash);
        $this->look('/reader');
        $this->assertSame([], $this->seen);
        // The title of the tab has the name in it.
        foreach (['/shop/dark', $club->url()] as $page) {
            $this->get($page)->assertSee('<title translate="no">Example', false);
        }
        $this->get('/shop')->assertDontSee('<title translate', false);
    }
}
