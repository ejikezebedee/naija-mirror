<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Media;
use App\Models\Product;
use App\Models\Setting;
use App\Services\Shop\ProductFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** What helps a buyer decide: pictures of every side, sizes, facts, a sample, delivery prices, and a clear cart. */
class ShopPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
    }

    private function shirt(array $with = []): Product
    {
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 2500000]]);

        return Product::query()->create($with + ['name' => 'Mirror shirt', 'slug' => 'mirror-shirt', 'type' => 'clothing', 'price_minor' => 850000, 'currency' => 'NGN',
            'options' => ['M' => 2, 'L' => 9, 'XL' => 0], 'published' => true]);
    }

    private function picture(string $name, string $status = 'approved'): Media
    {
        return Media::query()->create(['uuid' => (string) Str::uuid(), 'status' => $status, 'original_name' => "$name.jpg", 'mime' => 'image/jpeg', 'size' => 1, 'width' => 900, 'height' => 900,
            'sha256' => hash('sha256', $name), 'alt' => 'x', 'credit' => 'Own', 'license' => 'Own', 'scan_status' => 'clean', 'uploaded_by' => $this->staff(Role::Owner)->id,
            'variants' => [['format' => 'jpeg', 'width' => 900, 'height' => 900, 'path' => "media/$name/900.jpg"]]]);
    }

    private function form(array $with = []): array
    {
        return $with + ['name' => 'Mirror shirt', 'type' => 'clothing', 'prices' => ['USD' => '', 'EUR' => '', 'NGN' => '8500'], 'sizes' => "M: 2\nL: 9", 'published' => '1'];
    }

    public function test_the_product_page_shows_the_front_and_the_back(): void
    {
        $this->shirt(['media_id' => $this->picture('front')->id, 'pictures' => ['back' => $this->picture('back')->id, 'detail' => $this->picture('hidden', 'staging')->id]]);
        $page = $this->get('/shop/mirror-shirt')->assertOk()->assertSee('media/front/900.jpg', false)->assertSee('media/back/900.jpg', false)
            ->assertSee('alt="Mirror shirt, front"', false)->assertSee('alt="Mirror shirt, back"', false)
            ->assertSeeInOrder(['href="#picture-front"', 'href="#picture-back"'], false)->assertDontSee('media/hidden', false);
        $this->assertCount(2, $this->productData($page->getContent())['image'], 'Google gets both sides');
    }

    public function test_one_picture_has_no_small_previews(): void
    {
        $this->shirt(['media_id' => $this->picture('front')->id]);
        $this->get('/shop/mirror-shirt')->assertOk()->assertSee('media/front/900.jpg', false)->assertDontSee('href="#picture-front"', false);
    }

    public function test_the_owner_adds_keeps_and_removes_the_back(): void
    {
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->post(route('admin.shop.store'), $this->form(['picture' => UploadedFile::fake()->image('f.jpg', 900, 900), 'pictures' => ['back' => UploadedFile::fake()->image('b.jpg', 800, 900)]]))->assertSessionHasNoErrors();
        $product = Product::query()->sole();
        $back = $product->pictures['back'];
        $this->assertNotSame($product->media_id, $back);
        $this->signIn($owner)->put(route('admin.shop.update', $product), $this->form())->assertSessionHasNoErrors();
        $this->assertSame(['back' => $back], $product->refresh()->pictures, 'saving without a new picture keeps the old one');
        $this->signIn($owner)->put(route('admin.shop.update', $product), $this->form(['remove_pictures' => ['back']]))->assertSessionHasNoErrors();
        $this->assertNull($product->refresh()->pictures);
        $this->signIn($owner)->put(route('admin.shop.update', $product), $this->form(['pictures' => ['inside' => UploadedFile::fake()->image('i.jpg', 900, 900)]]))->assertSessionHasErrors('pictures');
    }

    public function test_a_picture_the_library_already_has_is_used_again(): void
    {
        $owner = $this->staff(Role::Owner);
        $file = fn () => UploadedFile::fake()->image('f.jpg', 900, 900);
        $this->signIn($owner)->post(route('admin.shop.store'), $this->form(['picture' => $file()]))->assertSessionHasNoErrors();
        $this->signIn($owner)->post(route('admin.shop.store'), $this->form(['picture' => $file()]))->assertSessionHasNoErrors();
        $this->assertCount(1, Product::query()->pluck('media_id')->unique());
    }

    public function test_the_size_guide_and_facts_are_the_owners_own(): void
    {
        $owner = $this->staff(Role::Owner);
        $this->shirt();
        $this->get('/shop/mirror-shirt')->assertOk()->assertDontSee('Size guide');
        $product = Product::query()->sole();
        $this->signIn($owner)->put(route('admin.shop.update', $product), $this->form(['size_guide' => "M: 52 x 72\nL: 55,5 x 74 cm", 'details' => "100% cotton\n\nMachine wash cold"]))->assertSessionHasNoErrors();
        $this->assertEquals(['M' => [52, 72], 'L' => [55.5, 74]], $product->refresh()->size_guide);
        $this->get('/shop/mirror-shirt')->assertSee('Size guide')->assertSeeInOrder(['M', '52 cm', '20.5 in', '72 cm', '28.3 in', '55.5 cm'])->assertSee('<li>100% cotton</li>', false)->assertSee('<li>Machine wash cold</li>', false);
        $this->signIn($owner)->get(route('admin.shop.edit', $product))->assertSee("M: 52 x 72\nL: 55.5 x 74", false);
        $this->signIn($owner)->put(route('admin.shop.update', $product), $this->form(['size_guide' => 'M is big']))->assertSessionHasErrors('size_guide');
    }

    public function test_delivery_prices_returns_and_low_stock_stand_beside_the_button(): void
    {
        $this->shirt();
        Setting::put('shop.terms', 'Send it back within 14 days.');
        $this->get('/shop/mirror-shirt')->assertOk()->assertSeeInOrder(['Add to cart', 'Delivery in Nigeria', '₦2,000', 'Delivery to other countries', '₦25,000', 'Send it back within 14 days.'])
            ->assertSee('M (2 left)')->assertDontSee('9 left')->assertSee('XL (sold out)');
    }

    public function test_google_is_told_when_it_is_sold_out(): void
    {
        $shirt = $this->shirt();
        $offer = $this->productData($this->get('/shop/mirror-shirt')->getContent())['offers'];
        $this->assertSame(['8500.00', 'https://schema.org/InStock', 'https://schema.org/NewCondition'], [$offer['price'], $offer['availability'], $offer['itemCondition']]);
        $shirt->update(['options' => ['M' => 0]]);
        app(\App\Services\ContentCache::class)->bump();
        $this->assertSame('https://schema.org/OutOfStock', $this->productData($this->get('/shop/mirror-shirt')->getContent())['offers']['availability']);
    }

    public function test_the_cart_says_what_was_added_and_shows_the_whole_cost(): void
    {
        $shirt = $this->shirt();
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'M', 'quantity' => 2])->assertRedirect('/cart');
        $this->get('/cart')->assertOk()->assertSee('Mirror shirt is in your cart.')->assertSee('data-cart-count="2"', false)
            ->assertSeeInOrder(['Total in Nigeria', '₦19,000', 'Total to other countries', '₦42,000'])->assertSee('Continue to payment');
        $this->get('/cart')->assertDontSee('is in your cart.');
    }

    public function test_a_song_sample_plays_for_everyone_but_never_the_song(): void
    {
        $owner = $this->staff(Role::Owner);
        $files = app(ProductFiles::class);
        [$song, $sample] = [tempnam(sys_get_temp_dir(), 'nm'), tempnam(sys_get_temp_dir(), 'nm')];
        file_put_contents($song, 'WHOLE SONG');
        file_put_contents($sample, 'SAMPLE');
        config(['media.allow_unscanned' => true]);
        $form = ['name' => 'Mirror song', 'type' => 'music', 'sizes' => '', 'file_token' => $files->accept($song, 'song.mp3', $owner), 'sample_token' => $files->accept($sample, 'sample.mp3', $owner)];
        $this->signIn($owner)->post(route('admin.shop.store'), $this->form($form))->assertSessionHasNoErrors();
        $product = Product::query()->sole();
        $this->get('/shop/mirror-song')->assertOk()->assertSee('src="'.route('shop.listen', 'mirror-song').'"', false);
        $heard = $this->get('/shop/listen/mirror-song')->assertOk();
        $this->assertSame('SAMPLE', $heard->getFile()->getContent());
        $this->assertStringContainsString('private', (string) $heard->headers->get('Cache-Control'));
        $this->travel(3)->days();
        $files->prune();
        Storage::disk('local')->assertExists([$product->file_path, $product->sample_path]);

        $this->signIn($owner)->put(route('admin.shop.update', $product), $this->form(['remove_sample' => '1', 'file_token' => null, 'sample_token' => null] + $form))->assertSessionHasNoErrors();
        Storage::disk('local')->assertMissing($product->sample_path);
        Storage::disk('local')->assertExists($product->file_path);
        $this->get('/shop/listen/mirror-song')->assertNotFound();
        $product->update(['sample_path' => $product->file_path, 'published' => false]);
        $this->get('/shop/listen/mirror-song')->assertNotFound();
    }

    public function test_the_whole_song_is_never_taken_as_its_sample(): void
    {
        $owner = $this->staff(Role::Owner);
        config(['media.allow_unscanned' => true]);
        $token = function (string $sound) use ($owner): string {
            file_put_contents($path = tempnam(sys_get_temp_dir(), 'nm'), $sound);

            return app(ProductFiles::class)->accept($path, 'song.mp3', $owner);
        };
        $form = $this->form(['name' => 'Mirror song', 'type' => 'music', 'sizes' => '', 'file_token' => $token('WHOLE SONG')]);
        $this->signIn($owner)->post(route('admin.shop.store'), ['sample_token' => $token('WHOLE SONG')] + $form)->assertSessionHasErrors('sample_token');
        $this->signIn($owner)->post(route('admin.shop.store'), ['sample_token' => $token(str_repeat('x', 2 * 1048576 + 1))] + $form)->assertSessionHasErrors('sample_token');
        $this->signIn($owner)->post(route('admin.shop.store'), $form)->assertSessionHasNoErrors();
        $this->signIn($owner)->put(route('admin.shop.update', Product::query()->sole()), ['file_token' => null, 'sample_token' => $token('WHOLE SONG')] + $form)->assertSessionHasErrors('sample_token');
    }

    public function test_a_free_shirt_still_shows_its_delivery_price(): void
    {
        $this->shirt(['price_minor' => 0]);
        $this->get('/shop/mirror-shirt')->assertOk()->assertSeeInOrder(['Add to cart', 'Delivery in Nigeria', '₦2,000']);
    }

    public function test_a_total_in_another_currency_says_so(): void
    {
        Setting::put('membership.charge_usd', true);
        $shirt = $this->shirt(['other_prices' => ['USD' => 1500]]);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['USD' => 2500]]);
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'L']);
        $this->get('/cart')->assertOk()->assertSeeInOrder(['Total to other countries', 'charged in US dollars', '$40']);
    }

    public function test_buyers_abroad_see_and_pay_dollars_or_euros_and_not_naira(): void
    {
        Setting::put('membership.charge_usd', true);
        $shirt = $this->shirt(['other_prices' => ['USD' => 1500, 'EUR' => 1400]]);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 900000, 'USD' => 2500, 'EUR' => 2300]]);
        $this->get('/shop/mirror-shirt')->assertOk()->assertSeeInOrder(['Delivery in Nigeria', '₦2,000', 'Delivery to other countries', '$25', 'charged as $25 in US dollars', '€23'])->assertDontSee('₦9,000');
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'L']);
        $this->get('/cart')->assertOk()->assertSeeInOrder(['Total to other countries', 'charged in US dollars', '$40'])->assertDontSee('₦9,000');
        $this->post('/cart/checkout', ['currency' => 'NGN', 'email' => 'ada@example.com', 'name' => 'Ada Obi', 'country' => 'DE', 'street' => '1 Example Street', 'city' => 'Berlin', 'postcode' => '10115', 'phone' => '+49 30 000000'])->assertSessionHasNoErrors();
        $order = \App\Models\ShopOrder::query()->sole();
        $this->assertSame(['USD', 4000], [$order->currency, $order->amount_minor]);
    }

    public function test_abroad_shows_dollars_and_what_is_charged_while_dollars_cannot_be_taken(): void
    {
        $shirt = $this->shirt(['other_prices' => ['USD' => 1500]]);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 900000, 'USD' => 2500]]);
        $this->get('/shop/mirror-shirt')->assertOk()->assertSeeInOrder(['Delivery to other countries', 'charged as ₦9,000 in naira', '$25']);
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'L']);
        $this->get('/cart')->assertOk()->assertSeeInOrder(['Delivery to other countries', 'charged as ₦9,000 in naira', 'About $25', 'Total to other countries', 'charged as ₦17,500 in naira', 'About $40']);
        // Free delivery abroad in one currency only is not the same order in the other: the naira stands alone.
        foreach (['NGN' => 100000, 'USD' => 1000] as $currency => $from) {
            Setting::put('shop.free_from', ['abroad' => [$currency => $from]]);
            $this->get('/cart')->assertOk()->assertSee('Total to other countries')->assertDontSee('About $40')->assertDontSee('About $0')->assertDontSee('About $25');
        }
        Setting::put('shop.free_from', []);
        // Without a dollar price for the product there is no dollar total to show, only what is charged.
        $shirt->update(['other_prices' => []]);
        $this->get('/cart')->assertOk()->assertSeeInOrder(['Delivery to other countries', '₦9,000', 'Total to other countries', '₦17,500'])->assertDontSee('About $40');
    }

    public function test_a_sample_must_be_sound(): void
    {
        $owner = $this->staff(Role::Owner);
        config(['media.allow_unscanned' => true]);
        $path = tempnam(sys_get_temp_dir(), 'nm');
        file_put_contents($path, 'PDF');
        $token = app(ProductFiles::class)->accept($path, 'book.pdf', $owner);
        $this->signIn($owner)->post(route('admin.shop.store'), $this->form(['type' => 'music', 'sizes' => '', 'sample_token' => $token]))->assertSessionHasErrors('sample_token');
    }

    public function test_a_price_can_be_typed_the_way_people_write_it(): void
    {
        $owner = $this->staff(Role::Owner);
        $this->shirt();
        $product = Product::query()->sole();
        foreach (['39.99' => 3999, '39,99' => 3999, '$39.99' => 3999, ' 39.9 ' => 3990, '1,250.50' => 125050, '1.250,50' => 125050, '8,500' => 850000, '1 250,50' => 125050, '39.99 $' => 3999, '40' => 4000] as $typed => $minor) {
            $this->signIn($owner)->put(route('admin.shop.update', $product), $this->form(['prices' => ['USD' => (string) $typed]]))->assertSessionHasNoErrors();
            $this->assertSame($minor, $product->refresh()->price_minor, (string) $typed);
        }
        foreach (['8.500', 'abc', '3 9 x', '-5', '1e3', '0,500', '39 99', '39$99', '€39', '₦39.99', '1,25,000'] as $unclear) {
            $this->signIn($owner)->put(route('admin.shop.update', $product), $this->form(['prices' => ['USD' => $unclear]]))->assertSessionHasErrors('prices.USD');
        }
        $this->signIn($owner)->get(route('admin.shop.edit', $product))->assertSee('inputmode="decimal" name="prices[USD]"', false);
        $this->signIn($owner)->put(route('admin.shop.settings'), ['delivery' => ['home' => ['NGN' => '₦2.000,50'], 'abroad' => ['NGN' => '']]])->assertSessionHasNoErrors();
        $this->assertSame(200050, Setting::get('shop.delivery')['home']['NGN']);
        $this->signIn($owner)->put(route('admin.shop.update', $product), $this->form())->assertSessionHasNoErrors();
        $this->get('/shop/mirror-shirt')->assertSee('₦2,000.50');
    }

    /** @return array<string, mixed> */
    private function productData(string $html): array
    {
        preg_match_all('#<script[^>]*application/ld\+json[^>]*>(.*?)</script>#s', $html, $found);

        return collect($found[1])->map(fn ($json) => json_decode($json, true))->firstWhere('@type', 'Product');
    }
}
