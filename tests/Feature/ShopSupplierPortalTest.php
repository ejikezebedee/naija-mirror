<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\ProductionJob;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\SuppliesOrders;
use Tests\TestCase;

/** Commerce milestone 12: what the people at a supplier see, and everything they do not. */
class ShopSupplierPortalTest extends TestCase
{
    use RefreshDatabase, SuppliesOrders;

    private function person(Supplier $supplier): User
    {
        $user = $this->staff(Role::Supplier);
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.suppliers.people.store', $supplier), ['user' => $user->id])->assertSessionHasNoErrors();

        return $user;
    }

    public function test_they_see_only_their_own_orders_that_were_sent(): void
    {
        [$a, $b] = [$this->supplier('Example A'), $this->supplier('Example B')];
        [$pa, $pb] = [$this->person($a), $this->person($b)];
        $sent = $this->sent($a);
        $order = $this->paidOrder();
        $this->split($order, [$order->items()->value('id') => [$a, 1]]);
        $draft = \App\Models\SupplierOrder::query()->latest('id')->firstOrFail();
        $this->signIn($pa)->get(route('admin.supply'))->assertOk()->assertSee($sent->number())->assertDontSee($draft->number().'<', false);
        $this->get(route('admin.supply.show', $sent->id))->assertOk()->assertSee('EX-M');
        $this->get(route('admin.supply.show', $draft->id))->assertNotFound();
        $this->signIn($pb)->get(route('admin.supply'))->assertOk()->assertSee('No orders yet.');
        foreach (['admin.supply.show', 'admin.supply.csv'] as $page) {
            $this->get(route($page, $sent->id))->assertNotFound();
        }
        $this->post(route('admin.supply.step', [$sent->id, 'confirm']))->assertNotFound();
        $this->assertSame('sent', $sent->refresh()->status);
    }

    public function test_they_never_see_the_buyers_email_what_was_paid_or_the_rest_of_the_office(): void
    {
        Setting::put('shop.switch.direct_supply', true);
        $a = $this->supplier();
        $person = $this->person($a);
        $o = $this->sent($a, ['ship_to' => 'buyer']);
        $this->signIn($person);
        $page = $this->get(route('admin.supply.show', $o->id))->assertOk()->assertSee('1 Test Road')->assertSee('Ada Example');
        $csv = $this->get(route('admin.supply.csv', $o->id))->assertOk()->streamedContent();
        foreach (['buyer@example.com', '$', $o->order->number()] as $secret) {
            $page->assertDontSee($secret);
            $this->assertStringNotContainsString($secret, $csv);
        }
        foreach ([route('admin.shop'), route('admin.shop.orders'), route('admin.shop.order', $o->order_id), route('admin.shop.supplier-orders'), route('admin.shop.supplier-orders.show', $o), route('admin.shop.suppliers'), route('admin.shop.production'), route('admin.staff')] as $closed) {
            $this->get($closed)->assertForbidden();
        }
        $this->post(route('admin.search'), ['q' => 'Ada'])->assertForbidden();
        $this->get(route('admin.dashboard'))->assertRedirect(route('admin.supply'));
        $this->get(route('admin.supply'))->assertDontSee('admin/search', false)->assertDontSee('admin/assignments', false)->assertDontSee('admin/investigations', false);
        Setting::put('shop.switch.direct_supply', false);
        $this->get(route('admin.supply.show', $o->id))->assertOk()->assertDontSee('1 Test Road');
    }

    public function test_the_address_is_gone_once_the_parcel_arrived_or_the_order_was_refunded(): void
    {
        Setting::put('shop.switch.direct_supply', true);
        $a = $this->supplier();
        $person = $this->person($a);
        $o = $this->sent($a, ['ship_to' => 'buyer']);
        $o->order->update(['status' => 'refunded']);
        $this->signIn($person)->get(route('admin.supply.show', $o->id))->assertOk()->assertSee('Stop: this order is no longer wanted.')->assertDontSee('1 Test Road');
        $o->order->update(['status' => 'paid']);
        $o->update(['status' => 'arrived']);
        $this->get(route('admin.supply.show', $o->id))->assertOk()->assertDontSee('1 Test Road');
    }

    public function test_they_answer_send_and_the_shop_is_told(): void
    {
        $a = $this->supplier();
        $person = $this->person($a);
        $manager = $this->staff(Role::StoreManager);
        $o = $this->sent($a);
        $this->signIn($person);
        $this->from('/admin/supply')->post(route('admin.supply.step', [$o->id, 'confirm']), ['expected_on' => now()->subDay()->toDateString()])->assertSessionHasErrors('expected_on');
        $this->post(route('admin.supply.step', [$o->id, 'confirm']), ['expected_on' => now()->addDays(3)->toDateString(), 'their_number' => 'T-1'])->assertSessionHasNoErrors();
        $this->post(route('admin.supply.step', [$o->id, 'dispatch']), ['tracking' => 'TR-9'])->assertSessionHasNoErrors();
        $this->assertSame(['dispatched', 'T-1', 'TR-9'], [$o->refresh()->status, $o->their_number, $o->tracking]);
        $this->assertSame(2, $manager->notifications()->count());
        $this->post('/admin/supply/'.$o->id.'/arrived')->assertNotFound();
        $two = $this->signIn($this->staff(Role::Owner))->sent($a);
        $this->signIn($person)->post(route('admin.supply.step', [$two->id, 'refused']), ['why' => 'No fabric'])->assertRedirect(route('admin.supply'));
        $this->assertSame('refused', $two->refresh()->status);
        $this->get(route('admin.supply'))->assertDontSee('admin/supply/'.$two->id.'"', false);
    }

    public function test_they_get_the_files_for_the_printer_of_their_own_jobs_only(): void
    {
        $a = $this->supplier('Example A');
        [$person, $other] = [$this->person($a), $this->person($this->supplier('Example B'))];
        $this->app['auth']->forgetGuards();
        $order = $this->designed(2);
        $this->signIn($this->staff(Role::Owner));
        $this->split($order, [$order->items()->value('id') => [$a, 1]])->assertSessionHasNoErrors();
        $o = \App\Models\SupplierOrder::query()->sole();
        $this->jobs($order);
        [$theirs, $ours] = [ProductionJob::query()->where('supplier_id', $a->id)->sole(), ProductionJob::query()->whereNull('supplier_id')->sole()];
        $this->costs($o);
        $this->step($o, 'approve');
        $this->signIn($person)->get(route('admin.supply.file', [$o->id, $theirs->id, 'front', 'png']))->assertNotFound();
        $this->signIn($this->staff(Role::Owner))->step($o, 'send')->assertSessionHasNoErrors();
        $this->signIn($person)->get(route('admin.supply.show', $o->id))->assertOk()->assertSee('60 × 80 mm');
        $this->get(route('admin.supply.file', [$o->id, $theirs->id, 'front', 'png']))->assertOk();
        $this->get(route('admin.supply.file', [$o->id, $ours->id, 'front', 'png']))->assertNotFound();
        $this->post(route('admin.supply.job', [$o->id, $theirs->id, 'made']))->assertSessionHasNoErrors();
        $this->assertSame('made', $theirs->refresh()->status);
        $this->post('/admin/supply/'.$o->id.'/jobs/'.$theirs->id.'/checked')->assertNotFound();
        $this->signIn($other)->get(route('admin.supply.file', [$o->id, $theirs->id, 'front', 'png']))->assertNotFound();
    }

    public function test_a_person_belongs_to_one_supplier_and_loses_it_with_the_role(): void
    {
        [$a, $b] = [$this->supplier('Example A'), $this->supplier('Example B')];
        $person = $this->person($a);
        $this->post(route('admin.shop.suppliers.people.store', $b), ['user' => $person->id])->assertSessionHasErrors('user');
        $this->post(route('admin.shop.suppliers.people.store', $b), ['user' => $this->staff(Role::WarehouseManager)->id])->assertSessionHasErrors('user');
        $this->get(route('admin.shop.suppliers.edit', $a))->assertSee($person->name);
        $this->signIn($this->staff(Role::StoreManager))->post(route('admin.shop.suppliers.people.store', $b), ['user' => $person->id])->assertForbidden();
        $this->signIn($this->staff(Role::Owner))->put(route('admin.staff.update', $person), ['role' => 'reader', 'is_active' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('supplier_users')->count(), 'a new role ends it');
        $person->refresh()->forceFill(['role' => 'supplier'])->save();
        $this->post(route('admin.shop.suppliers.people.store', $a), ['user' => $person->id])->assertSessionHasNoErrors();
        $this->delete(route('admin.shop.suppliers.people.destroy', [$a, $person->id]))->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('supplier_users')->count());
        $this->signIn($person)->get(route('admin.supply'))->assertOk()->assertSee('not connected with a supplier yet');
    }

    public function test_a_closed_supplier_and_other_roles_see_nothing_here(): void
    {
        $a = $this->supplier();
        $person = $this->person($a);
        $o = $this->sent($a);
        $a->update(['archived_at' => now()]);
        $this->signIn($person)->get(route('admin.supply.show', $o->id))->assertForbidden();
        $a->update(['archived_at' => null]);
        Setting::put('shop.switch.supply', false);
        $this->get(route('admin.supply'))->assertOk()->assertSee('closed for now');
        $this->get(route('admin.supply.show', $o->id))->assertForbidden();
        foreach ([Role::Owner, Role::Editor, Role::WarehouseManager] as $role) {
            $this->signIn($this->staff($role))->get(route('admin.supply'))->assertForbidden();
        }
    }

    public function test_the_address_is_gone_two_weeks_after_dispatch_even_when_nobody_says_it_arrived(): void
    {
        Setting::put('shop.switch.direct_supply', true);
        $a = $this->supplier();
        $person = $this->person($a);
        $o = $this->sent($a, ['ship_to' => 'buyer']);
        $page = fn () => $this->signIn($person)->get(route('admin.supply.show', $o->id))->assertOk();
        $this->travel(20)->days();
        $page()->assertSee('1 Test Road');
        $this->post(route('admin.supply.step', [$o->id, 'dispatch']), ['tracking' => 'TR-1'])->assertSessionHasNoErrors();
        $this->travel(13)->days();
        $page()->assertSee('1 Test Road');
        $this->post(route('admin.supply.step', [$o->id, 'dispatch']), ['tracking' => 'TR-2'])->assertSessionHasNoErrors();
        $this->travel(25)->hours();
        $page()->assertDontSee('1 Test Road')->assertDontSee('0800555');
        $this->assertStringNotContainsString('1 Test Road', $this->get(route('admin.supply.csv', $o->id))->streamedContent());
        $two = $this->signIn($this->staff(Role::Owner))->sent($a, ['ship_to' => 'buyer']);
        $two->order->update(['sent_at' => now()]);
        $this->travel(15)->days();
        $this->signIn($person)->get(route('admin.supply.show', $two->id))->assertOk()->assertDontSee('1 Test Road');
    }

    public function test_they_do_not_see_a_remake_before_it_is_approved_and_sent(): void
    {
        $a = $this->supplier();
        $person = $this->person($a);
        $o = $this->sent($a);
        $job = $this->jobs($o->order);
        $this->post(route('admin.shop.production.step', [$job, 'made']))->assertSessionHasNoErrors();
        $this->post(route('admin.shop.production.check', $job), ['good' => 2, 'bad' => 1, 'note' => 'Crooked'])->assertSessionHasNoErrors();
        $this->post(route('admin.shop.production.again', $job), ['quantity' => 1, 'reason' => 'Crooked'])->assertSessionHasNoErrors();
        $new = ProductionJob::query()->where('kind', 'again')->sole();
        $this->signIn($person)->get(route('admin.supply.show', $o->id))->assertOk()->assertDontSee($new->number());
        $this->post(route('admin.supply.job', [$o->id, $new->id, 'making']))->assertNotFound();
    }
}
