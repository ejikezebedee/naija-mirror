<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Models\ShopReturn;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SuppliesOrders;
use Tests\TestCase;

/** COM-12-018: an order is cancelled while a supplier is working on it. The office hears who has to be stopped, and the supplier too. */
class ShopCancelAtSupplierTest extends TestCase
{
    use RefreshDatabase, SuppliesOrders;

    private function person(Supplier $supplier): User
    {
        $user = $this->staff(Role::Supplier);
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.suppliers.people.store', $supplier), ['user' => $user->id])->assertSessionHasNoErrors();

        return $user;
    }

    private function cancel(ShopOrder $order): ShopReturn
    {
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.order.cancel', $order), ['reason' => 'shop_none', 'sure' => '1'])->assertSessionHasNoErrors();

        return ShopReturn::query()->latest('id')->firstOrFail();
    }

    public function test_the_office_reads_who_still_works_on_it_and_the_supplier_reads_stop(): void
    {
        Setting::put('shop.switch.direct_supply', true);
        $supplier = $this->supplier('Example A');
        $person = $this->person($supplier);
        $o = $this->sent($supplier, ['ship_to' => 'buyer']);
        $this->signIn($person)->get(route('admin.supply.show', $o->id))->assertSee('1 Test Road')->assertDontSee('Stop:');

        $return = $this->cancel($o->order);
        $this->assertStringContainsString('Stop the work on it: '.$o->number().' (Example A)', session('message'));
        $this->get(route('admin.shop.returns.show', $return))->assertOk()->assertSee('Somebody still works on this')->assertSee(route('admin.shop.supplier-orders.show', $o), false);
        $this->get(route('admin.shop.supplier-orders.show', $o))->assertSee('cancelled or refunded')->assertSee('Cancel this order');

        $this->signIn($person)->get(route('admin.supply.show', $o->id))->assertOk()->assertSee('Stop: this order is no longer wanted.')->assertDontSee('1 Test Road')->assertDontSee('Can you do it?');
        $this->assertStringNotContainsString('1 Test Road', $this->get(route('admin.supply.csv', $o->id))->streamedContent());
        $this->get(route('admin.supply'))->assertSee('Stop: no longer wanted');
        // A page they opened before still has the button.
        $this->post(route('admin.supply.step', [$o->id, 'confirm']))->assertSessionHasErrors('order');
        $this->assertSame('sent', $o->refresh()->status);

        $this->signIn($this->staff(Role::Owner));
        $this->step($o, 'cancel', ['why' => 'Example'])->assertSessionHasNoErrors();
        $this->get(route('admin.shop.returns.show', $return))->assertDontSee('Somebody still works on this');
    }

    public function test_when_the_buyer_wants_fewer_pieces_nobody_is_told_to_stop_the_rest(): void
    {
        $this->signIn($this->staff(Role::Owner));
        $o = $this->sent($this->supplier('Example A'));
        $line = $o->order->items()->firstOrFail();
        $this->assertGreaterThan(1, $line->quantity);
        $return = app(\App\Services\Shop\Returns\Returns::class)->ask($o->order, [$line->id => 1], [], ['reason' => 'mind', 'wish' => 'money'], [], (string) \Illuminate\Support\Str::uuid());
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.returns.step', [$return, 'approve']), ['send_back' => '0'])->assertSessionHasNoErrors();
        $this->get(route('admin.shop.returns.show', $return))->assertOk()->assertSee('Fewer pieces of this order are needed now')->assertSee($o->number())->assertDontSee('Stop it there');
    }

    public function test_pieces_in_the_making_are_named_too_and_a_quiet_order_says_nothing(): void
    {
        $order = $this->designed();
        $this->signIn($this->staff(Role::Owner));
        $job = $this->jobs($order);
        $return = $this->cancel($order);
        $this->assertStringContainsString('Stop the work on it: '.$job->number(), session('message'));
        $this->get(route('admin.shop.returns.show', $return))->assertSee(route('admin.shop.production.show', $job), false);

        $quiet = $this->cancel($this->paidOrder());
        $this->assertStringNotContainsString('Stop the work', session('message'));
        $this->get(route('admin.shop.returns.show', $quiet))->assertDontSee('Somebody still works on this');
    }
}
