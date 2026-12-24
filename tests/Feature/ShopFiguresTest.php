<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Product;
use App\Models\ShopOrder;
use App\Services\Comments\CommentGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Commerce milestone 04: the owner's figures, counted from orders and never converted between currencies. */
class ShopFiguresTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-24 12:00:00');
    }

    private function order(array $with = [], array $items = [['Mirror shirt', 'M', 1, 850000]]): ShopOrder
    {
        $sum = array_sum(array_map(fn (array $i) => $i[2] * $i[3], $items));
        $email = $with['email'] ?? 'ada@example.com';
        $order = ShopOrder::query()->forceCreate($with + ['uuid' => (string) Str::uuid(), 'provider' => 'paystack', 'email' => $email, 'email_hash' => app(CommentGuard::class)->emailHash($email), 'currency' => 'NGN',
            'items_minor' => $sum, 'delivery_minor' => 0, 'amount_minor' => $sum, 'status' => ShopOrder::PAID, 'paid_at' => now(), 'needs_delivery' => false]);
        foreach ($items as [$name, $option, $quantity, $unit]) {
            $order->items()->create(['name' => $name, 'option' => $option, 'quantity' => $quantity, 'unit_minor' => $unit]);
        }

        return $order;
    }

    private function page(array $query = [], Role $role = Role::Owner): TestResponse
    {
        return $this->signIn($this->staff($role))->get(route('admin.shop.figures', $query));
    }

    public function test_sales_are_counted_in_each_currency_on_its_own(): void
    {
        $this->order();
        $this->order(['email' => 'eve@example.com'], [['Mirror shirt', 'M', 2, 850000]]);
        $this->order(['currency' => 'USD'], [['Song', null, 1, 150]]);
        $this->order(['provider' => 'practice'], [['Practice', null, 1, 99900000]]);
        $this->order(['status' => ShopOrder::PENDING, 'paid_at' => null], [['Unpaid', null, 1, 77700000]]);
        $figures = $this->page()->assertOk()->viewData('now');
        $this->assertSame(['NGN' => 2550000, 'USD' => 150], $figures['sales']);
        $this->assertSame([3, 4], [$figures['orders'], $figures['pieces']]);
        $this->assertSame(['NGN' => 1275000, 'USD' => 150], $figures['average']);
        $this->page()->assertSee('₦25,500')->assertSee('$1.50')->assertDontSee('999,000')->assertDontSee('Practice');
    }

    public function test_a_refund_counts_on_the_day_the_money_went_back(): void
    {
        $this->order(['paid_at' => now()->subDays(40), 'status' => ShopOrder::REFUNDED, 'refunded_at' => now()]);
        $this->order();
        $now = $this->page(['period' => '30'])->viewData('now');
        $this->assertSame([['NGN' => 850000], ['NGN' => 850000], ['NGN' => 0]], [$now['sales'], $now['refunds'], $now['net']]);
        $before = $this->page(['period' => '30'])->viewData('before');
        $this->assertSame([['NGN' => 850000], []], [$before['sales'], $before['refunds']]);
    }

    public function test_the_period_is_chosen_and_compared_with_the_one_before(): void
    {
        $this->order(['paid_at' => '2026-12-24 00:00:00']);
        $this->order(['paid_at' => '2026-12-23 23:59:59']);
        $this->order(['paid_at' => '2026-12-01 00:00:00']);
        $this->order(['paid_at' => '2026-11-30 23:59:59']);
        $this->order(['paid_at' => '2026-01-01 00:00:00']);
        foreach (['today' => [1, 1], 'month' => [3, 1], 'year' => [5, 0], '30' => [4, 0], '7' => [2, 0]] as $period => $counts) {
            $page = $this->page(['period' => (string) $period]);
            $this->assertSame($counts, [$page->viewData('now')['orders'], $page->viewData('before')['orders']], (string) $period);
        }
        $page = $this->page(['from' => '2026-11-30', 'to' => '2026-12-01']);
        $this->assertSame(2, $page->viewData('now')['orders']);
        $this->page(['from' => '2026-12-02', 'to' => '2026-12-01'])->assertRedirect();
        $this->page(['from' => '2020-01-01', 'to' => '2026-12-01'])->assertRedirect();
    }

    public function test_new_and_returning_buyers_best_sellers_and_countries(): void
    {
        $address = ['name' => 'Ada', 'country' => 'DE', 'street' => 'S', 'city' => 'C', 'region' => '', 'postcode' => '', 'phone' => '1'];
        $this->order(['paid_at' => now()->subDays(60)]);
        $this->order(['needs_delivery' => true, 'delivery' => $address], [['Mirror shirt', 'M', 2, 850000], ['Song', null, 1, 100]]);
        $this->order(['email' => 'eve@example.com', 'needs_delivery' => true, 'delivery' => ['country' => 'NG'] + $address], [['Mirror shirt', 'L', 1, 850000]]);
        $this->order(['email' => 'eve@example.com'], [['Song', null, 1, 100]]);
        $this->order(['email' => 'bob@example.com'], [['Song', null, 1, 100]]);
        $now = $this->page()->viewData('now');
        $this->assertSame([2, 1], [$now['newBuyers'], $now['returningBuyers']]);
        $this->assertSame([['Mirror shirt', 3, ['NGN' => 2550000]], ['Song', 3, ['NGN' => 300]]], array_map(fn ($p) => [$p['name'], $p['pieces'], $p['sales']], $now['products']));
        $this->assertSame(['Germany' => 1, 'Nigeria' => 1], $this->page()->viewData('countries'));
    }

    public function test_what_needs_doing_is_shown_with_a_way_to_it(): void
    {
        $this->order(['needs_delivery' => true, 'paid_at' => now()->subDays(5)]);
        $this->order(['needs_delivery' => true]);
        $this->order(['oversold' => true, 'needs_delivery' => true]);
        $this->order(['status' => ShopOrder::PENDING, 'paid_at' => null, 'created_at' => now()->subDays(2)]);
        Product::query()->create(['name' => 'Low shirt', 'slug' => 'low', 'type' => 'clothing', 'price_minor' => 1, 'currency' => 'NGN', 'options' => ['M' => 2, 'L' => 40, 'XL' => null], 'published' => true]);
        $page = $this->page();
        $this->assertSame(['toSend' => 3, 'late' => 1, 'oversold' => 1, 'unfinished' => 1], array_intersect_key($page->viewData('todo'), array_flip(['toSend', 'late', 'oversold', 'unfinished'])));
        $page->assertSee('Low shirt, M: 2 left')->assertDontSee('Low shirt, L')->assertSee(route('admin.shop.orders', ['show' => 'to-send']), false);
    }

    public function test_what_is_not_recorded_is_not_shown_as_a_number(): void
    {
        $this->page()->assertSee('Not counted yet')->assertSee('Profit')->assertDontSee('Buyers per 100 visits');
    }

    public function test_only_people_who_may_see_money_open_the_figures(): void
    {
        foreach (['owner' => 200, 'administrator' => 200, 'store_manager' => 200, 'finance_manager' => 200, 'auditor' => 200, 'warehouse_manager' => 403, 'product_manager' => 403, 'editor' => 403] as $role => $status) {
            $this->page([], Role::from($role))->assertStatus($status);
            $this->signIn($this->staff($role))->get(route('admin.shop.figures.csv'))->assertStatus($status);
        }
    }

    public function test_the_figures_download_as_a_table_a_spreadsheet_can_open_safely(): void
    {
        $this->order(['delivery_minor' => 200000, 'amount_minor' => 1050000], [['=HYPERLINK("x")', null, 1, 850000]]);
        $this->order([], [['-1+HYPERLINK("y")', null, 1, 100]]);
        $this->order([], [['Ọjà', null, 1, 100]]);
        $this->order(['currency' => 'USD'], [['Ọjà', null, 2, 150]]);
        $this->order(['paid_at' => now()->subDays(60), 'status' => ShopOrder::REFUNDED, 'refunded_at' => now()], [['Old', null, 1, 9900000]]);
        $csv = $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.figures.csv'))->assertDownload()->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString("Sales,NGN,10502.00\nSales,USD,3.00\n\"Delivery, included in sales\",NGN,2000.00\n", $csv);
        $this->assertStringContainsString('NGN,-88498.00', $csv);
        $this->assertStringContainsString("\"'=HYPERLINK", $csv);
        $this->assertStringContainsString("\"'-1+HYPERLINK", $csv);
        $this->assertStringContainsString("Ọjà,1,NGN,1.00\nỌjà,2,USD,3.00\n", $csv);
        $this->assertStringNotContainsString('ada@example.com', $csv);
        $this->assertTrue(DB::table('audit_logs')->where('event', 'shop.figures_exported')->exists());
    }

    public function test_an_order_is_found_by_its_number_or_the_whole_email(): void
    {
        $order = $this->order();
        $other = $this->order(['email' => 'eve@example.com'], [['Song', null, 1, 100]]);
        $find = fn (string $q, Role $role = Role::Owner) => $this->signIn($this->staff($role))->get(route('admin.shop.orders', ['find' => $q]))->assertOk();
        $find(strtolower($order->number()))->assertSee($order->number())->assertDontSee($other->number());
        $find(' Eve@Example.com ')->assertSee($other->number())->assertDontSee($order->number());
        $find('%')->assertDontSee($order->number());
        // Someone who may not see buyers cannot use an email address to find out who bought.
        $find('eve@example.com', Role::Auditor)->assertDontSee($other->number());
    }

    public function test_failed_payment_pages_and_what_one_buyer_brings_are_counted(): void
    {
        $this->order();
        $this->order(['paid_at' => now()->subYear()]);
        $this->order(['paid_at' => now()->subYears(2)]);
        $this->order(['email' => 'eve@example.com', 'status' => ShopOrder::REFUNDED, 'refunded_at' => now()]);
        $failed = $this->order(['email' => 'bob@example.com', 'status' => ShopOrder::PENDING, 'paid_at' => null]);
        $failed->note('pay_failed');
        $failed->note('pay_failed');
        $page = $this->page()->assertSee('1 order could not open the payment page and was not paid');
        $this->assertSame(1, $page->viewData('now')['payFailed']);
        // Two buyers ever; three orders stayed paid, one was given back.
        $this->assertSame(['NGN' => 1275000], $page->viewData('perBuyer'));
        $page->assertSee('data-print', false);
        // A second try that worked is no longer a failure.
        $failed->update(['status' => ShopOrder::PAID, 'paid_at' => now()]);
        $this->assertSame(0, $this->page()->viewData('now')['payFailed']);
    }

    public function test_the_main_dashboard_shows_shop_sales_to_those_who_may_see_money(): void
    {
        $this->order();
        $this->signIn($this->staff(Role::Owner))->get(route('admin.executive'))->assertOk()->assertSee('Shop sales')->assertSee('₦8,500')->assertSee(route('admin.shop.figures'), false);
        $this->signIn($this->staff('managing_editor'))->get(route('admin.executive'))->assertOk()->assertDontSee('₦8,500');
    }

    public function test_free_downloads_are_told_apart_from_sales(): void
    {
        $this->order();
        $this->order(['email' => 'eve@example.com'], [['Free song', null, 1, 0]]);
        $page = $this->page()->assertSee('1 free download');
        $now = $page->viewData('now');
        $this->assertSame([1, 1, 1, 1], [$now['orders'], $now['newBuyers'], $now['free'], array_sum($now['days'])]);
    }

    public function test_practice_refunds_never_count_and_net_can_be_below_zero(): void
    {
        $this->order(['provider' => 'practice', 'status' => ShopOrder::REFUNDED, 'refunded_at' => now()]);
        $this->order(['paid_at' => now()->subDays(60), 'status' => ShopOrder::REFUNDED, 'refunded_at' => now()]);
        $page = $this->page();
        $this->assertSame([['NGN' => 850000], ['NGN' => -850000]], [$page->viewData('now')['refunds'], $page->viewData('now')['net']]);
        $page->assertSee('−₦8,500');
    }

    public function test_the_same_words_mean_the_same_sum_on_every_screen(): void
    {
        $this->order(['status' => ShopOrder::REFUNDED, 'refunded_at' => now()]);
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.orders'))->assertSee('Sold this month, before refunds: ₦8,500');
        $this->signIn($this->staff(Role::Owner))->get(route('admin.executive', ['days' => 7]))->assertSee('before refunds')->assertSee(e(route('admin.shop.figures', ['from' => '2026-12-18', 'to' => '2026-12-24'])), false);
    }

    public function test_an_email_address_is_not_written_into_the_page_address(): void
    {
        $order = $this->order();
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.orders.find'), ['find' => 'ada@example.com'])->assertOk()->assertSee($order->number());
        $this->signIn($this->staff(Role::Owner))->post(route('admin.search'), ['q' => 'ada@example.com'])->assertOk()->assertSee($order->number());
        $page = $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.orders'))->getContent();
        $this->assertSame(2, preg_match_all('/<form method="post"[^>]*role="search"/', $page));
    }

    public function test_printing_other_office_pages_keeps_their_forms(): void
    {
        $this->assertDoesNotMatchRegularExpression('/@media print\{[^@]*\.admin-body form/', (string) file_get_contents(public_path('assets/site.css')));
    }
}
