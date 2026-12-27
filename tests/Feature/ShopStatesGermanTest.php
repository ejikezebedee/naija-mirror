<?php

namespace Tests\Feature;

use App\Models\PaymentAttempt;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\ShopDocument;
use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Models\ShopReturn;
use App\Services\Shop\Shipping\Parcels;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ReadsPhrases;
use Tests\Support\TakesReturns;
use Tests\TestCase;

/** The pages of an order and of a return in every state they can be in, so a German buyer reads our own words about their money. SIMULATION: no real money. */
class ShopStatesGermanTest extends TestCase
{
    use ReadsPhrases, RefreshDatabase, TakesReturns;

    public function test_every_state_of_a_return_is_there_in_german(): void
    {
        Mail::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        $this->rules(['pays' => 'buyer', 'pays_fault' => 'shop']);
        Setting::put('shop.switch.refunds', true);
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 4, 'L' => 1]));
        $m = $order->items->firstWhere('option', 'M');
        $return = $this->returned($order, [$m->id => 2], ['reason' => 'faulty', 'wish' => 'replace', 'sizes' => [$m->id => 'L']]);
        $page = '/shop/order/'.$order->uuid.'/return/'.$return->uuid;
        $seen = [];
        $look = function (array $with = []) use ($return, $page, &$seen): void {
            $return->refresh()->forceFill($with)->save();
            $seen += array_flip($this->sentences((string) $this->get($page)->assertOk()->getContent()));
        };
        foreach (array_keys(ShopReturn::STATUSES) as $status) {
            foreach (array_keys(ShopReturn::REASONS) as $reason) {
                $look(['status' => $status, 'reason' => $reason, 'send_back' => true]);
            }
            foreach (array_keys(ShopReturn::WISHES) as $wish) {
                $look(['wish' => $wish, 'send_back' => false, 'answer' => 'Beispieltext', 'objection' => 'Beispieltext']);
            }
        }
        $look(['status' => ShopReturn::APPROVED, 'send_back' => true, 'approved_at' => now(), 'pays' => 'shop']);
        $return->items()->update(['stopped' => 1]);
        $look();
        $look(['sent_at' => now()]);
        $look(['status' => ShopReturn::REFUSED, 'objection' => null]);
        // Every state of the money, also when it is the second refund.
        $paid = PaymentAttempt::query()->where('order_id', $order->id)->firstOrFail();
        $refund = fn (int $minor): ShopRefund => ShopRefund::query()->forceCreate(['uuid' => ShopReturn::newUuid(), 'order_id' => $order->id, 'attempt_id' => $paid->id, 'amount_minor' => $minor, 'currency' => 'USD', 'state' => ShopRefund::DONE, 'reason' => 'return']);
        [$first, $second] = [$refund(400), $refund(600)];
        $return->items()->update(['stopped' => 0]);
        $look(['status' => ShopReturn::DONE, 'closed_at' => now(), 'money_order_id' => $order->id, 'refund_key' => $second->uuid, 'refund_minor' => 600, 'extras_minor' => 0,
            'earlier_refunds' => [['key' => $first->uuid, 'minor' => 400, 'extras' => 0]]]);
        foreach (array_keys(ShopRefund::STATES) as $state) {
            $second->update(['state' => $state]);
            $look();
        }

        $this->assertContains('You got $4 back before, so it is $10 in all.', array_keys($seen));
        $this->assertContains('You get $6 back.', array_keys($seen));
        $this->allInGerman($seen);
        $this->assertSame('Sie haben vorher schon $4 zurückbekommen, zusammen sind es also $10.', $this->phrase('de', 'You got $4 back before, so it is $10 in all.'));
    }

    public function test_every_state_of_an_order_is_there_in_german(): void
    {
        Mail::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        $order = $this->bought($this->shirt(), ['M' => 2, 'L' => 1]);
        $line = $order->items->firstOrFail();
        $page = '/shop/order/'.$order->uuid;
        $seen = [];
        $look = function (array $with = []) use ($order, $page, &$seen): void {
            $order->refresh()->forceFill($with)->save();
            $seen += array_flip($this->sentences((string) $this->get($page)->assertOk()->getContent()));
        };
        $place = ['name' => 'Beispieltext', 'address' => 'Beispieltext', 'hours' => 'Beispieltext'];
        $look(['receipt_sent_at' => now(), 'delivery_days' => '3-5', 'gift_message' => 'Beispieltext', 'discount_name' => 'Beispieltext', 'discount_minor' => 100, 'wrap_minor' => 200, 'points_used' => 10, 'points_minor' => 100, 'delivery_method' => 'Beispieltext']);
        $look(['pickup' => $place]);
        $line->update(['owed' => 1, 'later_note' => 'Beispieltext']);
        $look();
        $line->update(['owed' => 2]);
        $look();
        $line->update(['owed' => 0]);
        $parcel = app(Parcels::class)->pack($order->refresh(), [$line->id => 1], ['carrier' => 'other', 'carrier_name' => 'Beispieltext', 'tracking' => 'Beispieltext'], null, true, (string) Str::uuid())[0];
        foreach ([$place, null] as $where) {
            foreach ([Shipment::PACKING, Shipment::SENT, Shipment::DELIVERED, Shipment::UNDELIVERABLE, Shipment::RETURNED, Shipment::LOST, Shipment::DAMAGED, Shipment::CANCELLED] as $status) {
                $parcel->update(['status' => $status, 'delivered_at' => now(), 'tracking_url' => 'https://example.com/track']);
                $look(['pickup' => $where, 'sent_at' => null]);
                $look(['sent_at' => now()]);
            }
        }
        $refund = ShopRefund::query()->forceCreate(['uuid' => ShopReturn::newUuid(), 'order_id' => $order->id, 'attempt_id' => PaymentAttempt::query()->where('order_id', $order->id)->firstOrFail()->id, 'amount_minor' => 400, 'currency' => 'USD', 'state' => ShopRefund::DONE, 'reason' => 'return']);
        foreach (array_keys(ShopRefund::STATES) as $state) {
            $refund->update(['state' => $state, 'done_at' => now()]);
            $look();
        }
        $look(['status' => ShopOrder::REFUNDED]);
        $look(['status' => ShopOrder::PENDING, 'paid_at' => null]);

        foreach (ShopDocument::KINDS as $kind => $name) {
            $seen += [$name => 1] + (isset(ShopDocument::NUMBERED[$kind]) ? [$name.' '.ShopDocument::NUMBERED[$kind].'-2026-00001' => 1] : []);
        }
        $this->assertContains('It came back to us.', array_keys($seen));
        $this->assertContains('This order was refunded', array_keys($seen));
        $this->allInGerman($seen);
    }

    /** @param  array<string, int>  $seen  by sentence */
    private function allInGerman(array $seen): void
    {
        $own = ['Beispieltext', 'Example Shop', '2 Example Road', 'Lagos', 'Example words of the buyer.', 'Ada Obi', '1 Example Street', 'Enugu', 'Nigeria'];
        $missing = array_values(array_filter(array_map(strval(...), array_keys($seen)), fn (string $one) => preg_match('/[a-z]{3}/i', str_replace($own, '', $one)) === 1 && $this->phrase('de', $one) === null));
        $this->assertSame([], $missing, count($missing).' sentences are not in public/assets/phrases/de.json');
    }
}
