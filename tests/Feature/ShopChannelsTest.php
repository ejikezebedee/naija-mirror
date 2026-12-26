<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Media;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopChannel;
use App\Services\ContentCache;
use App\Services\Shop\Channels\ChannelKind;
use App\Services\Shop\Stock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Files with the products for other sites. The site only offers a file at a secret address, and only after the owner turned it on. */
class ShopChannelsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['site.indexable' => true, 'membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 900000]]);
        Http::fake();
    }

    /** @param  array<string, mixed>  $with */
    private function shirt(array $with = []): Product
    {
        $photo = Media::query()->firstOrCreate(['sha256' => hash('sha256', 'example')], ['uuid' => (string) Str::uuid(), 'status' => 'approved', 'original_name' => 'example.jpg', 'mime' => 'image/jpeg', 'size' => 1, 'width' => 900, 'height' => 900,
            'alt' => 'x', 'credit' => 'Own', 'license' => 'Own', 'scan_status' => 'clean', 'uploaded_by' => $this->staff(Role::Owner)->id, 'variants' => [['format' => 'jpeg', 'width' => 900, 'height' => 900, 'path' => 'media/example/900.jpg']]]);
        $shirt = Product::query()->create($with + ['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'price_minor' => 1000000, 'currency' => 'NGN', 'other_prices' => ['USD' => 2500, 'EUR' => 2300], 'options' => ['M' => 3, 'L' => 0], 'published' => true, 'media_id' => $photo->id, 'summary' => 'Example text, "quoted"']);
        DB::transaction(fn () => app(Stock::class)->record($shirt, 'opening'));

        return $shirt;
    }

    private function owner(): static
    {
        return $this->signIn($this->staff(Role::Owner));
    }

    private function on(ChannelKind $kind, string $currency = 'USD'): ShopChannel
    {
        $this->owner()->put('/admin/shop/channels/'.$kind->value, ['on' => 1, 'currency' => $currency])->assertSessionHasNoErrors();

        return ShopChannel::query()->where('key', $kind->value)->sole();
    }

    /** @return list<array<string, string>> */
    private function rows(ShopChannel $channel): array
    {
        app(ContentCache::class)->bump();
        $lines = array_map(fn (string $line) => str_getcsv($line, ',', '"', ''), explode("\n", trim((string) $this->get($channel->address())->assertOk()->getContent())));
        $head = array_shift($lines);

        return array_map(fn (array $line) => array_combine($head, $line), $lines);
    }

    public function test_every_file_is_off_until_the_owner_turns_it_on(): void
    {
        $this->shirt();
        $this->owner()->get('/admin/shop/channels')->assertOk()->assertSee('Facebook')->assertSee('Off');
        $this->assertSame(0, ShopChannel::query()->where('is_on', true)->count());
        $channel = $this->on(ChannelKind::Meta);
        $this->assertGreaterThanOrEqual(40, strlen($channel->token));
        $address = $channel->address();
        $this->get($address)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get(str_replace($channel->token, str_repeat('a', 40), $address))->assertNotFound();
        $this->get(str_replace('/meta/', '/tiktok/', $address))->assertNotFound();
        $this->get('/admin/shop/channels')->assertSee($address);
        // Another address, for example when somebody has it who should not.
        $this->post('/admin/shop/channels/meta/address')->assertSessionHasNoErrors();
        $this->get($address)->assertNotFound();
        $address = $channel->refresh()->address();
        $this->get($address)->assertOk();
        $this->put('/admin/shop/channels/meta', ['on' => 0, 'currency' => 'USD']);
        $this->get($address)->assertNotFound();
        $this->put('/admin/shop/channels/meta', ['on' => 1, 'currency' => 'USD']);
        Setting::put('shop.switch.channels', false);
        $this->get($address)->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_the_file_says_what_the_page_says(): void
    {
        $shirt = $this->shirt();
        $rows = $this->rows($this->on(ChannelKind::Meta));
        $this->assertSame([['in stock', 'M'], ['out of stock', 'L']], array_map(fn (array $r) => [$r['availability'], $r['size']], $rows));
        $this->assertSame(['Example shirt', 'Example text, "quoted"', '25.00 USD', $shirt->url(), 'new'], [$rows[0]['title'], $rows[0]['description'], $rows[0]['price'], $rows[0]['link'], $rows[0]['condition']]);
        $this->assertSame('23.00 EUR', $this->rows($this->on(ChannelKind::Tiktok, 'EUR'))[0]['price']);
        $this->assertArrayHasKey('sku_id', $this->rows($this->on(ChannelKind::Tiktok, 'EUR'))[0]);
        $xml = simplexml_load_string((string) $this->get($this->on(ChannelKind::Google)->address())->assertOk()->getContent());
        $this->assertSame('in_stock', (string) $xml->channel->item[0]->children('http://base.google.com/ns/1.0')->availability);
        $shirt->update(['options' => ['M' => 0, 'L' => 0]]);
        $this->assertSame(['out of stock', 'out of stock'], array_column($this->rows(ShopChannel::query()->where('key', 'meta')->sole()), 'availability'));
        $this->assertNotNull(ShopChannel::query()->where('key', 'meta')->sole()->read_at);
    }

    public function test_the_owner_sees_why_a_product_is_not_in_a_file_and_can_leave_one_out_or_name_it_differently(): void
    {
        $shirt = $this->shirt();
        $this->shirt(['name' => 'No picture', 'slug' => 'no-picture', 'media_id' => null]);
        $this->shirt(['name' => 'Only a design', 'slug' => 'only-a-design', 'design_preview' => true]);
        $this->shirt(['name' => 'Elsewhere', 'slug' => 'elsewhere', 'buy_url' => 'https://example.com/x']);
        $this->shirt(['name' => 'Naira only', 'slug' => 'naira-only', 'other_prices' => null]);
        $this->shirt(['name' => 'Hidden', 'slug' => 'hidden', 'published' => false]);
        $twin = $this->shirt(['name' => 'Twin', 'slug' => 'twin', 'sku' => 'NM-'.$shirt->id]);
        $channel = $this->on(ChannelKind::Meta);
        $this->assertSame(['Example shirt', 'Example shirt'], array_column($this->rows($channel), 'title'));
        $page = $this->get('/admin/shop/channels/meta')->assertOk();
        foreach (['It has no real photo', 'The picture shows only a design', 'It is sold on another site', 'It has no price in US dollars', 'Another product has the same number'] as $why) {
            $page->assertSee($why);
        }
        $page->assertDontSee('Hidden');
        $this->put('/admin/shop/channels/meta/products/'.$shirt->id, ['title' => 'Shirt for this channel', 'description' => ''])->assertSessionHasNoErrors();
        $this->assertSame(['Shirt for this channel', 'Example text, "quoted"'], [$this->rows($channel)[0]['title'], $this->rows($channel)[0]['description']]);
        $this->assertSame('Example shirt', $this->rows($this->on(ChannelKind::Pinterest))[0]['title'], 'only for that one');
        $this->put('/admin/shop/channels/meta/products/'.$shirt->id, ['left_out' => 1]);
        $this->assertSame(['Twin', 'Twin'], array_column($this->rows($channel), 'title'));
        $this->assertSame(1, $twin->fresh()?->published ? 1 : 0);
    }

    public function test_only_the_owner_and_administrators_open_a_file_to_others(): void
    {
        $shirt = $this->shirt();
        $this->signIn($this->staff(Role::CommercialManager));
        $this->get('/admin/shop/channels')->assertForbidden();
        $this->put('/admin/shop/channels/meta', ['on' => 1, 'currency' => 'USD'])->assertForbidden();
        $this->put('/admin/shop/channels/meta/products/'.$shirt->id, ['title' => 'x'])->assertForbidden();
        $this->owner()->put('/admin/shop/channels/amazon', ['on' => 1, 'currency' => 'USD'])->assertNotFound();
        $this->put('/admin/shop/channels/meta', ['on' => 1, 'currency' => 'XXX'])->assertSessionHasErrors('currency');
        $this->assertSame(0, ShopChannel::query()->where('is_on', true)->count());
        $this->put('/admin/shop/channels/meta', ['on' => 1, 'currency' => 'USD']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'shop.channel']);
        // To look at before it is turned on.
        $this->get('/admin/shop/channels/list/file')->assertOk()->assertSee('Example shirt');
    }

    public function test_no_text_of_a_product_runs_as_a_formula_when_a_person_opens_the_file(): void
    {
        $evil = '=HYPERLINK("https://example.com";"x")';
        $shirt = $this->shirt(['name' => $evil, 'summary' => "\n\t+1+1", 'colour' => '@SUM(1)', 'sku' => '-2+3']);
        $facts = fn (string $file): array => array_intersect_key(array_combine(...array_slice(array_map(fn (string $line) => str_getcsv($line, ',', '"', ''), explode("\n", trim($file))), 0, 2)), ['title' => 1, 'description' => 1, 'color' => 1, 'item_group_id' => 1]);
        $safe = ['item_group_id' => "'-2+3", 'title' => "'".$evil, 'description' => "'+1+1", 'color' => "'@SUM(1)"];
        $this->owner();
        foreach ([ChannelKind::Meta, ChannelKind::Tiktok, ChannelKind::Pinterest, ChannelKind::List] as $kind) {
            $this->assertSame($safe, $facts((string) $this->get('/admin/shop/channels/'.$kind->value.'/file')->assertOk()->getContent()), $kind->value.' in the office');
        }
        // Words typed for one channel only are no exception.
        $this->on(ChannelKind::Meta);
        $this->put('/admin/shop/channels/meta/products/'.$shirt->id, ['title' => '@only here', 'description' => ' =1+1']);
        $office = $facts((string) $this->get('/admin/shop/channels/meta/file')->getContent());
        $this->assertSame(["'@only here", "'=1+1"], [$office['title'], $office['description']]);
        // A program reads its own address, and there the name is the name. The plain list is for people, also there.
        $this->assertSame($evil, $this->rows($this->on(ChannelKind::Tiktok))[0]['title']);
        $this->assertSame("'".$evil, $this->rows($this->on(ChannelKind::List))[0]['title']);
    }
}
