<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Product;
use App\Models\ProductCollection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Many products at once: from a table, or ticked in the list. */
class ShopImportTest extends TestCase
{
    use RefreshDatabase;

    private function product(array $with = []): Product
    {
        return Product::query()->create($with + ['name' => 'Mirror shirt', 'slug' => 'mirror-shirt', 'type' => 'clothing', 'price_minor' => 3999, 'currency' => 'USD', 'options' => ['M' => 5], 'published' => true, 'sku' => 'TNM-001']);
    }

    private function import(string $table, string|Role $as = Role::Owner): TestResponse
    {
        return $this->signIn($this->staff($as))->post(route('admin.shop.products.import'), ['table' => UploadedFile::fake()->createWithContent('products.csv', $table)]);
    }

    public function test_new_products_arrive_hidden_and_with_nothing_in_stock(): void
    {
        $this->import("Name,Code,Kind,Colour,Collection,Price EUR,Sizes,Summary,Left\nGreen Wave,tnm-003,T-shirts,Emerald Green,Signature,34.99,\"S, M\",A line,99\n")->assertSessionHasNoErrors();
        $product = Product::query()->sole();
        $this->assertSame(['Green Wave', 'TNM-003', 'clothing', 'Emerald Green', 3499, 'EUR', ['S' => 0, 'M' => 0], 'A line', false, true],
            [$product->name, $product->sku, $product->type->value, $product->colour, $product->price_minor, $product->currency, $product->options, $product->summary, $product->published, $product->design_preview]);
        $this->assertSame('Signature', $product->collection->name);
    }

    public function test_a_known_code_is_changed_only_where_the_table_says_something(): void
    {
        $product = $this->product(['summary' => 'Stays', 'other_prices' => ['NGN' => 5400000]]);
        $this->import("Code;Price USD;Summary;Left;Colour\nTNM-001;45,50;;0;Green\n")->assertSessionHasNoErrors();
        $product->refresh();
        $this->assertSame([4550, ['NGN' => 5400000], 'Stays', ['M' => 5], 'Green', true], [$product->price_minor, $product->other_prices, $product->summary, $product->options, $product->colour, $product->published]);
        $this->assertSame([3999, 4550], $product->history()->sole()->fields['price_minor']);
    }

    public function test_one_bad_line_stops_the_whole_table(): void
    {
        $this->product();
        $this->import("Name,Code,Kind,Price USD\nGood,A-1,T-shirts,10\nBad,A-2,Hats,10\nBad,A-3,T-shirts,ten\nNo code,,T-shirts,10\nTwice,A-1,T-shirts,10\n")
            ->assertSessionHasErrors(['table']);
        $message = implode(' ', session('errors')->get('table'));
        foreach (['Line 3', 'Line 4', 'Line 5', 'Line 6'] as $line) {
            $this->assertStringContainsString($line, $message);
        }
        $this->assertSame(1, Product::query()->count());
        $this->import("Something,Else\n1,2\n")->assertSessionHasErrors('table');
        $this->import('')->assertSessionHasErrors('table');
    }

    public function test_the_downloaded_table_can_be_sent_back_without_changing_anything(): void
    {
        $this->product(['name' => '=Shirt', 'colour' => 'Ọ̀yọ́ green', 'collection_id' => ProductCollection::query()->create(['name' => 'Signature', 'slug' => 'signature'])->id]);
        $before = Product::query()->sole()->getAttributes();
        $csv = $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.products.csv'))->streamedContent();
        $this->import($csv)->assertSessionHasNoErrors();
        $this->assertSame($before, Product::query()->sole()->getAttributes());
        $this->assertSame(1, ProductCollection::query()->count());
    }

    public function test_an_archived_product_is_not_changed_by_a_table(): void
    {
        $this->product(['archived_at' => now(), 'published' => false]);
        $this->import("Code,Colour\nTNM-001,Red\n")->assertSessionHasErrors('table');
        $this->assertNull(Product::query()->sole()->colour);
    }

    public function test_ticked_products_are_hidden_shown_or_archived_together(): void
    {
        $a = $this->product();
        $b = $this->product(['slug' => 'b', 'sku' => 'B']);
        $c = $this->product(['slug' => 'c', 'sku' => 'C']);
        $owner = $this->staff(Role::Owner);
        $do = fn (string $what) => $this->signIn($owner)->post(route('admin.shop.products.together'), ['products' => [$a->id, $b->id], 'do' => $what]);
        $do('hide')->assertSessionHasNoErrors();
        $this->assertSame([false, false, true], [$a->fresh()->published, $b->fresh()->published, $c->fresh()->published]);
        $do('show');
        $this->assertTrue($a->fresh()->published);
        $do('archive');
        $this->assertNotNull($b->fresh()->archived_at);
        $this->assertNull($c->fresh()->archived_at);
        // What is put away is not shown by a list that was open before.
        $do('show');
        $this->assertFalse($a->fresh()->published);
        $do('delete')->assertSessionHasErrors('do');
    }

    public function test_only_who_runs_the_products_may_do_this(): void
    {
        $this->import("Name,Code\nX,X\n", 'warehouse_manager')->assertForbidden();
        $this->signIn($this->staff('warehouse_manager'))->post(route('admin.shop.products.together'), ['products' => [1], 'do' => 'hide'])->assertForbidden();
    }

    public function test_a_barcode_must_be_a_real_one(): void
    {
        $product = $this->product();
        $save = fn (string $code) => $this->signIn($this->staff(Role::Owner))->put(route('admin.shop.update', $product), ['name' => 'Mirror shirt', 'type' => 'clothing', 'prices' => ['USD' => '39.99'], 'published' => 1, 'sku' => 'TNM-001', 'design_preview' => 1, 'barcode' => $code]);
        $save('4006381333932')->assertSessionHasErrors('barcode');
        $save('4006381 333931')->assertSessionHasNoErrors();
        $this->assertSame('4006381333931', $product->fresh()->barcode);
        $this->get($product->url())->assertSee('"gtin":"4006381333931"', false);
    }

    /** @return array<string, array{string, string}> */
    public static function unclearTables(): array
    {
        return [
            'a price cut in two by its comma' => ["Code,Price USD,Price EUR\nTNM-001,39,99,\n", 'columns'],
            'a missing cell' => ["Code,Colour,Price USD\nTNM-001,10\n", 'columns'],
            'a quote that never ends' => ["Code,Colour,Address\nTNM-001,Red,\"x\nTNM-002,Blue,y\n", 'quote'],
            'a line break in a name' => ["Code,Name\nTNM-001,\"Two\nlines\"\n", 'line break'],
            'a line break in a column that is not read' => ["Code,Colour,Address\nTNM-001,Red,\"x\nTNM-002,Blue,y\"\n", 'line break'],
            'letters Excel cannot save' => ["Code,Colour\nTNM-001,Gr\xFCn\n", 'UTF-8'],
            'another kind' => ["Code,Kind\nTNM-001,Songs\n", 'kind'],
            'a price above the limit' => ["Code,Price USD\nTNM-001,100000001\n", 'price'],
            'numbers in the sizes' => ["Code,Name,Kind,Sizes\nNEW,New,T-shirts,\"S: 5, M: 3\"\n", 'size'],
            'sizes without commas' => ["Code,Name,Kind,Sizes\nNEW,New,T-shirts,S;M\n", 'size'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unclearTables')]
    public function test_an_unclear_table_changes_nothing(string $table, string $about): void
    {
        $this->product();
        $before = Product::query()->sole()->getAttributes();
        $this->import($table)->assertSessionHasErrors('table');
        $this->assertStringContainsString($about, implode(' ', session('errors')->get('table')));
        $this->assertSame($before, Product::query()->sole()->getAttributes());
    }

    public function test_a_stopped_table_leaves_no_collection_behind(): void
    {
        $this->import("Name,Code,Kind,Collection\nGood,A-1,T-shirts,Brand new\nBad,A-2,Hats,\n")->assertSessionHasErrors('table');
        $this->assertSame([0, 0], [Product::query()->count(), ProductCollection::query()->count()]);
    }

    public function test_the_download_of_a_whole_shop_can_be_sent_back(): void
    {
        $twice = [ProductCollection::query()->create(['name' => 'Same', 'slug' => 'same']), ProductCollection::query()->create(['name' => 'Same', 'slug' => 'same-2'])];
        $this->product(['collection_id' => $twice[1]->id]);
        $this->product(['slug' => 'no-code', 'sku' => null, 'name' => 'No code']);
        $this->product(['slug' => 'away', 'sku' => 'AWAY', 'published' => false, 'archived_at' => now()]);
        $this->product(['slug' => 'song', 'sku' => 'SONG', 'type' => 'music', 'options' => null]);
        $all = fn () => Product::query()->orderBy('id')->get()->map->getAttributes()->all();
        $before = $all();
        $csv = $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.products.csv'))->streamedContent();
        $this->import($csv)->assertSessionHasNoErrors();
        $this->assertSame($before, $all());
        // A change to a product without a code is refused, not forgotten.
        $this->import(str_replace('No code', 'New name', $csv))->assertSessionHasErrors('table');
        // Two collections with this name: which one is meant is not clear.
        $this->import("Code,Collection\nSONG,Same\n")->assertSessionHasErrors('table');
        $this->assertSame($before, $all());
    }

    public function test_letters_that_excel_lost_do_not_replace_the_real_name(): void
    {
        $product = $this->product(['name' => 'Ọ̀yọ́ shirt']);
        $this->import("Code,Name\nTNM-001,??y?? shirt\n")->assertSessionHasErrors('table');
        $this->assertSame('Ọ̀yọ́ shirt', $product->fresh()->name);
    }

    public function test_showing_ticked_products_does_not_bring_back_one_archived_meanwhile(): void
    {
        $product = $this->product(['published' => false]);
        $done = false;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionBeginning::class, function () use (&$done): void {
            if (! $done && request()->routeIs('admin.shop.products.together')) {
                $done = true;
                \Illuminate\Support\Facades\DB::table('products')->update(['archived_at' => '2026-12-24 10:00:00']);
            }
        });
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.products.together'), ['products' => [$product->id], 'do' => 'show']);
        $this->assertTrue($done);
        $this->assertFalse($product->fresh()->published);
    }

    public function test_a_song_never_says_design_preview(): void
    {
        $product = $this->product(['type' => 'music', 'options' => null, 'design_preview' => true]);
        $this->get($product->url())->assertOk()->assertDontSee('Design preview');
        $this->get(route('shop'))->assertDontSee('Design preview');
    }
}
