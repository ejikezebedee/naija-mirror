<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\ProductionJob;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderLine;
use App\Models\SupplierProduct;
use App\Models\SupplyEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Support\SuppliesOrders;
use Tests\TestCase;

/** Commerce milestone 12: orders at suppliers. They wait for a yes, a person sends them, and no piece is ordered twice. */
class ShopSupplierOrderTest extends TestCase
{
    use RefreshDatabase, SuppliesOrders;

    protected function owner(): void
    {
        $this->signIn($this->staff(Role::Owner));
    }

    public function test_one_order_is_split_over_two_suppliers_and_waits_for_approval(): void
    {
        $this->owner();
        [$a, $b] = [$this->supplier('Example A'), $this->supplier('Example B')];
        SupplierProduct::query()->create(['supplier_id' => $a->id, 'product_id' => $this->shirt->id, 'option' => 'M', 'code' => 'A-1', 'available' => 2, 'cost_minor' => 500, 'currency' => 'USD', 'turn' => 1]);
        $order = $this->paidOrder(['M' => 3, 'L' => 1]);
        [$m, $l] = $order->items()->orderBy('id')->pluck('id')->all();
        $this->get(route('admin.shop.order.supply', $order))->assertOk()->assertSee('Example A, $5 each')->assertSee('Not enough')->assertDontSee('buyer@example.com');
        $this->split($order, [$m => [$a, 2], $l => [$b, 1]])->assertSessionHasNoErrors();
        $this->split($order, [$m => [$b, 1]])->assertSessionHasNoErrors();
        $this->assertSame([['draft', 1], ['draft', 2]], SupplierOrder::query()->orderBy('id')->get()->map(fn ($o) => [$o->status, $o->lines()->count()])->all(), 'the second choice joins the draft for the same supplier');
        $this->assertSame([500, null, null], SupplierOrderLine::query()->orderBy('id')->pluck('unit_minor')->all(), 'no cost is invented');
        $this->get(route('admin.shop.order.supply', $order))->assertSee('All pieces are ordered or made here.');
        $this->get(route('admin.shop.order', $order))->assertOk()->assertSee('Example A')->assertSee('Waits for approval');
        Mail::assertNothingOutgoing();
    }

    public function test_the_choice_lists_the_suppliers_in_the_owners_order(): void
    {
        $this->owner();
        foreach (['Example A' => null, 'Example B' => 2, 'Example C' => 1] as $name => $turn) {
            $s = $this->supplier($name);
            if ($turn !== null) {
                SupplierProduct::query()->create(['supplier_id' => $s->id, 'product_id' => $this->shirt->id, 'option' => 'M', 'min_quantity' => 10, 'turn' => $turn]);
            }
        }
        $this->get(route('admin.shop.order.supply', $this->paidOrder()))->assertOk()->assertSeeInOrder(['Example C, has it', 'Example B, has it', 'Example A'])->assertSee('You need fewer');
    }

    public function test_no_piece_is_ordered_twice(): void
    {
        $this->owner();
        $s = $this->supplier();
        $order = $this->paidOrder(['M' => 3]);
        $m = $order->items()->value('id');
        $form = (string) Str::uuid();
        $this->split($order, [$m => [$s, 2]], $form)->assertSessionHasNoErrors();
        $this->split($order, [$m => [$s, 2]], $form)->assertSessionHasNoErrors();
        $this->assertSame(2, (int) SupplierOrderLine::query()->sum('quantity'), 'the same form pressed twice');
        $this->split($order, [$m => [$s, 2]])->assertSessionHasErrors('lines');
        $this->split($order, [$m => [$s, 1]])->assertSessionHasNoErrors();
        $this->assertSame(3, (int) SupplierOrderLine::query()->sum('quantity'));
        $this->step(SupplierOrder::query()->sole(), 'cancel')->assertSessionHasNoErrors();
        $this->split($order, [$m => [$this->supplier('Other'), 3]])->assertSessionHasNoErrors();
    }

    public function test_only_a_paid_order_and_a_supplier_in_use(): void
    {
        $this->owner();
        $paused = $this->supplier('Paused', ['paused_at' => now()]);
        $order = $this->paidOrder();
        $m = $order->items()->value('id');
        $this->split($order, [$m => [$paused, 1]])->assertSessionHasErrors('lines');
        foreach ([['status' => 'pending'], ['status' => 'refunded'], ['sent_at' => now()]] as $with) {
            $other = $this->paidOrder(['M' => 1], $with);
            $this->split($other, [$other->items()->value('id') => [$this->supplier('S'.Str::random(5)), 1]])->assertSessionHasErrors('lines');
        }
        $strange = $this->paidOrder();
        $this->split($order, [$strange->items()->value('id') => [$this->supplier(), 1]])->assertSessionHasErrors('lines');
        $this->assertSame(0, SupplierOrder::query()->count());
    }

    public function test_every_step_from_draft_to_arrived_is_written_down(): void
    {
        $this->owner();
        $s = $this->supplier();
        $order = $this->paidOrder(['M' => 2]);
        $this->split($order, [$order->items()->value('id') => [$s, 2]]);
        $o = SupplierOrder::query()->sole();
        $this->step($o, 'approve')->assertSessionHasErrors('costs');
        $this->step($o, 'send')->assertConflict();
        $this->costs($o, '5.50', '3', ['note' => 'Please fold'])->assertSessionHasNoErrors();
        $this->get(route('admin.shop.supplier-orders.show', $o))->assertOk()->assertSee('$14')->assertSee('That leaves $26');
        $this->step($o, 'approve')->assertSessionHasNoErrors();
        $this->costs($o, '1')->assertConflict();
        $this->step($o, 'reopen')->assertSessionHasNoErrors();
        $this->step($o, 'approve')->assertSessionHasNoErrors();
        $this->get(route('admin.shop.supplier-orders.show', $o))->assertSee('This site sends nothing.');
        $this->step($o, 'send')->assertSessionHasNoErrors();
        $this->step($o, 'send')->assertConflict();
        $this->step($o, 'confirm', ['expected_on' => now()->addWeek()->toDateString(), 'their_number' => 'X-7'])->assertSessionHasNoErrors();
        $this->step($o, 'dispatch', ['tracking' => 'TR-1'])->assertSessionHasNoErrors();
        $this->step($o, 'cancel')->assertConflict();
        $this->step($o, 'arrived')->assertSessionHasNoErrors();
        $this->assertSame(['arrived', 'X-7', 'TR-1'], [$o->refresh()->status, $o->their_number, $o->tracking]);
        $this->assertSame(['made', 'changed', 'approved', 'reopened', 'approved', 'sent', 'confirmed', 'dispatched', 'arrived'], SupplyEvent::query()->orderBy('id')->pluck('event')->all());
        foreach (['shop.supplier_order_approved', 'shop.supplier_order_sent'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['event' => $event]);
        }
        $this->get(route('admin.shop.supplier-orders.show', $o))->assertOk()->assertSee('TR-1');
        $this->get(route('admin.shop.supplier-orders'))->assertOk()->assertSee($o->number());
        $this->assertNull($order->refresh()->sent_at, 'the customer’s order is sent by a person, not by this');
        Mail::assertNothingOutgoing();
    }

    public function test_a_loss_a_limit_and_a_missing_right_stop_the_approval(): void
    {
        $this->owner();
        $s = $this->supplier();
        $order = $this->paidOrder(['M' => 1]);
        $this->split($order, [$order->items()->value('id') => [$s, 1]]);
        $o = SupplierOrder::query()->sole();
        $this->costs($o, '25');
        $this->step($o, 'approve')->assertSessionHasErrors('sure');
        $this->put(route('admin.shop.supplier-orders.settings'), ['limit' => ['USD' => '10', 'EUR' => ''], 'address' => "Example Shop\n2 Test Road"])->assertSessionHasNoErrors();
        $this->assertSame(['USD' => 1000], Setting::get('shop.supply_limit'));
        $manager = $this->staff(Role::StoreManager);
        $this->signIn($manager)->step($o, 'approve', ['sure' => '1'])->assertSessionHasErrors('costs');
        $this->put(route('admin.shop.supplier-orders.settings'), ['limit' => ['USD' => '1000']])->assertForbidden();
        $this->signIn($this->staff(Role::FinanceManager))->step($o, 'approve', ['sure' => '1'])->assertForbidden();
        $this->signIn($this->staff(Role::CustomerSupport))->get(route('admin.shop.supplier-orders.show', $o))->assertForbidden();
        $this->owner();
        $this->step($o, 'approve', ['sure' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $o->refresh()->status);
    }

    public function test_the_discount_counts_when_the_site_compares_cost_and_price(): void
    {
        $this->owner();
        $order = $this->paidOrder(['M' => 2], ['discount_minor' => 1000, 'amount_minor' => 3000]);
        $this->split($order, [$order->items()->value('id') => [$this->supplier(), 1]]);
        $o = SupplierOrder::query()->sole();
        $this->assertSame(1500, $o->earned());
        $this->costs($o, '16');
        $this->step($o, 'approve')->assertSessionHasErrors('sure');
    }

    public function test_nothing_is_approved_or_sent_after_a_refund(): void
    {
        $this->owner();
        $order = $this->paidOrder();
        $this->split($order, [$order->items()->value('id') => [$this->supplier(), 3]]);
        $o = SupplierOrder::query()->sole();
        $this->costs($o);
        $this->step($o, 'approve')->assertSessionHasNoErrors();
        $order->update(['status' => 'refunded']);
        $this->step($o, 'send')->assertSessionHasErrors('order');
        $this->assertSame('approved', $o->refresh()->status);
        $this->get(route('admin.shop.supplier-orders'))->assertSee('refunded, but the supplier order is still open');
        $this->step($o, 'cancel')->assertSessionHasNoErrors();
    }

    public function test_a_refusal_frees_the_pieces_for_another_supplier(): void
    {
        $this->owner();
        $o = $this->sent($this->supplier());
        $this->step($o, 'refused')->assertSessionHasErrors('why');
        $this->step($o, 'refused', ['why' => 'No fabric'])->assertSessionHasNoErrors();
        $order = $o->order;
        $this->get(route('admin.shop.supplier-orders.show', $o))->assertSee('Choose another supplier');
        $this->split($order, [$order->items()->value('id') => [$this->supplier('Second'), 3]])->assertSessionHasNoErrors();
        $this->assertSame(2, SupplierOrder::query()->count());
    }

    public function test_the_buyers_address_goes_to_a_supplier_only_with_the_switch_and_never_the_email_or_price(): void
    {
        $this->owner();
        $s = $this->supplier();
        $order = $this->paidOrder();
        $this->split($order, [$order->items()->value('id') => [$s, 3]]);
        $o = SupplierOrder::query()->sole();
        $this->costs($o, with: ['ship_to' => 'buyer'])->assertSessionHasErrors('ship_to');
        Setting::put('shop.switch.direct_supply', true);
        $this->costs($o, with: ['ship_to' => 'buyer'])->assertSessionHasNoErrors();
        $sheet = $this->get(route('admin.shop.supplier-orders.sheet', $o))->assertOk()->assertSee('1 Test Road')->assertSee('0800555')->assertSee('Not approved yet');
        $csv = $this->get(route('admin.shop.supplier-orders.csv', $o))->assertOk()->streamedContent();
        $this->assertStringContainsString('1 Test Road', $csv);
        foreach (['buyer@example.com', '$20', '$60', '2000'] as $secret) {
            $sheet->assertDontSee($secret);
            $this->assertStringNotContainsString($secret, $csv);
        }
        Setting::put('shop.switch.direct_supply', false);
        $this->step($o, 'approve')->assertSessionHasErrors('ship_to');
        $this->get(route('admin.shop.supplier-orders.sheet', $o))->assertDontSee('1 Test Road');
    }

    public function test_the_privacy_page_says_it_only_while_suppliers_send_to_buyers(): void
    {
        $this->get('/privacy')->assertOk()->assertDontSee('If a supplier sends your parcel');
        Setting::put('shop.switch.direct_supply', true);
        $this->get('/privacy')->assertOk()->assertSee('If a supplier sends your parcel');
        Setting::put('shop.switch.supply', false);
        $this->get('/privacy')->assertOk()->assertDontSee('If a supplier sends your parcel');
    }

    public function test_the_bill_the_money_still_to_pay_and_a_problem(): void
    {
        $this->owner();
        $o = $this->sent($this->supplier());
        $this->get(route('admin.shop.supplier-orders'))->assertSee('Approved and not paid yet: <strong>$15</strong>', false);
        $this->put(route('admin.shop.supplier-orders.invoice', $o), ['invoice_number' => 'I-1', 'invoice' => '16', 'invoice_on' => now()->toDateString()])->assertSessionHasNoErrors();
        $this->get(route('admin.shop.supplier-orders.show', $o))->assertSee('The bill is not what you approved ($15).');
        $this->put(route('admin.shop.supplier-orders.invoice', $o), ['invoice' => '16', 'paid_on' => now()->toDateString()])->assertSessionHasNoErrors();
        $this->get(route('admin.shop.supplier-orders'))->assertDontSee('Approved and not paid yet');
        $this->post(route('admin.shop.supplier-orders.problem', $o), ['problem' => 'Wrong size'])->assertSessionHasNoErrors();
        $this->get(route('admin.shop.supplier-orders.show', $o))->assertSee('Problem: Wrong size');
        $this->post(route('admin.shop.supplier-orders.problem', $o), ['problem' => 'They sent new ones', 'solved' => '1'])->assertSessionHasNoErrors();
        $this->assertNotNull($o->refresh()->problem_solved_at);
    }

    public function test_a_late_order_is_told_once_and_again_after_a_new_day(): void
    {
        $manager = $this->staff(Role::StoreManager);
        $this->owner();
        $o = $this->sent($this->supplier());
        $this->step($o, 'confirm', ['expected_on' => now()->addDay()->toDateString()]);
        $told = fn () => $manager->notifications()->where('data', 'like', '%is late%')->count();
        $this->artisan('shop:supply-late')->assertSuccessful();
        $this->assertSame(0, $told());
        $this->travel(3)->days();
        $this->artisan('shop:supply-late')->assertSuccessful();
        $this->artisan('shop:supply-late')->assertSuccessful();
        $this->assertSame(1, $told());
        $this->signIn($manager)->get(route('admin.shop.supplier-orders', ['show' => 'late']))->assertOk()->assertSee($o->number());
        $this->step($o, 'confirm', ['expected_on' => now()->addDay()->toDateString()])->assertSessionHasNoErrors();
        $this->travel(3)->days();
        $this->artisan('shop:supply-late');
        $this->assertSame(2, $told());
    }

    public function test_a_line_can_be_taken_out_and_the_last_one_takes_the_draft_along(): void
    {
        $this->owner();
        $s = $this->supplier();
        $order = $this->paidOrder(['M' => 1, 'L' => 1]);
        $this->split($order, $order->items->mapWithKeys(fn ($i) => [$i->id => [$s, 1]])->all());
        $o = SupplierOrder::query()->sole();
        foreach ($o->lines()->pluck('id') as $line) {
            $this->delete(route('admin.shop.supplier-orders.unline', [$o, $line]))->assertSessionHasNoErrors();
        }
        $this->assertSame(0, SupplierOrder::query()->count());
    }

    public function test_the_switch_closes_the_pages_and_keeps_the_records(): void
    {
        $this->owner();
        $o = $this->sent($this->supplier());
        Setting::put('shop.switch.supply', false);
        foreach ([route('admin.shop.supplier-orders'), route('admin.shop.supplier-orders.show', $o), route('admin.shop.production'), route('admin.shop.order.supply', $o->order_id)] as $page) {
            $this->get($page)->assertNotFound();
        }
        $this->get(route('admin.shop.order', $o->order_id))->assertOk()->assertDontSee('Suppliers and production');
        $this->get(route('admin.shop.suppliers.edit', $o->supplier_id))->assertOk();
        $this->assertSame(1, SupplierOrder::query()->count());
        $this->assertInstanceOf(ShopOrder::class, $o->order);
    }

    public function test_a_line_taken_out_takes_its_production_job_along(): void
    {
        $this->owner();
        [$a, $b] = [$this->supplier('Example A'), $this->supplier('Example B')];
        $order = $this->paidOrder(['M' => 3, 'L' => 1]);
        [$m, $l] = $order->items()->orderBy('id')->pluck('id')->all();
        $this->split($order, [$m => [$a, 2], $l => [$a, 1]])->assertSessionHasNoErrors();
        $this->split($order, [$m => [$a, 1]])->assertSessionHasNoErrors();
        $this->jobs($order);
        $o = SupplierOrder::query()->sole();
        $job = ProductionJob::query()->where('item_id', $m)->sole();
        $this->assertSame(3, $job->quantity);
        [$two, $one] = $o->lines()->where('item_id', $m)->orderByDesc('quantity')->pluck('id')->all();
        $this->delete(route('admin.shop.supplier-orders.unline', [$o, $one]))->assertSessionHasNoErrors();
        $this->assertSame([2, 'waiting'], [$job->refresh()->quantity, $job->status], 'the other line of the same product stays');
        $this->delete(route('admin.shop.supplier-orders.unline', [$o, $two]))->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $job->refresh()->status);
        $this->assertSame('waiting', ProductionJob::query()->where('item_id', $l)->sole()->status);
        $this->split($order, [$m => [$b, 3]])->assertSessionHasNoErrors();
        $this->jobs($order);
        $this->assertSame([[$b->id, 3]], ProductionJob::query()->where('item_id', $m)->where('status', '!=', 'cancelled')->get()->map(fn ($j) => [$j->supplier_id, $j->quantity])->all());
    }

    public function test_pieces_made_in_the_own_workshop_are_not_bought_too(): void
    {
        $this->owner();
        $s = $this->supplier();
        $order = $this->paidOrder(['M' => 3]);
        $m = $order->items()->value('id');
        $job = $this->jobs($order);
        $this->split($order, [$m => [$s, 1]])->assertSessionHasErrors('lines');
        $this->get(route('admin.shop.order.supply', $order))->assertSee('All pieces are ordered or made here.');
        $this->post(route('admin.shop.production.step', [$job, 'making']))->assertSessionHasNoErrors();
        $this->post(route('admin.shop.production.step', [$job, 'failed']), ['why' => 'Machine broke'])->assertSessionHasNoErrors();
        $this->split($order, [$m => [$s, 1]])->assertSessionHasErrors('lines');
        $this->post(route('admin.shop.production.step', [$job, 'cancelled']))->assertSessionHasNoErrors();
        $this->assertSame(0, $job->refresh()->toRepeat(), 'given up, so it is not made again here');
        $this->split($order, [$m => [$s, 3]])->assertSessionHasNoErrors();
    }

    public function test_jobs_of_a_supplier_who_said_no_do_not_count_as_made(): void
    {
        $this->owner();
        $o = $this->sent($this->supplier('Example A'));
        $job = $this->jobs($o->order);
        $this->post(route('admin.shop.production.step', [$job, 'made']))->assertSessionHasNoErrors();
        $this->post(route('admin.shop.production.check', $job), ['good' => 3, 'bad' => 0])->assertSessionHasNoErrors();
        $this->step($o, 'refused', ['why' => 'We lost them'])->assertSessionHasNoErrors();
        $b = $this->supplier('Example B');
        $this->split($o->order, [$o->order->items()->value('id') => [$b, 3]])->assertSessionHasNoErrors();
        $this->jobs($o->order);
        $this->assertSame([3], ProductionJob::query()->where('supplier_id', $b->id)->pluck('quantity')->all());
    }

    public function test_the_limit_counts_all_supplier_orders_of_one_customers_order(): void
    {
        $this->owner();
        $this->put(route('admin.shop.supplier-orders.settings'), ['limit' => ['USD' => '12']])->assertSessionHasNoErrors();
        $order = $this->paidOrder(['M' => 3]);
        $m = $order->items()->value('id');
        $this->signIn($this->staff(Role::StoreManager));
        foreach (['Example A', 'Example B', 'Example C'] as $i => $name) {
            $this->split($order, [$m => [$this->supplier($name), 1]])->assertSessionHasNoErrors();
            $made[$i] = SupplierOrder::query()->latest('id')->firstOrFail();
            $this->costs($made[$i], '5')->assertSessionHasNoErrors();
        }
        $this->step($made[0], 'approve')->assertSessionHasNoErrors();
        $this->step($made[0], 'send')->assertSessionHasNoErrors();
        $this->step($made[1], 'approve')->assertSessionHasNoErrors();
        $this->step($made[2], 'approve')->assertSessionHasErrors('costs');
        $this->assertSame('draft', $made[2]->refresh()->status);
        $this->step($made[1], 'cancel')->assertSessionHasNoErrors();
        $this->step($made[2], 'approve')->assertSessionHasNoErrors();
    }

    public function test_without_a_limit_in_that_currency_only_an_owner_or_administrator_approves(): void
    {
        $manager = $this->staff(Role::StoreManager);
        $this->signIn($manager);
        $make = function (string $currency): SupplierOrder {
            $order = $this->paidOrder(['M' => 1]);
            $this->split($order, [$order->items()->value('id') => [$this->supplier('S'.Str::random(6)), 1]])->assertSessionHasNoErrors();
            $o = SupplierOrder::query()->latest('id')->firstOrFail();
            $this->costs($o, '1', with: ['currency' => $currency])->assertSessionHasNoErrors();

            return $o;
        };
        $o = $make('USD');
        $this->step($o, 'approve', ['sure' => '1'])->assertSessionHasErrors('costs');
        Setting::put('shop.supply_limit', ['USD' => 1000]);
        $euro = $make('EUR');
        $this->step($euro, 'approve', ['sure' => '1'])->assertSessionHasErrors('costs');
        $this->step($o, 'approve')->assertSessionHasNoErrors();
        $this->signIn($this->staff(Role::Administrator))->step($euro, 'approve', ['sure' => '1'])->assertSessionHasNoErrors();
        $this->get(route('admin.shop.supplier-orders'))->assertSee('Leave it empty and only an owner or administrator approves');
    }

    public function test_the_privacy_page_says_how_long_a_supplier_sees_the_address(): void
    {
        Setting::put('shop.switch.direct_supply', true);
        $this->get('/privacy')->assertOk()->assertSee('at most '.SupplierOrder::ADDRESS_DAYS.' days after it was marked as sent');
    }
}
