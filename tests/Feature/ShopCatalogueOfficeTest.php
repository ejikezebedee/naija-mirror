<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Media;
use App\Models\Product;
use App\Models\ProductCollection;
use App\Support\ShopSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Products in the office: a table looked at before it changes anything, many at once, what goes together, what is missing. All data here is example data. */
class ShopCatalogueOfficeTest extends TestCase
{
    use RefreshDatabase;

    private function product(array $with = []): Product
    {
        return Product::query()->create($with + ['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'price_minor' => 4100, 'currency' => 'USD', 'options' => ['M' => 5], 'published' => true, 'sku' => 'EX-001']);
    }

    private function picture(string $name, string $status = Media::APPROVED): Media
    {
        return Media::query()->create(['uuid' => (string) Str::uuid(), 'status' => $status, 'original_name' => "$name.jpg", 'mime' => 'image/jpeg', 'size' => 1, 'width' => 900, 'height' => 900,
            'sha256' => hash('sha256', $name), 'alt' => 'x', 'credit' => 'Own', 'license' => 'Own', 'scan_status' => 'clean', 'uploaded_by' => $this->staff(Role::Owner)->id,
            'variants' => [['format' => 'jpeg', 'width' => 900, 'height' => 900, 'path' => "media/$name/900.jpg"]]]);
    }

    private function look(string $table): TestResponse
    {
        return $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.products.import'), ['look' => 1, 'table' => UploadedFile::fake()->createWithContent('products.csv', $table)]);
    }

    private function together(array $with): TestResponse
    {
        return $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.products.together'), $with);
    }

    private function form(Product $product, array $with = []): TestResponse
    {
        return $this->signIn($this->staff(Role::Owner))->put(route('admin.shop.update', $product), $with + ['name' => $product->name, 'type' => 'clothing', 'prices' => ['USD' => '41'], 'sku' => $product->sku, 'design_preview' => 1, 'plan' => 1, 'sizes' => 'M: 5', 'sizes_were' => 'M: 5']);
    }

    public function test_a_table_is_shown_first_and_changes_nothing_until_the_owner_agrees(): void
    {
        $product = $this->product();
        $table = "Name,Code,Kind,Collection,Price USD,Sizes,Tags,Material\n,EX-001,,,45.50,,\"sport, green\",Example cloth\nNew one,A-2,T-shirts,Brand new,10,\"S, M\",,\n";
        $page = $this->look($table)->assertOk()->assertSee('Nothing has changed yet')->assertSee('$41 → $45.50')->assertSee('Tags: sport, green')->assertSee('Material: Example cloth')->assertSee('New one')->assertSee('Brand new (a new collection)')->assertSee('Kind: T-shirts');
        $this->look("Name,Code,Kind\nNo price,A-9,T-shirts\n")->assertDontSee('no price →');
        $page = $this->look($table);
        $this->assertSame([1, 0, 4100, 0], [Product::query()->count(), ProductCollection::query()->count(), $product->fresh()->price_minor, $product->history()->count()]);

        $send = ['text' => $page->viewData('text'), 'seen' => $page->viewData('seen')];
        $this->post(route('admin.shop.products.import'), $send)->assertRedirect(route('admin.shop'))->assertSessionHasNoErrors();
        $product->refresh();
        $this->assertSame([4550, ['sport', 'green'], ['material' => 'Example cloth']], [$product->price_minor, $product->tags, $product->specs]);
        $new = Product::query()->where('sku', 'A-2')->sole();
        $this->assertSame([false, ['S' => 0, 'M' => 0], 'Brand new'], [$new->published, $new->options, $new->collection->name]);
    }

    public function test_what_changed_since_the_look_is_shown_again_first(): void
    {
        $product = $this->product();
        $page = $this->look("Code,Price USD\nEX-001,45.50\n");
        $product->update(['price_minor' => 5000]);
        $again = $this->post(route('admin.shop.products.import'), ['text' => $page->viewData('text'), 'seen' => $page->viewData('seen')])->assertOk()->assertSee('changed since you looked')->assertSee('$50 → $45.50');
        $this->assertSame(5000, $product->fresh()->price_minor);
        $this->post(route('admin.shop.products.import'), ['text' => $again->viewData('text'), 'seen' => $again->viewData('seen')])->assertSessionHasNoErrors();
        $this->assertSame(4550, $product->fresh()->price_minor);
    }

    public function test_an_unclear_table_goes_back_to_the_shop_page(): void
    {
        $this->look("Code,Barcode\nA-1,4.00638E+12\n")->assertRedirect(route('admin.shop'))->assertSessionHasErrors('table');
        $this->product();
        $this->look("Code,Barcode\nEX-001,4.00638E+12\n")->assertSessionHasErrors('table');
        $this->assertStringContainsString('barcode', implode(' ', session('errors')->get('table')));
        $this->post(route('admin.shop.products.import'), ['text' => '%%%', 'seen' => 'x'])->assertRedirect(route('admin.shop'))->assertSessionHasErrors('table');
        $this->look("Code,Colour\nEX-001,\n")->assertOk()->assertSee('The table changes nothing.')->assertDontSee('Change them now');
    }

    public function test_the_whole_text_of_a_product_travels_through_the_table(): void
    {
        $this->product(['summary' => 'One line', 'description' => "Two\nlines ", 'tags' => ['a', 'b'], 'specs' => ['care' => 'Cold wash', 'material' => 'Example cloth']]);
        $before = Product::query()->sole()->getAttributes();
        $csv = $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.products.csv'))->streamedContent();
        foreach (['Summary', 'Description', 'Tags', 'Washing and care', 'One line', 'Cold wash', '"a, b"'] as $text) {
            $this->assertStringContainsString($text, $csv);
        }
        $this->look($csv)->assertOk()->assertSee('The table changes nothing.');
        $this->post(route('admin.shop.products.import'), ['table' => UploadedFile::fake()->createWithContent('p.csv', $csv)])->assertSessionHasNoErrors();
        $this->assertSame($before, Product::query()->sole()->getAttributes());
    }

    public function test_ticked_products_get_a_collection_a_tag_or_a_time_together(): void
    {
        $shown = $this->product(['tags' => ['old']]);
        $hidden = $this->product(['slug' => 'b', 'sku' => 'B', 'published' => false]);
        $collection = ProductCollection::query()->create(['name' => 'Example', 'slug' => 'example']);
        $both = ['products' => [$shown->id, $hidden->id]];

        $this->together($both + ['do' => 'collection', 'collection_id' => $collection->id])->assertSessionHasNoErrors();
        $this->assertSame([$collection->id, $collection->id], [$shown->fresh()->collection_id, $hidden->fresh()->collection_id]);
        $this->together($both + ['do' => 'collection', 'collection_id' => ''])->assertSessionHasNoErrors();
        $this->assertNull($shown->fresh()->collection_id);
        $this->together($both + ['do' => 'collection', 'collection_id' => 999])->assertSessionHasErrors('collection_id');

        $this->together($both + ['do' => 'tag', 'tag' => 'Sport'])->assertSessionHasNoErrors();
        $this->together($both + ['do' => 'tag', 'tag' => 'sport'])->assertSessionHasNoErrors();
        $this->assertSame([['old', 'Sport'], ['Sport']], [$shown->fresh()->tags, $hidden->fresh()->tags]);
        $this->together($both + ['do' => 'untag', 'tag' => 'SPORT']);
        $this->assertSame([['old'], null], [$shown->fresh()->tags, $hidden->fresh()->tags]);
        $this->together($both + ['do' => 'tag', 'tag' => ''])->assertSessionHasErrors('tag');

        // A product on show stays on show: a time is for those that are hidden.
        $this->together($both + ['do' => 'appear', 'publish_at' => now('UTC')->addDay()->format('Y-m-d\TH:i')])->assertSessionHasNoErrors();
        $this->assertSame([true, null], [$shown->fresh()->published, $shown->fresh()->publish_at]);
        $this->assertNotNull($hidden->fresh()->publish_at);
        $this->together($both + ['do' => 'appear', 'publish_at' => '2020-01-01T10:00'])->assertSessionHasErrors('publish_at');
        $this->together($both + ['do' => 'price', 'price' => 1])->assertSessionHasErrors('do');
        $this->assertSame(4100, $shown->fresh()->price_minor);
    }

    public function test_a_product_waits_for_the_pictures_the_owner_wants_first(): void
    {
        $product = $this->product(['published' => false, 'media_id' => $this->picture('front')->id]);
        $this->form($product, ['published' => 1, 'wants' => ['front', 'back']])->assertSessionHasNoErrors();
        $this->assertStringContainsString('back', session('message'));
        $this->assertSame([false, ['front', 'back']], [$product->fresh()->published, $product->fresh()->wants]);

        $this->together(['products' => [$product->id], 'do' => 'show']);
        $this->assertFalse($product->fresh()->published);
        $this->assertStringContainsString('Example shirt', session('message'));

        $product->update(['publish_at' => now()->subMinute()]);
        $this->artisan('shop:publish-due')->assertSuccessful();
        $this->assertFalse($product->fresh()->published);

        // A picture that waits for approval is not there for buyers.
        $back = $this->picture('back', Media::STAGING);
        $product->update(['pictures' => ['back' => $back->id]]);
        $this->artisan('shop:publish-due');
        $this->assertFalse($product->fresh()->published);
        $back->forceFill(['status' => Media::APPROVED])->save();
        $this->artisan('shop:publish-due');
        $this->assertTrue($product->fresh()->published);
    }

    public function test_the_owner_chooses_what_goes_together(): void
    {
        $product = $this->product();
        foreach (range(1, 6) as $n) {
            $this->product(['name' => "Other $n", 'slug' => "other-$n", 'sku' => "O-$n", 'position' => $n]);
        }
        $chosen = Product::query()->whereIn('sku', ['O-6', 'O-5'])->pluck('id', 'sku');
        $this->form($product, ['published' => 1, 'related' => [$chosen['O-6'], $chosen['O-5'], $product->id]])->assertSessionHasNoErrors();
        $this->assertSame([$chosen['O-6'], $chosen['O-5']], $product->fresh()->related);
        $others = fn () => $this->get($product->url())->assertOk()->viewData('others')->pluck('name')->all();
        $this->assertSame(['Other 6', 'Other 5', 'Other 1', 'Other 2'], $others());
        Product::query()->where('sku', 'O-6')->update(['published' => false]);
        $this->assertSame('Other 5', $others()[0]);
        \App\Models\Setting::put('shop.switch.'.ShopSwitch::Catalogue->value, false);
        $this->assertSame('Other 1', $others()[0]);
    }

    public function test_an_older_form_does_not_empty_the_new_boxes(): void
    {
        $product = $this->product(['related' => [99], 'wants' => ['front']]);
        $this->signIn($this->staff(Role::Owner))->put(route('admin.shop.update', $product), ['name' => 'New name', 'type' => 'clothing', 'design_preview' => 1])->assertSessionHasNoErrors();
        $this->assertSame([[99], ['front']], [$product->fresh()->related, $product->fresh()->wants]);
    }

    public function test_a_hidden_product_can_be_looked_at_as_buyers_will_see_it(): void
    {
        $product = $this->product(['published' => false, 'summary' => 'Example line']);
        $this->get($product->url())->assertNotFound();
        $page = $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.preview', $product))->assertOk()->assertSee('Example line')->assertSee('Only you and your colleagues see this page');
        $this->assertStringContainsString('noindex', (string) $page->headers->get('X-Robots-Tag'));
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        $this->signIn($this->staff('warehouse_manager'))->get(route('admin.shop.preview', $product))->assertForbidden();
        $product->update(['published' => true]);
        $this->get($product->url())->assertDontSee('Only you and your colleagues see this page');
    }

    public function test_the_list_of_what_is_missing_names_each_gap(): void
    {
        $this->product(['colour' => 'Example green', 'specs' => ['material' => 'Example cloth'], 'wants' => ['back']]);
        $this->product(['name' => 'Put away', 'slug' => 'away', 'sku' => 'AWAY', 'archived_at' => now(), 'published' => false]);
        $page = $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.gaps'))->assertOk()->assertSee('Example shirt')->assertDontSee('Put away')->assertSee('size guide')->assertSee('its weight');
        $gaps = $page->viewData('products')->sole();
        $this->assertNotContains('colour', $gaps['more']);
        $this->assertContains('short line', $gaps['more']);
        $this->assertSame(['back'], $gaps['waits']);
        $this->signIn($this->staff('warehouse_manager'))->get(route('admin.shop.gaps'))->assertForbidden();
        \App\Models\Setting::put('shop.switch.'.ShopSwitch::Catalogue->value, false);
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.gaps'))->assertNotFound();
    }
}
