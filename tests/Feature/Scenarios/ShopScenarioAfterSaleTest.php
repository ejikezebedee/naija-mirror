<?php

namespace Tests\Feature\Scenarios;

use App\Enums\Role;
use App\Mail\ReturnNews;
use App\Mail\ShopOrderSent;
use App\Mail\ShopReceipt;
use App\Mail\ShopRefunded;
use App\Models\AffiliateCommission;
use App\Models\ProductionJob;
use App\Models\Shipment;
use App\Models\ShopOrder;
use App\Models\ShopPartner;
use App\Models\ShopRefund;
use App\Models\ShopReturn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\PlaysShop;
use Tests\Support\PlaysSuppliers;
use Tests\TestCase;

/** Section 41, after the sale: cancelled, sent back, lost, exchanged. SIMULATION: see Tests\Support\PlaysShop. */
class ShopScenarioAfterSaleTest extends TestCase
{
    use PlaysShop, PlaysSuppliers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->opensShop();
        $this->put(route('admin.shop.returns.rules'), ['days' => '14', 'pays' => 'buyer', 'pays_fault' => 'shop', 'address' => "Example Shop\nLagos"])->assertSessionHasNoErrors();
    }

    /** The parcel leaves with everything in it, and arrives two days later. */
    private function arrives(ShopOrder $order): Shipment
    {
        $this->packs($order, $order->items()->pluck('quantity', 'id')->all(), ['carrier_name' => 'Example Post', 'tracking' => 'P-1'])->assertSessionHasNoErrors();
        $this->travel(2)->days();
        $parcel = Shipment::query()->latest('id')->firstOrFail();
        $this->post(route('admin.shop.parcel.status', $parcel), ['status' => 'delivered'])->assertSessionHasNoErrors();

        return $parcel;
    }

    /** @param  array<int, int>  $pieces  by order line */
    private function sendsBack(ShopOrder $order, array $pieces, array $with = []): ShopReturn
    {
        $this->buyer()->get('/shop/order/'.$order->uuid.'/return')->assertOk();
        $this->post('/shop/order/'.$order->uuid.'/return', $with + ['pieces' => $pieces, 'reason' => 'mind', 'wish' => 'money', 'form' => (string) Str::uuid()])->assertSessionHasNoErrors()->assertRedirect();

        return ShopReturn::query()->latest('id')->firstOrFail();
    }

    private function decides(ShopReturn $return, string $step, array $with = []): TestResponse
    {
        return $this->office()->from(route('admin.shop.returns.show', $return))->post(route('admin.shop.returns.step', [$return, $step]), $with);
    }

    /** Accepted, here again, and looked at: all pieces are good and go back on sale. */
    private function comesBack(ShopReturn $return): void
    {
        $this->decides($return, 'approve', ['send_back' => '1'])->assertSessionHasNoErrors();
        $this->decides($return, 'received')->assertSessionHasNoErrors();
        $this->decides($return, 'inspect', ['lines' => $return->items->mapWithKeys(fn ($i) => [$i->id => ['back' => $i->quantity, 'bad' => 0, 'missing' => 0, 'condition' => 'new']])->all()])->assertSessionHasNoErrors();
    }

    /** The money of a return leaves in two steps: decided there, and sent on the page of the order. */
    private function givesBack(ShopReturn $return, array $with = []): ShopRefund
    {
        $this->decides($return, 'money', $with)->assertSessionHasNoErrors();
        $this->decides($return, 'money', $with)->assertConflict();
        $this->post(route('admin.shop.refunds.send', ShopRefund::query()->sole()))->assertSessionHasNoErrors();

        return $this->refundArrives();
    }

    public function test_e2e_013_a_buyer_cancels_before_anything_is_made(): void
    {
        $shirt = $this->sellsShirt();
        $order = $this->buyer()->buysNow($shirt, 'M', 2);
        $this->pays($order);
        $line = $order->items()->sole()->id;
        $this->office()->post(route('admin.shop.order.production', $order), ['items' => [$line]])->assertSessionHasNoErrors();
        $job = ProductionJob::query()->sole();

        $form = ['pieces' => [$line => 2], 'form' => (string) Str::uuid()];
        foreach ([1, 2] as $press) {
            $this->buyer()->post('/shop/order/'.$order->uuid.'/withdraw', $form)->assertSessionHasNoErrors()->assertRedirect();
        }
        $return = ShopReturn::query()->sole();
        $this->assertMails(1, ReturnNews::class, 'ada@example.com');
        $this->office()->get(route('admin.shop.returns'))->assertOk()->assertSee($return->number);
        $this->decides($return, 'approve', ['send_back' => '0'])->assertSessionHasNoErrors();
        $this->job($job, 'cancelled')->assertSessionHasNoErrors();
        $this->assertSame([5, false], [$this->left($shirt), $order->refresh()->toSend()]);
        $refund = $this->givesBack($return, ['extras' => 'back']);
        $this->hour();
        $this->night();

        $this->assertSame([2000000, 'done', 'refunded', 5, 'cancelled'], [$refund->amount_minor, $refund->state, $order->refresh()->status, $this->left($shirt), $job->refresh()->status]);
        $this->assertSame([['invoice', 'cancellation'], 2000000, -14500], [$this->papers($order), $this->books()['refunds'], $this->books()['paystack']]);
        $this->packs($order, [$line => 2])->assertConflict();
        $this->buyer()->get('/shop/order/'.$order->uuid.'/return/'.$return->uuid)->assertOk()->assertSee('₦20,000');
        $this->assertMails(0, ShopOrderSent::class);
        $this->assertCount(1, $this->refunds, 'Paystack was asked once');
    }

    public function test_e2e_014_a_buyer_sends_one_piece_back(): void
    {
        $shirt = $this->sellsShirt();
        $this->buyer()->puts($shirt, 'M', 2)->assertSessionHasNoErrors();
        $order = $this->buysNow($shirt, 'L');
        $this->pays($order);
        $this->arrives($order);
        $m = $order->items()->where('option', 'M')->sole()->id;
        $return = $this->sendsBack($order, [$m => 1]);
        $this->comesBack($return);
        $refund = $this->givesBack($return);
        $this->hour();
        $this->night();

        // One of three pieces: its price goes back, and the delivery stays paid.
        $this->assertSame([900000, 'paid', 2900000], [$refund->amount_minor, $order->refresh()->status, $order->amount_minor]);
        $this->assertSame([4, 4, ['invoice', 'credit_note']], [$this->left($shirt), $this->left($shirt, 'L'), $this->papers($order)]);
        $this->assertSame([1985500, 900000, -2700000], [$this->books()['paystack'], $this->books()['refunds'], $this->books()['sales']]);
        $this->buyer()->get('/shop/order/'.$order->uuid)->assertOk()->assertSee($return->number);
        $this->get('/shop/order/'.$order->uuid.'/return/'.$return->uuid)->assertOk()->assertSee('₦9,000');
        $this->office()->get(route('admin.shop.order', $order))->assertOk()->assertSee('₦9,000');
        // What came back cannot be sent back again, the other pieces can.
        $this->buyer()->post('/shop/order/'.$order->uuid.'/return', ['pieces' => [$m => 2], 'reason' => 'mind', 'wish' => 'money', 'form' => (string) Str::uuid()])->assertSessionHasErrors();
        $this->assertSame([1, 1], [ShopReturn::query()->count(), count($this->refunds)]);
    }

    public function test_e2e_015_a_whole_order_is_paid_back(): void
    {
        [$shirt, $book] = [$this->sellsShirt(), $this->sellsBook()];
        $this->buyer()->puts($book)->assertSessionHasNoErrors();
        $order = $this->buysNow($shirt, 'M', 2);
        $this->pays($order);
        $line = $order->items()->where('product_id', $shirt->id)->sole()->id;
        $download = '/shop/download/'.$order->uuid.'/'.$order->items()->where('product_id', $book->id)->sole()->id;
        $this->get($download)->assertOk();
        $this->packs($order, [$line => 2])->assertSessionHasNoErrors();

        $refund = $this->refunds($order);
        // Paystack reports it twice, and the server asks again by itself.
        $this->refundArrives();
        $this->hour();
        $this->night();
        $this->assertSame([2300000, 'done', 'refunded', 3], [$refund->amount_minor, $refund->state, $order->refresh()->status, $this->left($shirt)]);
        $this->assertSame([['invoice', 'credit_note'], 2300000, -14500], [$this->papers($order), $this->books()['refunds'], $this->books()['paystack']]);
        $this->assertSame([1, 1], [ShopRefund::query()->count(), count($this->refunds)]);
        $this->buyer()->get($download)->assertStatus(404);
        $this->get('/shop/order/'.$order->uuid)->assertOk()->assertDontSee($download);
        $this->assertMails(1, ShopRefunded::class, 'ada@example.com');
        $this->office()->post(route('admin.shop.refunds.ask', $order), ['reason' => 'Example', 'key' => (string) Str::uuid()])->assertSessionHasErrors();
    }

    public function test_e2e_016_a_parcel_is_lost(): void
    {
        $shirt = $this->sellsShirt();
        $order = $this->buyer()->buysNow($shirt, 'M', 2);
        $this->pays($order);
        $line = $order->items()->sole()->id;
        $this->packs($order, [$line => 2], ['carrier_name' => 'Example Post', 'tracking' => 'P-1'])->assertSessionHasNoErrors();
        $lost = Shipment::query()->sole();
        $this->travel(9)->days();
        $this->office()->post(route('admin.shop.parcel.status', $lost), ['status' => 'lost'])->assertSessionHasNoErrors();
        $this->assertSame(['problem', 3], [$order->refresh()->shipping_state, $this->left($shirt)]);
        $this->office(Role::WarehouseManager)->get(route('admin.shop.orders', ['show' => 'problems']))->assertOk()->assertSee($order->number());
        $this->buyer()->get('/shop/order/'.$order->uuid)->assertOk()->assertSee('It was lost');

        // The same pieces go out again from the stock. The buyer pays nothing for them.
        $this->packs($order, [$line => 2], ['carrier_name' => 'Example Post', 'tracking' => 'P-2'])->assertSessionHasNoErrors();
        $this->packs($order, [$line => 1])->assertSessionHasErrors();
        $new = Shipment::query()->latest('id')->firstOrFail();
        $this->post(route('admin.shop.parcel.status', $new), ['status' => 'delivered'])->assertSessionHasNoErrors();
        $this->hour();
        $this->night();
        $this->assertSame(['delivered', false, 1, 'paid'], [$order->refresh()->shipping_state, $order->toSend(), $this->left($shirt), $order->status]);
        $this->assertSame([-1800000, 1985500, ['invoice']], [$this->books()['sales'], $this->books()['paystack'], $this->papers($order)]);
        $this->buyer()->get('/shop/order/'.$order->uuid)->assertOk()->assertSee('P-2');
        $this->assertMails(2, ShopOrderSent::class, 'ada@example.com');
        $this->assertMails(1, ShopReceipt::class);
    }

    public function test_e2e_017_a_buyer_wants_another_size(): void
    {
        $shirt = $this->sellsShirt();
        $order = $this->buyer()->buysNow($shirt, 'M');
        $this->pays($order);
        $this->arrives($order);
        $line = $order->items()->sole()->id;
        $return = $this->sendsBack($order, [$line => 1], ['reason' => 'size', 'wish' => 'size', 'sizes' => [$line => 'L']]);
        $this->comesBack($return);
        $this->decides($return, 'replace')->assertSessionHasNoErrors();
        $this->decides($return, 'replace')->assertConflict();
        $this->decides($return, 'money')->assertConflict();

        $new = ShopOrder::query()->latest('id')->firstOrFail();
        $this->assertSame([2, 'paid', 0, 'L', $new->id], [ShopOrder::query()->count(), $new->status, $new->amount_minor, $new->items()->sole()->option, $return->refresh()->new_order_id]);
        $this->assertSame([5, 4], [$this->left($shirt), $this->left($shirt, 'L')]);
        $this->office()->get(route('admin.shop.orders'))->assertOk()->assertSee($new->number());
        $this->packs($new, [$new->items()->sole()->id => 1])->assertSessionHasNoErrors();
        $this->hour();
        $this->night();
        $this->assertSame([5, 4, 0], [$this->left($shirt), $this->left($shirt, 'L'), count($this->refunds)]);
        $this->assertSame([-900000, 1085500, false], [$this->books()['sales'], $this->books()['paystack'], isset($this->books()['refunds'])]);
        $this->buyer()->get('/shop/order/'.$new->uuid)->assertOk()->assertSee('You pay nothing');
        $this->assertMails(2, ShopOrderSent::class, 'ada@example.com');
        $this->assertCount(1, $this->payments, 'the buyer paid once');
    }

    public function test_e2e_034_a_buyer_withdraws_in_time(): void
    {
        $shirt = $this->sellsShirt();
        $order = $this->buyer()->buysNow($shirt, 'M');
        $this->pays($order);
        $this->arrives($order);
        $this->travel(10)->days();

        // With another device, so without the address of the order: only its number and the email.
        $who = ['number' => $order->number(), 'email' => 'ada@example.com'];
        $this->buyer('phone')->get('/shop/withdraw')->assertOk();
        $this->post('/shop/withdraw', $who)->assertOk()->assertSee($order->number());
        $this->assertSame(0, ShopReturn::query()->count(), 'nothing happens before the second button');
        $form = $who + ['form' => (string) Str::uuid()];
        foreach ([1, 2] as $press) {
            $this->post('/shop/withdraw/confirm', $form)->assertOk();
        }
        $return = ShopReturn::query()->sole();
        $this->assertSame([ShopReturn::WITHDRAWAL, ShopReturn::ASKED], [$return->kind, $return->status]);
        $this->assertMails(1, ReturnNews::class, 'ada@example.com');

        $this->comesBack($return);
        $this->decides($return, 'money')->assertSessionHasErrors('extras');
        $refund = $this->givesBack($return, ['extras' => 'back']);
        $this->hour();
        $this->night();
        $this->assertSame([1100000, 'refunded', 5], [$refund->amount_minor, $order->refresh()->status, $this->left($shirt)]);
        $this->assertSame([['invoice', 'credit_note'], 1100000, -14500], [$this->papers($order), $this->books()['refunds'], $this->books()['paystack']]);
        $this->buyer()->get('/shop/order/'.$order->uuid.'/return/'.$return->uuid)->assertOk()->assertSee('₦11,000');
        $this->assertCount(1, $this->refunds);
    }

    public function test_e2e_037_a_partner_loses_the_commission_when_the_money_goes_back(): void
    {
        $rules = ['rate' => '10', 'days' => '14', 'least' => ['NGN' => ''], 'discount' => '', 'terms' => 'Example terms.'];
        $this->office()->put('/admin/shop/partners', $rules)->assertSessionHasNoErrors();
        $shirt = $this->sellsShirt();
        $this->buyer('partner')->signsIn('partner@example.com');
        $this->post('/partners', ['name' => 'Example partner', 'email' => 'partner@example.com', 'about' => 'Example: my own page.', 'agree' => '1'])->assertSessionHasNoErrors();
        $partner = ShopPartner::query()->sole();
        $this->office()->put('/admin/shop/partners/'.$partner->id, ['do' => 'active'])->assertSessionHasNoErrors();

        $orders = [];
        foreach (['ada', 'ben'] as $name) {
            $this->buyer($name)->get('/shop/with/'.$partner->refresh()->code)->assertRedirect(route('shop'));
            $this->pays($orders[$name] = $this->buysNow($shirt, 'M', 2, ['email' => $name.'@example.com']));
        }
        $earned = fn (string $name): AffiliateCommission => AffiliateCommission::query()->where('order_id', $orders[$name]->id)->sole();
        $this->hour();
        $this->assertSame([180000, 'waiting', 360000], [$earned('ada')->amount_minor, $earned('ada')->status, $this->books()['commission']]);

        // Ada gets her money back before the commission is approved, Ben after it was paid.
        $this->refunds($orders['ada']);
        $this->assertSame('reversed', $earned('ada')->status);
        $this->night();
        $this->travel(15)->days();
        $this->office()->put('/admin/shop/commissions/'.$earned('ada')->id, ['do' => 'approve'])->assertSessionHasErrors('do');
        $this->put('/admin/shop/commissions/'.$earned('ben')->id, ['do' => 'approve'])->assertSessionHasNoErrors();
        $this->post('/admin/shop/partners/'.$partner->id.'/paid', ['currency' => 'NGN', 'paid_on' => now()->toDateString(), 'note' => 'Example transfer', 'amount' => 180000, 'sure' => '1'])->assertSessionHasNoErrors();
        $this->hour();
        $this->assertSame([180000, -180000, false], [$this->books()['commission'], $this->books()['bank'], isset($this->books()['commission_due'])]);
        $this->refunds($orders['ben']);
        $this->night();
        $this->assertSame(['reversed', 'owed', ['NGN' => -180000]], [$earned('ada')->status, $earned('ben')->status, $partner->refresh()->owed()]);
        $this->assertSame([false, 180000], [isset($this->books()['commission']), $this->books()['commission_due']], 'the partner owes it now');
        $this->assertSame(2, AffiliateCommission::query()->count());
        $this->buyer('partner')->get('/partners')->assertOk()->assertDontSee('ada@example.com')->assertDontSee($orders['ben']->number());
        $this->office(Role::StoreManager)->put('/admin/shop/partners', $rules)->assertForbidden();
    }
}
