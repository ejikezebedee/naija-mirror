<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Product;
use App\Models\ProductQuestion;
use App\Models\ProductReview;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Models\ShopTicket;
use App\Services\Comments\CommentGuard;
use App\Services\Shop\Care\CustomerFile;
use App\Services\Shop\Care\Tickets;
use App\Services\Shop\Loyalty;
use App\Services\Shop\Payments\Refunds;
use App\Support\Tables;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\TakesReturns;
use Tests\TestCase;

/** Commerce milestone 14: one page about a buyer for the shop's staff, and the help page for everybody. Example data only. */
class ShopCustomerPageTest extends TestCase
{
    use RefreshDatabase, TakesReturns;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    public function test_one_page_shows_everything_about_a_buyer(): void
    {
        $this->rules();
        $shirt = $this->shirt();
        $order = $this->delivered($this->bought($shirt, ['M' => 2], ['billing' => ['company' => 'Example Company Ltd', 'street' => '1 Road', 'tax_number' => 'X1']]));
        $naira = $this->bought($shirt, ['L' => 1], ['currency' => 'NGN']);
        $this->bought($shirt, ['L' => 1], ['provider' => 'practice']);
        $return = $this->inspected($this->returned($order, [$order->items->first()->id => 1]));
        $this->step($return, 'money')->assertSessionHasNoErrors();
        app(Tickets::class)->open(['email' => 'ada@example.com', 'subject' => 'Example subject', 'source' => 'form'], 'Example message.', [], (string) Str::uuid());
        $hash = $this->hash();
        DB::table('newsletter_subscribers')->insert(['email' => 'ada@example.com', 'status' => 'confirmed', 'confirmed_at' => '2026-05-04 10:00:00', 'consent_text' => 'Example consent.', 'created_at' => now(), 'updated_at' => now()]);
        Loyalty::write($hash, 'changed', 417);
        ProductReview::query()->create(['product_id' => $shirt->id, 'order_id' => $order->id, 'email_hash' => $hash, 'name' => 'Ada', 'stars' => 4, 'text' => 'Example review words.', 'status' => ProductReview::WAITING]);

        // 25.00 paid and 10.00 given back; the naira order stands for itself, and practice money does not count.
        $this->assertSame(['NGN' => 1500, 'USD' => 1500], CustomerFile::spent($hash));
        $page = $this->signIn($this->staff(Role::CustomerSupport))->get(route('admin.shop.customers.show', $hash))->assertOk();
        foreach (['ada@example.com', $order->number(), $naira->number(), $return->number, ShopTicket::query()->sole()->number, 'Example Company Ltd', '$15, after refunds', 'Example consent.', '4 May 2026', 'Comes back', 'Got money back', 'Points: 417', 'Changed by us', 'Example review words.', '4 of 5 stars'] as $seen) {
            $page->assertSee($seen);
        }
        $this->get(route('admin.shop.order', $order))->assertSee(route('admin.shop.customers.show', $hash), false);
        $this->get(route('admin.shop.customers.show', str_repeat('a', 64)))->assertNotFound();
    }

    public function test_the_groups_follow_plain_rules(): void
    {
        $shirt = $this->shirt(['options' => ['M' => 100]]);
        $this->bought($shirt, ['M' => 1], ['email' => 'new@example.com']);
        $this->bought($shirt, ['M' => 1], ['email' => 'back@example.com']);
        $this->bought($shirt, ['M' => 1], ['email' => 'back@example.com']);
        $this->bought($shirt, ['M' => 1], ['email' => 'gone@example.com'])->forceFill(['paid_at' => now()->subMonths(13)])->save();
        $refunded = $this->bought($shirt, ['M' => 1], ['email' => 'money@example.com']);
        app(Refunds::class)->byHand($refunded, \App\Models\PaymentAttempt::query()->where('order_id', $refunded->id)->sole(), null, $this->staff(Role::Owner), false);
        $this->bought($shirt, ['M' => 1], ['email' => 'practice@example.com', 'provider' => 'practice']);
        $in = fn (string $group): array => CustomerFile::list($group, null)->getCollection()->map(fn (ShopOrder $newest) => $newest->email)->sort()->values()->all();
        $this->assertSame([['money@example.com', 'new@example.com'], ['back@example.com'], ['gone@example.com'], ['money@example.com']], [$in('new'), $in('returning'), $in('lapsed'), $in('refunds')]);
        $this->assertCount(4, $in('all'));
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.customers', ['group' => 'lapsed']))->assertOk()->assertSee('gone@example.com')->assertDontSee('new@example.com');
        $this->post(route('admin.shop.customers.find'), ['email' => 'NEW@example.com'])->assertRedirect(route('admin.shop.customers.show', $this->hash('new@example.com')));
        $this->post(route('admin.shop.customers.find'), ['email' => 'nobody@example.com'])->assertSessionHasErrors('email');
    }

    public function test_notes_and_tags_stay_in_the_office_and_go_in_time(): void
    {
        $this->bought($this->shirt(), ['M' => 1]);
        $hash = $this->hash();
        $at = route('admin.shop.customers.note', $hash);
        $this->signIn($this->staff(Role::CustomerSupport))->post($at, ['note' => 'Example note about Ada.'])->assertSessionHasNoErrors();
        $this->post(route('admin.shop.customers.tag', $hash), ['tag' => ' Regular  buyer '])->assertSessionHasNoErrors();
        $this->post(route('admin.shop.customers.tag', $hash), ['tag' => 'Regular buyer'])->assertSessionHasNoErrors();
        $this->assertSame(['Regular buyer'], DB::table('shop_customer_tags')->pluck('tag')->all());
        $this->assertStringNotContainsString('Example note', DB::table('shop_customer_notes')->get()->toJson().DB::table('audit_logs')->get()->toJson());
        $this->get(route('admin.shop.customers.show', $hash))->assertSee('Example note about Ada.')->assertSee('Regular buyer');
        $this->get(route('admin.shop.customers', ['tag' => 'Regular buyer']))->assertOk()->assertSee('ada@example.com');

        $data = json_decode($this->withReader($hash)->get('/reader/data')->streamedContent(), true);
        $this->assertSame([1, ['Regular buyer']], [$data['what_our_staff_noted']['notes'], $data['what_our_staff_noted']['tags']]);
        $this->assertStringNotContainsString('Example note', (string) json_encode($data));
        $this->get('/privacy')->assertSee('Notes of our staff');
        DB::table('shop_customer_notes')->update(['created_at' => now()->subMonths(14)]);
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        $this->assertSame([0, 1], [DB::table('shop_customer_notes')->count(), DB::table('shop_customer_tags')->count()]);
        $this->signIn($this->staff(Role::Owner))->post($at, ['note' => 'Another example.']);
        $this->delete(route('admin.shop.customers.untag', $hash), ['tag' => 'Regular buyer'])->assertSessionHasNoErrors();
        $this->post(route('admin.shop.customers.tag', $hash), ['tag' => 'Again']);
        $this->withReader($hash)->delete('/reader', ['sure' => '1'])->assertRedirect(route('home'));
        $this->assertSame([0, 0], [DB::table('shop_customer_notes')->count(), DB::table('shop_customer_tags')->count()]);
    }

    public function test_only_people_who_answer_buyers_open_these_pages(): void
    {
        $this->bought($this->shirt(), ['M' => 1]);
        foreach ([Role::Auditor, Role::WarehouseManager, Role::FinanceManager, Role::MarketingManager, Role::Editor] as $role) {
            $this->signIn($this->staff($role))->get(route('admin.shop.customers'))->assertForbidden();
            $this->get(route('admin.shop.customers.show', $this->hash()))->assertForbidden();
            $this->post(route('admin.shop.customers.note', $this->hash()), ['note' => 'x'])->assertForbidden();
        }
        Setting::put('shop.switch.customers', false);
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.customers'))->assertNotFound();
        $this->get(route('admin.shop.returns'))->assertOk()->assertDontSee(route('admin.shop.customers'), false);
    }

    public function test_the_help_page_shows_the_shops_own_questions(): void
    {
        $shirt = $this->shirt();
        ProductQuestion::query()->create(['question' => 'How long does it take?', 'answer' => 'An example answer.']);
        ProductQuestion::query()->create(['product_id' => $shirt->id, 'question' => 'Is it cotton?', 'answer' => 'Another example.']);
        $hidden = Product::query()->create(['name' => 'Hidden thing', 'slug' => 'hidden-thing', 'type' => 'clothing', 'price_minor' => 1, 'currency' => 'USD', 'published' => false]);
        ProductQuestion::query()->create(['product_id' => $hidden->id, 'question' => 'What is hidden?', 'answer' => 'Nothing.']);
        $this->get('/shop/help')->assertOk()->assertSee('How long does it take?')->assertSee('Is it cotton?')->assertSee('Example shirt')->assertDontSee('What is hidden?')->assertSee(route('shop.withdraw'), false)->assertSee(route('contact', ['category' => 'order']), false);
        $this->get('/shop/help?q=COTTON')->assertOk()->assertSee('Is it cotton?')->assertDontSee('How long does it take?');
        $this->get('/shop/help?q=nothing-like-this')->assertOk()->assertSee('Nothing found');
        $this->rules(['days' => 9]);
        $this->get('/shop/help')->assertSee('within 9 days');
        $this->get('/shop')->assertSee(route('shop.help'), false);
        $this->assertSame('help-2', Product::freeSlug('Help'));
        Setting::put('shop.switch.help', false);
        $this->get('/shop/help')->assertNotFound();
        $this->get('/shop')->assertDontSee(route('shop.help'), false);
    }

    public function test_the_office_works_before_the_tables_are_there(): void
    {
        $order = $this->bought($this->shirt(), ['M' => 1]);
        (new \ReflectionProperty(Tables::class, 'ready'))->setValue(null, []);
        $migration = require database_path('migrations/2026_12_28_001003_create_shop_customer_notes.php');
        $migration->down();
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.customers.show', $order->email_hash))->assertNotFound();
        $this->get(route('admin.shop.order', $order))->assertOk();
        $this->withReader($order->email_hash)->get('/reader/data')->assertOk();
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        $migration->up();
        (new \ReflectionProperty(Tables::class, 'ready'))->setValue(null, []);
    }

    private function hash(string $email = 'ada@example.com'): string
    {
        return app(CommentGuard::class)->emailHash($email);
    }
}
