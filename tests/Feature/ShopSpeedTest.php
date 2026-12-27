<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Media;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Services\Shop\Rules\RuleEvent;
use App\Services\Shop\Rules\Watch;
use App\Services\Shop\ShopFigures;
use App\Services\Shop\Stock;
use App\Services\Shop\StockAlerts;
use App\Services\Shop\StockBook;
use App\Support\Cart;
use App\Support\ImageSizes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ReadsPhrases;
use Tests\Support\SuppliesOrders;
use Tests\TestCase;

/** The shop and its office ask the database as often for many products as for a few, and a page works nothing out twice. */
class ShopSpeedTest extends TestCase
{
    use ReadsPhrases, RefreshDatabase, SuppliesOrders;

    private const SCRIPT = ['X-Requested-With' => 'XMLHttpRequest'];

    /** @var list<string>|null */
    private ?array $asked = null;

    /** @return list<string> what was asked of the database meanwhile */
    private function asked(callable $do): array
    {
        static $listens = null;
        if ($listens !== $this) {
            $listens = $this;
            DB::listen(function ($query): void {
                if ($this->asked !== null) {
                    $this->asked[] = str_replace('`', '"', $query->sql); // as SQLite writes it, also on MariaDB
                }
            });
        }
        $this->asked = [];
        $do();
        [$asked, $this->asked] = [$this->asked, null];

        return $asked;
    }

    private function picture(string $name): Media
    {
        return Media::query()->create(['uuid' => (string) Str::uuid(), 'status' => 'approved', 'original_name' => "$name.jpg", 'mime' => 'image/jpeg', 'size' => 1, 'width' => 900, 'height' => 900, 'sha256' => hash('sha256', $name), 'alt' => 'x', 'credit' => 'Own', 'license' => 'Own', 'scan_status' => 'clean',
            'uploaded_by' => $this->staff(Role::Owner)->id, 'variants' => [['format' => 'jpeg', 'width' => 900, 'height' => 900, 'path' => "media/$name/900.jpg"]]]);
    }

    /** More shirts of which nearly nothing is left. */
    private function shirts(int $from, int $to): void
    {
        for ($i = $from; $i <= $to; $i++) {
            $shirt = Product::query()->create(['name' => 'Shirt number '.$i, 'slug' => 'shirt-number-'.$i, 'type' => 'clothing', 'price_minor' => 2000, 'currency' => 'USD', 'other_prices' => ['NGN' => 1500000, 'EUR' => 1900], 'options' => ['S' => 2, 'M' => 9], 'low_at' => 3, 'published' => true, 'position' => $i]);
            DB::transaction(fn () => app(Stock::class)->record($shirt, 'opening'));
        }
    }

    private function sameForMany(callable $do): void
    {
        $this->shirts(1, 3);
        $do();
        $few = $this->asked($do);
        $this->shirts(4, 23);
        $many = $this->asked($do);
        $this->assertLessThanOrEqual(count($few) + 1, count($many), implode("\n", array_keys(array_filter(array_count_values($many), fn (int $n) => $n > 3))));
    }

    public function test_the_list_of_what_runs_low_asks_once_for_all_products(): void
    {
        $this->sameForMany(fn () => app(StockAlerts::class)->low());
    }

    public function test_the_figures_ask_once_for_all_products(): void
    {
        $this->sameForMany(fn () => app(ShopFigures::class)->todo());
    }

    public function test_the_rule_about_what_is_sold_out_asks_once_for_all_products(): void
    {
        $rule = new \App\Models\ShopRule(['event' => RuleEvent::SoldOut->value]);
        $this->sameForMany(fn () => app(Watch::class)->find($rule, now()->subDay()));
    }

    public function test_what_to_order_is_asked_once_for_all_products(): void
    {
        $this->sameForMany(fn () => app(StockBook::class)->suggestions());
    }

    public function test_what_to_order_counts_the_days_of_the_last_supplier_of_each_product(): void
    {
        $this->shirts(1, 3);
        [$one, $two, $three] = Product::query()->where('slug', 'like', 'shirt-number-%')->orderBy('id')->pluck('id')->all();
        foreach ([['Slow example', 50, [$one, $two]], ['Quick example', 5, [$one]]] as [$name, $days, $products]) {
            $supplier = $this->supplier($name, ['lead_days' => $days]);
            $purchase = DB::table('purchases')->insertGetId(['supplier_id' => $supplier->id, 'currency' => 'USD', 'status' => 'closed', 'ordered_at' => now()->subDays($days), 'created_at' => now(), 'updated_at' => now()]);
            foreach ($products as $product) {
                DB::table('purchase_lines')->insert(['purchase_id' => $purchase, 'product_id' => $product, 'option' => 'S', 'name' => 'Example', 'quantity' => 1, 'received' => 1]);
            }
        }
        $days = collect(app(StockBook::class)->suggestions())->mapWithKeys(fn (array $s) => [$s['product']->id => $s['days'] - StockBook::DAYS])->all();
        $this->assertSame([$one => 5, $two => 50, $three => 0], $days);
    }

    public function test_the_office_lists_ask_once_for_all_products(): void
    {
        $this->signIn($this->staff(Role::Owner));
        $this->sameForMany(function (): void {
            foreach (['admin.shop', 'admin.shop.stock', 'admin.shop.figures', 'admin.shop.today'] as $page) {
                $this->get(route($page))->assertOk();
            }
        });
    }

    public function test_what_is_promised_is_the_same_for_many_at_once_as_for_one(): void
    {
        $this->shirts(1, 1);
        $other = Product::query()->where('slug', 'shirt-number-1')->sole();
        $this->paidOrder(['M' => 3, 'L' => 2])->items()->where('option', 'M')->update(['owed' => 2]);
        $mine = $this->paidOrder(['M' => 1], ['status' => ShopOrder::PENDING, 'paid_at' => null]);
        $theirs = $this->paidOrder(['M' => 1], ['status' => ShopOrder::PENDING, 'paid_at' => null]);
        foreach ([[$mine, $this->shirt, 'M', 4, 1, 5], [$theirs, $this->shirt, 'M', 2, 3, 5], [$theirs, $other, 'S', 1, 0, 5], [$theirs, $this->shirt, 'L', 1, 0, -5]] as [$order, $product, $size, $now, $later, $minutes]) {
            DB::table('stock_holds')->insert(['order_id' => $order->id, 'product_id' => $product->id, 'option' => $size, 'quantity' => $now, 'later' => $later, 'until' => now()->addMinutes($minutes)]);
        }
        $this->assertSame(['held' => 2, 'later' => 3, 'owed' => 2], Stock::promisedOf([$this->shirt->id, $other->id], $mine->id)($this->shirt->id, 'M'));
        foreach ([null, $mine->id, $theirs->id] as $own) {
            $promised = Stock::promisedOf([$this->shirt->id, $other->id], $own);
            foreach ([$this->shirt, $other] as $product) {
                foreach (['S', 'M', 'L'] as $size) {
                    $this->assertSame(Stock::promised($product->id, $size, $own), $promised($product->id, $size));
                }
            }
        }
    }

    public function test_the_cart_asks_as_often_for_eight_products_as_for_two(): void
    {
        Setting::put('membership.charge_usd', true);
        Setting::put('shop.delivery', ['home' => ['USD' => 500], 'abroad' => ['USD' => 900]]);
        $this->shirts(1, 8);
        $fill = function (int $from, int $to): void {
            foreach (range($from, $to) as $i) {
                $this->post('/cart', ['product' => Product::query()->where('slug', 'shirt-number-'.$i)->value('id'), 'option' => 'M'])->assertSessionHasNoErrors();
            }
        };
        foreach (['/cart', '/cart/drawer'] as $page) {
            $this->post('/cart', ['product' => $this->shirt->id, 'option' => 'M']);
            $fill(1, 2);
            $this->get($page, self::SCRIPT);
            $few = $this->asked(fn () => $this->get($page, self::SCRIPT)->assertOk()->assertSee('Shirt number 2'));
            $fill(3, 8);
            $many = $this->asked(fn () => $this->get($page, self::SCRIPT)->assertOk()->assertSee('Shirt number 8'));
            $this->assertLessThanOrEqual(count($few) + 1, count($many), implode("\n", array_keys(array_filter(array_count_values($many), fn (int $n) => $n > 3))));
            app(Cart::class, ['session' => session()->driver()])->clear();
        }
    }

    public function test_a_card_works_out_once_whether_the_product_can_be_bought(): void
    {
        Setting::put('membership.charge_usd', true);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000, 'USD' => 500], 'abroad' => ['NGN' => 900000, 'USD' => 900]]);
        $this->shirts(1, 1);
        $counting = new class extends Product
        {
            public static int $asked = 0;

            protected $table = 'products';

            public function getForeignKey(): string
            {
                return 'product_id';
            }

            public function state(): string
            {
                self::$asked++;

                return parent::state();
            }
        };
        $product = $counting->newQuery()->where('slug', 'shirt-number-1')->firstOrFail();
        $card = fn () => view('partials.product-card', ['product' => $product, 'currencies' => ['USD', 'EUR', 'NGN'], 'quick' => true])->render();
        $this->assertStringContainsString('About €19', $card());
        $this->assertSame(1, $counting::$asked);
        // A change in the same request shows at once, in the number, in what is owed and in the owner's price.
        $product->options = ['S' => 0, 'M' => 0];
        $this->assertStringContainsString('Sold out', $card());
        $product->options = ['S' => 0, 'M' => 1];
        $this->assertStringNotContainsString('Sold out', $card());
        $product->knowOwed(['M' => 1]);
        $this->assertStringContainsString('Sold out', $card());
        $product->knowOwed([]);
        [$product->price_minor, $product->other_prices] = [null, null];
        $this->assertStringContainsString('Available soon', $card());
    }

    /** @return list<string> the names in the list itself, without the rows above it */
    private function listed(string $address): array
    {
        $page = (string) $this->get($address)->assertOk()->getContent();
        $list = substr($page, (int) strrpos($page, '<div class="product-grid">'));
        preg_match_all('/<h[23][^>]*>\s*<a [^>]*>([^<]+)</', substr($list, 0, strpos($list, '<footer') ?: null), $names);

        return array_map(trim(...), $names[1]);
    }

    public function test_the_shop_shows_24_products_on_a_page_and_none_is_lost(): void
    {
        config(['site.indexable' => true]);
        $this->shirts(1, 59);
        // Two stand above on the first page, so the list has 58 of the 60.
        Setting::put('shop.front', ['featured' => [$this->shirt->id, Product::query()->where('slug', 'shirt-number-30')->value('id')], 'banner' => ['title' => 'Example words']]);
        $pages = array_map($this->listed(...), ['/shop', '/shop?page=2', '/shop?page=3']);
        $this->assertSame([24, 24, 10], array_map(count(...), $pages));
        $this->assertCount(58, array_unique(array_merge(...$pages)));
        $this->assertNotContains('Shirt number 30', array_merge(...$pages));

        $url = route('shop');
        $this->get('/shop')->assertSee('<link rel="canonical" href="'.$url.'">', false)->assertSee('<link rel="next" href="'.$url.'?page=2">', false)->assertDontSee('rel="prev"', false)->assertSee('Page 1 of 3')->assertSee('Example words')->assertSee('Featured');
        $second = $this->get('/shop?page=2')->assertSee('<link rel="canonical" href="'.$url.'?page=2">', false)->assertSee('<link rel="prev" href="'.$url.'">', false)->assertSee('<link rel="next" href="'.$url.'?page=3">', false)
            ->assertSee('<title>Shop · Page 2 | '.config('app.name').'</title>', false)->assertSee('Page 2 of 3')->assertSee('class="shop-find"', false)->assertDontSee('Example words')->assertDontSee('Featured');
        $this->assertStringNotContainsString('noindex', (string) $second->getContent());
        $this->get('/shop?page=3')->assertDontSee('rel="next"', false);
        foreach (['4', '0', 'x'] as $wrong) {
            $this->get('/shop?page='.$wrong)->assertNotFound();
        }
        foreach ($this->sentences((string) $second->getContent(), '//nav[@class="pagination"]') as $sentence) {
            $this->assertNotNull($this->phrase('de', $sentence), $sentence);
        }
        $this->assertSame('Shop · Seite 2 | The Naija Mirror', $this->phrase('de', 'Shop · Page 2 | The Naija Mirror'));
    }

    public function test_the_pages_of_a_search_keep_what_was_asked_for_and_the_order(): void
    {
        config(['site.indexable' => true]);
        $this->shirts(1, 30);
        Product::query()->where('slug', 'shirt-number-7')->update(['price_minor' => 100]);
        $asked = '/shop?q=number&sort=price&in=USD';
        $first = $this->get($asked.'&utm_source=x')->assertOk()->assertSee('30 products')->assertSee('noindex', false)->assertSee('<link rel="canonical" href="'.route('shop').'">', false);
        $this->assertSame(1, preg_match('/<a href="([^"]+)" rel="next">/', (string) $first->getContent(), $next));
        parse_str((string) parse_url(html_entity_decode($next[1]), PHP_URL_QUERY), $carried);
        $this->assertEquals(['q' => 'number', 'sort' => 'price', 'in' => 'USD', 'page' => '2'], $carried);
        [$one, $two] = [$this->listed($asked), $this->listed(html_entity_decode($next[1]))];
        $this->assertSame(['Shirt number 7', 24, 6, 30], [$one[0], count($one), count($two), count(array_unique([...$one, ...$two]))]);
        $this->get(html_entity_decode($next[1]))->assertSee('30 products')->assertSee('noindex', false)->assertSee('<link rel="canonical" href="'.route('shop').'">', false);
    }

    public function test_a_shop_of_one_page_has_no_page_links(): void
    {
        $this->shirts(1, 23);
        $this->get('/shop')->assertOk()->assertDontSee('class="pagination"', false)->assertDontSee('rel="next"', false);
        $this->assertCount(24, $this->listed('/shop'));
    }

    public function test_the_page_of_a_product_reads_its_pictures_once(): void
    {
        $this->shirt->update(['media_id' => $this->picture('front')->id, 'pictures' => ['back' => $this->picture('back')->id]]);
        $this->get('/shop'); // the menu, which stays the same for a while
        $asked = $this->asked(fn () => $this->get('/shop/example-shirt')->assertOk()->assertSee('media/back/900.jpg', false)->assertSee('og:image', false));
        // Once for the product itself, and once for all its sides.
        $this->assertCount(2, array_filter($asked, fn (string $sql) => str_contains($sql, 'from "media"')), implode("\n", $asked));
    }

    public function test_the_first_two_cards_load_at_once_in_the_size_they_have(): void
    {
        $this->shirts(1, 4);
        Product::query()->update(['media_id' => $this->picture('card')->id]);
        preg_match_all('/<article class="product .*?<img[^>]*sizes="([^"]*)"[^>]*loading="(\w+)"/s', (string) $this->get('/shop')->assertOk()->getContent(), $cards);
        $this->assertSame(['eager', 'eager', 'lazy', 'lazy', 'lazy'], $cards[2]);
        $this->assertSame([ImageSizes::PRODUCT], array_unique(array_map(html_entity_decode(...), $cards[1])));
        $this->assertStringEndsWith('calc(50vw - 23px)', ImageSizes::PRODUCT);
        // What stands far down a page waits.
        preg_match_all('/<article class="product .*?<img[^>]*loading="(\w+)"/s', (string) $this->get('/shop/example-shirt')->assertOk()->getContent(), $others);
        $this->assertSame(['lazy', 'lazy', 'lazy', 'lazy'], $others[1]);
    }

    public function test_the_logo_at_the_foot_is_the_file_the_page_has_already(): void
    {
        $page = (string) $this->get('/shop')->assertOk()->getContent();
        [$head, $foot] = explode('<footer', $page);
        foreach (['light', 'dark'] as $kind) {
            $sources = function (string $html) use ($kind): array {
                $this->assertSame(1, preg_match('/<picture class="logo-'.$kind.'">(.*?)<\/picture>/s', $html, $logo));
                preg_match_all('/(?:srcset|sizes|type|src)="[^"]*"/', $logo[1], $of);

                return $of[0];
            };
            $this->assertSame($sources($head), $sources($foot));
        }
        $this->assertSame(2, substr_count(Str::between($foot, 'footer-logo', '</a>'), 'loading="lazy"'));
    }
}
