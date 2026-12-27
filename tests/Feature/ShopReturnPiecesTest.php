<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\PaymentAttempt;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Models\ShopReturn;
use App\Models\User;
use App\Services\Shop\Payments\Refunds;
use App\Services\Shop\Returns\Returns;
use App\Services\Shop\Returns\Worth;
use App\Services\Shop\Shipping\Parcels;
use App\Services\Shop\Stock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\TakesReturns;
use Tests\TestCase;

/** Where every piece is and what was paid back, when parcels and returns cross each other. SIMULATION: no real money. */
class ShopReturnPiecesTest extends TestCase
{
    use RefreshDatabase, TakesReturns;

    private User $me;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        $this->rules();
        $this->me = $this->staff(Role::Owner);
    }

    public function test_the_buyers_other_piece_is_not_sold_when_a_parcel_does_not_arrive(): void
    {
        foreach ([[Shipment::RETURNED, false, 8], [Shipment::RETURNED, true, 9], [Shipment::LOST, false, 8]] as $n => [$how, $sell, $right]) {
            [$shirt, $order, $m] = $this->two(['slug' => 'a'.$n]);
            $parcel = $this->send($order, [$m => 1]);
            $return = $this->accepted($order, [$m => 1], true);
            $this->move($parcel, $how, $sell);
            $this->pay($return);
            $this->assertSame($right, $this->left($shirt), "$how: the other one waits for this buyer");
            $this->send($order, [$m => 1]);
            $this->assertSame([$right, []], [$this->left($shirt), $this->open($order)], $how);
        }
    }

    public function test_nobody_else_buys_the_last_piece_that_waits_for_a_buyer(): void
    {
        [$shirt, $order, $m] = $this->two(['options' => ['M' => 2, 'L' => 0]]);
        $parcel = $this->send($order, [$m => 1]);
        $return = $this->accepted($order, [$m => 1], true);
        $this->move($parcel, Shipment::RETURNED);
        $this->pay($return);
        $eve = $this->bought($shirt, ['M' => 1], ['email' => 'eve@example.com']);
        $this->assertSame(1, $eve->items()->sole()->owed);
    }

    public function test_a_piece_that_is_not_there_yet_still_waits_for_new_stock(): void
    {
        foreach ([Shipment::RETURNED, Shipment::LOST] as $how) {
            [$shirt, $order, $m] = $this->two(['slug' => $how, 'options' => ['M' => 1, 'L' => 0]]);
            $parcel = $this->send($order, [$m => 1]);
            $return = $this->accepted($order, [$m => 1], true);
            $this->move($parcel, $how);
            $this->pay($return);
            $this->assertSame(1, $order->items()->sole()->owed, $how);
            $this->arrive($shirt, 5);
            $this->send($order, [$m => 1]);
            $this->assertSame([4, []], [$this->left($shirt), $this->open($order)], $how);
        }
    }

    public function test_a_piece_lying_aside_is_given_up_before_the_good_one(): void
    {
        [$shirt, $order, $m] = $this->two();
        $this->move($this->send($order, [$m => 1]), Shipment::RETURNED);
        $this->pay($this->accepted($order, [$m => 1], false));
        $this->assertSame(8, $this->left($shirt));
        $this->send($order, [$m => 1]);
        $this->assertSame([8, []], [$this->left($shirt), $this->open($order)]);
    }

    public function test_refusing_twice_gives_a_piece_back_once(): void
    {
        [$shirt, $order, $m] = $this->order(['M' => 3]);
        $this->move($this->send($order, [$m => 2]), Shipment::DELIVERED);
        $first = $this->looked($this->accepted($order, [$m => 1], true, 'faulty'), 0, 1);
        $this->refuse($first);
        $second = $this->looked($this->accepted($order, [$m => 1], true, 'faulty'), 1, 0);
        $this->pay($second);
        $this->returns()->object($first->refresh(), 'Look again.');
        $this->refuse($first);
        $this->assertSame([1, 1, 8], [$order->items()->sole()->came_back, Parcels::held($order->refresh())[$m], $this->left($shirt)]);
        app(Refunds::class)->byHand($order, PaymentAttempt::query()->sole(), null, $this->me, true);
        $this->assertLessThanOrEqual(10, $this->left($shirt));
    }

    public function test_an_objection_starts_the_check_again(): void
    {
        [, $order, $m] = $this->order(['M' => 3]);
        $this->move($this->send($order, [$m => 3]), Shipment::DELIVERED);
        $return = $this->looked($this->accepted($order, [$m => 2], true, 'faulty'), 0, 1, 1);
        $this->refuse($return);
        $this->returns()->object($return->refresh(), 'I sent both.');
        $this->returns()->approve($return->refresh(), false, null, $this->me);
        $this->pay($return);
        $this->assertSame(2000, $return->refresh()->refund_minor);
    }

    public function test_a_refused_damaged_piece_is_not_counted_as_ours(): void
    {
        [$shirt, $order, $m] = $this->order(['M' => 1]);
        $damaged = fn (): int => (int) ProductVariant::query()->where('product_id', $shirt->id)->where('option', 'M')->value('damaged');
        $this->move($this->send($order, [$m => 1]), Shipment::DELIVERED);
        $return = $this->looked($this->accepted($order, [$m => 1], true, 'faulty'), 0, 1);
        $this->assertSame(1, $damaged());
        $this->refuse($return);
        $this->assertSame([0, 1], [$damaged(), $shirt->movements()->where('reason', 'refused_back')->count()]);
        $this->returns()->object($return->refresh(), 'Look again.');
        $this->returns()->approve($return->refresh(), true, null, $this->me);
        $this->looked($return, 0, 1);
        $this->assertSame([1, 9], [$damaged(), $this->left($shirt)]);
    }

    public function test_a_parcel_whose_pieces_came_back_in_a_return_did_arrive(): void
    {
        foreach ([Shipment::RETURNED, Shipment::DAMAGED] as $how) {
            [$shirt, $order, $m] = $this->two(['slug' => $how]);
            $parcel = $this->send($order, [$m => 2]);
            $this->move($parcel, Shipment::DELIVERED);
            $this->pay($this->looked($this->accepted($order, [$m => 2], true, 'damaged'), 0, 2));
            $this->signIn($this->me)->from(route('admin.shop.order', $order))->followingRedirects()->post(route('admin.shop.parcel.status', $parcel), ['status' => $how, 'put_back' => '1'])
                ->assertOk()->assertSee('Pieces of this parcel came back in a return already, so it arrived. Write down what is wrong with them on the return.');
            $this->assertSame([Shipment::DELIVERED, [], 8], [$parcel->refresh()->status, $this->open($order), $this->left($shirt)], $how);
        }
    }

    public function test_own_designs_are_counted_once_and_never_sold(): void
    {
        [$shirt, $order, $m] = $this->order(['M' => 4]);
        $this->ownDesign($order);
        $lost = $this->send($order, [$m => 2]);
        $first = $this->accepted($order, [$m => 2], false, 'missing');
        $this->move($lost, Shipment::LOST);
        $this->pay($first);
        $this->move($this->send($order, [$m => 1]), Shipment::DELIVERED);
        $second = $this->looked($this->accepted($order, [$m => 1], true, 'faulty'), 0, 1);
        $this->pay($second);
        $this->assertSame([1, 0], [$order->items()->sole()->came_back, Parcels::held($order->refresh())[$m]]);
        $this->pay($this->accepted($order, [$m => 1], false, 'faulty'));
        $this->assertSame([[], 6], [$this->open($order), $this->left($shirt)]);
        // One was not there yet and is not wanted any more: the stock that comes is not touched for it.
        [$shirt, $order, $m] = $this->two(['slug' => 'later', 'options' => ['M' => 1, 'L' => 0]]);
        $this->ownDesign($order);
        $this->accepted($order, [$m => 1], false);
        $this->arrive($shirt, 5);
        $this->move($this->send($order, [$m => 1]), Shipment::LOST);
        $this->send($order, [$m => 1]);
        $this->assertSame([4, []], [$this->left($shirt), $this->open($order)]);
    }

    public function test_money_of_an_earlier_request_counts_once(): void
    {
        [, $order, $m, $l] = $this->order(['M' => 1, 'L' => 1]);
        $this->move($this->send($order, [$m => 1, $l => 1]), Shipment::DELIVERED);
        $this->takenBackAfter500($order, [$m => 1, $l => 1]);
        $this->pay($this->looked($this->accepted($order, [$m => 1], true), 1, 0));
        $this->pay($this->looked($this->accepted($order, [$l => 1], true), 1, 0));
        $this->assertSame(2000, $this->given($order));

        [, $order, $m, $l] = $this->order(['M' => 2, 'L' => 1], ['slug' => 'second']);
        $this->move($this->send($order, [$m => 2, $l => 1]), Shipment::DELIVERED);
        $this->takenBackAfter500($order, [$l => 1]);
        $this->pay($this->looked($this->accepted($order, [$m => 1, $l => 1], true), 1, 0));
        $this->assertSame(2000, $this->given($order));
        $this->takenBackAfter500($order, [$m => 1]);
        $this->pay($this->looked($this->accepted($order, [$m => 1], true), 1, 0));
        $this->assertSame(3000, $this->given($order));
    }

    public function test_a_lost_parcel_that_arrives_after_all_can_be_written_down(): void
    {
        // Nothing was given for it yet: somebody decides again.
        foreach (['missing' => false, 'mind' => true] as $why => $sendBack) {
            [$shirt, $order, $m] = $this->two(['slug' => $why]);
            $parcel = $this->send($order, [$m => 2]);
            $return = $this->accepted($order, [$m => $why === 'missing' ? 1 : 2], $sendBack, $why);
            $this->move($parcel, Shipment::LOST);
            $this->assertGreaterThan(0, $return->items()->sole()->stopped);
            $this->move($parcel, Shipment::DELIVERED);
            $this->assertSame([Shipment::DELIVERED, [], 0, ShopReturn::ASKED, 2, 8], [$parcel->refresh()->status, $this->open($order), $return->items()->sole()->stopped, $return->refresh()->status, Parcels::held($order->refresh())[$m], $this->left($shirt)], $why);
            $this->refuse($return);
        }
        // It was paid back, and the other one still waited here: the buyer has the one they paid for, so the other is free.
        [$shirt, $order, $m] = $this->two(['slug' => 'paid']);
        $parcel = $this->send($order, [$m => 1]);
        $return = $this->accepted($order, [$m => 1], false, 'missing');
        $this->move($parcel, Shipment::LOST);
        $this->pay($return);
        $this->move($parcel, Shipment::DELIVERED);
        $this->assertSame([ShopReturn::DONE, 1, [], 9], [$return->refresh()->status, $return->items()->sole()->stopped, $this->open($order), $this->left($shirt)]);
        // The same when the others in the request were looked at: what was paid stays paid.
        [, $order, $m] = $this->order(['M' => 3], ['slug' => 'looked']);
        $lost = $this->send($order, [$m => 1]);
        $this->move($this->send($order, [$m => 1]), Shipment::DELIVERED);
        $this->move($lost, Shipment::LOST);
        $return = $this->looked($this->accepted($order, [$m => 3], true), 1, 0);
        $this->pay($return);
        $this->move($lost, Shipment::DELIVERED);
        $this->assertSame([3, 3000, []], [$return->items()->sole()->counts(), $return->refresh()->refund_minor, $this->open($order)]);
        // Accepted only after it was lost: the other piece was kept for the buyer, and is free when the lost one arrives.
        [$shirt, $order, $m] = $this->two(['slug' => 'after']);
        $parcel = $this->send($order, [$m => 1]);
        $this->move($parcel, Shipment::LOST);
        $this->pay($this->accepted($order, [$m => 1], false));
        $this->assertSame([8, [$m => 1]], [$this->left($shirt), $this->open($order)]);
        $this->move($parcel, Shipment::DELIVERED);
        $this->assertSame([9, []], [$this->left($shirt), $this->open($order)]);
    }

    public function test_a_lost_parcel_that_comes_back_keeps_the_stock_right(): void
    {
        foreach ([[Shipment::LOST, true, 9], [Shipment::LOST, false, 8], [Shipment::DAMAGED, false, 8]] as $n => [$how, $sell, $right]) {
            [$shirt, $order, $m] = $this->two(['slug' => 'b'.$n]);
            $parcel = $this->send($order, [$m => 1]);
            $return = $this->accepted($order, [$m => 1], false, 'missing');
            $this->move($parcel, $how);
            $this->pay($return);
            $this->move($parcel, Shipment::RETURNED, $sell);
            $this->assertSame($right, $this->left($shirt), $how);
            $this->send($order, [$m => 1]);
            $this->assertSame([$right, []], [$this->left($shirt), $this->open($order)], $how);
        }
    }

    public function test_a_found_parcel_counts_for_a_return_that_waits_for_a_new_decision(): void
    {
        [$shirt, $order, $m] = $this->two();
        $parcels = [$this->send($order, [$m => 1]), $this->send($order, [$m => 1])];
        $return = $this->accepted($order, [$m => 2], false, 'missing');
        foreach ([Shipment::LOST, Shipment::DELIVERED] as $how) {
            $this->move($parcels[0], $how);
            $this->move($parcels[1], $how);
        }
        $this->assertSame([ShopReturn::ASKED, 0, 0], [$return->refresh()->status, $return->items()->sole()->stopped, $order->items()->sole()->stopped]);
        $this->assertTrue($this->returns()->approve($return, true, null, $this->me));
        $this->pay($this->looked($return, 2, 0));
        $this->assertSame([10, 0], [$this->left($shirt), Parcels::held($order->refresh())[$m]]);

        // A part went back before, then they withdrew, and then it arrived.
        [$shirt, $order, $m] = $this->order(['M' => 1], ['slug' => 'part']);
        $parcel = $this->send($order, [$m => 1]);
        $return = $this->accepted($order, [$m => 1], false, 'missing');
        $this->move($parcel, Shipment::LOST);
        $this->pay($return, 200);
        $this->assertTrue($this->returns()->withdrawInstead($return->refresh()));
        $this->move($parcel, Shipment::DELIVERED);
        $this->assertTrue($this->returns()->approve($return->refresh(), true, null, $this->me));
        $this->pay($this->looked($return, 1, 0));
        $this->assertSame([10, 1000], [$this->left($shirt), $this->given($order)]);
    }

    public function test_nothing_has_to_come_back_when_nothing_can(): void
    {
        // Its own piece was never sent; the buyer has the other one.
        [, $order, $m] = $this->two();
        $return = $this->accepted($order, [$m => 1], false);
        $this->pay($return, 200);
        $this->move($this->send($order, [$m => 1]), Shipment::DELIVERED);
        $this->assertTrue($this->returns()->withdrawInstead($return->refresh()));
        $this->assertThrows(fn () => $this->returns()->approve($return->refresh(), true, null, $this->me), ValidationException::class, 'None of these pieces');
        $this->assertTrue($this->returns()->approve($return->refresh(), false, null, $this->me));
        $this->pay($return);
        $this->assertSame(1000, $this->given($order));

        // Marked as arrived, but the parcel came back from the door.
        [, $order, $m] = $this->order(['M' => 1], ['slug' => 'door']);
        $parcel = $this->send($order, [$m => 1]);
        $return = $this->accepted($order, [$m => 1], true);
        $this->assertTrue($this->returns()->received($return, $this->me));
        $this->move($parcel, Shipment::RETURNED);
        $this->assertSame([ShopReturn::APPROVED, false, null], [$return->refresh()->status, $return->send_back, $return->received_at]);
        $this->pay($return, 200);
        $this->assertTrue($this->returns()->withdrawInstead($return->refresh()));
        $this->assertSame([ShopReturn::ASKED, null], [$return->refresh()->status, $return->send_back]);
        $this->assertTrue($this->returns()->approve($return, false, null, $this->me));
        $this->pay($return);
        $this->assertSame(1000, $this->given($order));
    }

    public function test_a_worn_piece_that_arrived_is_not_with_the_buyer(): void
    {
        [$shirt, $order, $m] = $this->two();
        $this->move($this->send($order, [$m => 2]), Shipment::DELIVERED);
        $this->pay($this->looked($this->accepted($order, [$m => 1], true), 0, 0));
        $this->pay($this->looked($this->accepted($order, [$m => 1], true), 1, 0));
        $this->assertSame([9, 0], [$this->left($shirt), Parcels::held($order->refresh())[$m]]);
    }

    public function test_a_count_of_the_shelf_knows_the_piece_that_waits(): void
    {
        [$shirt, $order, $m] = $this->two();
        $parcel = $this->send($order, [$m => 1]);
        $this->assertSame(['M' => 1], Stock::waiting([$shirt->id])[$shirt->id]);
        $this->accepted($order, [$m => 1], false, 'missing');
        $this->move($parcel, Shipment::LOST);
        $this->assertSame(['M' => 1], Stock::waiting([$shirt->id])[$shirt->id]);
        $this->accepted($order, [$m => 1], false);
        $this->assertSame([[], 9], [Stock::waiting([$shirt->id])[$shirt->id] ?? [], $this->left($shirt)]);
    }

    public function test_the_shelf_can_be_counted_after_a_piece_went_out_twice_and_came_back_twice(): void
    {
        // The other size keeps the order open, so its lines are counted.
        [$shirt, $order, $m] = $this->order(['M' => 1, 'L' => 1]);
        $first = $this->send($order, [$m => 1]);
        $this->move($first, Shipment::LOST);
        $this->move($this->send($order, [$m => 1]), Shipment::RETURNED);
        // The one that lies aside is not needed any more; then the lost one arrives, and comes back too.
        $this->accepted($order, [$m => 1], false, 'missing');
        $this->move($first, Shipment::DELIVERED);
        $this->move($first, Shipment::RETURNED);
        $this->assertTrue($this->returns()->approve(ShopReturn::query()->sole(), false, null, $this->me));
        $line = $order->items()->findOrFail($m);
        $this->assertSame([2, 0], [$line->kept_out + $line->put_back, $this->open($order)[$m] ?? 0]);
        $this->assertSame(['L' => 1], Stock::waiting([$shirt->id])[$shirt->id] ?? []);
    }

    public function test_a_refund_that_got_a_no_is_forgotten_when_new_pieces_go(): void
    {
        Setting::put('shop.switch.refunds', true);
        [, $order, $m] = $this->order(['M' => 1]);
        $this->move($this->send($order, [$m => 1]), Shipment::DELIVERED);
        $return = $this->looked($this->accepted($order, [$m => 1], true, 'faulty'), 0, 1);
        $this->pay($return);
        app(Refunds::class)->decline(ShopRefund::query()->sole(), $this->me);
        $this->assertTrue($this->returns()->replace($return->refresh(), [], $this->me));
        $this->assertSame([null, null, 0], [$return->refresh()->refund_key, $return->refund_minor, $order->returns()->waiting()->count()]);
    }

    public function test_own_designs_are_never_put_on_sale_whatever_somebody_ticks(): void
    {
        [$shirt, $order, $m] = $this->two();
        $this->withOwnDesign($order->items());
        $this->move($this->send($order, [$m => 1]), Shipment::RETURNED, true);
        $this->assertSame(8, $this->left($shirt));
        app(Refunds::class)->byHand($order, PaymentAttempt::query()->sole(), null, $this->me, true);
        $this->assertSame(8, $this->left($shirt));
    }

    public function test_a_whole_refund_leaves_the_pieces_that_are_on_their_way_back_to_their_return(): void
    {
        $damaged = fn (Product $shirt): int => (int) ProductVariant::query()->where('product_id', $shirt->id)->where('option', 'M')->value('damaged');
        // Accepted before the refund: it is counted when it arrives.
        [$shirt, $order, $m] = $this->order(['M' => 1]);
        $this->move($this->send($order, [$m => 1]), Shipment::DELIVERED);
        $return = $this->accepted($order, [$m => 1], true, 'faulty');
        $this->whole($order);
        $this->assertSame(9, $this->left($shirt));
        $this->looked($return, 0, 1);
        $this->assertSame([9, 1], [$this->left($shirt), $damaged($shirt)]);
        $this->refuse($return);
        $this->assertSame([9, 0], [$this->left($shirt), $damaged($shirt)]);
        // Accepted after it: somebody said that it is here and can be sold, and now sees that it cannot.
        [$shirt, $order, $m] = $this->two(['slug' => 'after']);
        $this->move($this->send($order, [$m => 2]), Shipment::DELIVERED);
        $this->travel(1)->minutes();
        $return = $this->returns()->ask($order->refresh(), [$m => 2], [], ['reason' => 'faulty', 'wish' => 'money'], [], (string) Str::uuid());
        $this->whole($order);
        $this->assertSame(10, $this->left($shirt));
        $this->assertTrue($this->returns()->approve($return, true, null, $this->me));
        $this->looked($return, 1, 1);
        $this->assertSame([9, 1], [$this->left($shirt), $damaged($shirt)]);
    }

    public function test_a_lost_parcel_that_arrives_after_a_refund_got_a_no_is_decided_again(): void
    {
        Setting::put('shop.switch.refunds', true);
        [$shirt, $order, $m] = $this->order(['M' => 1]);
        $parcel = $this->send($order, [$m => 1]);
        $return = $this->accepted($order, [$m => 1], false, 'missing');
        $this->move($parcel, Shipment::LOST);
        $this->pay($return);
        app(Refunds::class)->decline(ShopRefund::query()->sole(), $this->me);
        $this->move($parcel, Shipment::DELIVERED);
        $this->assertSame([ShopReturn::ASKED, null, null, 0], [$return->refresh()->status, $return->refund_key, $return->closed_at, $return->items()->sole()->stopped]);
        $this->refuse($return);
        $this->assertSame(9, $this->left($shirt));
    }

    public function test_the_rest_of_the_delivery_can_go_back_later(): void
    {
        [, $order, $m] = $this->order(['M' => 1]);
        $this->move($this->send($order, [$m => 1]), Shipment::DELIVERED);
        $return = $this->accepted($order, [$m => 1], false, 'faulty');
        $this->assertTrue($this->returns()->giveBack($return, 150, true, 'Example', $this->me));
        $this->assertTrue($this->returns()->withdrawInstead($return->refresh()));
        $this->assertTrue($this->returns()->approve($return->refresh(), false, null, $this->me));
        $this->assertSame(1350, Worth::of($return->refresh())->suggested(true));
        $this->assertTrue($this->returns()->giveBack($return, null, true, null, $this->me));
        $this->assertSame(1500, $this->given($order));
    }

    public function test_a_piece_another_return_waits_for_is_not_put_on_sale_by_this_one(): void
    {
        foreach ([[0, 1, 8, 9], [1, 0, 9, 10]] as $n => [$good, $bad, $right, $end]) {
            [$shirt, $order, $m] = $this->two(['slug' => 'e'.$n]);
            $this->move($this->send($order, [$m => 2]), Shipment::DELIVERED);
            $first = $this->accepted($order, [$m => 1], true, 'faulty');
            $second = $this->askFor($order, [$m => 1]);
            $this->whole($order);
            $this->assertSame(9, $this->left($shirt), 'the first one is looked at when it is here');
            $this->assertTrue($this->returns()->approve($second, true, null, $this->me));
            $this->looked($second, $good, $bad);
            $this->assertSame($right, $this->left($shirt), 'the first one is still with the buyer');
            $this->looked($first, 1, 0);
            $this->assertSame($end, $this->left($shirt));
        }
        // The first one is closed and never comes: the other one still counts once.
        [$shirt, $order, $m] = $this->two(['slug' => 'never']);
        $this->move($this->send($order, [$m => 2]), Shipment::DELIVERED);
        $first = $this->accepted($order, [$m => 1], true, 'faulty');
        $second = $this->askFor($order, [$m => 1]);
        $this->whole($order);
        $this->assertTrue($this->returns()->close($first->refresh(), 'Example', $this->me));
        $this->assertTrue($this->returns()->approve($second, true, null, $this->me));
        $this->looked($second, 1, 0);
        $this->assertSame(9, $this->left($shirt));
    }

    public function test_what_a_refund_put_back_too_early_is_taken_off_when_it_does_not_come(): void
    {
        foreach ([[Shipment::LOST, 9], [Shipment::DAMAGED, 9], [Shipment::RETURNED, 9]] as $n => [$how, $right]) {
            [$shirt, $order, $m] = $this->order(['M' => 1], ['slug' => 'g'.$n]);
            $parcel = $this->send($order, [$m => 1]);
            $this->whole($order);
            $this->assertSame(10, $this->left($shirt), 'somebody said it is here');
            $this->move($parcel, $how);
            $this->assertSame($right, $this->left($shirt), "$how, and it cannot be sold");
            if ($how === Shipment::LOST) {
                $this->move($parcel, Shipment::RETURNED, true);
                $this->assertSame(10, $this->left($shirt), 'it turned up');
            }
        }
        // Two parcels of the same piece, because the first one was lost: both come back later, and neither can be sold.
        [$shirt, $order, $m] = $this->order(['M' => 1], ['slug' => 'both']);
        $lost = $this->send($order, [$m => 1]);
        $this->move($lost, Shipment::LOST);
        $second = $this->send($order, [$m => 1]);
        $this->whole($order);
        $this->assertSame(9, $this->left($shirt), 'two left, and one is said to be here');
        $this->move($lost, Shipment::RETURNED);
        $this->move($second, Shipment::RETURNED);
        $this->assertSame(8, $this->left($shirt), 'none of the two can be sold');
        [$shirt, $order, $m] = $this->order(['M' => 1], ['slug' => 'good']);
        $parcel = $this->send($order, [$m => 1]);
        $this->whole($order);
        $this->move($parcel, Shipment::RETURNED, true);
        $this->assertSame(10, $this->left($shirt), 'it is here and good, and counts once');
    }

    public function test_a_parcel_from_the_door_does_not_sell_the_piece_a_return_waits_for(): void
    {
        [$shirt, $order, $m] = $this->two();
        $this->move($this->send($order, [$m => 1]), Shipment::DELIVERED);
        $return = $this->accepted($order, [$m => 1], true, 'faulty');
        $parcel = $this->send($order, [$m => 1]);
        $this->whole($order);
        $this->move($parcel, Shipment::RETURNED, true);
        $this->assertSame(9, $this->left($shirt), 'the refund put it back already');
        $this->looked($return, 1, 0);
        $this->assertSame(10, $this->left($shirt));
    }

    public function test_pieces_from_the_door_wait_on_the_shelf_again(): void
    {
        [$shirt, $order, $m] = $this->two();
        $this->move($this->send($order, [$m => 2]), Shipment::RETURNED);
        $this->assertSame(['M' => 2], Stock::waiting([$shirt->id])[$shirt->id] ?? []);
        $book = app(\App\Services\Shop\StockBook::class);
        $count = \App\Models\Stocktake::query()->create(['place_id' => null, 'place_name' => 'Main', 'user_id' => $this->me->id]);
        $book->count($count, [$shirt->id.'|M' => 10]);
        $book->finish($count, $this->me);
        $this->assertSame(8, $this->left($shirt), 'two of the ten are for this buyer');
        $this->send($order, [$m => 2]);
        $this->assertSame([8, []], [$this->left($shirt), Stock::waiting([$shirt->id])[$shirt->id] ?? []]);
        // One was lost and sent again, and then it came back: nobody waits for it.
        [$extra, $order, $m] = $this->order(['M' => 1], ['slug' => 'extra']);
        $lost = $this->send($order, [$m => 1]);
        $this->move($lost, Shipment::LOST);
        $this->send($order, [$m => 1]);
        $this->move($lost, Shipment::RETURNED);
        $this->assertSame([], Stock::waiting([$extra->id])[$extra->id] ?? []);
        // Those that can be sold are in the number already.
        [$other, $order, $m] = $this->two(['slug' => 'sold']);
        $this->move($this->send($order, [$m => 2]), Shipment::RETURNED, true);
        $this->assertSame([10, []], [$this->left($other), Stock::waiting([$other->id])[$other->id] ?? []]);
    }

    public function test_a_parcel_found_before_the_no_to_a_refund_counts_as_one_found_after_it(): void
    {
        Setting::put('shop.switch.refunds', true);
        foreach ([true, false] as $foundFirst) {
            [, $order, $m] = $this->order(['M' => 3], ['slug' => 'three'.(int) $foundFirst]);
            $lost = $this->send($order, [$m => 1]);
            $this->move($this->send($order, [$m => 1]), Shipment::DELIVERED);
            $this->move($lost, Shipment::LOST);
            $return = $this->looked($this->accepted($order, [$m => 3], true), 1, 0);
            $this->pay($return);
            $foundFirst ? $this->move($lost, Shipment::DELIVERED) : null;
            $this->no($order);
            $foundFirst ?: $this->move($lost, Shipment::DELIVERED);
            $this->assertSame([2000, 0], [Worth::of($return->refresh())->suggested(false), (int) $return->items()->sole()->found], 'the buyer has the one that was found');

            [, $order, $m] = $this->order(['M' => 1], ['slug' => 'one'.(int) $foundFirst]);
            $lost = $this->send($order, [$m => 1]);
            $return = $this->accepted($order, [$m => 1], true);
            $this->move($lost, Shipment::LOST);
            $this->pay($return);
            $foundFirst ? $this->move($lost, Shipment::DELIVERED) : null;
            $this->no($order);
            $foundFirst ?: $this->move($lost, Shipment::DELIVERED);
            $this->assertSame(ShopReturn::ASKED, $return->refresh()->status);
            $this->assertTrue($this->returns()->approve($return, true, null, $this->me), 'now they can send it back');
        }
    }

    public function test_a_found_piece_stays_paid_when_the_refund_goes(): void
    {
        Setting::put('shop.switch.refunds', true);
        [, $order, $m] = $this->two();
        $lost = $this->send($order, [$m => 1]);
        $return = $this->accepted($order, [$m => 1], true);
        $this->move($lost, Shipment::LOST);
        $this->pay($return);
        $this->move($lost, Shipment::DELIVERED);
        ShopRefund::query()->sole()->update(['state' => ShopRefund::DONE, 'done_at' => now()]);
        $this->assertSame([ShopReturn::DONE, 1000], [$return->refresh()->status, $this->given($order)]);
        $this->assertNull($return->items()->sole()->missing);
    }

    public function test_a_refund_that_turns_out_to_have_gone_is_not_paid_twice(): void
    {
        Setting::put('shop.switch.refunds', true);
        foreach (['new pieces', 'money'] as $n => $then) {
            [, $order, $m] = $this->two(['slug' => 't'.$n]);
            $this->move($this->send($order, [$m => 2]), Shipment::DELIVERED);
            $return = $this->looked($this->accepted($order, [$m => 1], true, 'faulty'), 0, 1);
            $this->pay($return);
            $refund = ShopRefund::query()->where('order_id', $order->id)->sole();
            $refund->update(['state' => ShopRefund::FAILED, 'problem' => 'not_there', 'sent_at' => now()]);
            $n === 0 ? $this->assertTrue($this->returns()->replace($return->refresh(), [], $this->me)) : $this->pay($return);
            $this->assertSame(0, $return->refresh()->earlier(), 'as far as we know, nothing went');
            $refund->update(['state' => ShopRefund::DONE, 'problem' => null, 'done_at' => now()]);
            $this->assertSame(1000, $return->refresh()->earlier());
            if ($n === 0) {
                $new = $return->newOrder;
                $line = $new->items()->sole()->id;
                $this->move($this->send($new, [$line => 1]), Shipment::DELIVERED);
                $again = $this->looked($this->accepted($new, [$line => 1], true, 'faulty'), 0, 1);
                $this->assertSame(0, Worth::of($again)->suggested(false), 'the money for this piece is back');
            }
        }
        // Somebody said no, so no money can have gone: nothing is kept.
        [, $order, $m] = $this->two(['slug' => 'no']);
        $this->move($this->send($order, [$m => 2]), Shipment::DELIVERED);
        $return = $this->looked($this->accepted($order, [$m => 1], true, 'faulty'), 0, 1);
        $this->pay($return);
        $this->no($order);
        $this->assertTrue($this->returns()->replace($return->refresh(), [], $this->me));
        $this->assertSame([null, null], [$return->refresh()->refund_key, $return->earlier_refunds]);
    }

    public function test_a_return_says_what_really_went_back(): void
    {
        Setting::put('shop.switch.refunds', true);
        [, $order, $m] = $this->two();
        $this->move($this->send($order, [$m => 2]), Shipment::DELIVERED);
        $return = $this->looked($this->accepted($order, [$m => 1], true, 'faulty'), 0, 1);
        $this->pay($return);
        $refund = ShopRefund::query()->sole();
        $refund->update(['state' => ShopRefund::SENT, 'problem' => 'amount', 'sent_at' => now()]);
        app(Refunds::class)->closeByHand($refund, true, 400, $this->me);
        $this->assertSame([ShopReturn::INSPECTED, 400, 600, true], [$return->refresh()->status, $return->earlier(), Worth::of($return)->suggested(false), $return->canBecomeWithdrawal()]);
        $this->assertTrue($return->events()->where('event', 'other_amount')->exists(), 'the office sees why');
    }

    public function test_a_found_piece_belongs_to_the_refund_that_waited_then(): void
    {
        Setting::put('shop.switch.refunds', true);
        [, $order, $m] = $this->order(['M' => 1]);
        $parcel = $this->send($order, [$m => 1]);
        $return = $this->accepted($order, [$m => 1], false, 'missing');
        $this->move($parcel, Shipment::LOST);
        $this->pay($return, 200);
        $this->move($parcel, Shipment::DELIVERED);
        $this->ends($order, true);
        $this->assertTrue($this->returns()->withdrawInstead($return->refresh()));
        $this->assertTrue($this->returns()->approve($return, true, null, $this->me));
        $this->looked($return, 1, 0);
        $this->pay($return);
        $this->no($order);
        $this->assertSame(800, Worth::of($return->refresh())->suggested(false), 'they sent it back, and 200 went before');

        // They withdraw while the refund waits, and it gets a no only when the piece is here.
        [, $order, $m] = $this->order(['M' => 1], ['slug' => 'waits']);
        $parcel = $this->send($order, [$m => 1]);
        $return = $this->accepted($order, [$m => 1], false, 'missing');
        $this->move($parcel, Shipment::LOST);
        $this->pay($return, 200);
        $this->move($parcel, Shipment::DELIVERED);
        $this->assertTrue($this->returns()->withdrawInstead($return->refresh()));
        $this->assertTrue($this->returns()->approve($return, true, null, $this->me));
        $this->looked($return, 1, 0);
        $this->no($order);
        $this->assertSame([ShopReturn::INSPECTED, 1000], [$return->refresh()->status, Worth::of($return)->suggested(false)]);
    }

    public function test_every_refund_that_went_after_all_counts(): void
    {
        Setting::put('shop.switch.refunds', true);
        // The return was closed meanwhile.
        [, $order, $m] = $this->two();
        $this->move($this->send($order, [$m => 2]), Shipment::DELIVERED);
        $return = $this->looked($this->accepted($order, [$m => 1], true, 'faulty'), 0, 1);
        $this->pay($return);
        $first = $this->ends($order, false);
        $this->assertTrue($this->returns()->close($return->refresh(), 'Example', $this->me));
        $this->late($first);
        // As with every return that is paid: all of it is back, so nothing is left to withdraw from or to pay.
        $this->assertSame([$first->uuid, 1000, 0], [$return->refresh()->refund_key, $return->refund_minor, Worth::open($return)]);
        $this->assertFalse($this->returns()->withdrawInstead($return));
        $this->assertFalse($this->returns()->giveBack($return->refresh(), null, false, null, $this->me));
        $this->assertSame(1000, $this->given($order));

        // Two refunds that seemed to have failed, one that went, and then a withdrawal.
        [, $order, $m] = $this->two(['slug' => 'three']);
        $this->move($this->send($order, [$m => 2]), Shipment::DELIVERED);
        $return = $this->looked($this->accepted($order, [$m => 1], true, 'faulty'), 0, 1);
        $late = [];
        foreach ([200, 100] as $amount) {
            $this->pay($return, $amount);
            $late[] = $this->ends($order, false);
        }
        $this->pay($return, 300);
        $this->ends($order, true);
        array_map($this->late(...), $late);
        $this->assertSame(400, Worth::open($return->refresh()));
        $this->assertTrue($this->returns()->withdrawInstead($return));
        $this->assertSame([600, 400], [$return->refresh()->earlier(), Worth::of($return)->suggested(false)]);
        $this->pay($return);
        $this->assertSame(1000, $this->given($order));
    }

    public function test_when_less_went_than_we_decided_somebody_decides_about_the_rest(): void
    {
        Setting::put('shop.switch.refunds', true);
        [, $order, $m] = $this->two();
        $this->move($this->send($order, [$m => 2]), Shipment::DELIVERED);
        $return = $this->returns()->ask($order->refresh(), [$m => 1], [], ['reason' => 'withdraw', 'wish' => 'money'], [], (string) Str::uuid(), ShopReturn::WITHDRAWAL);
        $this->assertTrue($this->returns()->approve($return, true, null, $this->me));
        $this->looked($return, 1, 0);
        $this->pay($return);
        $this->ends($order, true, 400);
        $this->assertTrue(ShopReturn::query()->waiting()->whereKey($return->id)->exists(), 'it is on the list');
        $this->assertSame([ShopReturn::INSPECTED, 600], [$return->refresh()->status, Worth::of($return)->suggested(false)]);
        $this->pay($return);
        $this->ends($order, true);
        $this->assertSame([ShopReturn::DONE, 1000, false], [$return->refresh()->status, $this->given($order), ShopReturn::query()->waiting()->exists()]);
        // Two refunds, and every page says what it is in all.
        $this->signIn($this->me)->get(route('admin.shop.returns.show', $return))->assertOk()->assertSee('$4 went back before, so it is $10 in all.');
        $this->get(route('shop.return.show', [$order->uuid, $return->uuid]))->assertOk()->assertSee('We gave you $6 back.')->assertSee('You got $4 back before, so it is $10 in all.');
    }

    public function test_a_paid_piece_that_was_found_and_came_back_is_not_sent_again(): void
    {
        [, $order, $m] = $this->two();
        $lost = $this->send($order, [$m => 1]);
        $this->move($this->send($order, [$m => 1]), Shipment::DELIVERED);
        $this->move($lost, Shipment::LOST);
        $this->pay($this->looked($this->accepted($order, [$m => 2], true), 1, 0));
        $this->move($lost, Shipment::DELIVERED);
        $this->move($lost, Shipment::RETURNED);
        $this->assertSame([2000, []], [$this->given($order), $this->open($order)]);

        // One was not in the buyer's parcel, so it was not paid: when that one comes back from the door, it is sent again.
        [, $order, $m] = $this->two(['slug' => 'unpaid']);
        $first = $this->send($order, [$m => 1]);
        $this->move($this->send($order, [$m => 1]), Shipment::DELIVERED);
        $this->pay($this->looked($this->accepted($order, [$m => 2], true), 1, 0, 1));
        $this->move($first, Shipment::RETURNED);
        $this->assertSame([1000, [$m => 1]], [$this->given($order), $this->open($order)]);
    }

    /** All money for the pieces went, but not all we decided, or it seemed to have failed first; then somebody closed the return. */
    public function test_a_closed_return_keeps_the_refund_that_paid_its_pieces(): void
    {
        Setting::put('shop.switch.refunds', true);
        foreach (['usual', 'less', 'late'] as $n => $how) {
            [, $order, $m] = $this->order(['M' => 1], ['slug' => 'c'.$n]);
            $parcel = $this->send($order, [$m => 1]);
            $return = $this->accepted($order, [$m => 1], false);
            $this->assertTrue($this->returns()->giveBack($return, null, $how === 'less', null, $this->me));
            $refund = $this->ends($order, $how !== 'late', $how === 'less' ? 1200 : null);
            if ($how !== 'usual') {
                $this->assertTrue($this->returns()->close($return->refresh(), 'Example', $this->me));
            }
            $how === 'late' ? $this->late($refund) : null;
            $this->assertSame([ShopReturn::DONE, $refund->uuid, $how === 'less' ? 1200 : 1000], [$return->refresh()->status, $return->refund_key, $return->refund_minor], $how);
            $this->move($parcel, Shipment::RETURNED);
            $this->assertSame([], $this->open($order), "$how: it is paid, so it is not sent again");
        }
    }

    public function test_a_piece_found_before_less_money_went_counts_as_one_found_after_it(): void
    {
        Setting::put('shop.switch.refunds', true);
        foreach ([true, false] as $n => $first) {
            [, $order, $m] = $this->two(['slug' => 'l'.$n]);
            $lost = $this->send($order, [$m => 1]);
            $this->move($this->send($order, [$m => 1]), Shipment::DELIVERED);
            $this->move($lost, Shipment::LOST);
            $return = $this->looked($this->accepted($order, [$m => 2], true), 1, 0);
            $this->pay($return);
            $first ? $this->move($lost, Shipment::DELIVERED) : null;
            $this->ends($order, true, 1000);
            $first ? null : $this->move($lost, Shipment::DELIVERED);
            $this->assertSame([ShopReturn::INSPECTED, 0, 1], [$return->refresh()->status, Worth::of($return)->suggested(false), (int) $return->items()->sole()->missing], 'the buyer has that piece');

            // Nobody looked yet.
            [, $order, $m] = $this->order(['M' => 1], ['slug' => 'n'.$n]);
            $lost = $this->send($order, [$m => 1]);
            $return = $this->accepted($order, [$m => 1], true);
            $this->move($lost, Shipment::LOST);
            $this->pay($return);
            $first ? $this->move($lost, Shipment::DELIVERED) : null;
            $this->ends($order, true, 400);
            $first ? null : $this->move($lost, Shipment::DELIVERED);
            $this->assertSame([ShopReturn::ASKED, null], [$return->refresh()->status, $return->send_back], 'whether it has to come back is asked once more');
        }
    }

    public function test_a_found_piece_is_not_paid_after_a_withdrawal(): void
    {
        Setting::put('shop.switch.refunds', true);
        foreach (['waits', 'went'] as $n => $when) {
            [, $order, $m] = $this->two(['slug' => 'w'.$n]);
            $lost = $this->send($order, [$m => 1]);
            $this->move($this->send($order, [$m => 1]), Shipment::DELIVERED);
            $this->move($lost, Shipment::LOST);
            $return = $this->looked($this->accepted($order, [$m => 2], true), 1, 0);
            $this->pay($return, 1000);
            $when === 'went' ? $this->ends($order, true) : null;
            $this->move($lost, Shipment::DELIVERED);
            $this->assertTrue($this->returns()->withdrawInstead($return->refresh()));
            $when === 'waits' ? $this->ends($order, true) : null;
            $this->assertSame(0, Worth::of($return->refresh())->suggested(false), "$when: the buyer has one piece and the money for the other");
            // That one comes back from the door: it is theirs, so it is sent again.
            $this->move($lost, Shipment::RETURNED);
            $this->assertSame([$m => 1], $this->open($order), $when);
        }
    }

    public function test_a_return_is_not_closed_while_its_refund_waits(): void
    {
        Setting::put('shop.switch.refunds', true);
        [, $order, $m] = $this->order(['M' => 1]);
        $this->move($this->send($order, [$m => 1]), Shipment::DELIVERED);
        $return = $this->looked($this->accepted($order, [$m => 1], true), 1, 0);
        $this->pay($return, 700);
        $this->assertTrue($this->returns()->withdrawInstead($return->refresh()));
        foreach (['close' => fn () => $this->returns()->close($return->refresh(), 'Example', $this->me), 'replace' => fn () => $this->returns()->replace($return->refresh(), [], $this->me)] as $what => $do) {
            try {
                $do();
                $this->fail($what);
            } catch (ValidationException $no) {
                $this->assertStringContainsString('not finished yet', $no->getMessage(), $what);
            }
        }
        $this->no($order);
        $this->assertTrue(ShopReturn::query()->waiting()->whereKey($return->id)->exists());
        $this->assertSame(1000, Worth::of($return->refresh())->suggested(false));
        $this->assertTrue($this->returns()->close($return, 'Example', $this->me));
    }

    /** The last piece brings the delivery up, and everybody reads what went, also after a smaller refund and a close. */
    public function test_a_closed_return_with_less_money_counts_and_says_how_much(): void
    {
        Setting::put('shop.switch.refunds', true);
        [, $order, $m] = $this->two();
        $this->move($this->send($order, [$m => 2]), Shipment::DELIVERED);
        $first = $this->looked($this->accepted($order, [$m => 1], true), 1, 0);
        $this->pay($first);
        $this->ends($order, true, 400);
        $said = fn () => Returns::exported($order->email_hash)[0]['given_back_in_smallest_unit'];
        $this->assertSame(400, $said(), 'also while the return is open again');
        $this->assertTrue($this->returns()->close($first->refresh(), 'Example', $this->me));
        $this->assertSame(400, $said());
        $this->signIn($this->me)->get(route('admin.shop.returns.show', $first))->assertOk()->assertSee('How it ended')->assertSee($first->refresh()->money());
        $this->get(route('shop.return.show', [$order->uuid, $first->uuid]))->assertOk()->assertSee('We gave you '.$first->money().' back.');
        $second = $this->looked($this->accepted($order, [$m => 1], true), 1, 0);
        $this->assertSame(500, Worth::of($second)->extras, 'nothing of the order is left with the buyer');
    }

    public function test_nothing_is_read_without_a_lock_before_the_products_are_locked(): void
    {
        [, $order, $m] = $this->two();
        $door = $this->send($order, [$m => 1]);
        $this->move($this->send($order, [$m => 1]), Shipment::DELIVERED);
        $return = $this->accepted($order, [$m => 1], true, 'faulty');
        $this->returns()->received($return, $this->me);
        $seen = [$return->items()->sole()->id => ['back' => 0, 'bad' => 1, 'missing' => 0, 'condition' => 'worn']];
        $sql = DB::connection();
        // SQLite knows no locks, so there they are only written down. MariaDB shows its real ones.
        if ($sql->getDriverName() === 'sqlite') {
            $sql->setQueryGrammar(new class($sql) extends \Illuminate\Database\Query\Grammars\SQLiteGrammar
            {
                protected function compileLock(\Illuminate\Database\Query\Builder $query, $value)
                {
                    return '/*for update*/';
                }
            });
        }
        $reads = [];
        DB::listen(function ($query) use (&$reads): void {
            $reads[] = str_replace('`', '"', $query->sql);
        });
        foreach (['inspect' => fn () => $this->returns()->inspect($return->refresh(), $seen, $this->me), 'door' => fn () => $this->move($door, Shipment::RETURNED), 'new pieces' => fn () => $this->returns()->replace($return->refresh(), [], $this->me), 'whole refund' => fn () => $this->whole($order)] as $what => $do) {
            $reads = [];
            $do();
            $locked = fn (string $table) => array_key_first(array_filter($reads, fn (string $q) => str_contains($q, 'from "'.$table.'"') && str_contains($q, 'for update')));
            $between = array_slice($reads, $locked('shop_orders'), $locked('products') - $locked('shop_orders'));
            $this->assertSame([], array_values(array_filter($between, fn (string $q) => str_starts_with($q, 'select') && ! str_contains($q, 'for update'))), $what);
        }
    }

    /** Somebody looked how the last refund ended. */
    private function ends(ShopOrder $order, bool $went, ?int $amount = null): ShopRefund
    {
        $refund = ShopRefund::query()->where('order_id', $order->id)->latest('id')->firstOrFail();
        $refund->update(['state' => ShopRefund::SENT, 'problem' => 'amount', 'sent_at' => now()]);
        app(Refunds::class)->closeByHand($refund, $went, $amount, $this->me);

        return $refund;
    }

    /** It seemed to have failed, and went after all. */
    private function late(ShopRefund $refund): void
    {
        (fn () => $this->done($refund))->call(app(Refunds::class));
    }

    private function askFor(ShopOrder $order, array $pieces): ShopReturn
    {
        $this->travel(1)->minutes();

        return $this->returns()->ask($order->refresh(), $pieces, [], ['reason' => 'mind', 'wish' => 'money'], [], (string) Str::uuid());
    }

    private function no(ShopOrder $order): void
    {
        app(Refunds::class)->decline(ShopRefund::query()->where('order_id', $order->id)->where('state', ShopRefund::ASKED)->sole(), $this->me);
    }

    private function whole(ShopOrder $order): void
    {
        $this->assertTrue(app(Refunds::class)->byHand($order->refresh(), PaymentAttempt::query()->where('order_id', $order->id)->sole(), null, $this->me, true));
    }

    /** @return array{0: Product, 1: ShopOrder, 2: int} */
    private function two(array $with = []): array
    {
        return $this->order(['M' => 2], $with);
    }

    /** @return list<mixed> the shirt, the order and its lines */
    private function order(array $sizes, array $with = []): array
    {
        $shirt = $this->shirt($with);
        $order = $this->bought($shirt, $sizes);

        return [$shirt, $order, ...$order->items->pluck('id')->all()];
    }

    private function returns(): Returns
    {
        return app(Returns::class);
    }

    private function send(ShopOrder $order, array $pieces): Shipment
    {
        $this->travel(1)->minutes();

        return app(Parcels::class)->pack($order->refresh(), $pieces, [], $this->me, true, (string) Str::uuid())[0];
    }

    private function move(Shipment $parcel, string $to, bool $sell = false): void
    {
        $this->travel(1)->minutes();
        $this->assertTrue(app(Parcels::class)->move($parcel, $to, null, $sell, [], $this->me), $to);
    }

    private function accepted(ShopOrder $order, array $pieces, bool $sendBack, string $why = 'mind'): ShopReturn
    {
        $this->travel(1)->minutes();
        $return = $this->returns()->ask($order->refresh(), $pieces, [], ['reason' => $why, 'wish' => 'money'], [], (string) Str::uuid());
        $this->travel(1)->minutes();
        $this->assertTrue($this->returns()->approve($return, $sendBack, null, $this->me));

        return $return->refresh();
    }

    /** Each line of it: so many good, damaged and not there. */
    private function looked(ShopReturn $return, int $good, int $bad, int $missing = 0): ShopReturn
    {
        $this->returns()->received($return, $this->me);
        $this->assertTrue($this->returns()->inspect($return, $return->items()->pluck('id')->mapWithKeys(fn (int $id) => [$id => ['back' => $good, 'bad' => $bad, 'missing' => $missing, 'condition' => 'new']])->all(), $this->me));

        return $return->refresh();
    }

    private function pay(ShopReturn $return, ?int $amount = null): void
    {
        $this->assertTrue($this->returns()->giveBack($return->refresh(), $amount, false, $amount === null ? null : 'For the hole.', $this->me));
    }

    private function refuse(ShopReturn $return): void
    {
        $this->assertTrue($this->returns()->refuse($return->refresh(), $return->isFault() ? 'nothing' : 'other', 'No.', $this->me));
    }

    private function takenBackAfter500(ShopOrder $order, array $pieces): void
    {
        $return = $this->accepted($order, $pieces, false, 'faulty');
        $this->pay($return, 500);
        $this->assertTrue($this->returns()->withdrawInstead($return->refresh()));
        $this->assertTrue($this->returns()->cancel($return->refresh()));
    }

    private function arrive(Product $shirt, int $many): void
    {
        DB::transaction(function () use ($shirt, $many): void {
            $locked = Product::query()->lockForUpdate()->findOrFail($shirt->id);
            $locked->setLeft('M', $many);
            app(Stock::class)->record($locked, 'received');
        });
    }

    private function ownDesign(ShopOrder $order): void
    {
        $this->withOwnDesign($order->items());
    }

    /** @return array<int, int> */
    private function open(ShopOrder $order): array
    {
        return array_filter(Parcels::left($order->refresh()));
    }

    private function given(ShopOrder $order): int
    {
        return (int) ShopRefund::query()->where('order_id', $order->id)->whereIn('state', ShopRefund::COUNTING)->sum('amount_minor');
    }
}
