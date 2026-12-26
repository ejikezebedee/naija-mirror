<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\ReturnNews;
use App\Mail\ShopOrderSent;
use App\Mail\ShopPaper;
use App\Mail\ShopReceipt;
use App\Mail\ShopRefunded;
use App\Mail\TicketNews;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\ShopDocument;
use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Models\ShopReturn;
use App\Models\ShopTicket;
use App\Services\Shop\Returns\Returns;
use App\Support\Phrases;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Tests\Support\TakesReturns;
use Tests\TestCase;

/** Commerce milestone 17: whoever ordered in German gets the emails about the order in German, in our own words. */
class ShopGermanMailTest extends TestCase
{
    use RefreshDatabase, TakesReturns;

    /** @var array<string, string> sentences without German, and the email */
    private array $missing = [];

    /** Every line with words must be known, except names, addresses and what the owner wrote. */
    private function reads(Mailable $mail): string
    {
        $english = clone $mail;
        $words = '';
        View::composer('mail.words', function ($view) use (&$words): void {
            $words = $view->getData()['words'];
        });
        $mail->render();
        $this->assertNotSame('', $words, $mail::class);
        $own = ['Example shirt', 'Beispieltext', 'Ada Obi', '1 Example Street', '2 Example Road', 'Example Shop', 'Lagos', 'Enugu', 'Nigeria', 'http'];
        foreach ([...explode("\n", $words)] as $line) {
            // A German line is one that English does not have.
            if (preg_match('/[a-z]{3}/i', $line) === 1 && ! Str::contains($line, $own) && in_array($line, $this->plain($english), true)) {
                $this->missing[$line] = $mail::class;
            }
        }

        return $words;
    }

    /** @return list<string> */
    private function plain(Mailable $mail): array
    {
        $order = $mail->order ?? $mail->return->order ?? $mail->refund->order ?? $mail->paper->order ?? $mail->ticket->order;
        $was = $order->language;
        $order->language = null;
        $mail = clone $mail;
        $mail->textView = null;
        $mail->build();
        $lines = explode("\n", view($mail->textView, $mail->buildViewData())->render());
        $order->language = $was;

        return [...$lines, $mail->subject];
    }

    public function test_the_checkout_remembers_the_language_and_the_receipt_comes_in_german(): void
    {
        Mail::fake();
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 2500000]]);
        $shirt = $this->shirt(['other_prices' => ['NGN' => 1500000]]);
        $pay = function (string $language) use ($shirt): ShopOrder {
            $this->flushSession();
            $this->post('/cart', ['product' => $shirt->id, 'option' => 'M', 'quantity' => 1])->assertSessionHasNoErrors();
            $this->post('/cart/checkout', ['name' => 'Ada Obi', 'country' => 'NG', 'street' => '1 Example Street', 'city' => 'Enugu', 'phone' => '+234 800', 'email' => 'ada@example.com', 'currency' => 'NGN', 'choices' => '1', 'language' => $language])->assertSessionHasNoErrors();

            return ShopOrder::query()->latest('id')->firstOrFail();
        };
        $this->assertNull($pay('fr')->language, 'only a language our emails know');
        $this->assertNull($pay('../../etc')->language);
        $order = $pay('de');
        $this->assertSame('de', $order->language);
        $mail = new ShopReceipt($order);
        $mail->assertHasSubject('Ihre Bestellung bei '.config('app.name'));
        $mail->assertSeeInText('Vielen Dank für Ihre Bestellung bei '.config('app.name').'.');
        $mail->assertSeeInText('Lieferung: ₦2,000');
        $mail->assertSeeInText('Example shirt, M: ₦15,000');
        $mail->assertSeeInText(route('shop.order', $order->uuid));
        $mail->assertDontSeeInText('Thank you');
        (new ShopReceipt($pay('en')))->assertSeeInText('Thank you for your order');
    }

    public function test_every_sentence_of_every_email_about_an_order_is_there_in_german(): void
    {
        Mail::fake();
        $this->rules(['days' => 14, 'pays' => 'buyer', 'pays_fault' => 'shop']);
        $shirt = $this->shirt();
        $order = $this->bought($shirt, ['M' => 2, 'L' => 1]);
        $order->update(['language' => 'de', 'delivery_days' => '3-5', 'tax_minor' => 100, 'tax_rate' => 1900, 'wrap_minor' => 100, 'points_used' => 5, 'points_minor' => 5,
            'billing' => ['company' => 'Example Shop', 'street' => '2 Example Road', 'city' => 'Lagos', 'country' => 'NG']]);
        $this->reads(new ShopReceipt($order->fresh()));
        $order->items->first()->update(['owed' => 1]);
        $order->items->last()->update(['owed' => 1]);
        $this->reads(new ShopReceipt($order->fresh()));
        $this->reads(new ShopReceipt($order->fresh()->fill(['needs_delivery' => false])));
        $order->items()->update(['owed' => 0]);
        $order = $order->fresh();
        $pickup = ['pickup' => ['name' => 'Beispieltext', 'address' => 'Beispieltext', 'hours' => null], 'delivery_method' => 'Beispieltext'];
        $this->reads(new ShopReceipt($order->fresh()->fill($pickup)));
        $this->reads(new ShopOrderSent($order));
        $this->reads(new ShopOrderSent($order->fresh()->fill($pickup)));
        $parcel = Shipment::query()->create(['order_id' => $order->id, 'uuid' => (string) Str::uuid(), 'number' => 1, 'status' => 'sent', 'carrier' => 'other', 'carrier_name' => 'Example Shop', 'tracking' => '12345']);
        $this->reads(new ShopOrderSent($order, $parcel));
        $this->reads(new ShopOrderSent($order->fresh()->fill($pickup), $parcel));

        $order = $this->delivered($order);
        $return = $this->returned($order, [$order->items->first()->id => 1], ['reason' => 'faulty']);
        $return->fill(['refund_minor' => 100])->setRelation('order', $order->fresh());
        foreach (['asked', 'objected', 'approved', 'refused', 'received', 'money', 'closed'] as $what) {
            foreach ([['send_back' => true, 'pays' => 'buyer'], ['send_back' => true, 'pays' => 'shop'], ['send_back' => false]] as $with) {
                $this->reads(new ReturnNews($return->fill($with), $what));
            }
        }
        $this->reads(new ReturnNews($return->fill(['kind' => ShopReturn::WITHDRAWAL, 'withdrew_at' => '2026-12-26 10:00:00']), 'asked'));
        $refund = (new ShopRefund)->forceFill(['uuid' => (string) Str::uuid(), 'order_id' => $order->id, 'amount_minor' => 100, 'currency' => $order->currency, 'extra' => false])->setRelation('order', $order->fresh());
        $this->assertStringContainsString('Das ist ein Teil dessen', $this->reads(new ShopRefunded($refund)));
        $this->reads(new ShopRefunded($refund->forceFill(['extra' => true])));
        foreach (['got', 'solved', 'answer'] as $what) {
            $ticket = (new ShopTicket)->forceFill(['uuid' => (string) Str::uuid(), 'number' => 'T-1'])->setRelation('order', $order->fresh());
            $this->reads(new TicketNews($ticket, $what, 'Beispieltext'));
        }
        foreach (array_keys(ShopDocument::KINDS) as $kind) {
            $this->reads(new ShopPaper((new ShopDocument)->forceFill(['kind' => $kind, 'number' => isset(ShopDocument::NUMBERED[$kind]) ? ShopDocument::NUMBERED[$kind].'-1' : null])->setRelation('order', $order->fresh())));
        }
        $new = view('mail.shop-replacement', ['order' => $order, 'return' => $return])->render();
        foreach (array_filter(explode("\n", str_replace($order->items->map->label()->all(), '', $new)), fn (string $line) => trim($line) !== '') as $line) {
            $this->assertNotNull(Phrases::line('de', trim($line)), $line);
        }
        $this->assertSame([], $this->missing);
        $this->assertSame('26. Dezember 2026', Phrases::line('de', '26 December 2026'));
        $this->assertStringContainsString('Ihr Widerruf ging am 26. Dezember 2026 um 10:00 Uhr (UTC) bei uns ein.', $this->reads(new ReturnNews($return, 'asked')));
    }

    public function test_the_owners_own_words_and_unknown_languages_stay_as_they_are(): void
    {
        $this->assertSame("Beispieltext\n\nBezahlt: ₦5,000", Phrases::text('de', "Beispieltext\n\nPaid: ₦5,000"));
        $this->assertSame('Paid: ₦5,000', Phrases::text('fr', 'Paid: ₦5,000'));
    }
}
