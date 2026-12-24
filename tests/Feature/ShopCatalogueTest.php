<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Product;
use App\Models\ProductCollection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Commerce milestone 05: what a product record holds, and what the owner can do with it. */
class ShopCatalogueTest extends TestCase
{
    use RefreshDatabase;

    private function product(array $with = []): Product
    {
        return Product::query()->create($with + ['name' => 'Mirror shirt', 'slug' => 'mirror-shirt', 'type' => 'clothing', 'price_minor' => 3999, 'currency' => 'USD', 'options' => ['M' => 5], 'published' => true, 'sku' => 'TNM-001']);
    }

    private function save(Product $product, array $with): \Illuminate\Testing\TestResponse
    {
        return $this->signIn($this->staff(Role::Owner))->put(route('admin.shop.update', $product), $with + ['name' => $product->name, 'type' => 'clothing', 'prices' => ['USD' => '39.99'], 'sizes' => 'M: 5', 'sizes_were' => 'M: 5', 'published' => 1, 'sku' => $product->sku, 'design_preview' => 0]);
    }

    public function test_the_details_are_kept_and_only_what_is_filled_in_is_shown(): void
    {
        $product = $this->product();
        $this->save($product, ['summary' => 'A short line.', 'colour' => 'Emerald Green', 'tags' => 'Sport, sport ,Green', 'specs' => ['material' => '100% cotton', 'origin' => 'Portugal', 'maker' => '', 'safety' => '<b>Keep dry</b>']])->assertSessionHasNoErrors();
        $product->refresh();
        $this->assertSame(['material' => '100% cotton', 'safety' => '<b>Keep dry</b>', 'origin' => 'Portugal'], $product->specs);
        $this->assertSame(['Sport', 'Green'], $product->tags);
        $page = $this->get($product->url())->assertOk()->assertSee('A short line.')->assertSee('Emerald Green')->assertSee('Material')->assertSee('Portugal')->assertDontSee('Made by')->assertDontSee('<b>Keep dry', false)->assertSee('&lt;b&gt;Keep dry', false);
        $page->assertSee('"color":"Emerald Green"', false)->assertSee('"sku":"TNM-001"', false);
        $this->save($product, ['specs' => ['price' => 'x']])->assertSessionHasErrors('specs');
    }

    public function test_a_design_is_never_passed_off_as_a_photo(): void
    {
        $product = $this->product(['design_preview' => true]);
        $this->get(route('shop'))->assertSee('Design preview');
        $this->get($product->url())->assertSee('These pictures show the design. They are not photos of a finished T-shirt.');
        $this->save($product, ['design_preview' => 0]);
        $this->get(route('shop'))->assertDontSee('Design preview');
        // A new T-shirt starts with the note on; only the owner's own tick takes it away.
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.create'))->assertSee('name="design_preview" value="1" checked', false);
    }

    public function test_a_collection_has_its_own_page(): void
    {
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->post(route('admin.shop.collections.store'), ['name' => 'Signature Collection', 'slogan' => 'Wear the Voice of Nigeria'])->assertSessionHasNoErrors();
        $collection = ProductCollection::query()->firstOrFail();
        $product = $this->product();
        $this->product(['name' => 'Other shirt', 'slug' => 'other', 'sku' => null]);
        $this->save($product, ['collection_id' => $collection->id])->assertSessionHasNoErrors();
        // The Shop menu above lists every product, so only the page itself is looked at.
        $main = strstr((string) $this->get(route('shop.collection', $collection->slug))->assertOk()->assertSee('Wear the Voice of Nigeria')->getContent(), '<main');
        $this->assertStringContainsString('Mirror shirt', $main);
        $this->assertStringNotContainsString('Other shirt', $main);
        $this->get($product->url())->assertSee(route('shop.collection', $collection->slug), false);
        $this->get(route('shop'))->assertSee('Signature Collection');
        $this->signIn($owner)->delete(route('admin.shop.collections.destroy', $collection));
        $this->assertNull($product->fresh()->collection_id);
        $this->get(route('shop.collection', $collection->slug))->assertNotFound();
        // Without a product on show there is nothing to open.
        $empty = ProductCollection::query()->create(['name' => 'Empty', 'slug' => 'empty']);
        $this->get(route('shop.collection', $empty->slug))->assertNotFound();
        $this->signIn($this->staff('warehouse_manager'))->post(route('admin.shop.collections.store'), ['name' => 'X'])->assertForbidden();
    }

    public function test_an_archived_product_is_gone_from_the_shop_and_comes_back_hidden(): void
    {
        $product = $this->product();
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->post(route('admin.shop.archive', $product))->assertRedirect(route('admin.shop'));
        $this->get($product->url())->assertNotFound();
        $this->signIn($owner)->get(route('admin.shop'))->assertSee('Archived');
        $this->save($product->fresh(), [])->assertStatus(409);
        $this->signIn($owner)->post(route('admin.shop.restore', $product));
        $this->assertFalse($product->fresh()->published);
        $this->assertNull($product->fresh()->archived_at);
        $this->assertSame(['M' => 5], $product->fresh()->options);
    }

    public function test_a_copy_is_hidden_and_takes_no_stock_code_or_buyers_file_with_it(): void
    {
        $product = $this->product(['file_path' => 'shop/x.zip', 'file_name' => 'x.zip', 'summary' => 'Line', 'other_prices' => ['NGN' => 100]]);
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.copy', $product));
        $copy = Product::query()->latest('id')->firstOrFail();
        $this->assertSame(['Mirror shirt (copy)', false, null, null, 'Line', ['M' => 0], ['NGN' => 100]], [$copy->name, $copy->published, $copy->sku, $copy->file_path, $copy->summary, $copy->options, $copy->other_prices]);
        $this->assertNotSame($product->slug, $copy->slug);
    }

    public function test_a_product_appears_at_the_chosen_time(): void
    {
        $this->travelTo('2026-12-24 12:00:00');
        $product = $this->product();
        $this->save($product, ['published' => 1, 'publish_at' => '2026-12-25T08:00'])->assertSessionHasNoErrors();
        $this->assertFalse($product->fresh()->published);
        $this->artisan('shop:publish-due')->assertSuccessful();
        $this->assertFalse($product->fresh()->published);
        $this->travelTo('2026-12-25 08:00:30');
        $this->artisan('shop:publish-due')->assertSuccessful();
        $this->assertTrue($product->fresh()->published);
        $this->assertNull($product->fresh()->publish_at);
        $this->get($product->url())->assertOk();
        $this->save($product, ['publish_at' => '2026-12-20T08:00'])->assertSessionHasErrors('publish_at');
    }

    public function test_every_change_is_kept_with_who_made_it(): void
    {
        $product = $this->product();
        $this->save($product, ['prices' => ['USD' => '45'], 'summary' => 'New line']);
        $this->save($product, ['prices' => ['USD' => '45'], 'summary' => 'New line']);
        $changes = $product->history()->get();
        $this->assertCount(1, $changes);
        $this->assertSame([3999, 4500], $changes[0]->fields['price_minor']);
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.edit', $product))->assertSee('Changes')->assertSee('$39.99 → $45');
        $this->expectException(\LogicException::class);
        $changes[0]->update(['fields' => []]);
    }

    public function test_the_products_download_as_a_table(): void
    {
        $this->product(['name' => '=1+1', 'colour' => 'Green']);
        $csv = $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.products.csv'))->assertDownload()->streamedContent();
        $this->assertStringContainsString("'=1+1", $csv);
        $this->assertStringContainsString('39.99', $csv);
        $this->signIn($this->staff('warehouse_manager'))->get(route('admin.shop.products.csv'))->assertForbidden();
    }

    public function test_the_shop_works_before_the_new_tables_are_there(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('MariaDB ends the test\'s transaction when a table changes.');
        }
        $product = $this->product();
        $migration = require database_path('migrations/2026_12_24_000500_product_catalogue.php');
        $migration->down();
        (new \ReflectionProperty(\App\Support\Tables::class, 'ready'))->setValue(null, []);
        $this->get(route('shop'))->assertOk()->assertSee('Mirror shirt');
        $this->get($product->url())->assertOk();
        $this->get(route('shop.collection', 'signature'))->assertNotFound();
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.products.csv'))->assertOk();
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.copy', $product))->assertNotFound();
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.archive', $product))->assertNotFound();
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop'))->assertOk();
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.edit', $product))->assertOk();
        $this->save($product, ['name' => 'Renamed'])->assertSessionHasNoErrors();
        $this->assertSame('Renamed', DB::table('products')->value('name'));
        $this->artisan('shop:publish-due')->assertSuccessful();
        $migration->up();
    }

    /** Runs $meanwhile after the form was accepted and just before the save locks the product. */
    private function meanwhile(callable $meanwhile): void
    {
        $done = false;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionBeginning::class, function () use (&$done, $meanwhile): void {
            if (! $done && request()->isMethod('PUT')) {
                $done = true;
                $meanwhile();
            }
        });
    }

    public function test_a_save_never_brings_back_what_was_archived_meanwhile(): void
    {
        $product = $this->product(['published' => false]);
        $this->meanwhile(fn () => DB::table('products')->update(['archived_at' => '2026-12-24 10:00:00']));
        $this->save($product, ['published' => 1])->assertStatus(409);
        $this->assertFalse($product->fresh()->published);
    }

    public function test_a_form_opened_before_the_chosen_time_does_not_hide_the_product_again(): void
    {
        $this->travelTo('2026-12-25 08:05:00');
        $product = $this->product(['published' => true]);
        $opened = ['published' => 0, 'published_was' => '0', 'publish_at' => '2026-12-25T08:00', 'publish_at_was' => '2026-12-25T08:00'];
        $this->save($product, $opened + ['name' => 'Typo corrected'])->assertSessionHasNoErrors();
        $this->assertSame(['Typo corrected', true, null], [$product->fresh()->name, $product->fresh()->published, $product->fresh()->publish_at]);
        // The time came, but the clock's own task has not run yet: saving still works and the product still appears.
        DB::table('products')->update(['published' => false, 'publish_at' => '2026-12-25 08:00:00']);
        $this->save($product, $opened)->assertSessionHasNoErrors();
        $this->artisan('shop:publish-due');
        $this->assertTrue($product->fresh()->published);
        // Emptying the box and leaving the tick away is the owner's own wish: hidden.
        $this->save($product, ['publish_at' => ''] + $opened);
        $this->assertFalse($product->fresh()->published);
    }

    public function test_a_form_without_the_new_boxes_leaves_their_contents_alone(): void
    {
        $product = $this->product(['design_preview' => true, 'summary' => 'Kept']);
        $this->signIn($this->staff(Role::Owner))->put(route('admin.shop.update', $product), ['name' => 'Older form', 'type' => 'clothing', 'prices' => ['USD' => '39.99'], 'published' => 1])->assertSessionHasNoErrors();
        $this->assertSame(['Older form', true, 'Kept'], [$product->fresh()->name, $product->fresh()->design_preview, $product->fresh()->summary]);
    }

    public function test_only_a_t_shirt_can_be_a_design_preview(): void
    {
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.store'), ['name' => 'A song', 'type' => 'music', 'prices' => ['USD' => '1'], 'published' => 1, 'design_preview' => 1])->assertSessionHasNoErrors();
        $this->assertFalse(Product::query()->sole()->design_preview);
    }

    public function test_the_history_also_knows_what_the_site_did_and_a_change_of_currency(): void
    {
        $this->travelTo('2026-12-25 08:00:30');
        $collection = ProductCollection::query()->create(['name' => 'Signature', 'slug' => 'signature']);
        $product = $this->product(['published' => false, 'publish_at' => '2026-12-25 08:00:00', 'collection_id' => $collection->id]);
        $this->artisan('shop:publish-due');
        $this->assertSame([false, true], $product->history()->first()->fields['published']);
        $this->assertNull($product->history()->first()->user_id);
        $this->signIn($this->staff(Role::Owner))->delete(route('admin.shop.collections.destroy', $collection));
        $this->assertSame([$collection->id, null], $product->history()->first()->fields['collection_id']);
        $this->save($product, ['prices' => ['EUR' => '39.99']]);
        $this->assertContains('Price: $39.99 → €39.99', $product->history()->first()->lines());
    }

    public function test_search_engines_hear_of_a_collection_with_something_in_it(): void
    {
        $collection = ProductCollection::query()->create(['name' => 'Signature', 'slug' => 'signature']);
        ProductCollection::query()->create(['name' => 'Empty', 'slug' => 'empty']);
        $this->product(['collection_id' => $collection->id]);
        config(['site.indexable' => true]);
        $pages = collect(app(\App\Services\Seo\SitemapService::class)->shard('pages'))->pluck('loc');
        $this->assertContains($collection->url(), $pages);
        $this->assertNotContains(route('shop.collection', 'empty'), $pages);
    }
}
