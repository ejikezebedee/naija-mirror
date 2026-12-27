<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\BackInStockNews;
use App\Mail\ConfirmBackInStock;
use App\Models\NewsletterSubscriber;
use App\Models\Product;
use App\Models\ProductRecall;
use App\Models\Setting;
use App\Models\ShopRestockWish;
use App\Models\StockHold;
use App\Services\Comments\CommentGuard;
use App\Services\Shop\BackInStock;
use App\Services\Shop\Stock;
use App\Support\Phrases;
use App\Support\ShopSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Tests\Support\ChecksAccess;
use Tests\Support\ReadsPhrases;
use Tests\TestCase;

/** COM-21-032: one email when a sold-out size is back, only to somebody who confirmed the address, and never two. */
class ShopBackInStockTest extends TestCase
{
    use ChecksAccess, ReadsPhrases, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 900000]]);
        $this->privacy('tells');
    }

    /** The privacy page with or without the sentence about this part. */
    private function privacy(string $which): void
    {
        $finder = View::getFinder();
        $finder->prependLocation(base_path('tests/fixtures/views/privacy-'.$which));
        $finder->flush();
    }

    private function shirt(array $with = []): Product
    {
        return Product::query()->create($with + ['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'price_minor' => 1000000, 'currency' => 'NGN', 'options' => ['M' => 0, 'L' => 4], 'published' => true]);
    }

    private function ask(Product $shirt, string $email = 'ada@example.com', array $with = []): \Illuminate\Testing\TestResponse
    {
        return $this->post('/shop/back-in-stock', $with + ['product' => $shirt->id, 'size' => 'M', 'email' => $email]);
    }

    /** Somebody asked and pressed the link. */
    private function wants(Product $shirt, string $email = 'ada@example.com', string $size = 'M'): void
    {
        $this->travel(1)->minutes(); // the form allows five in a minute
        $this->ask($shirt, $email, ['size' => $size])->assertSessionHasNoErrors();
        $this->post('/shop/back-in-stock/yes/'.$this->token($email))->assertOk()->assertSee('We email you once');
    }

    private function token(string $email = 'ada@example.com'): string
    {
        $token = null;
        Mail::assertSent(ConfirmBackInStock::class, function (ConfirmBackInStock $mail) use ($email, &$token): bool {
            $token = $mail->hasTo($email) ? $mail->token : $token;

            return true;
        });

        return (string) $token;
    }

    private function came(Product $shirt, int $pieces = 2, string $size = 'M'): void
    {
        $shirt->refresh()->update(['options' => array_replace($shirt->options, [$size => $pieces])]);
    }

    private function tell(): void
    {
        $this->artisan('shop:back-in-stock')->assertSuccessful();
    }

    public function test_the_page_offers_it_only_for_what_is_sold_out(): void
    {
        $shirt = $this->shirt();
        $page = $this->get('/shop/example-shirt')->assertOk()->assertSee('Tell me when it is back')->assertSee('<option value="M"', false)->assertDontSee('<option value="L"', false);
        $this->assertSame([], $this->barriers((string) $page->getContent()));
        $this->ask($shirt, with: ['size' => 'L'])->assertSessionHasErrors('size');
        $this->ask($shirt, with: ['size' => 'XXL'])->assertSessionHasErrors('size');
        $this->ask($shirt, with: ['size' => null])->assertSessionHasErrors(['size' => 'Choose a size.']);
        $this->ask($shirt, 'not an address')->assertSessionHasErrors('email');
        $this->came($shirt);
        $this->flushSession()->get('/shop/example-shirt')->assertDontSee('Tell me when it is back');
        // Sold out, but sold with a day for later: the size can be bought.
        $shirt->update(['options' => ['M' => 0, 'L' => 4], 'later' => ['kind' => 'preorder', 'note' => 'In March.', 'most' => 5]]);
        $this->get('/shop/example-shirt')->assertDontSee('Tell me when it is back');
        // Everything gone.
        $shirt->update(['options' => ['M' => 0, 'L' => 0], 'later' => null]);
        $this->get('/shop/example-shirt')->assertSee('Sold out')->assertSee('Tell me when it is back')->assertSee('<option value="L"', false);
        $shirt->update(['options' => null, 'stock' => 0]);
        $this->get('/shop/example-shirt')->assertSee('Tell me when it is back')->assertDontSee('<select name="size"', false);
        $this->travel(2)->minutes();
        $this->ask($shirt, with: ['size' => ''])->assertSessionHasNoErrors();
        $this->assertSame('', ShopRestockWish::query()->sole()->option);
        $shirt->update(['published' => false]);
        $this->ask($shirt, with: ['size' => ''])->assertNotFound();
    }

    public function test_nobody_can_ask_before_the_privacy_page_tells_of_it(): void
    {
        $shirt = $this->shirt();
        $this->wants($shirt);
        $this->privacy('silent');
        $this->assertTrue(ShopSwitch::BackInStock->isOn(), 'it ships switched on');
        $this->assertFalse(BackInStock::isOpen());
        $this->get('/shop/example-shirt')->assertOk()->assertDontSee('Tell me when it is back');
        $this->travel(2)->minutes();
        $this->ask($shirt, 'eve@example.com')->assertNotFound();
        $this->assertSame(1, ShopRestockWish::query()->count());
        $this->came($shirt);
        $this->tell();
        Mail::assertNotSent(BackInStockNews::class);
        $this->signIn($this->staff(Role::Owner))->get('/admin/shop')->assertOk()->assertSee('It does not work yet, because the privacy page does not tell of it.');
        $this->get('/admin/shop/stock')->assertOk()->assertSee('Nobody can ask yet');
        $this->privacy('tells');
        $this->get('/admin/shop')->assertDontSee('It does not work yet');
        $this->assertTrue(BackInStock::isOpen());
        foreach ([ShopSwitch::BackInStock, ShopSwitch::Orders] as $switch) {
            Setting::put($switch->key(), false);
            $this->assertFalse(BackInStock::isOpen(), $switch->value);
            Setting::put($switch->key(), true);
        }
        Setting::put('features.shop', false);
        $this->assertFalse(BackInStock::isOpen());
    }

    public function test_the_address_is_kept_encrypted_with_the_words_and_nothing_goes_out_before_the_click(): void
    {
        $shirt = $this->shirt();
        $this->ask($shirt, 'Ada@Example.com')->assertRedirect($shirt->url())->assertSessionHas('care');
        $wish = ShopRestockWish::query()->sole();
        $this->assertSame(['ada@example.com', ShopRestockWish::CONSENT, app(CommentGuard::class)->emailHash('ada@example.com')], [$wish->email, $wish->consent, $wish->email_hash]);
        $this->assertStringNotContainsString('ada@example.com', json_encode(DB::table('shop_restock_wishes')->get()));
        $this->came($shirt);
        $this->tell();
        Mail::assertNotSent(BackInStockNews::class);
        $token = $this->token();
        $this->assertStringNotContainsString($token, json_encode(DB::table('shop_restock_wishes')->get()));
        // Some mail programs open every link: opening alone says yes to nothing.
        $this->get('/shop/back-in-stock/yes/'.$token)->assertOk()->assertSee('Yes, email me once')->assertSee('Example shirt, M')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertNull($wish->refresh()->confirmed_at);
        $this->post('/shop/back-in-stock/yes/'.$token)->assertOk();
        $this->post('/shop/back-in-stock/yes/'.$token)->assertOk()->assertSee('We email you once');
        $this->assertNotNull($wish->refresh()->confirmed_at);
        $this->get('/shop/back-in-stock/yes/'.Str::random(64))->assertOk()->assertSee('does not work any more');
    }

    public function test_the_answer_never_tells_whether_an_address_is_known(): void
    {
        $shirt = $this->shirt();
        $this->wants($shirt);
        DB::table('newsletter_suppressions')->insert(['email_hash' => NewsletterSubscriber::hashEmail('never@example.com'), 'reason' => 'Example', 'created_at' => now(), 'updated_at' => now()]);
        $answers = [];
        foreach (['ada@example.com', 'new@example.com', 'never@example.com'] as $email) {
            $answer = $this->ask($shirt, $email);
            $answers[] = [$answer->getStatusCode(), $answer->headers->get('Location'), session('care')];
        }
        $answer = $this->ask($shirt, 'robot@example.com', ['website' => 'https://example.com']);
        $answers[] = [$answer->getStatusCode(), $answer->headers->get('Location'), session('care')];
        $this->assertCount(1, array_unique($answers, SORT_REGULAR));
        Mail::assertSent(ConfirmBackInStock::class, 2);
        $this->assertSame(2, ShopRestockWish::query()->count());
    }

    public function test_the_form_cannot_be_used_to_flood_somebody(): void
    {
        $sizes = array_map(fn (int $n) => 'S'.$n, range(1, 12));
        $shirt = $this->shirt(['options' => array_fill_keys($sizes, 0)]);
        foreach ([$sizes[0], $sizes[0], ...array_slice($sizes, 1)] as $size) {
            $this->travel(13)->seconds();
            $this->ask($shirt, with: ['size' => $size])->assertSessionHasNoErrors();
        }
        Mail::assertSent(ConfirmBackInStock::class, 8);
        for ($n = 0; $n < 6; $n++) {
            $last = $this->ask($shirt, 'eve'.$n.'@example.com', ['size' => 'S1']);
        }
        $last->assertStatus(429);
    }

    public function test_everybody_gets_one_email_and_is_then_forgotten(): void
    {
        $shirt = $this->shirt();
        $this->wants($shirt);
        $this->wants($shirt, 'eve@example.com');
        $this->tell();
        Mail::assertNotSent(BackInStockNews::class);
        $this->came($shirt, 1);
        $this->tell();
        $this->tell();
        Mail::assertSent(BackInStockNews::class, 2);
        Mail::assertSent(BackInStockNews::class, function (BackInStockNews $mail) use ($shirt): bool {
            $text = $mail->render();
            $this->assertStringContainsString('Example shirt, M', $text);
            $this->assertStringContainsString($shirt->url(), $text);
            $this->assertStringContainsString('we keep no piece for you', $text);
            $this->assertStringContainsString('/shop/back-in-stock/stop/', $text);
            $this->assertStringContainsString('One-Click', $mail->headers()->text['List-Unsubscribe-Post']);

            return $mail->hasTo('ada@example.com');
        });
        $this->assertSame(0, ShopRestockWish::query()->count());
    }

    public function test_two_runs_at_the_same_time_never_send_it_twice(): void
    {
        $shirt = $this->shirt();
        $this->wants($shirt);
        $this->wants($shirt, 'eve@example.com');
        $this->came($shirt);
        Mail::swap(new \Illuminate\Mail\MailManager($this->app));
        config(['mail.default' => 'array']);
        $to = [];
        // The second run starts while the first one is sending.
        Event::listen(MessageSending::class, function (MessageSending $event) use (&$to): void {
            $to[] = $event->message->getTo()[0]->getAddress();
            if (count($to) === 1) {
                app(BackInStock::class)->tell();
            }
        });
        app(BackInStock::class)->tell();
        sort($to);
        $this->assertSame(['ada@example.com', 'eve@example.com'], $to);
    }

    public function test_an_email_that_could_not_leave_is_tried_again_and_one_nobody_knows_of_is_not(): void
    {
        $shirt = $this->shirt();
        $this->wants($shirt);
        $this->came($shirt);
        Mail::swap(new \Illuminate\Mail\MailManager($this->app));
        config(['mail.default' => 'array']);
        $tries = 0;
        Event::listen(MessageSending::class, function () use (&$tries): void {
            $tries++;
            throw new \RuntimeException('Example: the mail server is away.');
        });
        $this->tell();
        $this->tell();
        $this->assertSame(1, $tries, 'not again within the hour');
        foreach (range(1, 4) as $ignored) {
            $this->travel(61)->minutes();
            $this->tell();
        }
        $this->assertSame(3, $tries, 'then once a day');
        $this->assertSame([$shirt->id => ['M' => 1]], BackInStock::waiting(), 'the office sees that somebody still waits');
        foreach (range(1, 14) as $day) {
            $this->travel(25)->hours();
            $this->tell();
            $this->assertSame(3 + $day, $tries);
        }
        $this->travel(25)->hours();
        $this->tell();
        $this->assertSame([17, 0], [$tries, ShopRestockWish::query()->count()], 'after two weeks nobody tries any more');
        // A run that was killed while it was sending: the email may have left, so it is not sent again.
        ShopRestockWish::query()->forceCreate(['email_hash' => 'x', 'email' => 'ada@example.com', 'product_id' => $shirt->id, 'option' => 'M', 'consent' => 'Example', 'token_hash' => 'x', 'stop_key' => 'x', 'asked_at' => now(), 'confirmed_at' => now(), 'told_at' => now(), 'tries' => 1]);
        $this->travel(2)->hours();
        $this->tell();
        $this->assertSame(17, $tries);
    }

    public function test_a_mail_server_that_was_away_for_hours_costs_nobody_the_email(): void
    {
        $shirt = $this->shirt();
        $this->wants($shirt);
        $this->came($shirt);
        Mail::swap(new \Illuminate\Mail\MailManager($this->app));
        config(['mail.default' => 'array']);
        $away = true;
        $left = 0;
        Event::listen(MessageSending::class, function () use (&$away, &$left): void {
            if ($away) {
                throw new \RuntimeException('Example: the mail server is away.');
            }
            $left++;
        });
        foreach (range(1, 6) as $ignored) {
            $this->tell();
            $this->travel(61)->minutes();
        }
        $away = false;
        $this->travel(1)->days();
        app(BackInStock::class)->prune();
        $this->tell();
        $this->assertSame([1, 0], [$left, ShopRestockWish::query()->count()]);
    }

    public function test_nothing_is_sent_while_it_cannot_be_bought(): void
    {
        $shirt = $this->shirt();
        $this->wants($shirt);
        $this->came($shirt);
        $quiet = function (string $why): void {
            $this->tell();
            Mail::assertNotSent(BackInStockNews::class);
            $this->assertSame(1, ShopRestockWish::query()->count(), $why);
        };
        $shirt->update(['published' => false]);
        $quiet('hidden');
        $shirt->update(['published' => true, 'price_minor' => null]);
        $quiet('without a price');
        $shirt->update(['price_minor' => 1000000]);
        foreach (['shop.switch.orders', 'shop.switch.back_in_stock', 'features.shop'] as $switch) {
            Setting::put($switch, false);
            $quiet($switch);
            Setting::put($switch, true);
        }
        // The only two pieces are held for people who pay now, or owed to people who paid.
        DB::transaction(fn () => app(Stock::class)->record($shirt->refresh(), 'opening'));
        $order = \App\Models\ShopOrder::query()->create(['uuid' => (string) Str::uuid(), 'status' => 'pending', 'currency' => 'NGN', 'items_minor' => 100, 'amount_minor' => 100, 'email' => 'eve@example.com', 'email_hash' => 'eve', 'provider' => 'paystack']);
        $hold = StockHold::query()->create(['order_id' => $order->id, 'product_id' => $shirt->id, 'option' => 'M', 'quantity' => 2, 'until' => now()->addMinutes(30)]);
        $quiet('held');
        $hold->delete();
        $recall = ProductRecall::query()->forceCreate(['product_id' => $shirt->id, 'product_name' => 'Example shirt', 'kind' => 'recall', 'status' => 'published', 'published_at' => now()]);
        $quiet('recalled');
        $recall->delete();
        $this->tell();
        Mail::assertSent(BackInStockNews::class, 1);
    }

    public function test_the_stop_link_works_without_signing_in_and_ends_everything_of_the_address(): void
    {
        $shirt = $this->shirt(['options' => ['M' => 0, 'L' => 0]]);
        $this->wants($shirt);
        $this->wants($shirt, 'ada@example.com', 'L');
        $this->wants($shirt, 'eve@example.com');
        $wish = ShopRestockWish::query()->where('option', 'M')->where('email_hash', app(CommentGuard::class)->emailHash('ada@example.com'))->sole();
        $link = $wish->stopUrl();
        $this->assertStringNotContainsString($wish->email_hash, $link);
        $wish->delete(); // told already: the link in that email still ends the other wish
        $this->flushSession();
        Setting::put('shop.switch.back_in_stock', false);
        $this->get('/shop/back-in-stock/stop/'.$wish->stop_key)->assertForbidden();
        $this->get($link)->assertOk()->assertSee('Stop these emails');
        $this->assertSame(2, ShopRestockWish::query()->count());
        $this->post($link, ['List-Unsubscribe' => 'One-Click'])->assertOk()->assertSee('We deleted your address');
        $this->assertSame('eve@example.com', ShopRestockWish::query()->sole()->email);
        $this->post($link)->assertOk();
    }

    public function test_wishes_go_after_their_time_also_while_it_is_switched_off(): void
    {
        $shirt = $this->shirt();
        $this->wants($shirt);
        $this->ask($shirt, 'eve@example.com');
        $token = $this->token('eve@example.com');
        Setting::put('shop.switch.back_in_stock', false);
        $this->travel(47)->hours();
        $this->tell();
        $this->assertSame(2, ShopRestockWish::query()->count());
        $this->travel(2)->hours();
        $this->post('/shop/back-in-stock/yes/'.$token)->assertOk()->assertSee('does not work any more');
        $this->tell();
        $this->assertSame('ada@example.com', ShopRestockWish::query()->sole()->email);
        $this->travel(5)->months();
        $this->tell();
        $this->assertSame(1, ShopRestockWish::query()->count());
        $this->travel(1)->months();
        $this->tell();
        $this->assertSame(0, ShopRestockWish::query()->count());
    }

    public function test_it_is_in_the_account_file_and_goes_with_the_account(): void
    {
        $shirt = $this->shirt();
        $this->wants($shirt);
        $this->wants($shirt, 'eve@example.com');
        $this->withReader(app(CommentGuard::class)->emailHash('ada@example.com'));
        $kept = $this->get('/reader/data')->assertOk()->json('tell_me_when_it_is_back');
        $this->assertCount(1, $kept);
        $this->assertSame(['Example shirt', 'M', 'ada@example.com', ShopRestockWish::CONSENT], [$kept[0]['product'], $kept[0]['size'], $kept[0]['email'], $kept[0]['you_agreed_to']]);
        $this->delete('/reader', ['sure' => '1'])->assertRedirect(route('home'));
        $this->assertSame('eve@example.com', ShopRestockWish::query()->sole()->email);
    }

    public function test_the_stock_page_counts_people_and_names_nobody(): void
    {
        $shirt = $this->shirt();
        DB::transaction(fn () => app(Stock::class)->record($shirt, 'opening'));
        $this->wants($shirt);
        $this->wants($shirt, 'eve@example.com');
        $this->travel(1)->minutes();
        $this->ask($shirt, 'not-confirmed@example.com');
        $this->assertSame([$shirt->id => ['M' => 2]], BackInStock::waiting());
        $this->signIn($this->staff(Role::WarehouseManager));
        foreach ([route('admin.shop.stock'), route('admin.shop.stock.product', $shirt)] as $page) {
            $html = (string) $this->get($page)->assertOk()->assertSeeInOrder(['to hear', '<td>2</td>'], false)->getContent();
            $this->assertStringNotContainsString('@example.com', $html);
        }
    }

    public function test_german_visitors_read_our_own_words(): void
    {
        $shirt = $this->shirt();
        $html = (string) $this->get('/shop/example-shirt')->getContent();
        $seen = $this->sentences($html, '//details[contains(@class, "product-back")]');
        $this->assertContains('Tell me', $seen);
        $this->ask($shirt, with: ['language' => 'de'])->assertSessionHasNoErrors();
        $seen[] = session('care');
        $token = $this->token();
        $link = ShopRestockWish::query()->sole()->stopUrl();
        foreach ([$this->get('/shop/back-in-stock/yes/'.$token), $this->post('/shop/back-in-stock/yes/'.$token), $this->get('/shop/back-in-stock/yes/'.Str::random(64)), $this->get($link)] as $page) {
            $seen = [...$seen, ...$this->sentences((string) $page->assertOk()->getContent(), '//main//section')];
        }
        $this->came($shirt);
        $this->tell();
        $seen = [...$seen, ...$this->sentences((string) $this->post($link)->getContent(), '//main//section'), 'Write your email address.', 'Choose a size.', 'It is not sold out now. Look at the page again.'];
        $this->assertSame([], array_values(array_filter(array_unique($seen), fn (string $one) => ! in_array($one, ['M', 'L'], true) && $this->phrase('de', $one) === null)));
        Mail::assertSent(ConfirmBackInStock::class, fn (ConfirmBackInStock $mail) => $this->isGerman($mail, 'mail.confirm-back-in-stock', ['wish' => $mail->wish, 'confirm' => 'https://example.com', 'stop' => 'https://example.com']));
        Mail::assertSent(BackInStockNews::class, fn (BackInStockNews $mail) => $this->isGerman($mail, 'mail.back-in-stock', ['wish' => $mail->wish, 'address' => null, 'stop' => 'https://example.com']));
    }

    /** @param  array<string, mixed>  $data */
    private function isGerman(ConfirmBackInStock|BackInStockNews $mail, string $view, array $data): bool
    {
        foreach (array_filter(array_map(trim(...), explode("\n", view($view, $data)->render()))) as $line) {
            if (! str_starts_with($line, 'http') && ! in_array($line, ['Example shirt, M', config('app.name')], true)) {
                $this->assertNotNull(Phrases::line('de', $line), $line);
            }
        }
        $this->assertStringNotContainsString('email', $mail->render());
        $this->assertStringContainsStringIgnoringCase('wieder', $mail->subject);

        return true;
    }

    public function test_the_shop_works_before_the_database_change_and_the_schedule_runs_it(): void
    {
        $shirt = $this->shirt();
        \Illuminate\Support\Facades\Schema::drop('shop_restock_wishes');
        (new \ReflectionProperty(\App\Support\Tables::class, 'ready'))->setValue(null, []);
        $this->get('/shop/example-shirt')->assertOk()->assertDontSee('Tell me when it is back');
        $this->ask($shirt)->assertNotFound();
        $this->tell();
        $this->assertSame([], BackInStock::waiting());
        $this->withReader('x')->get('/reader/data')->assertOk();
        $this->assertStringContainsString('shop:back-in-stock', collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->pluck('command')->implode(' '));
        (new \ReflectionProperty(\App\Support\Tables::class, 'ready'))->setValue(null, []);
    }
}
