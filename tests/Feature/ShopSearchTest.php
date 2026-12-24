<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductCollection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Commerce milestone 06: finding a product in the shop (App\Services\Shop\ShopFinder). */
class ShopSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $signature = ProductCollection::query()->create(['name' => 'Signature Collection', 'slug' => 'signature']);
        $this->product('Emerald Orbit', ['sku' => 'TNM-003', 'collection_id' => $signature->id, 'colour' => 'Emerald Green', 'specs' => ['material' => '100% cotton'], 'price_minor' => 3000, 'options' => ['S' => 0, 'M' => 4], 'tags' => ['Sport']]);
        Product::query()->where('sku', 'TNM-003')->sole()->variants()->create(['option' => 'M', 'sku' => 'TNM-003-M', 'sku_base' => 'TNM-003-M', 'stock' => 4, 'active' => true, 'position' => 1]);
        $this->product('Harmattan Dust', ['sku' => 'TNM-004', 'collection_id' => $signature->id, 'colour' => 'Sand', 'specs' => ['material' => 'Linen'], 'price_minor' => 5000, 'other_prices' => ['EUR' => 1000], 'options' => ['S' => 2, 'XL' => 1]]);
        $this->product('Èkó Nights', ['type' => 'music', 'description' => 'Recorded beside the lagoon.', 'price_minor' => 200, 'options' => null, 'stock' => 0]);
        $this->product('Pocket guide', ['type' => 'digital', 'price_minor' => null, 'options' => null]);
        $this->product('Secret drop', ['published' => false, 'colour' => 'Purple']);
    }

    private function product(string $name, array $with = []): Product
    {
        return Product::query()->create($with + ['name' => $name, 'slug' => \Illuminate\Support\Str::slug($name), 'type' => 'clothing', 'price_minor' => 3999, 'currency' => 'USD', 'published' => true]);
    }

    /** @return list<string> the products in the list itself, in order (the Shop menu above names products too) */
    private function found(array $query): array
    {
        $response = $this->get(route('shop', $query))->assertOk();

        return $response->viewData('products')->pluck('name')->all();
    }

    /** @return array<string, array{string, list<string>}> */
    public static function searches(): array
    {
        return [
            'a name' => ['emerald', ['Emerald Orbit']],
            'the start of a word' => ['harm', ['Harmattan Dust']],
            'one wrong letter' => ['emerld', ['Emerald Orbit']],
            'two wrong letters in a long word' => ['harmatan dusst', ['Harmattan Dust']],
            'without accents' => ['eko', ['Èkó Nights']],
            'with accents' => ['Èkó', ['Èkó Nights']],
            'a code' => ['tnm-003', ['Emerald Orbit']],
            'a code without its hyphen' => ['TNM003', ['Emerald Orbit']],
            'a code is never guessed' => ['TNM-009', []],
            'a colour' => ['sand', ['Harmattan Dust']],
            'a material' => ['linen', ['Harmattan Dust']],
            'a tag' => ['sport', ['Emerald Orbit']],
            'a word of the description' => ['lagoon', ['Èkó Nights']],
            'another word for the same thing' => ['track', ['Èkó Nights']],
            'every word must fit' => ['emerald linen', []],
            'a hidden product' => ['secret', []],
            'words joined by a hyphen' => ['emerald-green', ['Emerald Orbit']],
            'words joined by a comma' => ['emerald,orbit', ['Emerald Orbit']],
            'a slip inside joined words' => ['harmattan-dusst', ['Harmattan Dust']],
            'a joined code that does not exist' => ['TNM-9', []],
            'more than one of a thing' => ['lagoons', ['Èkó Nights']],
            'a size with its own code' => ['TNM-003-M', ['Emerald Orbit']],
            'nothing but signs' => ['%%%', []],
        ];
    }

    #[DataProvider('searches')]
    public function test_a_search_finds(string $words, array $expected): void
    {
        $this->assertSame($expected, $this->found(['q' => $words]));
    }

    public function test_a_search_for_a_collection_or_a_kind_finds_all_of_it(): void
    {
        $this->assertEqualsCanonicalizing(['Emerald Orbit', 'Harmattan Dust'], $this->found(['q' => 'signature']));
        $this->assertEqualsCanonicalizing(['Emerald Orbit', 'Harmattan Dust'], $this->found(['q' => 'tee']));
    }

    public function test_the_best_match_comes_first(): void
    {
        $this->product('Plain cap', ['description' => 'Goes with Emerald Orbit.', 'position' => -5]);
        $this->assertSame(['Emerald Orbit', 'Plain cap'], $this->found(['q' => 'emerald']));
    }

    public function test_filters_work_alone_and_together(): void
    {
        $this->assertSame(['Emerald Orbit'], $this->found(['colour' => 'emerald-green']));
        $this->assertSame(['Harmattan Dust'], $this->found(['material' => 'linen']));
        $this->assertSame(['Harmattan Dust'], $this->found(['size' => 'S']), 'Emerald Orbit comes in S, but none is left.');
        $this->assertEqualsCanonicalizing(['Emerald Orbit', 'Harmattan Dust'], $this->found(['collection' => 'signature']));
        $this->assertSame([], $this->found(['colour' => 'sand', 'material' => '100-cotton']));
        $this->assertSame(['Harmattan Dust'], $this->found(['q' => 'shirt', 'type' => 'clothing', 'size' => 'XL', 'colour' => 'sand']));
    }

    public function test_the_price_filter_reads_only_the_owners_own_price_in_that_currency(): void
    {
        $this->assertSame(['Emerald Orbit'], $this->found(['in' => 'USD', 'min' => '25', 'max' => '30']));
        $this->assertSame(['Harmattan Dust'], $this->found(['in' => 'EUR', 'max' => '10,00']));
        $this->assertSame([], $this->found(['in' => 'EUR', 'min' => '11']));
        // The two ends the wrong way round are read as meant.
        $this->assertSame(['Emerald Orbit'], $this->found(['in' => 'USD', 'min' => '30', 'max' => '25']));
    }

    public function test_one_plural_in_a_text_does_not_hide_the_thing_itself(): void
    {
        $this->product('Night cap');
        $this->product('Poster', ['description' => 'Looks well beside our caps.']);
        $this->assertSame(['Night cap', 'Poster'], $this->found(['q' => 'caps']));
        $this->product('Model 0', ['type' => 'digital']);
        $this->assertSame(['Model 0'], $this->found(['q' => '0', 'type' => 'digital']));
    }

    public function test_a_price_order_always_says_its_currency(): void
    {
        $this->get(route('shop', ['sort' => 'price']))->assertSee('data-currency-asked="USD"', false)->assertSee('Prices compared in US dollars');
        $this->get(route('shop', ['in' => 'EUR', 'max' => '10']))->assertSee('data-currency-asked="EUR"', false)->assertSee('Prices compared in Euros');
        $this->get(route('shop', ['sort' => 'name']))->assertDontSee('data-currency-asked', false)->assertDontSee('Prices compared');
    }

    public function test_a_filter_is_offered_only_when_it_would_change_something(): void
    {
        $this->get(route('shop'))->assertSee('name="collection"', false)->assertSee('name="colour"', false);
        Product::query()->whereNull('collection_id')->update(['published' => false]);
        $this->get(route('shop'))->assertDontSee('name="collection"', false)->assertSee('name="colour"', false);
    }

    public function test_only_what_can_be_bought_now(): void
    {
        $this->product('Elsewhere book', ['type' => 'digital', 'buy_url' => 'https://example.com/book', 'options' => null]);
        $this->assertSame(['Elsewhere book'], $this->found(['available' => '1']));
    }

    public function test_sorting(): void
    {
        $this->assertSame(['Èkó Nights', 'Emerald Orbit', 'Harmattan Dust', 'Pocket guide'], $this->found(['sort' => 'price', 'in' => 'USD']));
        $this->assertSame(['Harmattan Dust', 'Emerald Orbit', 'Èkó Nights', 'Pocket guide'], $this->found(['sort' => 'price-down', 'in' => 'USD']));
        $this->assertSame(['Èkó Nights', 'Emerald Orbit', 'Harmattan Dust', 'Pocket guide'], $this->found(['sort' => 'name']));
        $this->assertSame(['Pocket guide', 'Èkó Nights', 'Harmattan Dust', 'Emerald Orbit'], $this->found(['sort' => 'new']));
    }

    public function test_a_choice_that_does_not_exist_is_left_out(): void
    {
        $all = $this->found([]);
        $this->assertCount(4, $all);
        foreach ([['colour' => 'purple'], ['size' => 'nope'], ['sort' => 'x'], ['in' => 'ABC', 'min' => '5'], ['in' => 'NGN', 'min' => '5'], ['in' => 'USD', 'min' => 'abc'], ['q' => ['a']], ['type' => ['x']], ['min' => ['1']], ['q' => '   ']] as $odd) {
            $this->assertSame($all, $this->found($odd), json_encode($odd));
        }
        $this->get(route('shop', ['q' => str_repeat('a ', 5000)]))->assertOk();
        $this->get(route('shop', ['q' => "\xff\xfe"]))->assertOk();
    }

    public function test_the_page_keeps_what_was_asked_and_never_offers_a_hidden_products_choices(): void
    {
        $page = $this->get(route('shop', ['q' => 'emerald "x', 'colour' => 'emerald-green']));
        $page->assertSee('value="emerald &quot;x"', false)->assertSee('<option value="emerald-green" selected>', false)->assertDontSee('Purple');
        $this->get(route('shop', ['q' => 'emerald']))->assertSee('1 product')->assertSee('name="robots" content="noindex,follow"', false)->assertSee('<link rel="canonical" href="'.route('shop').'"', false);
    }

    public function test_a_products_page_shows_its_own_collection_first_then_its_own_kind(): void
    {
        $this->product('Unrelated shirt', ['position' => -9]);
        $this->product('First song', ['type' => 'music', 'position' => -10, 'options' => null]);
        $others = $this->get(route('shop.product', 'emerald-orbit'))->assertOk()->viewData('others')->pluck('name')->all();
        $this->assertSame(['Harmattan Dust', 'Unrelated shirt', 'First song'], array_slice($others, 0, 3));
        $this->assertCount(4, $others);
        $this->assertNotContains('Secret drop', $others);
    }

    public function test_nothing_found_says_so_and_shows_other_products(): void
    {
        $this->get(route('shop', ['q' => 'zzzzzz']))->assertOk()->assertSee('Nothing in the shop fits')->assertSee('Other products')->assertViewHas('others', fn ($others) => $others->isNotEmpty());
    }

    public function test_the_shop_still_opens_before_its_newest_tables_are_there(): void
    {
        if (\Illuminate\Support\Facades\DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('MariaDB ends the test\'s transaction when a table changes.');
        }
        $migration = require database_path('migrations/2026_12_24_000500_product_catalogue.php');
        $migration->down();
        $ready = new \ReflectionProperty(\App\Support\Tables::class, 'ready');
        $ready->setValue(null, []);
        $this->assertSame(['Emerald Orbit'], $this->found(['q' => 'emerald', 'sort' => 'price', 'colour' => 'sand']));
        $this->get(route('shop.product', 'emerald-orbit'))->assertOk();
        $migration->up();
        $ready->setValue(null, []);
    }
}
