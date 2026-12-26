<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Media;
use App\Models\Product;
use App\Models\ProductCollection;
use App\Models\Setting;
use App\Models\ShopContent;
use App\Support\ShopSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** What the office writes in the shop: the bar, blocks on the front and on collections, and pages. Draft, look, publish, undo. All data here is example data. */
class ShopContentTest extends TestCase
{
    use RefreshDatabase;

    private ?\App\Models\User $owner = null;

    private function office(): static
    {
        return $this->signIn($this->owner ??= $this->staff(Role::Owner));
    }

    private function product(array $with = []): Product
    {
        return Product::query()->create($with + ['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'price_minor' => 4100, 'currency' => 'USD', 'options' => ['M' => 5], 'published' => true, 'sku' => 'EX-001']);
    }

    private function save(string $spot, array $content, string $do = 'save'): TestResponse
    {
        return $this->office()->put(route('admin.shop.content.save', $spot), $content + ['do' => $do, 'edits' => ShopContent::query()->where('spot', $spot)->whereNull('published_at')->value('edits') ?? 0]);
    }

    private function publish(string $spot): TestResponse
    {
        return $this->office()->post(route('admin.shop.content.publish', $spot));
    }

    public function test_the_bar_is_a_draft_until_it_is_published_and_stands_only_in_the_shop(): void
    {
        $product = $this->product();
        $this->save('bar', ['text' => 'Example words <b>', 'to' => 'product:'.$product->id])->assertSessionHasNoErrors();
        $this->get('/shop')->assertOk()->assertDontSee('Example words');
        $preview = $this->office()->get(route('admin.shop.content.preview', 'bar'))->assertOk()->assertSee('Example words <b>')->assertSee('Only you and your colleagues see this page');
        $this->assertStringContainsString('noindex', (string) $preview->headers->get('X-Robots-Tag'));
        $this->assertStringContainsString('no-store', (string) $preview->headers->get('Cache-Control'));

        $this->publish('bar')->assertSessionHasNoErrors();
        $this->get('/shop')->assertSee('Example words <b>')->assertSee('href="'.$product->url().'"', false)->assertDontSee('Only you and your colleagues');
        $this->get('/cart')->assertSee('Example words');
        $this->get('/')->assertDontSee('Example words');

        // A link to what is not on show is no link.
        $product->update(['published' => false]);
        app(\App\Services\ContentCache::class)->bump();
        $this->get('/cart')->assertSee('Example words')->assertDontSee($product->url());

        Setting::put('shop.switch.'.ShopSwitch::Content->value, false);
        $this->get('/cart')->assertDontSee('Example words');
    }

    public function test_the_bar_keeps_its_days(): void
    {
        $this->save('bar', ['text' => 'Example words', 'from' => now('UTC')->addDay()->format('Y-m-d\TH:i'), 'until' => now('UTC')->addDays(2)->format('Y-m-d\TH:i')])->assertSessionHasNoErrors();
        $this->publish('bar');
        $this->get('/cart')->assertDontSee('Example words');
        $this->travel(25)->hours();
        $this->get('/cart')->assertSee('Example words');
        $this->travel(2)->days();
        $this->get('/cart')->assertDontSee('Example words');
        $this->save('bar', ['text' => 'x', 'from' => '2027-01-02T10:00', 'until' => '2027-01-01T10:00'])->assertSessionHasErrors('until');
    }

    public function test_an_earlier_version_can_be_used_again_and_nothing_is_lost(): void
    {
        foreach (['First words', 'Second words'] as $text) {
            $this->save('bar', ['text' => $text]);
            $this->publish('bar');
        }
        $this->get('/cart')->assertSee('Second words')->assertDontSee('First words');
        $first = ShopContent::query()->where('spot', 'bar')->orderBy('id')->first();
        $this->office()->post(route('admin.shop.content.again', ['bar', $first->id]))->assertSessionHasNoErrors();
        $this->get('/cart')->assertSee('First words')->assertDontSee('Second words');
        $this->assertSame(3, ShopContent::query()->count());
        $this->assertSame(1, ShopContent::query()->whereNotNull('published_at')->whereNull('ended_at')->count());
        $this->office()->post(route('admin.shop.content.down', 'bar'));
        $this->get('/cart')->assertDontSee('First words');
        // A version of another place is not taken.
        $this->office()->post(route('admin.shop.content.again', ['front', $first->id]))->assertNotFound();
        $this->office()->get(route('admin.shop.content.edit', 'bar'))->assertOk()->assertSee('Use this one again');
    }

    public function test_blocks_are_added_moved_and_taken_away_without_a_script(): void
    {
        $this->save('front', [], 'add:text')->assertSessionHasNoErrors();
        $this->save('front', ['blocks' => [['kind' => 'text', 'heading' => 'One', 'text' => 'Example text']]], 'add:question');
        $two = [['kind' => 'text', 'heading' => 'One', 'text' => 'Example text'], ['kind' => 'question', 'heading' => 'Two?', 'text' => 'Example answer']];
        $this->save('front', ['blocks' => $two], 'up:1')->assertSessionHasNoErrors();
        $kinds = fn () => array_column(ShopContent::query()->where('spot', 'front')->sole()->content['blocks'], 'kind');
        $this->assertSame(['question', 'text'], $kinds());
        $this->save('front', ['blocks' => array_reverse($two)], 'remove:0');
        $this->assertSame(['text'], $kinds());
        $this->save('front', ['blocks' => [['kind' => 'script', 'text' => 'x']]])->assertSessionHasErrors('blocks.0.kind');
        $this->save('front', [], 'add:script')->assertSessionHasErrors('do');
        $this->assertSame(['text'], $kinds());
    }

    public function test_what_somebody_else_saved_meanwhile_is_not_overwritten(): void
    {
        $this->save('bar', ['text' => 'Mine']);
        $this->office()->put(route('admin.shop.content.save', 'bar'), ['text' => 'Old form', 'do' => 'save', 'edits' => 0])->assertSessionHasErrors('content');
        $this->assertSame('Mine', ShopContent::query()->sole()->content['text']);
    }

    public function test_blocks_show_on_the_front_and_on_a_collection(): void
    {
        $collection = ProductCollection::query()->create(['name' => 'Example set', 'slug' => 'example-set']);
        $shirt = $this->product(['collection_id' => $collection->id]);
        $this->product(['name' => 'Hidden one', 'slug' => 'hidden', 'sku' => 'H', 'published' => false]);
        $this->save('front', ['blocks' => [
            ['kind' => 'banner', 'heading' => 'Example banner', 'text' => "Two\nlines", 'to' => 'collection:'.$collection->id, 'label' => 'Example button'],
            ['kind' => 'banner', 'heading' => 'Later banner', 'from' => now('UTC')->addDay()->format('Y-m-d\TH:i')],
            ['kind' => 'products', 'heading' => 'Example choice', 'products' => Product::query()->pluck('id')->all()],
        ]]);
        $this->publish('front')->assertSessionHasNoErrors();
        $this->get('/shop')->assertOk()->assertSee('Example banner')->assertSee("Two<br />\nlines", false)->assertSee('Example button')->assertSee('Example choice')->assertDontSee('Later banner')->assertDontSee('Hidden one');
        // Somebody who looks for something gets what they asked for, without the front.
        $this->get('/shop?q=shirt')->assertDontSee('Example banner');

        $spot = 'collection-'.$collection->id;
        $this->save($spot, ['blocks' => [['kind' => 'text', 'heading' => 'About this set', 'text' => 'Example text <script>']]]);
        $this->office()->get(route('admin.shop.content.preview', $spot))->assertOk()->assertSee('About this set');
        $this->publish($spot);
        $this->get($collection->url())->assertSee('About this set')->assertSee('Example text &lt;script&gt;', false);
        $this->office()->get(route('admin.shop.content.edit', 'collection-999'))->assertNotFound();
        $shirt->update(['published' => false]);
        $this->office()->get(route('admin.shop.content.preview', $spot))->assertOk()->assertSee('About this set');
    }

    public function test_a_page_has_its_own_address_once_it_is_published(): void
    {
        $shirt = $this->product();
        $media = Media::query()->create(['uuid' => (string) Str::uuid(), 'status' => 'approved', 'original_name' => 'a.jpg', 'mime' => 'image/jpeg', 'size' => 1, 'width' => 900, 'height' => 900, 'sha256' => hash('sha256', 'a'), 'alt' => 'x', 'credit' => 'Own', 'license' => 'Own', 'scan_status' => 'clean', 'uploaded_by' => $this->staff(Role::Owner)->id,
            'variants' => [['format' => 'jpeg', 'width' => 900, 'height' => 900, 'path' => 'media/a/900.jpg']]]);
        $this->office()->post(route('admin.shop.content.pages'), ['title' => 'Example guide'])->assertRedirect(route('admin.shop.content.edit', 'page-example-guide'));
        $this->get('/shop/page/example-guide')->assertNotFound();
        $this->publish('page-example-guide')->assertSessionHasErrors('content'); // nothing in it yet
        $this->save('page-example-guide', ['title' => 'Example guide', 'summary' => 'Example summary', 'listed' => 1, 'blocks' => [
            ['kind' => 'picture', 'media' => $media->id, 'alt' => 'Example picture', 'text' => 'Example caption'],
            ['kind' => 'question', 'heading' => 'Example question?', 'text' => 'Example answer'],
            ['kind' => 'products', 'heading' => 'See also', 'products' => [$shirt->id]],
        ]])->assertSessionHasNoErrors();
        $this->publish('page-example-guide')->assertSessionHasNoErrors();
        $this->get('/shop/page/example-guide')->assertOk()->assertSee('<h1>Example guide</h1>', false)->assertSee('Example caption')->assertSee('alt="Example picture"', false)->assertSee('Example answer')->assertSee('Example shirt');
        $this->get('/shop')->assertSee('/shop/page/example-guide');
        config(['site.indexable' => true]);
        $this->get('/sitemaps/pages.xml')->assertOk()->assertSee('/shop/page/example-guide</loc>', false);
        // The same title gets another address, and a copy starts with the same blocks.
        $this->office()->post(route('admin.shop.content.pages'), ['title' => 'Example guide', 'like' => 'page-example-guide'])->assertRedirect(route('admin.shop.content.edit', 'page-example-guide-2'));
        $this->assertCount(3, ShopContent::query()->where('spot', 'page-example-guide-2')->sole()->content['blocks']);
        $this->office()->post(route('admin.shop.content.down', 'page-example-guide'));
        $this->get('/shop/page/example-guide')->assertNotFound();
        Setting::put('shop.switch.'.ShopSwitch::Content->value, false);
        $this->office()->get(route('admin.shop.content'))->assertNotFound();
    }

    public function test_what_is_not_finished_is_not_published(): void
    {
        $this->save('front', ['blocks' => [['kind' => 'picture', 'alt' => ''], ['kind' => 'products', 'heading' => 'Example', 'products' => []]]])->assertSessionHasNoErrors();
        $this->publish('front')->assertSessionHasErrors('content');
        $said = implode(' ', session('errors')->get('content'));
        $this->assertStringContainsString('Block 1', $said);
        $this->assertStringContainsString('Block 2', $said);
        $this->assertSame(0, ShopContent::query()->whereNotNull('published_at')->count());
        $this->save('bar', ['text' => 'x', 'to' => 'https://example.com'])->assertSessionHasErrors('to');
    }

    public function test_only_who_may_change_the_shop_or_its_marketing_gets_in(): void
    {
        foreach (['marketing_manager', 'product_manager'] as $role) {
            $this->signIn($this->staff($role))->get(route('admin.shop.content'))->assertOk();
        }
        foreach (['warehouse_manager', 'editor'] as $role) {
            $this->signIn($this->staff($role))->get(route('admin.shop.content'))->assertForbidden();
            $this->signIn($this->staff($role))->put(route('admin.shop.content.save', 'bar'), ['text' => 'x', 'do' => 'save', 'edits' => 0])->assertForbidden();
            $this->signIn($this->staff($role))->post(route('admin.shop.content.publish', 'bar'))->assertForbidden();
        }
    }
}
