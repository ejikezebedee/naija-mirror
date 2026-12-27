<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\ReturnNews;
use App\Mail\ShopRefunded;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Models\ShopReturn;
use App\Services\Shop\Care\CareFiles;
use App\Services\Shop\Payments\Refunds;
use App\Services\Shop\Returns\Returns;
use App\Services\Shop\Shipping\Parcels;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\TakesReturns;
use Tests\TestCase;

/** Commerce milestone 14: what the second independent review found. Parcels that never arrived, and withdrawals after an answer. Example data only. */
class ShopReturnsAgainTest extends TestCase
{
    use RefreshDatabase, TakesReturns;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    private function withdraw(ShopOrder $order): ?ShopReturn
    {
        return app(Returns::class)->withdraw($order->number(), 'ada@example.com', (string) Str::uuid());
    }

    /** @param  array<int, int>  $pieces */
    private function parcel(ShopOrder $order, array $pieces): Shipment
    {
        app(Parcels::class)->pack($order->refresh(), $pieces, [], null, true, (string) Str::uuid());

        return $order->shipments()->reorder()->latest('id')->firstOrFail();
    }

    private function moved(Shipment $parcel, string $to, bool $putBack = false): void
    {
        $this->assertTrue(app(Parcels::class)->move($parcel->refresh(), $to, null, $putBack, [], null));
    }

    /** @return array<int, int> */
    private function toSend(ShopOrder $order): array
    {
        return array_filter(Parcels::left($order->refresh()));
    }

    private function waits(ShopReturn $return): bool
    {
        return ShopReturn::query()->waiting()->whereKey($return->id)->exists();
    }

    public function test_a_lost_parcel_is_not_with_the_buyer(): void
    {
        $this->rules();
        $shirt = $this->shirt();
        foreach ([[Shipment::LOST, 'missing'], [Shipment::DAMAGED, 'damaged'], [Shipment::LOST, 'mind']] as [$what, $reason]) {
            $order = $this->bought($shirt, ['M' => 1]);
            $before = $this->left($shirt);
            $this->moved($this->parcel($order, [$order->items->first()->id => 1]), $what);
            $return = $this->returned($order->refresh(), [], ['reason' => $reason]);
            $this->step($return, 'approve', ['send_back' => '1'])->assertSessionHasErrors(['send_back' => 'None of these pieces is with the buyer: they never left, did not arrive, or are files. Choose “Nothing has to come back”.']);
            $this->step($return, 'approve', ['send_back' => '0'])->assertSessionHasNoErrors();
            // It is not sent again, and what is lost never goes back into the stock.
            $this->assertSame([1, [], $before], [$return->items()->sole()->stopped, $this->toSend($order), $this->left($shirt)], $reason);
            $this->step($return, 'money', ['extras' => 'keep'])->assertSessionHasNoErrors();
            $this->assertSame([1000, []], [$return->refresh()->refund_minor, $this->toSend($order)]);
        }
        // New pieces for a lost one: only the new order has something to send.
        $order = $this->bought($shirt, ['L' => 1]);
        $this->moved($this->parcel($order, [$order->items->first()->id => 1]), Shipment::LOST);
        $return = $this->returned($order->refresh(), [], ['reason' => 'missing', 'wish' => 'replace']);
        $this->step($return, 'approve', ['send_back' => '0'])->assertSessionHasNoErrors();
        $this->step($return, 'replace')->assertSessionHasNoErrors();
        $this->assertSame([[], 1], [$this->toSend($order), array_sum($this->toSend($return->refresh()->newOrder))]);
    }

    public function test_only_what_is_with_the_buyer_comes_back_from_a_mixed_order(): void
    {
        $this->rules();
        $order = $this->bought($this->shirt(), ['M' => 3]);
        $m = $order->items->first()->id;
        $this->moved($this->parcel($order, [$m => 1]), Shipment::LOST);
        $this->parcel($order, [$m => 1]);
        $return = $this->withdraw($order->refresh());
        $this->step($return, 'approve', ['send_back' => '1'])->assertSessionHasNoErrors();
        $this->assertSame([2, 1, []], [$return->items()->sole()->stopped, $return->refresh()->items->first()->comesBack(), $this->toSend($order)]);
        $this->step($return, 'received');
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.returns.show', $return))->assertOk()->assertDontSee('never left');
    }

    public function test_a_piece_that_came_back_from_the_door_is_counted_once(): void
    {
        $this->rules();
        $shirt = $this->shirt();
        $order = $this->bought($shirt, ['M' => 2]);
        $m = $order->items->first()->id;
        [$one, $two] = [$this->parcel($order, [$m => 1]), $this->parcel($order, [$m => 1])];
        $first = $this->returned($order->refresh(), [$m => 1]);
        $this->step($first, 'approve', ['send_back' => '1'])->assertSessionHasNoErrors();
        $this->moved($one, Shipment::RETURNED, true);
        $this->moved($two, Shipment::DELIVERED);
        $this->assertSame(9, $this->left($shirt));
        $this->travel(1)->hours();
        $second = $this->returned($order->refresh(), [$m => 1]);
        $this->step($second, 'approve', ['send_back' => '1'])->assertSessionHasNoErrors();
        $this->assertSame([0, 9], [$second->items()->sole()->stopped, $this->left($shirt)]);
        foreach ([$first, $second] as $return) {
            $this->step($return, 'received')->assertSessionHasNoErrors();
            $this->step($return, 'inspect', ['lines' => [$return->items->first()->id => ['back' => 1, 'condition' => 'new']]])->assertSessionHasNoErrors();
            $this->step($return, 'money', ['extras' => 'keep'])->assertSessionHasNoErrors();
        }
        $this->assertSame([10, [], 2000], [$this->left($shirt), $this->toSend($order), (int) ShopReturn::query()->sum('refund_minor')]);
    }

    public function test_one_that_came_back_before_the_first_request_is_not_taken_for_its_piece(): void
    {
        $this->rules();
        $shirt = $this->shirt();
        $order = $this->bought($shirt, ['M' => 2]);
        $m = $order->items->first()->id;
        [$one, $two] = [$this->parcel($order, [$m => 1]), $this->parcel($order, [$m => 1])];
        $this->moved($one, Shipment::RETURNED, true);
        $this->moved($two, Shipment::DELIVERED);
        $this->travel(1)->hours();
        $first = $this->returned($order->refresh(), [$m => 1]);
        $this->step($first, 'approve', ['send_back' => '1'])->assertSessionHasNoErrors();
        $second = $this->returned($order->refresh(), [$m => 1]);
        $this->step($second, 'approve', ['send_back' => '1'])->assertSessionHasErrors('send_back');
        $this->step($second, 'approve', ['send_back' => '0'])->assertSessionHasNoErrors();
        $this->assertSame([0, 1, [], 9], [$first->items()->sole()->stopped, $second->items()->sole()->stopped, $this->toSend($order), $this->left($shirt)]);
    }

    public function test_a_paid_back_piece_that_was_not_taken_at_the_door_is_not_sent_again(): void
    {
        $this->rules();
        $shirt = $this->shirt();
        foreach ([true, false] as $putBack) {
            $order = $this->bought($shirt, ['M' => 1]);
            $m = $order->items->first()->id;
            $parcel = $this->parcel($order, [$m => 1]);
            $return = $this->withdraw($order->refresh());
            $this->step($return, 'approve', ['send_back' => '1'])->assertSessionHasNoErrors();
            $this->moved($parcel, Shipment::RETURNED, $putBack);
            // It is here already: nothing more has to come, and whoever took the parcel said whether it can be sold.
            $this->assertFalse($return->refresh()->send_back);
            $this->step($return, 'money', ['extras' => 'keep'])->assertSessionHasNoErrors();
            $this->assertSame([$putBack ? 10 : 9, []], [$this->left($shirt), $this->toSend($order)], $putBack ? 'put back' : 'kept');
        }
        // Accepted to keep, and then the parcel came back: the same, and what was not put back stays out of the stock.
        $order = $this->bought($shirt, ['L' => 1]);
        $parcel = $this->parcel($order, [$order->items->first()->id => 1]);
        $return = $this->returned($order->refresh(), [], ['reason' => 'faulty', 'wish' => 'replace']);
        $this->step($return, 'approve', ['send_back' => '0']);
        $this->moved($parcel, Shipment::RETURNED);
        $this->step($return, 'replace')->assertSessionHasNoErrors();
        $this->assertSame([[], 8], [$this->toSend($order), $this->left($shirt, 'L')]);
    }

    public function test_after_a_paid_withdrawal_nothing_is_sent_again_also_when_a_little_less_went_back(): void
    {
        $this->rules();
        $shirt = $this->shirt();
        foreach ([[Shipment::RETURNED, false], [Shipment::RETURNED, true], [Shipment::LOST, false]] as [$how, $putBack]) {
            $before = $this->left($shirt);
            $order = $this->bought($shirt, ['M' => 1]);
            $parcel = $this->parcel($order, [$order->items->first()->id => 1]);
            $return = $this->withdraw($order->refresh());
            $this->step($return, 'approve', ['send_back' => '0'])->assertSessionHasNoErrors();
            $this->step($return, 'money', ['extras' => 'keep', 'amount' => '9', 'answer' => 'One dollar less because it was worn.'])->assertSessionHasNoErrors();
            $this->moved($parcel, $how, $putBack);
            $this->assertSame([ShopReturn::DONE, [], $before - ($putBack ? 0 : 1)], [$return->refresh()->status, $this->toSend($order), $this->left($shirt)], $how);
        }
    }

    public function test_a_withdrawal_after_a_part_refund_is_decided_again(): void
    {
        $this->rules(['days' => 14]);
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 1, 'L' => 1]));
        $return = $this->returned($order, [$order->items->first()->id => 1], ['reason' => 'faulty']);
        $this->step($return, 'approve', ['send_back' => '0']);
        $this->step($return, 'money', ['extras' => 'keep', 'amount' => '2', 'answer' => 'Two dollars for the small hole.'])->assertSessionHasNoErrors();
        $this->assertSame(200, $return->refresh()->refund_minor);
        $this->withdraw($order);
        $return->refresh();
        $this->assertSame([ShopReturn::WITHDRAWAL, ShopReturn::ASKED, true, null], [$return->kind, $return->status, $this->waits($return), $return->send_back]);
        $this->inspected($return);
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.returns.show', $return))->assertOk()->assertSee('Given back for these pieces before')->assertSee('$8');
        $this->step($return, 'money', ['extras' => 'keep'])->assertSessionHasNoErrors();
        $this->assertSame([ShopReturn::DONE, 800, 1000], [$return->refresh()->status, $return->refund_minor, (int) ShopRefund::query()->sum('amount_minor')]);
        // Now everything of this piece is given back, so nothing is offered for it any more.
        $this->assertFalse($return->canBecomeWithdrawal());
    }

    public function test_a_part_refund_that_still_waits_for_a_yes_counts_until_somebody_says_no(): void
    {
        $this->rules();
        Setting::put('shop.switch.refunds', true);
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 1, 'L' => 1]));
        $return = $this->returned($order, [$order->items->first()->id => 1], ['reason' => 'faulty']);
        $this->step($return, 'approve', ['send_back' => '0']);
        $this->step($return, 'money', ['extras' => 'keep', 'amount' => '2', 'answer' => 'For the small hole.'])->assertSessionHasNoErrors();
        $asked = ShopRefund::query()->sole();
        $this->withdraw($order);
        $this->step($return->refresh(), 'approve', ['send_back' => '0'])->assertSessionHasNoErrors();
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.returns.show', $return))->assertSee('data-suggested="800"', false);
        app(Refunds::class)->decline($asked, $this->staff(Role::Owner));
        $this->get(route('admin.shop.returns.show', $return))->assertSee('data-suggested="1000"', false);
    }

    public function test_a_piece_that_was_paid_back_is_not_offered_again(): void
    {
        $this->rules();
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 1, 'L' => 1]));
        $return = $this->inspected($this->returned($order, [$order->items->first()->id => 1], ['reason' => 'faulty']));
        $this->step($return, 'money', ['extras' => 'keep'])->assertSessionHasNoErrors();
        $this->get('/shop/order/'.$order->uuid.'/withdraw')->assertOk()->assertSee('Confirm withdrawal')->assertDontSee('You can withdraw from these pieces instead');
        $this->withdraw($order);
        $this->assertSame([ShopReturn::RETURN, ShopReturn::DONE], [$return->refresh()->kind, $return->status]);
    }

    public function test_whether_a_withdrawal_is_in_time_counts_from_the_withdrawal(): void
    {
        $this->rules(['days' => 14]);
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 1]));
        $return = $this->returned($order, [], ['wish' => 'replace']);
        $this->assertTrue($return->in_time);
        $this->travel(60)->days();
        $this->withdraw($order);
        $this->assertFalse($return->refresh()->in_time);
        $this->step($return, 'refuse', ['refusal' => 'late', 'answer' => 'It is too late.'])->assertSessionHasNoErrors();
        $this->assertSame(ShopReturn::REFUSED, $return->refresh()->status);
    }

    public function test_what_was_solved_in_another_way_waits_for_a_decision_again(): void
    {
        $this->rules();
        $shirt = $this->shirt();
        $kept = $this->returned($this->delivered($this->bought($shirt, ['M' => 1])), [], ['reason' => 'faulty']);
        $this->step($kept, 'approve', ['send_back' => '0']);
        $this->step($kept, 'close', ['answer' => 'We send you a sticker.'])->assertSessionHasNoErrors();
        $this->withdraw($kept->order);
        // Nobody accepted the withdrawal yet, and the office may ask for the shirt.
        $this->assertSame([ShopReturn::ASKED, 'We got your request. We are looking at it and write to you by email.'], [$kept->refresh()->status, $kept->said()]);
        $this->step($kept, 'approve', ['send_back' => '1'])->assertSessionHasNoErrors();
        $here = $this->returned($this->delivered($this->bought($shirt, ['L' => 1])), [], ['reason' => 'faulty']);
        $this->step($here, 'approve', ['send_back' => '1']);
        $this->step($here, 'received');
        $this->step($here, 'close', ['answer' => 'Repaired and sent.'])->assertSessionHasNoErrors();
        $this->withdraw($here->order);
        $this->assertSame([ShopReturn::RECEIVED, null], [$here->refresh()->status, $here->closed_at]);
    }

    public function test_pieces_that_were_never_sent_are_not_closed_without_money(): void
    {
        $order = $this->bought($this->shirt(), ['M' => 1]);
        $return = $this->withdraw($order);
        $this->step($return, 'approve', ['send_back' => '0']);
        $this->step($return, 'close', ['answer' => 'No money.'])->assertSessionHasErrors('answer');
        $this->assertSame(ShopReturn::APPROVED, $return->refresh()->status);
        $this->step($return, 'money', ['extras' => 'back'])->assertSessionHasNoErrors();
        $this->assertSame([1500, ShopOrder::REFUNDED], [$return->refresh()->refund_minor, $order->refresh()->status]);
    }

    public function test_the_nightly_sweep_takes_only_what_belongs_to_nobody(): void
    {
        $return = $this->returned($this->bought($this->shirt(), ['M' => 1]), [], ['photos' => [UploadedFile::fake()->image('a.jpg', 30, 30)]]);
        $photo = $return->photos()->sole()->path;
        $disk = Storage::disk('local');
        $strays = [dirname($photo).'/.photo.tmp', 'shop-care/.gitignore', 'shop-care/'.Str::uuid().'/photo.jpg'];
        foreach ($strays as $stray) {
            $disk->put($stray, 'x');
            touch($disk->path($stray), now()->subDays(3)->getTimestamp());
        }
        app(CareFiles::class)->sweep();
        $this->assertTrue($disk->exists($photo));
        foreach ($strays as $stray) {
            $this->assertFalse($disk->exists($stray), $stray);
        }
        $this->assertFalse($disk->exists(dirname($strays[2])));
    }

    public function test_an_old_page_leads_to_the_order_with_the_new_pieces(): void
    {
        $this->rules();
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 1]));
        $return = $this->inspected($this->returned($order, [], ['wish' => 'replace', 'reason' => 'faulty']));
        $this->step($return, 'replace')->assertSessionHasNoErrors();
        $new = $return->refresh()->newOrder;
        $this->post('/shop/order/'.$order->uuid.'/return/'.$return->uuid.'/withdraw')->assertRedirect('/shop/order/'.$new->uuid.'/withdraw');
        $this->get('/shop/order/'.$new->uuid.'/withdraw')->assertOk()->assertSee('We made an order with your new pieces already. You can withdraw from it here.')->assertSee('Confirm withdrawal');
    }

    public function test_the_email_about_money_has_only_the_words_about_money(): void
    {
        $this->rules();
        Setting::put('shop.switch.refunds', true);
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 1, 'L' => 1]));
        $return = $this->returned($order, [$order->items->first()->id => 1]);
        $this->step($return, 'approve', ['send_back' => '1', 'answer' => 'Please send it by Friday.']);
        $this->step($return, 'received');
        $this->step($return, 'inspect', ['lines' => [$return->items->first()->id => ['back' => 1, 'condition' => 'new']]]);
        $this->step($return, 'money', ['extras' => 'keep'])->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('Friday', (new ShopRefunded(ShopRefund::query()->sole()))->render());
    }

    public function test_a_withdrawal_is_confirmed_only_as_often_as_it_helps(): void
    {
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 1, 'L' => 1]));
        $return = $this->withdraw($order);
        foreach (range(1, 12) as $press) {
            $this->travel(11)->minutes();
            $this->withdraw($order);
        }
        Mail::assertSent(ReturnNews::class, 5);
        // Taken back before the first email left: nothing is confirmed any more.
        $this->post('/shop/order/'.$order->uuid.'/return/'.$return->uuid.'/cancel')->assertSessionHasNoErrors();
        $real = Mail::getFacadeRoot();
        Mail::swap(new class
        {
            public function to(): static
            {
                return $this;
            }

            public function send(): never
            {
                throw new RuntimeException('The mail server is down.');
            }
        });
        $second = $this->withdraw($order);
        Mail::swap($real);
        $this->post('/shop/order/'.$order->uuid.'/return/'.$second->uuid.'/cancel')->assertSessionHasNoErrors();
        $this->travel(1)->hours();
        app(Returns::class)->finish();
        Mail::assertSent(ReturnNews::class, 5);
    }

    public function test_somebody_who_changes_their_mind_often_can_still_withdraw(): void
    {
        $order = $this->bought($this->shirt(), ['M' => 1]);
        foreach (range(1, 20) as $time) {
            // Without the page, which lets nobody press so often.
            $this->assertTrue(app(Returns::class)->cancel($this->withdraw($order)));
        }
        $this->assertSame(20, $order->returns()->count());
        $this->travel(25)->hours();
        $this->assertSame(ShopReturn::ASKED, $this->withdraw($order)?->status);
    }

    public function test_a_lost_piece_is_not_taken_for_one_on_the_shelf(): void
    {
        $this->rules();
        $shirt = $this->shirt();
        foreach (['0', '1'] as $sendBack) {
            $order = $this->bought($shirt, ['M' => 2]);
            $m = $order->items->first()->id;
            $this->moved($this->parcel($order, [$m => 1]), Shipment::LOST);
            $this->moved($this->parcel($order, [$m => 1]), Shipment::DELIVERED);
            $before = $this->left($shirt);
            $return = $this->returned($order->refresh(), [$m => 2]);
            $this->step($return, 'approve', ['send_back' => $sendBack])->assertSessionHasNoErrors();
            $this->assertSame([$before, []], [$this->left($shirt), $this->toSend($order)], $sendBack);
        }
    }

    public function test_one_parcel_belongs_to_one_return_only(): void
    {
        $this->rules();
        $order = $this->bought($this->shirt(), ['M' => 3]);
        $m = $order->items->first()->id;
        $parcels = [$this->parcel($order, [$m => 1]), $this->parcel($order, [$m => 1]), $this->parcel($order, [$m => 1])];
        $both = [$this->returned($order->refresh(), [$m => 1]), $this->returned($order->refresh(), [$m => 1])];
        foreach ($both as $return) {
            $this->step($return, 'approve', ['send_back' => '1'])->assertSessionHasNoErrors();
            $this->travel(1)->minutes();
        }
        $this->moved($parcels[0], Shipment::RETURNED, true);
        $stopped = array_map(fn (ShopReturn $r) => $r->items()->sole()->stopped, $both);
        sort($stopped);
        $this->assertSame([[0, 1], []], [$stopped, $this->toSend($order)]);
        // The one whose piece is here needs nothing more from the buyer; the other one still waits for its parcel.
        $here = collect($both)->firstOrFail(fn (ShopReturn $r) => $r->refresh()->hasStopped());
        $this->assertFalse($here->send_back);
        $this->step($here, 'money', ['extras' => 'keep'])->assertSessionHasNoErrors();
        $other = $this->inspectedAfter(collect($both)->firstOrFail(fn (ShopReturn $r) => ! $r->is($here)));
        $this->step($other, 'money', ['extras' => 'keep'])->assertSessionHasNoErrors();
        $this->assertSame([[], 2000], [$this->toSend($order), (int) ShopReturn::query()->sum('refund_minor')]);
    }

    private function inspectedAfter(ShopReturn $return): ShopReturn
    {
        $this->step($return, 'received')->assertSessionHasNoErrors();
        $this->step($return, 'inspect', ['lines' => [$return->items->first()->id => ['back' => 1, 'condition' => 'new']]])->assertSessionHasNoErrors();

        return $return->refresh();
    }

    public function test_a_parcel_that_left_later_is_not_the_piece_of_an_older_return(): void
    {
        $this->rules();
        $order = $this->bought($this->shirt(), ['M' => 2]);
        $m = $order->items->first()->id;
        $this->moved($this->parcel($order, [$m => 1]), Shipment::DELIVERED);
        $first = $this->inspected($this->returned($order->refresh(), [$m => 1]));
        $this->step($first, 'money', ['extras' => 'keep'])->assertSessionHasNoErrors();
        $this->travel(1)->hours();
        $this->moved($this->parcel($order, [$m => 1]), Shipment::LOST);
        $second = $this->returned($order->refresh(), [$m => 1], ['reason' => 'missing']);
        $this->step($second, 'approve', ['send_back' => '1'])->assertSessionHasErrors('send_back');
        $this->step($second, 'approve', ['send_back' => '0'])->assertSessionHasNoErrors();
        $this->step($second, 'money', ['extras' => 'keep'])->assertSessionHasNoErrors();
        $this->assertSame([[], 1], [$this->toSend($order), $second->items()->sole()->stopped]);
    }

    public function test_a_piece_nobody_gave_money_for_is_still_sent(): void
    {
        $this->rules();
        Setting::put('shop.switch.refunds', true);
        $shirt = $this->shirt();
        // Two accepted, one arrived, and only then it turns out that the other one was lost on the way to the buyer.
        $order = $this->bought($shirt, ['M' => 2]);
        $m = $order->items->first()->id;
        [$one, $two] = [$this->parcel($order, [$m => 1]), $this->parcel($order, [$m => 1])];
        $this->moved($one, Shipment::DELIVERED);
        $return = $this->returned($order->refresh(), [$m => 2]);
        $this->step($return, 'approve', ['send_back' => '1']);
        $this->step($return, 'received');
        $this->step($return, 'inspect', ['lines' => [$return->items->first()->id => ['back' => 1, 'missing' => 1, 'condition' => 'new']]])->assertSessionHasNoErrors();
        $this->moved($two, Shipment::LOST);
        $this->step($return, 'money', ['extras' => 'keep'])->assertSessionHasNoErrors();
        $this->assertSame([1000, [$m => 1]], [$return->refresh()->refund_minor, $this->toSend($order)]);
        // One lost and paid back, the other one still on the shelf: a no and a second try change nothing about it.
        $order = $this->bought($shirt, ['L' => 2]);
        $l = $order->items->first()->id;
        $parcel = $this->parcel($order, [$l => 1]);
        $return = $this->returned($order->refresh(), [$l => 1], ['reason' => 'missing']);
        $this->step($return, 'approve', ['send_back' => '0']);
        $this->moved($parcel, Shipment::LOST);
        $this->step($return, 'money', ['extras' => 'keep'])->assertSessionHasNoErrors();
        app(Refunds::class)->decline(ShopRefund::query()->latest('id')->firstOrFail(), $this->staff(Role::Owner));
        $this->step($return->refresh(), 'money', ['extras' => 'keep'])->assertSessionHasNoErrors();
        $this->assertSame([$l => 1], $this->toSend($order));
    }

    public function test_money_given_back_before_a_withdrawal_that_was_taken_back_still_counts(): void
    {
        $this->rules(['days' => 14]);
        foreach (['cancel', 'refuse'] as $end) {
            $order = $this->delivered($this->bought($this->shirt(['slug' => $end]), ['M' => 1, 'L' => 1]));
            $m = $order->items->first()->id;
            $first = $this->returned($order, [$m => 1]);
            $this->step($first, 'approve', ['send_back' => '0']);
            $this->step($first, 'money', ['extras' => 'keep', 'amount' => '6', 'answer' => 'For the hole.'])->assertSessionHasNoErrors();
            $this->withdraw($order);
            if ($end === 'cancel') {
                $this->post('/shop/order/'.$order->uuid.'/return/'.$first->uuid.'/cancel')->assertSessionHasNoErrors();
            } else {
                $this->step($first->refresh(), 'refuse', ['refusal' => 'other', 'answer' => 'No.'])->assertSessionHasNoErrors();
            }
            $again = $this->inspected($this->returned($order->refresh(), [$m => 1], ['reason' => 'faulty']));
            $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.returns.show', $again))->assertSee('data-suggested="400"', false)->assertSee('Given back for these pieces before');
            $this->step($again, 'money', ['extras' => 'keep'])->assertSessionHasNoErrors();
            $this->assertSame([400, 1000], [$again->refresh()->refund_minor, (int) ShopRefund::query()->where('order_id', $order->id)->sum('amount_minor')], $end);
        }
    }

    public function test_a_withdrawal_from_pieces_that_are_not_sent_any_more_cannot_be_taken_back(): void
    {
        $this->rules(['days' => 14]);
        $order = $this->bought($this->shirt(), ['M' => 1]);
        $return = $this->returned($order);
        $this->step($return, 'approve', ['send_back' => '0'])->assertSessionHasNoErrors();
        $this->step($return, 'money', ['extras' => 'keep', 'amount' => '2', 'answer' => 'A part first.'])->assertSessionHasNoErrors();
        $this->withdraw($order);
        $this->assertSame([ShopReturn::ASKED, 1], [$return->refresh()->status, $return->items()->sole()->stopped]);
        $this->get('/shop/order/'.$order->uuid.'/return/'.$return->uuid)->assertOk()->assertDontSee('I want to keep it');
        $this->post('/shop/order/'.$order->uuid.'/return/'.$return->uuid.'/cancel');
        $this->assertSame(ShopReturn::ASKED, $return->refresh()->status);
    }

    public function test_the_rest_waits_until_the_first_refund_is_decided(): void
    {
        $this->rules();
        Setting::put('shop.switch.refunds', true);
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 1, 'L' => 1]));
        $return = $this->returned($order, [$order->items->first()->id => 1], ['reason' => 'faulty']);
        $this->step($return, 'approve', ['send_back' => '0']);
        $this->step($return, 'money', ['extras' => 'keep', 'amount' => '2', 'answer' => 'For the small hole.'])->assertSessionHasNoErrors();
        $this->withdraw($order);
        $this->step($return->refresh(), 'approve', ['send_back' => '0']);
        $this->step($return, 'money', ['extras' => 'keep'])->assertSessionHasErrors(['refund' => 'An earlier refund for these pieces is not finished yet. Finish it or say no to it first.']);
        app(Refunds::class)->decline(ShopRefund::query()->sole(), $this->staff(Role::Owner));
        $this->step($return, 'money', ['extras' => 'keep'])->assertSessionHasNoErrors();
        $this->assertSame(1000, $return->refresh()->refund_minor);
    }

    public function test_a_cent_of_rounding_opens_nothing_again(): void
    {
        $this->rules();
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 4], ['discount_minor' => 150, 'amount_minor' => 4350]));
        $m = $order->items->first()->id;
        $all = [];
        foreach ([1, 2, 3] as $n) {
            $all[] = $return = $this->inspected($this->returned($order, [$m => 1]));
            $this->step($return, 'money', ['extras' => 'keep'])->assertSessionHasNoErrors();
        }
        foreach ($all as $return) {
            $this->assertFalse($return->refresh()->canBecomeWithdrawal());
        }
    }

    public function test_a_good_piece_is_not_kept_out_of_the_stock(): void
    {
        $this->rules();
        $shirt = $this->shirt();
        // One came back into the stock and one was packed. The other two are not sent any more, and then the packed one neither.
        $order = $this->bought($shirt, ['M' => 3]);
        $m = $order->items->first()->id;
        $this->moved($this->parcel($order, [$m => 1]), Shipment::RETURNED, true);
        app(Parcels::class)->pack($order->refresh(), [$m => 1], [], null, false, (string) Str::uuid());
        $packed = $order->shipments()->reorder()->latest('id')->firstOrFail();
        $this->step($this->returned($order->refresh(), [$m => 2]), 'approve', ['send_back' => '0'])->assertSessionHasNoErrors();
        $this->moved($packed, Shipment::CANCELLED);
        $this->step($this->returned($order->refresh(), [$m => 1]), 'approve', ['send_back' => '0'])->assertSessionHasNoErrors();
        $this->assertSame([10, []], [$this->left($shirt), $this->toSend($order)]);
    }

    public function test_a_refused_piece_goes_back_to_the_buyer(): void
    {
        $this->rules();
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 1]));
        $return = $this->inspected($this->returned($order), ['back' => 0, 'bad' => 1]);
        $this->step($return, 'refuse', ['refusal' => 'used', 'answer' => 'It was worn.'])->assertSessionHasNoErrors();
        $again = $this->returned($order->refresh(), [], ['reason' => 'faulty']);
        $this->step($again, 'approve', ['send_back' => '1'])->assertSessionHasNoErrors();
        $this->assertSame([0, 1], [$again->items()->sole()->stopped, $again->refresh()->items->first()->comesBack()]);
    }
}
