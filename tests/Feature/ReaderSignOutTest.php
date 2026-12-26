<?php

namespace Tests\Feature;

use App\Mail\ReaderCode;
use App\Models\MembershipOrder;
use App\Models\Product;
use App\Models\Setting;
use App\Services\Comments\CommentGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/** However a sign-in ends, nothing of that person stays in the session, and the session gets a new number. */
class ReaderSignOutTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = ['reader_hash', 'reader_name', 'reader_epoch', 'reader_challenge', 'shop.cart', 'shop.saved', 'shop.looked', 'shop.cart_account', 'shop.visitor'];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('features.membership', true);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 900000]]);
    }

    private function hash(string $email): string
    {
        return app(CommentGuard::class)->emailHash($email);
    }

    /** Ada is signed in with something in her cart, and a code she asked for once is still open. Returns the number of her session. */
    private function ada(): string
    {
        $shirt = Product::query()->create(['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'price_minor' => 850000, 'currency' => 'NGN', 'options' => ['M' => 5], 'published' => true]);
        DB::table('reader_profiles')->insert(['email_hash' => $this->hash('ada@example.com'), 'display_name' => 'Ada', 'created_at' => now(), 'epoch' => 7]);
        Cache::put('reader:challenge:old-code', ['digest' => 'x', 'hash' => $this->hash('ada@example.com'), 'story' => null], 600);
        $this->withSession(['reader_hash' => $this->hash('ada@example.com'), 'reader_name' => 'Ada', 'reader_epoch' => 7, 'reader_challenge' => 'old-code']);
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'M'])->assertSessionHasNoErrors();
        $this->get('/shop/example-shirt')->assertOk();
        $this->assertNotEmpty(session('shop.cart'));

        return session()->getId();
    }

    private function assertAdaIsGone(string $id): void
    {
        foreach (self::PERSON as $key) {
            $this->assertEmpty(session($key), $key.' is still there');
        }
        $this->assertNotSame($id, session()->getId(), 'the session has a new number');
        $this->assertNull(Cache::get('reader:challenge:old-code'), 'and the open code no longer works');
    }

    private function order(string $email): MembershipOrder
    {
        return MembershipOrder::query()->create(['uuid' => (string) Str::uuid(), 'kind' => 'join', 'plan' => 'month', 'amount_minor' => 100000, 'currency' => 'NGN', 'email_hash' => $this->hash($email), 'email' => $email, 'provider' => 'paystack']);
    }

    public function test_paying_for_somebody_elses_membership_ends_the_sign_in_completely_and_the_member_still_gets_in(): void
    {
        $id = $this->ada();
        $order = $this->order('bola@example.com');
        $this->get(route('membership.pay', $order->uuid))->assertRedirect(route('reader', ['change' => 1]))->assertSessionHasErrorsIn('reader', ['address']);
        $this->assertAdaIsGone($id);
        $this->assertSame($order->uuid, session('reader_order'));

        $this->post('/reader/code', ['address' => 'bola@example.com'])->assertSessionHasNoErrors();
        $code = null;
        Mail::assertSent(ReaderCode::class, function (ReaderCode $mail) use (&$code) {
            $code = $mail->code;

            return true;
        });
        $this->post('/reader/verify', ['code' => $code])->assertRedirect(route('membership.order', $order->uuid));
        $this->assertSame($this->hash('bola@example.com'), session('reader_hash'));
        $this->assertNotSame('Ada', session('reader_name'));
    }

    public function test_a_visitor_who_is_not_signed_in_keeps_the_cart_on_the_way_to_the_payment(): void
    {
        $shirt = Product::query()->create(['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'price_minor' => 850000, 'currency' => 'NGN', 'options' => ['M' => 5], 'published' => true]);
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'M']);
        $this->get(route('membership.pay', $this->order('bola@example.com')->uuid))->assertRedirect(route('reader', ['change' => 1]));
        $this->assertNotEmpty(session('shop.cart'));
    }

    public function test_signing_out_ends_it_completely(): void
    {
        $id = $this->ada();
        $this->post('/reader/logout')->assertRedirect();
        $this->assertAdaIsGone($id);
    }

    public function test_an_account_signed_out_everywhere_ends_it_completely(): void
    {
        $id = $this->ada();
        DB::table('reader_profiles')->increment('epoch');
        $this->get('/reader')->assertOk();
        $this->assertAdaIsGone($id);
    }

    public function test_signing_in_over_another_person_leaves_nothing_of_the_first(): void
    {
        $id = $this->ada();
        \App\Services\Shop\Customers::signIn(session()->driver(), $this->hash('bola@example.com'));
        $this->assertSame($this->hash('bola@example.com'), session('reader_hash'));
        $this->assertNull(session('reader_name'));
        $this->assertEmpty(session('shop.cart'));
        $this->assertNull(session('reader_challenge'));
        $this->assertNotSame($id, session()->getId());
    }
}
