<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\ProductLabel;
use App\Models\ProductRecall;
use App\Models\Setting;
use App\Models\ShopMaker;
use App\Models\ShopTicket;
use App\Models\SizeChart;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ChecksAccess;
use Tests\Support\TakesReturns;
use Tests\TestCase;

/** Commerce milestone 17: everybody can use the shop, also with a screen reader or only a keyboard. Runs with every other test. */
class ShopAccessibilityTest extends TestCase
{
    use ChecksAccess, RefreshDatabase, TakesReturns;

    /** @var array<string, list<string>> */
    private array $wrong = [];

    private function look(string $page): void
    {
        $found = $this->barriers((string) $this->get($page)->assertOk()->getContent());
        if ($found !== []) {
            $this->wrong[(string) preg_replace('/[0-9a-f-]{36}/', '*', $page)] = array_values(array_unique($found));
        }
    }

    private function open(): \App\Models\Product
    {
        Mail::fake();
        Storage::fake('local');
        $this->rules(['days' => 14, 'pays' => 'buyer', 'pays_fault' => 'shop']);
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['USD' => 500, 'NGN' => 200000], 'abroad' => ['USD' => 2500, 'NGN' => 2500000]]);
        Setting::put('shop.terms', 'Example words');
        $shirt = $this->shirt(['other_prices' => ['NGN' => 1500000], 'size_guide' => ['M' => [52, 72], 'L' => [55, 74]], 'studio' => StudioTest::STUDIO]);
        $chart = SizeChart::query()->create(['name' => 'Example', 'measured' => 'body', 'columns' => [['name' => 'Chest', 'unit' => 'cm']], 'sizes' => [['size' => 'M', 'cells' => ['96-100']]]]);
        $maker = ShopMaker::query()->create(['name' => 'Example', 'address' => 'Example', 'country' => 'DE', 'contact' => 'maker@example.com']);
        ProductLabel::query()->create(['product_id' => $shirt->id, 'size_chart_id' => $chart->id, 'maker_id' => $maker->id, 'warnings' => 'Example', 'care' => ['wash' => '30'], 'fibres' => [['part' => null, 'fibres' => [['name' => 'Cotton', 'percent' => 100]]]]]);

        return $shirt;
    }

    public function test_the_pages_of_the_shop_have_no_barrier_a_program_can_find(): void
    {
        $shirt = $this->open();
        foreach (['/shop', '/shop?q=shirt', '/shop/'.$shirt->slug, '/shop/'.$shirt->slug.'/design', '/shop/help', '/shop/withdraw', '/shop/recalls', '/cart'] as $page) {
            $this->look($page);
        }
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'M', 'quantity' => 2])->assertSessionHasNoErrors();
        $this->look('/cart');
        $song = \App\Models\Product::query()->create(['name' => 'Example song', 'slug' => 'example-song', 'type' => 'music', 'price_minor' => 500, 'currency' => 'USD', 'other_prices' => ['NGN' => 300000], 'file_path' => 'shop-files/a/song.mp3', 'file_name' => 'song.mp3', 'file_size' => 5, 'published' => true]);
        $this->post('/cart', ['product' => $song->id, 'quantity' => 1])->assertSessionHasNoErrors();
        $this->get('/cart')->assertSee('name="downloads"', false);
        // With mistakes in the form, because then the page looks different.
        $this->post('/cart/checkout', ['currency' => 'NGN', 'country' => 'DE', 'phone' => 'x'])->assertSessionHasErrors();
        $this->look('/cart');
        $order = $this->bought($shirt, ['M' => 2, 'L' => 1]);
        $at = '/shop/order/'.$order->uuid;
        $this->look($at);
        $this->look($at.'/withdraw');
        $order = $this->delivered($order);
        $this->look($at.'/return');
        $return = $this->returned($order, [$order->items->first()->id => 1]);
        $this->look($at.'/return/'.$return->uuid);
        $this->look($at.'/question');
        $this->post($at.'/question', ['subject' => 'Example', 'message' => 'Example', 'form' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->look('/shop/ticket/'.ShopTicket::query()->sole()->uuid);
        ProductRecall::query()->create(['product_id' => $shirt->id, 'product_name' => $shirt->name, 'kind' => 'recall', 'status' => 'published', 'published_at' => now(), 'identifier' => 'Example', 'hazard' => 'Example', 'hazard_de' => 'Beispiel', 'todo' => 'Example', 'remedies' => ['replace', 'refund'], 'phone' => '+49 800 000000']);
        app(\App\Services\ContentCache::class)->bump();
        $this->look('/shop/recalls');
        $this->look('/shop/'.$shirt->slug);
        $this->look($at);
        $this->assertSame([], $this->wrong);
    }

    public function test_the_office_pages_about_rules_and_safety_have_none_either(): void
    {
        $shirt = $this->open();
        $recall = ProductRecall::query()->create(['product_id' => $shirt->id, 'product_name' => $shirt->name, 'kind' => 'recall', 'status' => 'draft']);
        $this->signIn($this->staff(Role::Owner));
        foreach (['admin.shop.countries', 'admin.shop.sizes', 'admin.shop.makers', 'admin.shop.recalls'] as $page) {
            $this->look(route($page, absolute: false));
        }
        $this->look(route('admin.shop.label', $shirt, false));
        $this->look(route('admin.shop.recalls.show', $recall, false));
        $this->assertSame([], $this->wrong);
    }

    public function test_the_check_finds_what_is_wrong(): void
    {
        $page = fn (string $main) => '<!doctype html><html lang="en"><head><title>x</title></head><body><main><h1>x</h1>'.$main.'</main></body></html>';
        $this->assertSame([], $this->barriers($page('<label for="a">A</label><input id="a"><label>B <input></label><fieldset><legend>C</legend><label><input type="radio"> D</label></fieldset><a href="/"><img src="x" alt="E"></a>')));
        foreach (['<input>', '<label for="a"></label><input id="a">', '<label for="b">A</label>', '<img src="x">', '<a href="/"></a>', '<button></button>', '<h3>x</h3>', '<h1>x</h1>', '<p id="a"></p><p id="a"></p>', '<table><tr><td>x</td></tr></table>', '<table><tr><th>x</th></tr></table>',
            '<label><input type="radio"> x</label>', '<div tabindex="2"></div>', '<fieldset></fieldset>', '<ul><p>x</p></ul>', '<p aria-describedby="none">x</p>', '<a href="/" aria-hidden="true">x</a>'] as $bad) {
            $this->assertNotSame([], $this->barriers($page($bad)), $bad);
        }
        $this->assertNotSame([], $this->barriers('<html><body><h1>x</h1></body></html>'));
    }
}
