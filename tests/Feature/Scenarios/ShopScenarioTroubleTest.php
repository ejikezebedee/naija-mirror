<?php

namespace Tests\Feature\Scenarios;

use App\Mail\ShopOrderSent;
use App\Mail\ShopReceipt;
use App\Mail\ShopRefunded;
use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Models\StockHold;
use App\Support\Tables;
use Illuminate\Cache\ArrayStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\BrokenCache;
use Tests\Support\PlaysShop;
use Tests\Support\PlaysSuppliers;
use Tests\TestCase;

/** Section 41, when the machines fail: Redis, email, a restart, a restored database, and a broken shop. SIMULATION: see Tests\Support\PlaysShop. */
class ShopScenarioTroubleTest extends TestCase
{
    use BrokenCache, PlaysShop, PlaysSuppliers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->opensShop();
    }

    /**
     * No real Redis is stopped here: the cache, its locks and its counters answer every question with an error, as they do on the
     * live site without Redis. There the sessions and the queue are in Redis too, so even fewer pages work than in this test.
     */
    public function test_e2e_022_redis_is_gone_for_a_while(): void
    {
        $shirt = $this->sellsShirt();
        $order = $this->buyer()->buysNow($shirt, 'M');
        $this->opens($order)->assertRedirectContains('https://checkout.paystack.com/');
        $reference = $this->atPaystack($order);
        $this->buyer('ben')->puts($shirt, 'L')->assertSessionHasNoErrors();

        Cache::store()->setStore($this->brokenStore());
        // Ada's payment is reported and Ben tries to order. Both get an error, and nothing is half done.
        $this->assertSame(500, $this->notice('charge.success', ['reference' => $reference])->getStatusCode(), 'Paystack hears an error, so it tells us again');
        $this->assertSame(500, $this->orders(['email' => 'ben@example.com'])->getStatusCode());
        $this->assertSame(['pending', 1, 1, 5, 5], [$order->refresh()->status, ShopOrder::query()->count(), StockHold::query()->count(), $this->left($shirt), $this->left($shirt, 'L')]);
        $this->assertMails(0, ShopReceipt::class);
        // Somebody starts the look at the payments by hand (the timetable of the live site needs Redis too). Ada's order is paid
        // all the same. Her receipt waits, and the command says that something is left to do.
        $this->travel(10)->minutes();
        $this->app->forgetScopedInstances(); // a new program: nothing read before Redis went away
        $this->artisan('shop:reconcile')->assertFailed();
        $this->assertSame(['paid', 4], [$order->refresh()->status, $this->left($shirt)]);

        // Redis is back, and empty. Paystack repeats its message, and Ben orders and pays.
        Cache::store()->setStore(new ArrayStore);
        $this->notice('charge.success', ['reference' => $reference])->assertOk();
        $this->orders(['email' => 'ben@example.com'])->assertSessionHasNoErrors();
        $this->pays($second = ShopOrder::query()->latest('id')->firstOrFail());
        $this->hour();
        $this->night();
        $this->assertSame([2, 'paid', 4, 4], [ShopOrder::query()->count(), $second->refresh()->status, $this->left($shirt), $this->left($shirt, 'L')]);
        $this->assertSame([-1800000, 2171000], [$this->books()['sales'], $this->books()['paystack']]);
        $this->assertMails(1, ShopReceipt::class, 'ada@example.com');
        $this->assertMails(1, ShopReceipt::class, 'ben@example.com');
    }

    public function test_e2e_023_no_email_leaves_for_a_while(): void
    {
        $works = Mail::getFacadeRoot();
        $shirt = $this->sellsShirt();
        $order = $this->buyer()->buysNow($shirt, 'M');
        Mail::shouldReceive('to')->andThrow(new RuntimeException('The mail server does not answer'));
        $this->pays($order);
        // The order counts, and the buyer sees it on the page.
        $this->assertSame(['paid', null, 4], [$order->refresh()->status, $order->receipt_sent_at, $this->left($shirt)]);
        $this->get('/shop/order/'.$order->uuid)->assertOk()->assertDontSee(route('shop.pay', $order->uuid));
        $this->packs($order, [$order->items()->sole()->id => 1])->assertSessionHas('message', fn (string $said) => str_contains($said, 'did not leave'));
        $this->hour();
        $this->assertNull($order->refresh()->receipt_sent_at);

        Mail::swap($works);
        $this->hour();
        $this->hour();
        $this->night();
        $this->assertNotNull($order->refresh()->receipt_sent_at);
        $this->assertMails(1, ShopReceipt::class, 'ada@example.com');
        // The news that the parcel left is not repeated by itself: the office was told to write.
        $this->assertMails(0, ShopOrderSent::class);
        $this->assertSame([1085500, -900000, 4, 1], [$this->books()['paystack'], $this->books()['sales'], $this->left($shirt), $order->shipments()->count()]);
    }

    /** A process that dies cannot be played in one process. An error in the middle of the work leaves the same behind: what was committed before. */
    public function test_e2e_024_the_site_restarts_in_the_middle_of_the_work(): void
    {
        $shirt = $this->sellsShirt();
        $order = $this->buyer()->buysNow($shirt, 'M', 2);
        $this->opens($order)->assertRedirectContains('https://checkout.paystack.com/');
        $reference = $this->atPaystack($order);
        $dies = true;
        // The last step of a payment: the pieces are taken already, and nothing is committed.
        ShopOrder::updated(function (ShopOrder $order) use (&$dies): void {
            if ($dies && $order->isPaid()) {
                throw new RuntimeException('The container was stopped');
            }
        });
        $this->assertSame(500, $this->notice('charge.success', ['reference' => $reference])->getStatusCode());
        $this->assertSame(['pending', 5, null], [$order->refresh()->status, $this->left($shirt), $order->paid_at]);
        $dies = false;
        foreach ([1, 2] as $time) {
            $this->notice('charge.success', ['reference' => $reference])->assertOk();
        }
        $this->assertSame(['paid', 3], [$order->refresh()->status, $this->left($shirt)]);

        // It dies again when Paystack has taken a refund already, and before the answer is written down.
        $this->office()->post(route('admin.shop.refunds.ask', $order), ['reason' => 'Example reason.', 'key' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $refund = ShopRefund::query()->sole();
        $this->loseRefundAnswer = true;
        $this->post(route('admin.shop.refunds.send', $refund));
        $this->loseRefundAnswer = false;
        $this->assertNotSame('done', $refund->refresh()->state);
        $this->travel(1)->hours();
        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->refundArrives();
        $this->hour();
        $this->night();
        $this->assertSame(['done', 'refunded', 1, 1], [$refund->refresh()->state, $order->refresh()->status, count($this->refunds), $this->asked('POST', '/refund')]);
        $this->assertSame([-14500, 2000000, -1800000], [$this->books()['paystack'], $this->books()['refunds'], $this->books()['sales']]);
        $this->assertMails(1, ShopReceipt::class, 'ada@example.com');
        $this->assertMails(1, ShopRefunded::class, 'ada@example.com');
    }

    /** The backup of the server is not part of this project. Every row is put back to an earlier moment here, which is what a restore does. */
    public function test_e2e_025_the_database_is_put_back_to_last_night(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('The rows are put back in one transaction, which only SQLite does here.');
        }
        $shirt = $this->sellsShirt();
        $open = $this->buyer()->buysNow($shirt, 'M');
        $this->opens($open)->assertRedirectContains('https://checkout.paystack.com/');
        $tables = array_values(array_diff(Schema::getTableListing(schemaQualified: false), ['migrations', 'sqlite_sequence']));
        $backup = array_combine($tables, array_map(fn (string $table) => DB::table($table)->get()->map(fn ($row) => (array) $row)->all(), $tables));

        // After the backup Ada pays, and Ben orders and pays.
        $this->paysThere($open);
        $lost = $this->buyer('ben')->buysNow($shirt, 'L', 1, ['email' => 'ben@example.com']);
        $this->pays($lost);
        $this->assertSame([4, 4], [$this->left($shirt), $this->left($shirt, 'L')]);

        DB::statement('PRAGMA defer_foreign_keys = ON');
        foreach ($tables as $table) {
            DB::table($table)->delete();
        }
        foreach ($backup as $table => $rows) {
            DB::table($table)->delete();
            foreach (array_chunk($rows, 50) as $some) {
                DB::table($table)->insert($some);
            }
        }
        Cache::flush();
        $this->assertSame([1, 'pending', 5, 5], [ShopOrder::query()->count(), $open->refresh()->status, $this->left($shirt), $this->left($shirt, 'L')]);

        // Ada's payment is found again by itself.
        $this->night();
        $this->night();
        $this->assertSame(['paid', 4, 5], [$open->refresh()->status, $this->left($shirt), $this->left($shirt, 'L')]);
        $this->assertSame([-900000, 1085500], [$this->books()['sales'], $this->books()['paystack']]);
        // She gets a second receipt: the database does not know the first one any more.
        $this->assertMails(2, ShopReceipt::class, 'ada@example.com');

        // Ben's order is gone. Paystack's message about it makes no wrong order: it fails loudly, so it stands among the failed
        // jobs. The comparison with Paystack's list shows his money.
        $this->assertSame(500, $this->notice('charge.success', ['reference' => 'nms-'.$lost->uuid])->getStatusCode());
        $this->assertSame(1, ShopOrder::query()->count());
        $list = "Kind,Day,Reference,Currency,Amount,Fee\npayment,2026-12-10,nms-{$open->uuid},NGN,11000.00,145.00\npayment,2026-12-10,nms-{$lost->uuid},NGN,11000.00,145.00\n";
        $this->office()->post(route('admin.shop.books.compared'), ['table' => UploadedFile::fake()->createWithContent('list.csv', $list)])->assertOk()
            ->assertSee('1 line is the same here')->assertSee('In your table and not here')->assertSee('nms-'.$lost->uuid);
    }

    public function test_e2e_040_the_shop_breaks_and_the_news_goes_on(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Taking tables away would end the test database transaction here.');
        }
        $shirt = $this->sellsShirt();
        $story = $this->article($this->person(\App\Enums\Role::Owner), attributes: ['status' => 'published', 'publish_at' => now()->subHour()]);
        $order = $this->buyer()->buysNow($shirt, 'M');
        $this->opens($order)->assertRedirectContains('https://checkout.paystack.com/');
        $reference = $this->atPaystack($order);
        $news = ['/', $story->url(), '/sitemap.xml', '/feed.xml', '/search?q=example', '/contact', '/privacy'];

        // The tables of the shop cannot be read any more.
        $away = ['shop_orders', 'products', 'stock_movements'];
        array_map(fn (string $table) => Schema::rename($table, $table.'_away'), $away);
        Cache::flush();
        foreach ($news as $page) {
            $this->assertSame(200, $this->buyer('reader')->get($page)->getStatusCode(), $page);
        }
        // The privacy page says which part is missing, and is not kept that way.
        $privacy = $this->buyer('reader')->get('/privacy')->assertSee('The part about our shop cannot be shown right now.')->assertSee('Automatic translations')->assertSee('Your rights')->assertDontSee('This applies only if you buy or download');
        $this->assertStringContainsString('no-store', (string) $privacy->headers->get('Cache-Control'));
        $this->office(\App\Enums\Role::Editor)->get(route('admin.dashboard'))->assertOk();
        $this->assertGreaterThanOrEqual(400, $this->buyer()->get('/shop/order/'.$order->uuid)->getStatusCode());
        $this->assertSame(500, $this->notice('charge.success', ['reference' => $reference])->getStatusCode(), 'Paystack hears an error, so it tells us again');

        // Repaired: the payment is found, once.
        array_map(fn (string $table) => Schema::rename($table.'_away', $table), $away);
        (new \ReflectionProperty(Tables::class, 'ready'))->setValue(null, []);
        Cache::flush();
        $this->buyer('reader')->get('/privacy')->assertOk()->assertSee('This applies only if you buy or download')->assertDontSee('cannot be shown right now');
        $this->hour();
        $this->notice('charge.success', ['reference' => $reference])->assertOk();
        $this->assertSame(['paid', 4], [$order->refresh()->status, $this->left($shirt)]);
        $this->assertMails(1, ShopReceipt::class, 'ada@example.com');

        // The owner can close the shop too. The news does not notice, and who bought still sees the order.
        $this->switches(['orders' => '0']);
        foreach ($news as $page) {
            $this->assertSame(200, $this->buyer('reader')->get($page)->getStatusCode(), $page);
        }
        $this->buyer('eve')->puts($shirt, 'M');
        $this->orders(['email' => 'eve@example.com']);
        $this->assertSame(1, ShopOrder::query()->count());
        $this->buyer()->get('/shop/order/'.$order->uuid)->assertOk();
    }
}
