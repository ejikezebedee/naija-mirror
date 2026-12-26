<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\ReturnAlert;
use App\Mail\ReturnNews;
use App\Mail\ShopRefunded;
use App\Models\PaymentAttempt;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\ShopCareFile;
use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Models\ShopReturn;
use App\Models\StockHold;
use App\Models\User;
use App\Services\Comments\CommentGuard;
use App\Services\Shop\Care\CareFiles;
use App\Services\Shop\Payments\Refunds;
use App\Services\Shop\Returns\Returns;
use App\Services\Shop\Shipping\Parcels;
use App\Services\Shop\ShopCheckout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Support\TakesReturns;
use Tests\TestCase;

/** Commerce milestone 14: what an independent review found. Each of these went wrong once. Example data only. */
class ShopReturnsCornersTest extends TestCase
{
    use RefreshDatabase, TakesReturns;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    private function withdraws(ShopOrder $order): TestResponse
    {
        return $this->post('/shop/withdraw/confirm', ['number' => $order->number(), 'email' => 'ada@example.com', 'form' => (string) Str::uuid()])->assertOk()->assertSee('we got your withdrawal');
    }

    private function mails(string $what): int
    {
        return Mail::sent(ReturnNews::class, fn (ReturnNews $mail) => $mail->what === $what)->count();
    }

    public function test_the_same_piece_is_never_in_two_open_returns(): void
    {
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 1, 'L' => 1]));
        [$m, $l] = $order->items->pluck('id')->all();
        $first = $this->returned($order, [$m => 1]);
        $this->step($first, 'refuse', ['refusal' => 'other', 'answer' => 'No.'])->assertSessionHasNoErrors();
        $second = $this->returned($order, [$m => 1], ['reason' => 'faulty']);
        $at = '/shop/order/'.$order->uuid.'/return/'.$first->uuid;
        $this->post($at.'/object', ['words' => 'Look again, please.'])->assertSessionHasErrors('words');
        $this->assertSame([ShopReturn::REFUSED, null], [$first->refresh()->status, $first->objected_at]);
        // Once the other one is out of the way, they can.
        $this->post('/shop/order/'.$order->uuid.'/return/'.$second->uuid.'/cancel')->assertSessionHasNoErrors();
        $this->post($at.'/object', ['words' => 'Look again, please.'])->assertSessionHasNoErrors();
        $this->assertSame(ShopReturn::OBJECTED, $first->refresh()->status);
        $this->ask($order, [$m => 1])->assertSessionHasErrors('pieces');
    }

    public function test_a_withdrawal_counts_although_the_buyer_asked_for_an_exchange_before(): void
    {
        Setting::put('shop.notify_email', 'office@example.com');
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 1, 'L' => 1]));
        $return = $this->returned($order, [$order->items->first()->id => 1], ['wish' => 'replace', 'reason' => 'faulty']);
        $this->travel(2)->days();
        Mail::fake();
        $this->withdraws($order);
        // The open request becomes a withdrawal, and the piece nobody asked about gets its own.
        $return->refresh();
        $this->assertSame([ShopReturn::WITHDRAWAL, 'money', 'faulty', ShopReturn::ASKED], [$return->kind, $return->wish, $return->reason, $return->status]);
        $this->assertSame(now()->format('Y-m-d H:i'), $return->withdrew_at?->format('Y-m-d H:i'));
        $this->assertSame([2, 2], [ShopReturn::query()->where('kind', ShopReturn::WITHDRAWAL)->count(), ShopReturn::query()->count()]);
        $this->assertContains('withdrew', $return->events()->pluck('event'));
        Mail::assertSent(ReturnAlert::class, 2);
        Mail::assertSent(ReturnNews::class, fn (ReturnNews $mail) => $mail->return->is($return) && str_contains($mail->render(), 'You told us that you withdraw from this order. We got it on '.now()->format('j F Y')));
        $this->get('/shop/order/'.$order->uuid.'/return/'.$return->uuid)->assertSee('You withdrew from this order on '.now()->format('j F Y'));
        // Pressed again: confirmed again at most every ten minutes, and nothing new for the office.
        $this->withdraws($order);
        Mail::assertSent(ReturnNews::class, 2);
        $this->travel(11)->minutes();
        foreach (range(1, 4) as $press) {
            $this->withdraws($order);
        }
        Mail::assertSent(ReturnNews::class, 4);
        Mail::assertSent(ReturnAlert::class, 2);
    }

    public function test_the_page_of_the_order_lets_them_withdraw_from_an_open_request(): void
    {
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 1]));
        $return = $this->returned($order, [], ['wish' => 'replace', 'reason' => 'faulty']);
        $page = '/shop/order/'.$order->uuid;
        $this->get($page)->assertSee('Withdraw from this order');
        $this->get($page.'/withdraw')->assertOk()->assertSee($return->number)->assertSee('Confirm withdrawal');
        $this->post($page.'/return/'.$return->uuid.'/withdraw')->assertRedirect($page.'/return/'.$return->uuid);
        $this->assertSame(ShopReturn::WITHDRAWAL, $return->refresh()->kind);
        $this->assertSame(1, $this->mails('asked') - 1);
        $this->post($page.'/return/'.$return->uuid.'/withdraw')->assertRedirect();
        $this->assertSame(1, $this->mails('asked') - 1);
        $this->get($page.'/withdraw')->assertOk()->assertDontSee('Confirm withdrawal');
        $this->get($page)->assertDontSee('Withdraw from this order');
        Setting::put('shop.switch.withdrawals', false);
        $this->post($page.'/return/'.$return->uuid.'/withdraw')->assertNotFound();
    }

    public function test_a_withdrawal_counts_after_the_shop_solved_it_in_another_way(): void
    {
        $this->rules();
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 1, 'L' => 1]));
        [$m, $l] = $order->items->pluck('id')->all();
        $closed = $this->inspected($this->returned($order, [$m => 1], ['reason' => 'faulty']));
        $this->step($closed, 'close', ['answer' => 'We send you a sticker.'])->assertSessionHasNoErrors();
        $replaced = $this->inspected($this->returned($order, [$l => 1], ['wish' => 'replace', 'reason' => 'faulty']));
        $this->step($replaced, 'replace')->assertSessionHasNoErrors();
        $this->withdraws($order);
        // The closed one waits for a decision again; the new pieces are withdrawn from with the order they came in.
        $this->assertSame([ShopReturn::INSPECTED, ShopReturn::WITHDRAWAL, null], [$closed->refresh()->status, $closed->kind, $closed->closed_at]);
        $this->assertSame([ShopReturn::DONE, ShopReturn::RETURN], [$replaced->refresh()->status, $replaced->kind]);
        $new = ShopReturn::query()->where('order_id', $replaced->new_order_id)->sole();
        $this->assertSame([ShopReturn::WITHDRAWAL, ShopReturn::ASKED], [$new->kind, $new->status]);
    }

    public function test_many_requests_never_stand_in_the_way_of_a_withdrawal(): void
    {
        $order = $this->bought($this->shirt(), ['M' => 1]);
        foreach (range(1, 20) as $n) {
            $order->returns()->create(['uuid' => (string) Str::uuid(), 'form' => (string) Str::uuid(), 'number' => ShopReturn::freeNumber(), 'kind' => ShopReturn::RETURN, 'reason' => 'mind', 'wish' => 'money', 'status' => ShopReturn::CANCELLED]);
        }
        $this->ask($order)->assertSessionHasErrors('pieces');
        $this->withdraws($order);
        $this->assertSame([1, 1], [ShopReturn::query()->where('kind', ShopReturn::WITHDRAWAL)->count(), $this->mails('asked')]);
    }

    public function test_a_confirmation_that_did_not_leave_is_sent_later(): void
    {
        $order = $this->bought($this->shirt(), ['M' => 1]);
        $fake = Mail::getFacadeRoot();
        Mail::swap(new class
        {
            public function to(mixed $to): static
            {
                return $this;
            }

            public function send(mixed $mail): never
            {
                throw new RuntimeException('no mail today');
            }
        });
        $this->withdraws($order);
        $return = ShopReturn::query()->sole();
        $this->travel(1)->hours();
        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->assertNull($return->refresh()->confirmed_at);
        $this->assertSame(1, $return->events()->where('event', 'not_told')->count());
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.returns.show', $return))->assertSee('The email that confirms this withdrawal did not leave');
        Mail::swap($fake);
        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->assertSame(1, $this->mails('asked'));
        $this->assertNotNull($return->refresh()->confirmed_at);
    }

    public function test_a_shirt_with_the_buyers_own_design_never_goes_back_for_sale(): void
    {
        $this->rules();
        $shirt = $this->shirt();
        $order = $this->delivered($this->bought($shirt, ['M' => 1]));
        $this->withOwnDesign($order->items());
        $return = $this->returned($order->refresh(), [], ['reason' => 'faulty']);
        $this->step($return, 'approve', ['send_back' => '1'])->assertSessionHasNoErrors();
        $this->step($return, 'received')->assertSessionHasNoErrors();
        $line = $return->items->first()->id;
        $this->get(route('admin.shop.returns.show', $return))->assertSee('It never goes back for sale')->assertDontSee('lines['.$line.'][back]', false);
        $this->step($return, 'inspect', ['lines' => [$line => ['back' => 1, 'condition' => 'new']]])->assertSessionHasErrors('lines');
        $this->step($return, 'inspect', ['lines' => [$line => ['condition' => 'new']]])->assertSessionHasNoErrors();
        app(Parcels::class)->comeBack($order, [$order->items->first()->id => ['here' => 1, 'back' => 1, 'bad' => 0]], null);
        $this->assertSame([9, ShopReturn::INSPECTED], [$this->left($shirt), $return->refresh()->status]);
    }

    public function test_no_new_pieces_after_the_money_of_the_order_went_back(): void
    {
        $this->rules();
        $shirt = $this->shirt();
        $order = $this->delivered($this->bought($shirt, ['M' => 1]));
        $return = $this->inspected($this->returned($order, [], ['wish' => 'replace', 'reason' => 'faulty']));
        app(Refunds::class)->byHand($order, PaymentAttempt::query()->sole(), null, $this->staff(Role::Owner), false);
        $this->step($return, 'replace')->assertSessionHasErrors('sizes');
        $this->assertSame([1, 10, ShopReturn::INSPECTED], [ShopOrder::query()->count(), $this->left($shirt), $return->refresh()->status]);
    }

    public function test_of_an_order_that_left_in_part_only_that_part_comes_back(): void
    {
        $this->rules();
        $shirt = $this->shirt();
        $file = Product::query()->create(['name' => 'Example file', 'slug' => 'example-file', 'type' => 'digital', 'price_minor' => 500, 'currency' => 'USD', 'published' => true]);
        $order = $this->bought($shirt, ['M' => 2, 'L' => 1]);
        $order->items()->create(['product_id' => $file->id, 'name' => 'Example file', 'quantity' => 1, 'unit_minor' => 500]);
        [$m, $l] = $order->refresh()->items->pluck('id')->all();
        app(Parcels::class)->pack($order, [$m => 1], [], null, true, (string) Str::uuid());
        $this->withdraws($order);
        $return = ShopReturn::query()->sole();
        $this->step($return, 'approve', ['send_back' => '1'])->assertSessionHasNoErrors();
        $this->assertSame([ShopReturn::APPROVED, true, [1, 1, 0]], [$return->refresh()->status, $return->send_back, $return->items->pluck('stopped')->all()]);
        $this->assertSame([9, 10, []], [$this->left($shirt), $this->left($shirt, 'L'), array_filter(Parcels::left($order->refresh()))]);
        $mail = Mail::sent(ReturnNews::class, fn (ReturnNews $mail) => $mail->what === 'approved')->sole()->render();
        $this->assertStringContainsString("Please send this back:\nExample shirt, M\n", str_replace("\r", '', $mail));
        $this->assertStringContainsString('We do not send the rest any more, and you do not have to send files back.', $mail);
        $this->get('/shop/order/'.$order->uuid.'/return/'.$return->uuid)->assertSee('We do not send the rest any more')
            // What was stopped would not be sent again, so it cannot be undone with one press.
            ->assertDontSee('I want to keep it');
        $this->step($return, 'received')->assertSessionHasNoErrors();
        $this->step($return, 'refuse', ['refusal' => 'other', 'answer' => 'No.'])->assertSessionHasErrors('refusal');
        [$im, $il, $if] = $return->items->pluck('id')->all();
        $this->get(route('admin.shop.returns.show', $return))->assertSee('lines['.$im.'][back]', false)->assertDontSee('lines['.$il.'][back]', false)->assertDontSee('lines['.$if.'][back]', false);
        $this->step($return, 'inspect', ['lines' => [$im => ['back' => 2, 'condition' => 'new']]])->assertSessionHasErrors('lines');
        $this->step($return, 'inspect', ['lines' => [$im => ['back' => 1, 'condition' => 'new']]])->assertSessionHasNoErrors();
        $this->assertSame(10, $this->left($shirt));
    }

    public function test_what_another_return_covers_is_not_asked_for_twice(): void
    {
        $this->rules();
        $shirt = $this->shirt();
        $order = $this->bought($shirt, ['M' => 2]);
        $m = $order->items->first()->id;
        app(Parcels::class)->pack($order, [$m => 1], [], null, true, (string) Str::uuid());
        // It is broken, and nothing has to come back: that is the one they have, so the other one is still sent.
        $broken = $this->returned($order, [$m => 1], ['reason' => 'faulty', 'wish' => 'money']);
        $this->step($broken, 'approve', ['send_back' => '0'])->assertSessionHasNoErrors();
        $this->assertSame([0, [$m => 1]], [$broken->items()->sole()->stopped, Parcels::left($order->refresh())]);
        // The second one never left, so nobody can send it back.
        $other = $this->returned($order, [$m => 1]);
        $this->step($other, 'approve', ['send_back' => '1'])->assertSessionHasErrors('send_back');
        $this->step($other, 'approve', ['send_back' => '0'])->assertSessionHasNoErrors();
        $this->assertSame([1, 9], [$other->items()->sole()->stopped, $this->left($shirt)]);
    }

    public function test_a_parcel_that_came_back_damaged_is_never_sold(): void
    {
        $shirt = $this->shirt();
        $order = $this->bought($shirt, ['M' => 2]);
        $m = $order->items->first()->id;
        app(Parcels::class)->pack($order, [$m => 1], [], null, true, (string) Str::uuid());
        app(Parcels::class)->move($order->shipments()->sole(), Shipment::RETURNED, null, false, [], null);
        $this->assertSame(8, $this->left($shirt));
        $this->step($this->returned($order->refresh(), [$m => 2]), 'approve', ['send_back' => '0'])->assertSessionHasNoErrors();
        $this->assertSame(9, $this->left($shirt), 'only the one that never left');
        app(Refunds::class)->byHand($order->refresh(), PaymentAttempt::query()->sole(), null, $this->staff(Role::Owner), true);
        $this->assertSame(9, $this->left($shirt));
    }

    public function test_a_refund_somebody_said_no_to_waits_in_the_list(): void
    {
        $this->rules();
        Setting::put('shop.switch.refunds', true);
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 1]));
        $return = $this->inspected($this->returned($order));
        $at = '/shop/order/'.$order->uuid.'/return/'.$return->uuid;
        $this->get($at)->assertSee('We checked it. We decide now and write to you by email.')->assertDontSee('your refund');
        $this->step($return, 'money', ['extras' => 'keep', 'amount' => '3', 'answer' => 'Less, because it was worn.'])->assertSessionHasNoErrors();
        // Nobody agreed yet, so nothing is promised.
        $this->get($at)->assertDontSee('You get $3')->assertSee('We decide now and write to you by email.');
        app(Refunds::class)->decline(ShopRefund::query()->sole(), $this->staff(Role::Owner));
        $list = fn () => $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.returns'))->assertOk();
        $list()->assertSee($return->number)->assertDontSee('Nobody is waiting');
        $this->get($at)->assertSee('We decide now and write to you by email.');
        $this->step($return, 'close', ['answer' => 'We agreed on something else.'])->assertSessionHasNoErrors();
        $list()->assertDontSee($return->number)->assertSee('Nobody is waiting');
        $this->get($at)->assertSee('Finished.');
    }

    public function test_the_buyer_reads_why_it_is_less(): void
    {
        $this->rules();
        Setting::put('shop.switch.refunds', true);
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 1]));
        $return = $this->inspected($this->returned($order));
        $this->step($return, 'money', ['extras' => 'keep', 'amount' => '3', 'answer' => 'Less, because it was worn.'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('Less, because it was worn.', (new ShopRefunded(ShopRefund::query()->sole()))->render());
        app(Refunds::class)->byHand($this->bought(Product::query()->sole(), ['L' => 1]), PaymentAttempt::query()->latest('id')->firstOrFail(), null, $this->staff(Role::Owner), false);
        $this->assertStringNotContainsString('worn', (new ShopRefunded(ShopRefund::query()->latest('id')->firstOrFail()))->render());
    }

    public function test_the_address_of_new_pieces_goes_with_the_first_order(): void
    {
        $this->rules();
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 2]));
        $m = $order->items->first()->id;
        $this->travel(12)->months();
        $new = [];
        foreach ([1, 2] as $n) {
            $return = $this->inspected($this->returned($order, [$m => 1], ['wish' => 'replace', 'reason' => 'faulty']));
            $this->step($return, 'replace')->assertSessionHasNoErrors();
            $new[] = $return->refresh()->newOrder;
        }
        app(Parcels::class)->sendRest($new[0], 'AB 12');
        $this->travel(2)->months();
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        $this->assertSame([null, null, null, null], [$order->refresh()->delivery, $new[0]->refresh()->delivery, $new[0]->tracking, $new[0]->shipments()->sole()->tracking]);
        // Without it the other one could not be sent. It goes the night after it left.
        $this->assertSame('Ada Obi', $new[1]->refresh()->delivery['name']);
        app(Parcels::class)->sendRest($new[1], null);
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        $this->assertNull($new[1]->refresh()->delivery);
    }

    public function test_photos_survive_a_second_try_of_the_database(): void
    {
        $order = $this->bought($this->shirt(), ['M' => 1]);
        $return = $this->returned($order);
        $care = app(CareFiles::class);
        $files = $care->take([UploadedFile::fake()->image('a.jpg', 30, 30)]);
        try {
            DB::transaction(function () use ($care, $files, $return): never {
                $care->keep($files, ['return_id' => $return->id]);
                throw new RuntimeException('Deadlock found, example');
            });
        } catch (RuntimeException) {
        }
        $this->assertSame(0, ShopCareFile::query()->count());
        DB::transaction(fn () => $care->keep($files, ['return_id' => $return->id]));
        $this->assertSame([$files[0]->path], $return->photos()->pluck('path')->all());
    }

    public function test_photos_nobody_owns_are_swept_away_and_the_others_stay(): void
    {
        $return = $this->returned($this->bought($this->shirt(), ['M' => 1]), [], ['photos' => [UploadedFile::fake()->image('a.jpg', 30, 30)]]);
        [$old] = app(CareFiles::class)->take([UploadedFile::fake()->image('b.jpg', 30, 30)]);
        [$fresh] = app(CareFiles::class)->take([UploadedFile::fake()->image('c.jpg', 30, 30)]);
        $disk = Storage::disk('local');
        $kept = $return->photos()->sole()->path;
        foreach ([$old->path, $kept] as $path) {
            touch($disk->path($path), time() - 2 * 86400);
        }
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        $this->assertSame([false, true, true], [$disk->exists($old->path), $disk->exists($kept), $disk->exists($fresh->path)]);
    }

    public function test_a_photo_loses_where_it_was_taken(): void
    {
        $image = imagecreatetruecolor(40, 40);
        ob_start();
        imagejpeg($image);
        $plain = (string) ob_get_clean();
        $place = 'EXAMPLE-PLACE-51.5N';
        $jpeg = substr($plain, 0, 2)."\xFF\xFE".pack('n', strlen($place) + 2).$place.substr($plain, 2).'<?php example';
        $this->returned($this->bought($this->shirt(), ['M' => 1]), [], ['photos' => [UploadedFile::fake()->createWithContent('x.jpg', $jpeg)]]);
        $kept = (string) Storage::disk('local')->get(ShopCareFile::query()->sole()->path);
        $this->assertStringNotContainsString('EXAMPLE-PLACE', $kept);
        $this->assertStringNotContainsString('<?php', $kept);
    }

    public function test_an_account_goes_although_a_photo_cannot_be_deleted_now(): void
    {
        $return = $this->returned($this->bought($this->shirt(), ['M' => 1]), [], ['photos' => [UploadedFile::fake()->image('a.jpg', 30, 30)]]);
        $disk = \Mockery::mock(Storage::disk('local'));
        $disk->shouldReceive('deleteDirectory')->andThrow(new RuntimeException('busy'));
        Storage::set('local', $disk);
        $this->withReader(app(CommentGuard::class)->emailHash('ada@example.com'))->delete('/reader', ['sure' => '1'])->assertRedirect(route('home'));
        $this->assertSame([null, 0], [$return->refresh()->words, ShopCareFile::query()->count()]);
    }

    public function test_a_forged_form_gets_an_answer_and_no_error_page(): void
    {
        $order = $this->bought($this->shirt(), ['M' => 1]);
        $form = ['pieces' => ['abc' => 1], 'form' => (string) Str::uuid()];
        $this->post('/shop/order/'.$order->uuid.'/withdraw', $form)->assertSessionHasErrors('pieces');
        $this->post('/shop/order/'.$order->uuid.'/return', $form + ['reason' => 'mind', 'wish' => 'money'])->assertSessionHasErrors('pieces');
        $this->assertSame(0, ShopReturn::query()->count());
    }

    /** Needs two connections, so it runs with phpunit.mariadb.xml. Snapshots as on the live site. */
    public function test_new_pieces_never_take_one_that_somebody_is_paying_for(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->markTestSkipped('Needs MariaDB: SQLite has no second connection to this database.');
        }
        $default = DB::getDefaultConnection();
        config(['database.connections.pay_a' => config('database.connections.'.$default), 'database.connections.pay_b' => config('database.connections.'.$default)]);
        $user = null;
        try {
            foreach (['pay_a', 'pay_b'] as $name) {
                DB::connection($name)->statement('SET SESSION innodb_lock_wait_timeout = 5');
                if (DB::connection($name)->selectOne("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'") !== null) {
                    DB::connection($name)->statement('SET SESSION innodb_snapshot_isolation = OFF');
                }
            }
            DB::setDefaultConnection('pay_a');
            $this->rules();
            $user = $this->staff(Role::Owner);
            $shirt = $this->shirt(['options' => ['M' => 2]]);
            $order = $this->delivered($this->bought($shirt, ['M' => 1]));
            $return = $this->returned($order, [], ['reason' => 'faulty', 'wish' => 'replace']);
            $return->forceFill(['status' => ShopReturn::INSPECTED, 'send_back' => true, 'inspected_at' => now()])->save();
            $other = ShopOrder::query()->forceCreate(['uuid' => (string) Str::uuid(), 'provider' => 'paystack', 'currency' => 'USD', 'items_minor' => 1000, 'amount_minor' => 1000, 'needs_delivery' => true, 'email' => 'other@example.com', 'email_hash' => app(CommentGuard::class)->emailHash('other@example.com')]);
            $other->items()->create(['product_id' => $shirt->id, 'name' => 'Example shirt', 'option' => 'M', 'quantity' => 1, 'unit_minor' => 1000]);
            DB::setDefaultConnection('pay_b');
            $held = false;
            // Just before the new pieces lock the product, somebody else gets the last one kept for them.
            DB::connection('pay_b')->beforeExecuting(function (string $query) use (&$held, $other): void {
                if (! $held && str_contains($query, 'from `products`') && str_contains($query, 'for update')) {
                    $held = true;
                    DB::setDefaultConnection('pay_a');
                    app(ShopCheckout::class)->hold(ShopOrder::query()->findOrFail($other->id));
                    DB::setDefaultConnection('pay_b');
                }
            });
            $refused = false;
            try {
                app(Returns::class)->replace(ShopReturn::query()->findOrFail($return->id), [], User::query()->findOrFail($user->id));
            } catch (\Illuminate\Validation\ValidationException) {
                $refused = true;
            }
            $this->assertSame([true, true, 1], [$held, $refused, (int) StockHold::query()->where('order_id', $other->id)->sum('quantity')]);
        } finally {
            DB::setDefaultConnection('pay_a');
            while (DB::connection('pay_b')->transactionLevel() > 0) {
                DB::connection('pay_b')->rollBack();
            }
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
            foreach (['shop_return_events', 'shop_return_items', 'shop_returns', 'stock_holds', 'stock_movements', 'product_variants', 'shipment_events', 'shipment_items', 'shipments', 'shop_order_items', 'shop_order_events', 'shop_orders', 'payment_attempts', 'products', 'audit_logs', 'settings'] as $table) {
                DB::table($table)->delete();
            }
            User::query()->whereKey($user->id ?? 0)->delete();
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
            DB::setDefaultConnection($default);
            DB::purge('pay_a');
            DB::purge('pay_b');
        }
    }
}
