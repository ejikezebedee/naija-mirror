<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\ReturnAlert;
use App\Mail\ReturnNews;
use App\Mail\ShopOrderAlert;
use App\Mail\ShopReceipt;
use App\Models\PaymentAttempt;
use App\Models\Setting;
use App\Models\ShopCareFile;
use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Models\ShopReturn;
use App\Services\Media\MalwareScanner;
use App\Services\Shop\Payments\Refunds;
use App\Services\Shop\Returns\Returns;
use App\Services\Shop\Shipping\Parcels;
use App\Services\Shop\ShopFigures;
use App\Support\Tables;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\TakesReturns;
use Tests\TestCase;

/** Commerce milestone 14: returns, from the buyer's request to the money or the new pieces. All data here is example data. */
class ShopReturnsTest extends TestCase
{
    use RefreshDatabase, TakesReturns;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    public function test_a_guest_asks_for_a_part_with_a_photo_and_only_once(): void
    {
        Setting::put('shop.notify_email', 'office@example.com');
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 2, 'L' => 1]));
        [$m, $l] = $order->items->pluck('id')->all();
        $this->get('/shop/order/'.$order->uuid)->assertOk()->assertSee('/shop/order/'.$order->uuid.'/return', false);
        $page = $this->get('/shop/order/'.$order->uuid.'/return')->assertOk()->assertSee('Example shirt, M')->assertHeader('X-Robots-Tag');
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        $form = ['form' => (string) Str::uuid(), 'reason' => 'faulty', 'wish' => 'replace', 'photos' => [UploadedFile::fake()->image('C:\\Ada at home.png', 2400, 1200)]];
        $this->ask($order, [$m => 1, $l => 0], $form)->assertSessionHasNoErrors()->assertRedirect();
        $this->ask($order, [$m => 1, $l => 0], $form)->assertRedirect();
        $return = ShopReturn::query()->sole();
        $this->assertMatchesRegularExpression('/^R-[A-Z0-9]{6}$/', $return->number);
        $this->assertSame([[$m, 1]], $return->items->map(fn ($i) => [$i->order_item_id, $i->quantity])->all());
        $this->assertStringNotContainsString('Example words', (string) DB::table('shop_returns')->value('words'));
        Mail::assertSent(ReturnNews::class, 1);
        Mail::assertSent(ReturnNews::class, fn (ReturnNews $mail) => $mail->hasTo('ada@example.com') && str_contains($mail->render(), $return->number) && ! str_contains($mail->render(), 'Example words'));
        Mail::assertSent(ReturnAlert::class, fn (ReturnAlert $mail) => $mail->hasTo('office@example.com') && ! str_contains($mail->render(), 'Ada') && ! str_contains($mail->render(), 'Example words'));

        // The photo is drawn anew, smaller, on the private disk, and opens only with the order's address.
        $photo = ShopCareFile::query()->sole();
        $this->assertSame([1600, 800, 'image/jpeg'], array_values(array_intersect_key((array) getimagesizefromstring((string) Storage::disk('local')->get($photo->path)), [0 => 1, 1 => 1, 'mime' => 1])));
        $url = '/shop/order/'.$order->uuid.'/return/'.$return->uuid.'/photo/'.$photo->uuid;
        $seen = $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', (string) $seen->headers->get('Cache-Control'));
        $other = $this->bought(\App\Models\Product::query()->sole(), ['L' => 1]);
        $this->get(str_replace($order->uuid, $other->uuid, $url))->assertNotFound();
        $this->get('/shop/order/'.$other->uuid.'/return/'.$return->uuid)->assertNotFound();
        $this->get('/shop/order/'.$order->uuid.'/return/'.$return->uuid)->assertOk()->assertSee($return->number)->assertSee('Example words of the buyer.')->assertSee('We are looking at it');
    }

    public function test_nobody_asks_for_more_than_was_bought_or_for_an_unpaid_order(): void
    {
        $order = $this->bought($this->shirt(), ['M' => 2]);
        $m = $order->items->first()->id;
        $this->ask($order, [$m => 3])->assertSessionHasErrors('pieces');
        $this->ask($order, [$m => 0])->assertSessionHasErrors('pieces');
        $this->ask($order, [999 => 1])->assertSessionHasErrors('pieces');
        $first = $this->returned($order, [$m => 1]);
        $this->ask($order, [$m => 2])->assertSessionHasErrors('pieces');
        // One that was refused does not stand in the way of a new one, for example when a fault shows later.
        $this->step($first, 'refuse', ['refusal' => 'other', 'answer' => 'Example answer.'])->assertSessionHasNoErrors();
        $this->ask($order->refresh(), [$m => 2], ['reason' => 'faulty'])->assertSessionHasNoErrors();
        $unpaid = $this->bought(\App\Models\Product::query()->sole(), ['M' => 1]);
        $unpaid->forceFill(['status' => ShopOrder::PENDING])->save();
        $this->ask($unpaid)->assertNotFound();
    }

    public function test_a_file_with_a_virus_or_that_is_no_photo_is_not_kept(): void
    {
        $this->mock(MalwareScanner::class)->shouldReceive('scan')->andReturn(['status' => 'infected', 'detail' => 'Example']);
        $order = $this->bought($this->shirt(), ['M' => 1]);
        $this->ask($order, [], ['photos' => [UploadedFile::fake()->createWithContent('photo.jpg', '<?php echo 1;')]])->assertSessionHasErrors('photos');
        $this->ask($order, [], ['photos' => [UploadedFile::fake()->image('a.jpg', 20, 20)]])->assertSessionHasErrors('photos');
        $this->assertSame([0, 0, []], [ShopReturn::query()->count(), ShopCareFile::query()->count(), Storage::disk('local')->allFiles()]);
    }

    public function test_a_fault_is_never_refused_because_of_time_and_a_refusal_can_be_answered_once(): void
    {
        $this->rules(['days' => 5]);
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 2]), now()->subDays(40));
        $m = $order->items->first()->id;
        $faulty = $this->returned($order, [$m => 1], ['reason' => 'faulty']);
        $this->step($faulty, 'refuse', ['refusal' => 'late', 'answer' => 'Example.'])->assertSessionHasErrors('refusal');
        $this->step($faulty, 'refuse', ['refusal' => 'own', 'answer' => 'Example.'])->assertSessionHasErrors('refusal');
        $this->assertSame(ShopReturn::ASKED, $faulty->refresh()->status);

        $mind = $this->returned($order, [$m => 1]);
        $this->assertFalse($mind->in_time);
        $this->step($mind, 'refuse', ['refusal' => 'late'])->assertSessionHasErrors('answer');
        $this->step($mind, 'refuse', ['refusal' => 'late', 'answer' => 'Example reason for the buyer.'])->assertSessionHasNoErrors();
        Mail::assertSent(ReturnNews::class, fn (ReturnNews $mail) => str_contains($mail->render(), 'Example reason for the buyer.'));
        $at = '/shop/order/'.$order->uuid.'/return/'.$mind->uuid;
        $this->get($at)->assertSee('Example reason for the buyer.')->assertSee('Ask us to look again');
        $this->post($at.'/object', ['words' => 'Please look at it again.'])->assertSessionHasNoErrors();
        $this->assertSame(ShopReturn::OBJECTED, $mind->refresh()->status);
        $this->get($at)->assertDontSee('Ask us to look again');
        $this->step($mind, 'refuse', ['refusal' => 'late', 'answer' => 'Our last word, an example.'])->assertSessionHasNoErrors();
        $this->get($at)->assertSee('Our last word, an example.')->assertDontSee('Ask us to look again');
        $this->post($at.'/object', ['words' => 'And once more, please.'])->assertConflict();
        $this->assertDatabaseHas('audit_logs', ['event' => 'shop.return_refuse']);
        $this->assertStringNotContainsString('Example reason', (string) DB::table('audit_logs')->get()->toJson());
    }

    public function test_pieces_that_come_back_go_into_the_stock_once(): void
    {
        $this->rules();
        $shirt = $this->shirt();
        $order = $this->delivered($this->bought($shirt, ['M' => 3]));
        $m = $order->items->first()->id;
        $this->assertSame(7, $this->left($shirt));
        $return = $this->returned($order, [$m => 3], ['reason' => 'size']);
        $this->step($return, 'received')->assertConflict();
        $this->step($return, 'approve', ['send_back' => '1'])->assertSessionHasNoErrors();
        $this->step($return, 'approve', ['send_back' => '1'])->assertConflict();
        $this->step($return, 'received', [], Role::WarehouseManager)->assertSessionHasNoErrors();
        $line = $return->items->first()->id;
        $this->step($return, 'inspect', ['lines' => [$line => ['back' => 3, 'bad' => 1, 'missing' => 0, 'condition' => 'new']]])->assertSessionHasErrors('lines');
        $look = ['lines' => [$line => ['back' => 1, 'bad' => 1, 'missing' => 1, 'condition' => 'worn']]];
        $this->step($return, 'inspect', $look, Role::WarehouseManager)->assertSessionHasNoErrors();
        $this->step($return, 'inspect', $look)->assertConflict();
        $this->assertSame(8, $this->left($shirt));
        $this->assertSame(1, (int) $shirt->variants()->where('option', 'M')->value('damaged'));
        $this->assertSame(['returned', 'returned_damaged'], $shirt->movements()->whereIn('reason', ['returned', 'returned_damaged'])->reorder('id')->pluck('reason')->all());
        // A refund that puts "the pieces" back finds only the one that is still out. The parcel cannot come back too: it arrived.
        app(Refunds::class)->byHand($order, PaymentAttempt::query()->sole(), null, $this->staff(Role::Owner), true);
        $this->assertSame(9, $this->left($shirt));
        $this->assertThrows(fn () => app(Parcels::class)->move($order->shipments()->sole(), 'returned', null, true, [], null), ValidationException::class, 'so it arrived');
        $this->assertSame(9, $this->left($shirt));
    }

    public function test_a_second_parcel_takes_nothing_twice_after_a_return(): void
    {
        $this->rules();
        $shirt = $this->shirt();
        $order = $this->bought($shirt, ['M' => 2]);
        $m = $order->items->first()->id;
        app(Parcels::class)->pack($order, [$m => 1], [], null, true, (string) Str::uuid());
        $this->inspected($this->returned($order, [$m => 1]));
        $this->assertSame(9, $this->left($shirt));
        app(Parcels::class)->pack($order, [$m => 1], [], null, true, (string) Str::uuid());
        $this->assertSame(9, $this->left($shirt));
        $this->assertNotNull($order->refresh()->sent_at);
    }

    public function test_the_refund_counts_discount_points_delivery_and_what_went_back_already(): void
    {
        $this->rules();
        // 3 × 10.00, less 1.00 discount and 1.00 points, and 5.00 delivery: 33.00
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 3], ['discount_name' => 'Example', 'discount_minor' => 100, 'points_used' => 20, 'points_minor' => 100, 'amount_minor' => 3300]));
        $m = $order->items->first()->id;
        $given = 0;
        foreach ([1, 2] as $n) {
            $return = $this->inspected($this->returned($order, [$m => 1]));
            $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.returns.show', $return))->assertOk()->assertSee('data-suggested="'.[1 => 934, 2 => 933][$n].'"', false);
            $this->step($return, 'money')->assertSessionHasNoErrors();
            $this->step($return, 'money')->assertConflict();
            $given += $return->refresh()->refund_minor;
            $this->assertSame(ShopReturn::DONE, $return->status);
        }
        $this->assertSame(1867, $given);
        $this->assertTrue($order->refresh()->isPaid());
        // With the last piece the whole order is back, so somebody has to say what happens with the delivery.
        $last = $this->inspected($this->returned($order, [$m => 1]));
        $this->step($last, 'money')->assertSessionHasErrors('extras');
        $this->step($last, 'money', ['extras' => 'back', 'amount' => '99'])->assertSessionHasErrors('refund');
        $this->step($last, 'money', ['extras' => 'back', 'amount' => '9'])->assertSessionHasErrors('answer');
        $this->step($last, 'money', ['extras' => 'back'])->assertSessionHasNoErrors();
        $this->assertSame([933 + 500, 500], [$last->refresh()->refund_minor, $last->extras_minor]);
        $this->assertSame(3300, (int) ShopRefund::query()->sum('amount_minor'));
        $this->assertSame(ShopOrder::REFUNDED, $order->refresh()->status);
        $this->get('/shop/order/'.$order->uuid.'/return/'.$last->uuid)->assertOk()->assertSee('$14.33');
    }

    public function test_money_given_back_before_is_taken_into_account(): void
    {
        $this->rules();
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 1]));
        app(Refunds::class)->byHand($order, PaymentAttempt::query()->sole(), 1200, $this->staff(Role::Owner), false);
        $return = $this->inspected($this->returned($order->refresh()));
        $this->step($return, 'money', ['extras' => 'back'])->assertSessionHasNoErrors();
        $this->assertSame([300, 1500], [$return->refresh()->refund_minor, (int) ShopRefund::query()->sum('amount_minor')]);
    }

    public function test_with_refunds_on_the_money_waits_for_a_person_in_the_refunds_part(): void
    {
        $this->rules();
        Setting::put('shop.switch.refunds', true);
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 2]));
        $return = $this->inspected($this->returned($order, [$order->items->first()->id => 1]));
        $this->step($return, 'money', [], Role::CustomerSupport)->assertForbidden();
        $this->step($return, 'money', [], Role::FinanceManager)->assertSessionHasNoErrors();
        $refund = ShopRefund::query()->sole();
        $this->assertSame([ShopRefund::ASKED, 1000, false, $return->refresh()->refund_key], [$refund->state, $refund->amount_minor, $refund->put_back, $refund->uuid]);
        app(Refunds::class)->decline($refund, $this->staff(Role::Owner));
        // Said no there: here somebody can decide again.
        $this->step($return, 'money')->assertSessionHasNoErrors();
        $this->assertSame([ShopRefund::DECLINED, ShopRefund::ASKED], ShopRefund::query()->orderBy('id')->pluck('state')->all());
    }

    public function test_money_that_was_never_written_down_can_be_decided_again(): void
    {
        $this->rules();
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 2]));
        $return = $this->inspected($this->returned($order, [$order->items->first()->id => 1]));
        // The server stopped between "decided" and the refund itself.
        $return->forceFill(['status' => ShopReturn::DONE, 'refund_key' => ShopReturn::newUuid(), 'money_order_id' => $order->id, 'refund_minor' => 1000, 'closed_at' => now()])->save();
        $this->step($return, 'money')->assertConflict();
        $this->travel(6)->minutes();
        $this->get(route('admin.shop.returns.show', $return))->assertSee('The refund did not go');
        $this->step($return, 'money')->assertSessionHasNoErrors();
        $this->step($return, 'money')->assertConflict();
        $this->travel(6)->minutes();
        $this->step($return, 'money')->assertConflict();
        $this->assertSame([1000], ShopRefund::query()->pluck('amount_minor')->all());
    }

    public function test_a_no_does_not_fit_pieces_that_are_back_for_sale(): void
    {
        $this->rules();
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 2]));
        $return = $this->inspected($this->returned($order, [$order->items->first()->id => 1]));
        $this->step($return, 'refuse', ['refusal' => 'other', 'answer' => 'Example.'])->assertSessionHasErrors('refusal');
        $this->assertSame(ShopReturn::INSPECTED, $return->refresh()->status);
    }

    public function test_another_size_goes_out_as_a_free_order_and_can_come_back_for_money(): void
    {
        $this->rules();
        Setting::put('shop.notify_email', 'office@example.com');
        $shirt = $this->shirt();
        $order = $this->delivered($this->bought($shirt, ['M' => 1]));
        $m = $order->items->first()->id;
        $this->ask($order, [$m => 1], ['reason' => 'size', 'wish' => 'size'])->assertSessionHasErrors('sizes.'.$m);
        $this->ask($order, [$m => 1], ['reason' => 'size', 'wish' => 'size', 'sizes' => [$m => 'XXL']])->assertSessionHasErrors('sizes.'.$m);
        $return = $this->inspected($this->returned($order, [$m => 1], ['reason' => 'size', 'wish' => 'size', 'sizes' => [$m => 'L']]));
        $free = app(ShopFigures::class)->between(now(), now())['free'];
        $line = $return->items->first()->id;
        $this->step($return, 'replace', ['sizes' => [$line => 'L']])->assertSessionHasNoErrors();
        $this->step($return, 'replace', ['sizes' => [$line => 'L']])->assertConflict();
        $new = ShopOrder::query()->latest('id')->first();
        $this->assertSame([2, 'free', 0, 'paid', true, 'Ada Obi'], [ShopOrder::query()->count(), $new->provider, $new->amount_minor, $new->status, $new->toSend(), $new->delivery['name']]);
        $this->assertSame(['L', 1, 0], [$new->items->first()->option, $new->items->first()->quantity, $new->items->first()->unit_minor]);
        $this->assertSame([10, 9, $new->id], [$this->left($shirt), $this->left($shirt, 'L'), $return->refresh()->new_order_id]);
        Mail::assertSent(ShopOrderAlert::class, 1);
        Mail::assertSent(ShopReceipt::class, fn (ShopReceipt $mail) => $mail->order->is($new) && str_contains($mail->render(), $return->number) && ! str_contains($mail->render(), 'Paid:'));
        $this->assertSame($free, app(ShopFigures::class)->between(now(), now())['free']);
        $this->get('/shop/order/'.$new->uuid)->assertOk()->assertSee('You pay nothing');

        // The new one does not please either: the money of the first order goes back.
        $again = $this->inspected($this->returned($this->delivered($new)));
        $this->step($again, 'money', ['extras' => 'keep'])->assertSessionHasNoErrors();
        $refund = ShopRefund::query()->sole();
        $this->assertSame([$order->id, 1000], [$refund->order_id, $refund->amount_minor]);
        $this->assertSame([10, 10], [$this->left($shirt), $this->left($shirt, 'L')]);
    }

    public function test_a_new_piece_is_only_promised_when_it_is_there(): void
    {
        $this->rules();
        $shirt = $this->shirt(['options' => ['M' => 1, 'L' => 0]]);
        $return = $this->inspected($this->returned($this->delivered($this->bought($shirt, ['M' => 1])), [], ['wish' => 'replace', 'reason' => 'faulty']), ['back' => 0, 'bad' => 1]);
        $this->step($return, 'replace', ['sizes' => [$return->items->first()->id => 'M']])->assertSessionHasErrors('sizes');
        $this->assertSame([1, ShopReturn::INSPECTED, null], [ShopOrder::query()->count(), $return->refresh()->status, $return->new_order_id]);
    }

    public function test_pieces_that_never_left_are_not_sent_and_go_back_to_the_stock(): void
    {
        $this->rules();
        $shirt = $this->shirt();
        $order = $this->bought($shirt, ['M' => 2]);
        $return = $this->returned($order, [$order->items->first()->id => 2]);
        $this->step($return, 'approve', ['send_back' => '1'])->assertSessionHasErrors('send_back');
        $this->step($return, 'approve', ['send_back' => '0'])->assertSessionHasNoErrors();
        $this->assertSame([10, false, 'Not sent'], [$this->left($shirt), $order->refresh()->toSend(), $order->statusLabel()]);
        $this->assertSame([], array_filter(Parcels::left($order)));
        $this->step($return, 'money', ['extras' => 'back'])->assertSessionHasNoErrors();
        $this->assertSame([ShopOrder::REFUNDED, 10], [$order->refresh()->status, $this->left($shirt)]);
        $this->assertSame(0, $order->shipments()->count());
    }

    public function test_a_packed_parcel_is_unpacked_first(): void
    {
        $order = $this->bought($this->shirt(), ['M' => 1]);
        app(Parcels::class)->pack($order, [$order->items->first()->id => 1], [], null, false, (string) Str::uuid());
        $return = $this->returned($order);
        $this->step($return, 'approve', ['send_back' => '0'])->assertSessionHasErrors('send_back');
        $this->assertSame(ShopReturn::ASKED, $return->refresh()->status);
    }

    public function test_the_buyer_prints_the_label_says_that_it_is_on_its_way_or_takes_the_request_back(): void
    {
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 2]));
        $m = $order->items->first()->id;
        $return = $this->returned($order, [$m => 1]);
        $at = '/shop/order/'.$order->uuid.'/return/'.$return->uuid;
        $this->get($at.'/label')->assertNotFound();
        $this->step($return, 'approve', ['send_back' => '1'])->assertSessionHasErrors('send_back'); // no address yet
        $this->rules();
        $this->step($return, 'approve', ['send_back' => '1', 'answer' => 'Put it into its bag, please.'])->assertSessionHasNoErrors();
        $this->get($at)->assertSee('2 Example Road')->assertSee('Put it into its bag, please.');
        $this->get($at.'/label')->assertOk()->assertSee('2 Example Road')->assertSee($return->number)->assertSee('Ada Obi');
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.returns.label', $return))->assertOk()->assertSee($return->number);
        $this->post($at.'/track', ['carrier_name' => 'Example Couriers', 'tracking' => 'AB 12'])->assertSessionHasNoErrors();
        $this->get($at)->assertSee('AB 12');
        $this->post($at.'/cancel')->assertConflict();
        $other = $this->returned($order, [$m => 1]);
        $this->post('/shop/order/'.$order->uuid.'/return/'.$other->uuid.'/cancel')->assertSessionHasNoErrors();
        $this->assertSame(ShopReturn::CANCELLED, $other->refresh()->status);
    }

    public function test_the_office_shows_words_only_to_people_who_may_see_buyers(): void
    {
        $return = $this->returned($this->bought($this->shirt(), ['M' => 1]));
        foreach ([[Role::CustomerSupport, true], [Role::ProductionManager, false], [Role::Auditor, false]] as [$role, $sees]) {
            $this->signIn($this->staff($role))->get(route('admin.shop.returns'))->assertOk()->assertSee($return->number);
            $page = $this->get(route('admin.shop.returns.show', $return))->assertOk();
            $sees ? $page->assertSee('Example words of the buyer.') : $page->assertDontSee('Example words of the buyer.');
        }
        $this->signIn($this->staff(Role::ProductManager))->get(route('admin.shop.returns'))->assertForbidden();
        $this->step($return, 'approve', ['send_back' => '0'], Role::Auditor)->assertForbidden();
        $this->step($return, 'refuse', ['refusal' => 'other', 'answer' => 'x'], Role::WarehouseManager)->assertForbidden();
        $this->signIn($this->staff(Role::StoreManager))->get(route('admin.shop.returns.rules'))->assertForbidden();
    }

    public function test_the_switch_closes_new_requests_and_keeps_the_open_ones(): void
    {
        $order = $this->bought($this->shirt(), ['M' => 2]);
        $return = $this->returned($order, [$order->items->first()->id => 1]);
        Setting::put('shop.switch.returns', false);
        $this->get('/shop/order/'.$order->uuid)->assertOk()->assertDontSee('Send something back')->assertSee($return->number);
        $this->get('/shop/order/'.$order->uuid.'/return')->assertNotFound();
        $this->ask($order)->assertNotFound();
        $this->get('/shop/order/'.$order->uuid.'/return/'.$return->uuid)->assertOk();
        $this->step($return, 'approve', ['send_back' => '0'])->assertSessionHasNoErrors();
    }

    public function test_the_shop_works_before_the_tables_of_returns_are_there(): void
    {
        $order = $this->bought($this->shirt(), ['M' => 1]);
        (new \ReflectionProperty(Tables::class, 'ready'))->setValue(null, []);
        // As a real way back does it: the newest first.
        $all = array_map(fn (string $name) => require database_path('migrations/2026_12_28_'.$name.'.php'), ['001001_create_shop_returns', '001002_create_shop_tickets', '001003_create_shop_customer_notes']);
        foreach (array_reverse($all) as $migration) {
            $migration->down();
        }
        $this->assertFalse(Returns::ready());
        $this->get('/shop/order/'.$order->uuid)->assertOk();
        $this->get('/shop/order/'.$order->uuid.'/return')->assertNotFound();
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.order', $order))->assertOk();
        $this->get(route('admin.shop.returns'))->assertNotFound();
        $this->delivered($order);
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        foreach ($all as $migration) {
            $migration->up();
        }
        $this->assertTrue(Returns::ready());
        (new \ReflectionProperty(Tables::class, 'ready'))->setValue(null, []);
    }
}
