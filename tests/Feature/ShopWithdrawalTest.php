<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\ReturnNews;
use App\Models\Setting;
use App\Models\ShopCareFile;
use App\Models\ShopOrder;
use App\Models\ShopReturn;
use App\Services\Comments\CommentGuard;
use App\Services\ContentCache;
use App\Services\Shop\Returns\ReturnRules;
use App\Services\Shop\Returns\Returns;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\TakesReturns;
use Tests\TestCase;

/** Commerce milestone 14: withdrawing from an order, the owner's rules, and how long what buyers wrote is kept. Example data only. */
class ShopWithdrawalTest extends TestCase
{
    use RefreshDatabase, TakesReturns;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    public function test_a_withdrawal_on_the_page_of_the_order_is_confirmed_by_email(): void
    {
        $order = $this->bought($this->shirt(), ['M' => 2]);
        $m = $order->items->first()->id;
        $this->get('/shop/order/'.$order->uuid)->assertSee('Withdraw from this order');
        $this->get('/shop/order/'.$order->uuid.'/withdraw')->assertOk()->assertSee('Confirm withdrawal');
        $form = ['pieces' => [$m => 2], 'form' => (string) Str::uuid()];
        $this->post('/shop/order/'.$order->uuid.'/withdraw', $form)->assertRedirect();
        $this->post('/shop/order/'.$order->uuid.'/withdraw', $form)->assertRedirect();
        $return = ShopReturn::query()->sole();
        $this->assertSame([ShopReturn::WITHDRAWAL, 'withdraw', 'money', ShopReturn::ASKED], [$return->kind, $return->reason, $return->wish, $return->status]);
        Mail::assertSent(ReturnNews::class, 1);
        Mail::assertSent(ReturnNews::class, fn (ReturnNews $mail) => $mail->hasTo('ada@example.com') && str_contains($mail->render(), 'You told us that you withdraw from this order') && str_contains($mail->render(), $return->created_at->format('H:i').' UTC'));
        $this->get('/shop/order/'.$order->uuid.'/return/'.$return->uuid)->assertOk()->assertSee('Withdrawal '.$return->number);
    }

    public function test_a_withdrawal_with_number_and_email_says_the_same_to_everybody(): void
    {
        $order = $this->bought($this->shirt(), ['M' => 1]);
        $this->get('/shop/withdraw')->assertOk()->assertSee('Withdraw from an order');
        $this->get(route('contact'))->assertSee(route('shop.withdraw'), false);
        $this->post('/shop/withdraw', ['number' => 'nothing', 'email' => 'no'])->assertSessionHasErrors(['number', 'email']);
        $right = ['number' => '#'.strtolower($order->number()).' ', 'email' => 'ADA@example.com'];
        $this->post('/shop/withdraw', $right)->assertOk()->assertSee('Is this right?')->assertSee($order->number());
        $this->assertSame(0, ShopReturn::query()->count());
        $answers = [];
        foreach ([$right, ['email' => 'other@example.com'] + $right, ['number' => 'ABCDEF01'] + $right] as $typed) {
            $answers[] = strip_tags((string) preg_replace('/.*<section class="member-form/s', '', $this->post('/shop/withdraw/confirm', $typed + ['form' => (string) Str::uuid()])->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')->getContent()));
        }
        $this->assertCount(1, array_unique(array_map(fn (string $a) => preg_replace('/\s+/', ' ', $a), $answers)));
        $this->assertSame([$order->id], ShopReturn::query()->pluck('order_id')->all());
        Mail::assertSent(ReturnNews::class, 1);
        // Asked again at once: nothing new, and no second email for a script to send.
        $this->post('/shop/withdraw/confirm', $right + ['form' => (string) Str::uuid()])->assertOk();
        Mail::assertSent(ReturnNews::class, 1);
        $this->assertSame(1, ShopReturn::query()->count());
    }

    public function test_every_page_leads_there_once_somebody_ordered(): void
    {
        $this->get('/privacy')->assertOk()->assertDontSee(route('shop.withdraw'), false);
        $this->bought($this->shirt(), ['M' => 1]);
        app(ContentCache::class)->bump();
        $this->get('/privacy')->assertSee(route('shop.withdraw'), false);
    }

    public function test_the_withdrawal_has_its_own_switch(): void
    {
        $order = $this->bought($this->shirt(), ['M' => 1]);
        Setting::put('shop.switch.returns', false);
        $this->get('/shop/withdraw')->assertOk();
        $this->get('/shop/order/'.$order->uuid.'/withdraw')->assertOk();
        Setting::put('shop.switch.withdrawals', false);
        $this->get('/shop/withdraw')->assertNotFound();
        $this->post('/shop/withdraw/confirm', ['number' => $order->number(), 'email' => 'ada@example.com', 'form' => (string) Str::uuid()])->assertNotFound();
        $this->get('/shop/order/'.$order->uuid.'/withdraw')->assertNotFound();
        $this->get('/shop/order/'.$order->uuid)->assertOk()->assertDontSee('Withdraw from this order');
    }

    public function test_buyers_read_only_what_the_owner_wrote(): void
    {
        $order = $this->bought($this->shirt(), ['M' => 1]);
        $page = '/shop/order/'.$order->uuid.'/return';
        $this->get($page)->assertOk()->assertDontSee('return-rules')->assertDontSee('within');
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.returns.rules'))->assertOk()->assertSee('Still empty: for how many days');
        $this->put(route('admin.shop.returns.rules'), ['days' => '0'])->assertSessionHasErrors('days');
        $this->put(route('admin.shop.returns.rules'), ['days' => '12', 'pays' => 'buyer', 'pays_fault' => 'shop', 'address' => "Example Shop\r\nLagos", 'own' => '', 'files' => 'Example words about files.'])->assertSessionHasNoErrors();
        $this->assertSame(['days' => 12, 'pays' => 'buyer', 'pays_fault' => 'shop', 'address' => "Example Shop\nLagos", 'own' => null, 'files' => 'Example words about files.'], ReturnRules::all());
        $this->get($page)->assertSee('within 12 days after it arrived')->assertSee('If something is wrong with it, these days do not count')->assertSee('you pay for sending it back')->assertDontSee('Example words about files');
        $this->put(route('admin.shop.returns.rules'), ['days' => ''])->assertSessionHasNoErrors();
        $this->assertSame(ReturnRules::EMPTY, ReturnRules::all());
        $this->signIn($this->staff(Role::StoreManager))->put(route('admin.shop.returns.rules'), ['days' => '3'])->assertForbidden();
    }

    public function test_own_designs_and_files_are_kept_apart_from_ordinary_products(): void
    {
        $this->rules(['own' => 'Example words about own designs.', 'files' => 'Example words about files.']);
        $shirt = $this->shirt();
        $file = \App\Models\Product::query()->create(['name' => 'Example file', 'slug' => 'example-file', 'type' => 'digital', 'price_minor' => 500, 'currency' => 'USD', 'published' => true]);
        $order = $this->bought($shirt, ['M' => 1]);
        $line = $order->items()->create(['product_id' => $file->id, 'name' => 'Example file', 'quantity' => 1, 'unit_minor' => 500]);
        $this->assertSame('own', ReturnRules::sort(new \App\Models\ShopOrderItem(['artwork_id' => 1])));
        $this->assertSame(['usual', 'file'], $order->items()->with('product')->get()->map(fn ($i) => ReturnRules::sort($i))->all());
        $this->get('/shop/order/'.$order->uuid.'/return')->assertSee('Example words about files.')->assertDontSee('Example words about own designs.');
        $return = $this->returned($order->refresh(), [$line->id => 1]);
        $this->assertSame(['file', 'used', 'other'], Returns::refusals($return));
        $this->assertSame(['used', 'nothing', 'other'], Returns::refusals($this->returned($order, [$order->items->first()->id => 1], ['reason' => 'damaged'])));
        $this->step($return, 'approve', ['send_back' => '1'])->assertSessionHasErrors('send_back');
    }

    public function test_what_buyers_wrote_goes_after_thirteen_months_and_with_their_account(): void
    {
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 3]));
        $m = $order->items->first()->id;
        $photo = ['photos' => [UploadedFile::fake()->image('a.jpg', 30, 30)]];
        [$old, $new, $open] = [$this->returned($order, [$m => 1], $photo), $this->returned($order, [$m => 1], $photo), $this->returned($order, [$m => 1])];
        foreach ([[$old, 14], [$new, 12]] as [$return, $months]) {
            $return->forceFill(['status' => ShopReturn::DONE, 'closed_at' => now()->subMonths($months), 'tracking' => 'AB 12'])->save();
        }
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        $this->assertSame([null, null, 'AB 12'], [$old->refresh()->words, $old->tracking, $new->refresh()->tracking]);
        $this->assertSame([1, 1], [ShopCareFile::query()->count(), count(Storage::disk('local')->allFiles('shop-care'))]);
        $this->assertSame('Example words of the buyer.', $open->refresh()->words);

        $reader = app(CommentGuard::class)->emailHash('ada@example.com');
        $data = json_decode($this->withReader($reader)->get('/reader/data')->streamedContent(), true);
        $this->assertSame([$new->number, 'Example words of the buyer.', 1], [$data['returns'][1]['number'], $data['returns'][1]['you_wrote'], $data['returns'][1]['photos']]);
        $this->get('/privacy')->assertSee('If you send something back');
        $this->withReader($reader)->get('/reader')->assertSee('what you wrote and the photos you sent us about returns');
        $this->delete('/reader', ['sure' => '1'])->assertRedirect(route('home'));
        $this->assertSame([0, []], [ShopCareFile::query()->count(), Storage::disk('local')->allFiles('shop-care')]);
        $this->assertSame([null, null, null], ShopReturn::query()->orderBy('id')->pluck('words')->all());
        $this->assertSame(ShopReturn::ASKED, $open->refresh()->status);
        $this->assertSame(1, ShopOrder::query()->count());
    }

    public function test_pages_of_returns_are_never_kept_by_the_browser(): void
    {
        foreach (['public/sw.js', 'public/assets/site.js'] as $file) {
            preg_match('~/\^\\\\/\(admin\|.*?/i~', (string) file_get_contents(base_path($file)), $found);
            foreach (['/shop/withdraw', '/shop/withdraw/confirm', '/shop/ticket/x', '/shop/order/x/return'] as $path) {
                $this->assertSame(1, preg_match($found[0], $path), $file.' '.$path);
            }
            $this->assertSame(0, preg_match($found[0], '/shop/withdrawal-shirt'));
        }
    }
}
