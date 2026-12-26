<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\RecallNews;
use App\Models\ProductRecall;
use App\Models\Setting;
use App\Support\ShopSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\Support\TakesReturns;
use Tests\TestCase;
use Throwable;

/** Commerce milestone 17: a dangerous product. A person writes the notice, publishes it, and presses the button that emails the buyers. */
class ShopRecallsTest extends TestCase
{
    use RefreshDatabase, TakesReturns;

    private const WORDS = ['kind' => 'recall', 'identifier' => 'TS-1, on the label inside the collar', 'hazard' => 'The print can burn your skin.', 'todo' => 'Stop wearing it and write to us.', 'remedies' => ['replace', 'refund'], 'phone' => '+49 800 000000'];

    private function draft(array $with = []): ProductRecall
    {
        $shirt = \App\Models\Product::query()->first() ?? $this->shirt();
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.recalls.store'), ['product_id' => $shirt->id, 'kind' => 'recall'])->assertSessionHasNoErrors();
        $recall = ProductRecall::query()->latest('id')->firstOrFail();
        $this->put(route('admin.shop.recalls.update', $recall), $with + self::WORDS)->assertSessionHasNoErrors();

        return $recall->refresh();
    }

    public function test_a_recall_is_public_only_after_a_person_publishes_it_and_the_sale_stops(): void
    {
        Mail::fake();
        $shirt = $this->shirt();
        $recall = $this->draft();
        $this->get('/shop/recalls')->assertOk()->assertDontSee('burn your skin')->assertSee('no recalls or safety warnings');
        $this->get('/')->assertDontSee('Product recalls');
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.recalls.publish', $recall))->assertSessionHasErrors('sure');
        $this->post(route('admin.shop.recalls.publish', $recall), ['sure' => '1', 'stop' => '1'])->assertSessionHasNoErrors();
        $this->assertFalse($shirt->refresh()->published);
        $this->assertDatabaseHas('product_changes', ['product_id' => $shirt->id]);
        $this->get('/shop/recalls')->assertOk()->assertSeeInOrder(['Product safety recall', 'Example shirt', 'TS-1', 'Stop using it immediately.', 'burn your skin', 'Stop wearing it', 'You can choose', 'You get a new, safe one', 'You get your money back', 'This costs you nothing.', '+49 800 000000', 'please tell them']);
        $this->get('/')->assertSee('Product recalls');
        Mail::assertNothingSent();

        $this->put(route('admin.shop.recalls.update', $recall), ['hazard' => ''] + self::WORDS)->assertSessionHasErrors('recall');
        $this->assertNotNull($recall->refresh()->hazard, 'a public notice stays complete');
        $this->post(route('admin.shop.recalls.end', $recall))->assertSessionHasNoErrors();
        $this->get('/shop/recalls')->assertDontSee('burn your skin');
        Setting::put(ShopSwitch::Recalls->key(), false);
        app(\App\Services\ContentCache::class)->bump();
        $this->get('/shop/recalls')->assertNotFound();
    }

    public function test_words_that_make_the_danger_sound_small_are_refused(): void
    {
        $recall = $this->draft();
        $this->assertSame([], $recall->missing());
        foreach (['This voluntary recall is a precaution.', 'It can burn, but no accidents were reported.', 'Ein vorsorglicher Rückruf. Es gab keine Unfälle.', 'It burns in rare situations.'] as $soft) {
            $this->assertNotSame([], $recall->fill(['hazard' => $soft])->missing(), $soft);
        }
        $recall->refresh();
        $recall->fill(['remedies' => ['refund']]);
        $this->assertCount(1, $recall->missing());
        $this->assertSame([], $recall->fill(['only_one' => true])->missing());
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['abroad' => ['NGN' => 2500000]]);
        $this->assertCount(2, $recall->missing(), 'buyers in Germany read it in German');
    }

    public function test_each_buyer_of_the_product_gets_one_email_and_only_when_somebody_presses_the_button(): void
    {
        Mail::fake();
        $shirt = $this->shirt();
        $other = $this->shirt(['slug' => 'other', 'name' => 'Other shirt']);
        $m = $this->bought($shirt, ['M' => 1]);
        $l = $this->bought($shirt, ['L' => 1], ['email' => 'second@example.com']);
        $this->bought($other, ['M' => 1], ['email' => 'third@example.com']);
        $recall = $this->draft(['sizes' => ['M'], 'hazard_de' => 'Der Druck kann die Haut verbrennen.', 'todo_de' => 'Tragen Sie es nicht mehr.']);
        $this->assertSame([$m->id], $recall->affected()->pluck('id')->all());
        $this->put(route('admin.shop.recalls.update', $recall), self::WORDS + ['hazard_de' => 'Der Druck kann die Haut verbrennen.', 'todo_de' => 'Tragen Sie es nicht mehr.'])->assertSessionHasNoErrors();
        $this->post(route('admin.shop.recalls.tell', $recall), ['sure' => '1'])->assertStatus(409);
        $this->post(route('admin.shop.recalls.publish', $recall), ['sure' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue($shirt->refresh()->published, 'the sale stops only when it is ticked');
        $this->get($shirt->url())->assertSee('Read what to do');
        $this->get('/shop/order/'.$m->uuid)->assertSee('Read what to do');
        Mail::assertNotSent(RecallNews::class);
        $this->post(route('admin.shop.recalls.tell', $recall))->assertSessionHasErrors('sure');
        $this->post(route('admin.shop.recalls.tell', $recall), ['sure' => '1'])->assertSessionHasNoErrors();
        $this->post(route('admin.shop.recalls.tell', $recall), ['sure' => '1'])->assertSessionHas('message', fn (string $say) => str_contains($say, 'told already'));
        Mail::assertSent(RecallNews::class, 2);
        Mail::assertSent(RecallNews::class, fn (RecallNews $mail) => $mail->hasTo('second@example.com'));
        $mail = new RecallNews($recall->refresh(), $l);
        $mail->assertHasSubject('Product safety recall: Example shirt');
        foreach (['PRODUCT SAFETY RECALL', 'The print can burn your skin.', $l->number(), 'PRODUKTSICHERHEITSRÜCKRUF', 'Der Druck kann die Haut verbrennen.', 'Sie bekommen Ihr Geld zurück'] as $words) {
            $mail->assertSeeInText($words);
        }
        $this->get(route('admin.shop.recalls.show', $recall))->assertOk()->assertSee('Every buyer of this product was told.');
    }

    public function test_an_email_that_did_not_go_out_can_be_sent_again(): void
    {
        $shirt = $this->shirt();
        $this->bought($shirt, ['M' => 1]);
        $recall = $this->draft();
        $this->post(route('admin.shop.recalls.publish', $recall), ['sure' => '1']);
        config(['mail.default' => 'nowhere']);
        $this->post(route('admin.shop.recalls.tell', $recall), ['sure' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(['failed'], $recall->notices()->pluck('status')->all());
        Mail::fake();
        $this->post(route('admin.shop.recalls.tell', $recall), ['sure' => '1'])->assertSessionHasNoErrors();
        Mail::assertSent(RecallNews::class, 1);
        $this->assertSame(['sent'], $recall->notices()->pluck('status')->all());
    }

    public function test_a_mail_error_never_puts_the_buyers_address_in_the_log(): void
    {
        $this->bought($this->shirt(), ['M' => 1]);
        $recall = $this->draft();
        $this->post(route('admin.shop.recalls.publish', $recall), ['sure' => '1'])->assertSessionHasNoErrors();
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $one) use (&$logged): void {
            // An exception in the context is written out with its message and everything before it.
            $logged[] = $one->message.' '.json_encode(array_map(fn (mixed $value) => $value instanceof Throwable ? (string) $value : $value, $one->context), JSON_UNESCAPED_SLASHES);
        });
        Event::listen(MessageSending::class, fn () => throw new RuntimeException('550 5.1.1 <ada@example.com>: Recipient address rejected', 0, new RuntimeException('RCPT TO:<ada@example.com>')));
        $this->post(route('admin.shop.recalls.tell', $recall), ['sure' => '1'])->assertSessionHasNoErrors();
        $notice = $recall->notices()->sole();
        $this->assertSame('failed', $notice->status);
        $log = implode("\n", $logged);
        $this->assertStringNotContainsString('ada@example.com', $log);
        // Still enough to find out what went wrong.
        foreach (['shop.recall_notice_failed', 'RuntimeException', 'Recipient address rejected', '[address]', '"notice":'.$notice->id] as $needed) {
            $this->assertStringContainsString($needed, $log);
        }
        $this->get(route('admin.shop.recalls.show', $recall))->assertOk()->assertSee('Did not go out')->assertDontSee('Every buyer of this product was told.');
    }

    public function test_a_buyer_is_not_forgotten_when_the_sending_broke_off(): void
    {
        $order = $this->bought($this->shirt(), ['M' => 1]);
        $recall = $this->draft();
        $this->post(route('admin.shop.recalls.publish', $recall), ['sure' => '1'])->assertSessionHasNoErrors();
        Mail::fake();
        $notice = $recall->notices()->create(['order_id' => $order->id, 'status' => 'sending']);
        $this->assertSame(0, $recall->untold()->count(), 'it may still be on its way');
        $this->post(route('admin.shop.recalls.tell', $recall), ['sure' => '1']);
        Mail::assertNothingSent();
        $this->travel(ProductRecall::STUCK + 1)->minutes();
        $this->assertSame(1, $recall->untold()->count());
        $this->post(route('admin.shop.recalls.tell', $recall), ['sure' => '1'])->assertSessionHasNoErrors();
        Mail::assertSent(RecallNews::class, 1);
        $this->assertSame('sent', $notice->refresh()->status);
        $this->assertSame(0, $recall->untold()->count());
    }

    public function test_only_people_with_the_right_touch_recalls(): void
    {
        $recall = $this->draft();
        foreach ([Role::ProductManager, Role::CustomerSupport, Role::Author] as $role) {
            $this->signIn($this->staff($role))->get(route('admin.shop.recalls'))->assertForbidden();
            $this->post(route('admin.shop.recalls.publish', $recall), ['sure' => '1'])->assertForbidden();
            $this->post(route('admin.shop.recalls.tell', $recall), ['sure' => '1'])->assertForbidden();
        }
        $this->signIn($this->staff(Role::StoreManager))->get(route('admin.shop.recalls'))->assertOk();
    }

    public function test_the_privacy_page_says_what_is_kept_about_recalls_and_the_language(): void
    {
        $recall = $this->draft();
        app(\App\Services\ContentCache::class)->bump();
        $this->get('/privacy')->assertOk()->assertSee('If a product you bought is recalled')->assertSee('If you order in German');
        Setting::put(ShopSwitch::Recalls->key(), false);
        app(\App\Services\ContentCache::class)->bump();
        $this->get('/privacy')->assertOk()->assertDontSee('If a product you bought is recalled');
        $order = $this->bought($recall->product, ['M' => 1]);
        $recall->notices()->create(['order_id' => $order->id, 'status' => 'sent']);
        app(\App\Services\ContentCache::class)->bump();
        $this->get('/privacy')->assertOk()->assertSee('If a product you bought is recalled');
    }
}
