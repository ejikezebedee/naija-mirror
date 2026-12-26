<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\ShopOrder;
use App\Models\ShopReturn;
use App\Models\ShopRule;
use App\Models\ShopRuleRun;
use App\Services\Shop\Rules\Rules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\TakesReturns;
use Tests\TestCase;

/** A buyer who was forgotten does not come back through the new pieces we sent for an old order. */
class ShopRulesForgottenTest extends TestCase
{
    use RefreshDatabase, TakesReturns;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        $this->rules();
        Setting::put('shop.notify_email', 'office@example.com');
    }

    /** New pieces for a return of this order, as the office sends them. */
    private function newPieces(ShopOrder $order): ShopOrder
    {
        $return = $this->inspected($this->returned($order));
        $this->step($return, 'replace')->assertSessionHasNoErrors();

        return $this->delivered(ShopOrder::query()->findOrFail($return->refresh()->new_order_id));
    }

    public function test_new_pieces_for_an_order_of_a_forgotten_buyer_bring_no_tag(): void
    {
        ShopRule::query()->create(['name' => 'Example', 'event' => 'return_asked', 'options' => ['tag' => 'Sends back'], 'steps' => ['tag'], 'is_on' => true, 'on_since' => now()->subMinute()]);
        $shirt = $this->shirt();
        $first = $this->delivered($this->bought($shirt, ['M' => 1]));
        $other = $this->delivered($this->bought($shirt, ['M' => 1], ['email' => 'other@example.com', 'email_hash' => hash('sha256', 'other')]));
        Rules::forget($first->email_hash);
        // New pieces, and new pieces for those again: neither of these orders carries the mark itself.
        $second = $this->newPieces($first->refresh());
        $third = $this->newPieces($second);
        $this->returned($third);
        $this->assertSame([null, null], DB::table('shop_orders')->whereIn('id', [$second->id, $third->id])->pluck('buyer_forgotten_at')->all());
        $this->returned($this->newPieces($other));
        $this->artisan('shop:rules');
        $this->assertSame(ShopReturn::query()->count(), ShopRuleRun::query()->where('state', 'done')->count());
        $this->assertSame([$other->email_hash], DB::table('shop_customer_tags')->distinct()->pluck('email_hash')->all());
    }
}
