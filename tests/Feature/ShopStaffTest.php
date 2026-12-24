<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Http\Controllers\Auth\LoginController;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Models\StaffGrant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Commerce milestone 03: who in the shop may see and do what, and rights given to one person, also for a while. */
class ShopStaffTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
    }

    private function order(): ShopOrder
    {
        $order = ShopOrder::query()->forceCreate(['uuid' => (string) \Str::uuid(), 'provider' => 'paystack', 'email_hash' => str_repeat('a', 64), 'email' => 'ada@example.com', 'currency' => 'NGN', 'amount_minor' => 1050000, 'items_minor' => 850000, 'delivery_minor' => 200000,
            'status' => ShopOrder::PAID, 'paid_at' => now(), 'needs_delivery' => true, 'delivery' => ['name' => 'Ada Obi', 'country' => 'NG', 'street' => '1 Example Street', 'city' => 'Enugu', 'region' => '', 'postcode' => '', 'phone' => '+234 800']]);
        $order->items()->create(['name' => 'Mirror shirt', 'option' => 'M', 'quantity' => 1, 'unit_minor' => 850000]);

        return $order;
    }

    public function test_each_shop_role_sees_only_what_its_work_needs(): void
    {
        $order = $this->order();
        // role => [products, the order, the address, the money, sending, refunding, delivery prices, the newsroom]
        $matrix = [
            'store_manager' => [true, true, true, true, true, true, false, false],
            'product_manager' => [true, false, false, false, false, false, false, false],
            'warehouse_manager' => [false, true, true, false, true, false, false, false],
            'production_manager' => [false, true, false, false, false, false, false, false],
            'customer_support' => [false, true, true, true, false, false, false, false],
            'auditor' => [false, true, false, true, false, false, false, false],
            'finance_manager' => [false, true, false, true, false, true, false, true],
            'commercial_manager' => [true, false, false, false, false, false, false, true],
            'editor' => [false, false, false, false, false, false, false, true],
            'owner' => [true, true, true, true, true, true, true, true],
        ];
        foreach ($matrix as $role => [$products, $orders, $address, $money, $send, $refund, $settings, $newsroom]) {
            $user = $this->staff($role);
            $this->signIn($user)->get('/admin/shop')->assertStatus($products ? 200 : 403);
            $page = $this->signIn($user)->get('/admin/shop/orders/'.$order->id)->assertStatus($orders ? 200 : 403);
            $list = $this->signIn($user)->get('/admin/shop/orders')->assertStatus($orders ? 200 : 403);
            if ($orders) {
                $page->assertSee('Mirror shirt');
                $see = fn (bool $may) => $may ? 'assertSee' : 'assertDontSee';
                $page->{$see($address)}('1 Example Street')->{$see($address)}('ada@example.com')->{$see($money)}('10,500')->{$see($send)}('Send the parcel')->{$see($refund)}('Refund this order');
                $list->{$see($money)}('10,500');
                // The buyer's own page holds the address and the money together.
                $page->{$see($address && $money)}($order->uuid);
            }
            $this->signIn($user)->put('/admin/shop/settings', [])->assertStatus($settings ? 302 : 403);
            $this->signIn($user)->put('/admin/shop/switches', ['switches' => ['orders' => '1']])->assertStatus($settings ? 302 : 403);
            $this->signIn($user)->get('/admin/calendar')->assertStatus($newsroom ? 200 : 403);
            $this->signIn($user)->get('/admin/account')->assertOk();
            if (! $send) {
                $this->signIn($user)->post("/admin/shop/orders/{$order->id}/sent")->assertForbidden();
            }
            if (! $refund) {
                $this->signIn($user)->post("/admin/shop/orders/{$order->id}/refunded")->assertForbidden();
            }
        }
        $this->assertTrue($order->refresh()->toSend());
        $this->signIn($this->staff('auditor'))->get('/admin/audit')->assertOk();
        $this->signIn($this->staff('warehouse_manager'))->get('/admin/audit')->assertForbidden();
    }

    public function test_shop_staff_start_in_the_shop_and_reach_no_other_page(): void
    {
        $packer = $this->staff('warehouse_manager');
        $this->assertTrue(LoginController::maySignIn($packer));
        $this->assertSame(route('admin.shop.orders'), LoginController::homeFor($packer));
        $this->assertSame(route('admin.shop'), LoginController::homeFor($this->staff('product_manager')));
        $this->signIn($packer)->get('/admin')->assertRedirect(route('admin.shop.orders'));
        foreach (\Route::getRoutes() as $route) {
            $name = (string) $route->getName();
            if (str_starts_with($name, 'admin.') && in_array('GET', $route->methods(), true) && $route->parameterNames() === [] && ! preg_match('/^admin\.(dashboard|shop|account|notifications|mfa|search$)/', $name)) {
                $this->signIn($packer)->get(route($name))->assertForbidden();
            }
        }
        $this->signIn($packer)->get('/admin/shop/orders')->assertDontSee('Editorial calendar')->assertDontSee('Write article');
    }

    public function test_the_owner_gives_one_person_a_right_for_a_while(): void
    {
        $owner = $this->staff(Role::Owner);
        $editor = $this->staff(Role::Editor);
        $this->signIn($editor)->get('/admin/shop/orders')->assertForbidden();
        $this->signIn($owner)->post("/admin/staff/{$editor->id}/grants", ['ability' => 'shop.orders', 'until' => now()->addDays(3)->toDateString()])->assertSessionHasNoErrors();
        $this->signIn($editor->fresh())->get('/admin/shop/orders')->assertOk();
        $this->signIn($owner)->get('/admin/staff')->assertSee('See orders');
        $this->assertTrue(DB::table('audit_logs')->where('event', 'staff.right_given')->exists());
        $this->travel(4)->days();
        $this->signIn($editor->fresh())->get('/admin/shop/orders')->assertForbidden();
    }

    public function test_a_right_can_be_taken_back_and_goes_with_a_new_role(): void
    {
        $owner = $this->staff(Role::Owner);
        $editor = $this->staff(Role::Editor);
        $give = fn (string $ability) => $this->signIn($owner)->post("/admin/staff/{$editor->id}/grants", ['ability' => $ability])->assertSessionHasNoErrors();
        $give('shop.orders');
        $give('shop.orders');
        $grant = StaffGrant::query()->sole();
        $this->signIn($owner)->delete("/admin/staff/{$editor->id}/grants/{$grant->id}");
        $this->signIn($editor->fresh())->get('/admin/shop/orders')->assertForbidden();
        $give('shop.manage');
        $this->signIn($owner)->put("/admin/staff/{$editor->id}", ['role' => 'author', 'is_active' => '1']);
        $this->assertSame(0, StaffGrant::query()->count());
    }

    public function test_only_shop_rights_can_be_given_and_only_by_who_holds_them(): void
    {
        $owner = $this->staff(Role::Owner);
        $editor = $this->staff(Role::Editor);
        $this->signIn($owner)->post("/admin/staff/{$editor->id}/grants", ['ability' => 'integrations.manage'])->assertSessionHasErrors('ability');
        $this->signIn($owner)->post("/admin/staff/{$editor->id}/grants", ['ability' => 'shop.orders', 'until' => now()->subDay()->toDateString()])->assertSessionHasErrors('until');
        $this->signIn($owner)->post("/admin/staff/{$owner->id}/grants", ['ability' => 'shop.orders'])->assertForbidden();
        $this->signIn($editor)->post("/admin/staff/{$editor->id}/grants", ['ability' => 'shop.orders'])->assertForbidden();
        $this->signIn($this->staff(Role::Administrator))->post("/admin/staff/{$owner->id}/grants", ['ability' => 'shop.orders'])->assertForbidden();
        // A right alone lets nobody in who is not staff, and a disabled person has none.
        $reader = $this->staff(Role::Reader);
        StaffGrant::query()->create(['user_id' => $reader->id, 'ability' => 'shop.orders']);
        $this->signIn($reader)->get('/admin/shop/orders')->assertForbidden();
        StaffGrant::query()->create(['user_id' => $editor->id, 'ability' => 'shop.orders']);
        $editor->forceFill(['is_active' => false])->save();
        $this->assertFalse(User::query()->findOrFail($editor->id)->canAccess('shop.orders'));
        // A right that is not on the list does nothing, even if it is in the table.
        $other = $this->staff(Role::Author);
        StaffGrant::query()->create(['user_id' => $other->id, 'ability' => 'integrations.manage']);
        $this->assertFalse($other->canAccess('integrations.manage'));
    }

    public function test_shop_people_are_not_offered_or_given_newsroom_work(): void
    {
        $packer = $this->staff('warehouse_manager', ['name' => 'Pat Packer']);
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->get('/admin/assignments')->assertOk()->assertDontSee('Pat Packer');
        $this->signIn($owner)->get('/admin/desks')->assertOk()->assertDontSee('Pat Packer');
        $this->assertFalse($packer->role->isNewsroom());
        $this->assertTrue($this->staff(Role::Editor)->role->isNewsroom());
        $this->signIn($owner)->post('/admin/assignments', ['title' => 'Secret story', 'type' => 'story', 'priority' => 'normal', 'assignee_id' => $packer->id])->assertSessionHasErrors();
        $this->assertSame(0, $packer->notifications()->count());
    }

    public function test_a_right_about_orders_brings_the_orders_with_it(): void
    {
        $owner = $this->staff(Role::Owner);
        $editor = $this->staff(Role::Editor);
        $order = $this->order();
        $this->signIn($owner)->post("/admin/staff/{$editor->id}/grants", ['ability' => 'shop.send']);
        $this->signIn($editor->fresh())->get('/admin/shop/orders/'.$order->id)->assertOk()->assertSee('Send the parcel')->assertDontSee('1 Example Street')->assertDontSee('10,500')->assertDontSee('Nigeria');
        $this->signIn($editor->fresh())->post("/admin/shop/orders/{$order->id}/resend")->assertForbidden();
        $this->signIn($owner)->post("/admin/staff/{$editor->id}/grants", ['ability' => 'shop.customers']);
        $this->signIn($editor->fresh())->get('/admin/shop/orders/'.$order->id)->assertSee('1 Example Street');
        $orders = StaffGrant::query()->where('ability', 'shop.orders')->sole();
        $this->signIn($owner)->delete("/admin/staff/{$editor->id}/grants/{$orders->id}");
        $this->assertSame(0, StaffGrant::query()->count(), 'rights about orders go with the orders');
    }

    public function test_rights_end_when_an_account_is_disabled(): void
    {
        $editor = $this->staff(Role::Editor);
        StaffGrant::query()->create(['user_id' => $editor->id, 'ability' => 'shop.orders']);
        $this->signIn($this->staff(Role::Owner))->put("/admin/staff/{$editor->id}", ['role' => 'editor', 'is_active' => '0']);
        $this->assertSame(0, StaffGrant::query()->count());
    }

    public function test_no_shop_role_can_change_anything_in_the_newsroom(): void
    {
        $order = $this->order();
        foreach (['store_manager', 'product_manager', 'warehouse_manager', 'production_manager', 'customer_support', 'auditor'] as $role) {
            $user = $this->staff($role);
            $middleware = new \App\Http\Middleware\EditorialAccess;
            foreach (\Route::getRoutes() as $route) {
                $name = (string) $route->getName();
                if (! str_starts_with($name, 'admin.') || in_array($name, ['admin.dashboard', 'admin.search'], true) || preg_match('/^admin\.(shop|account|passkeys|mfa|notifications)(\.|$)/', $name) || ($role === 'auditor' && str_starts_with($name, 'admin.audit'))) {
                    continue;
                }
                $request = \Illuminate\Http\Request::create('/admin/x', $route->methods()[0]);
                $request->setUserResolver(fn () => $user);
                $request->setRouteResolver(fn () => $route);
                try {
                    $middleware->handle($request, fn () => response('in'));
                    $this->fail("$role reaches $name");
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                    $this->assertSame(403, $e->getStatusCode());
                }
            }
        }
    }

    public function test_a_role_this_version_does_not_know_is_read_as_no_access(): void
    {
        $user = $this->staff(Role::Editor);
        DB::table('users')->where('id', $user->id)->update(['role' => 'role_of_tomorrow']);
        $user = User::query()->findOrFail($user->id);
        $this->assertSame(Role::Reader, $user->role);
        $this->assertFalse($user->canAccess('newsroom.access'));
        $user->update(['job_title' => 'Example']);
        $this->assertSame('role_of_tomorrow', DB::table('users')->where('id', $user->id)->value('role'));
        $this->signIn($this->staff(Role::Owner))->get('/admin/staff')->assertOk();
    }

    public function test_a_product_manager_puts_a_picture_live(): void
    {
        config(['newsroom.independent_approval' => false]);
        $this->assertTrue(\App\Http\Controllers\Admin\ProductController::approvesPictures($this->staff('product_manager')));
        $this->assertFalse(\App\Http\Controllers\Admin\ProductController::approvesPictures($this->staff(Role::Author)));
        config(['newsroom.independent_approval' => true]);
        $this->assertFalse(\App\Http\Controllers\Admin\ProductController::approvesPictures($this->staff('product_manager')));
    }
}
