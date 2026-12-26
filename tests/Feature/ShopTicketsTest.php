<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\TicketAlert;
use App\Mail\TicketNews;
use App\Models\Enquiry;
use App\Models\Setting;
use App\Models\ShopCareFile;
use App\Models\ShopReadyAnswer;
use App\Models\ShopTicket;
use App\Models\ShopTicketMessage;
use App\Models\User;
use App\Services\Comments\CommentGuard;
use App\Services\Shop\Care\Tickets;
use App\Support\Tables;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\TakesReturns;
use Tests\TestCase;

/** Commerce milestone 14: messages of buyers and the shop's answers. Example data only; no mailbox is read anywhere. */
class ShopTicketsTest extends TestCase
{
    use RefreshDatabase, TakesReturns;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    public function test_the_contact_form_makes_a_ticket_only_for_an_order(): void
    {
        Setting::put('shop.notify_email', 'office@example.com');
        $order = $this->bought($this->shirt(), ['M' => 1]);
        $this->get('/contact')->assertSee('An order in our shop');
        $this->write(['order' => $order->number()])->assertSessionHasNoErrors()->assertRedirect(route('contact'));
        $ticket = ShopTicket::query()->sole();
        $this->assertSame([$order->id, 'form', 'new', 'normal', 'ada@example.com', 'Example subject'], [$ticket->order_id, $ticket->source, $ticket->status, $ticket->priority, $ticket->email, $ticket->subject]);
        $this->assertMatchesRegularExpression('/^T-[A-Z0-9]{6}$/', $ticket->number);
        $this->assertSame(0, Enquiry::query()->count());
        $stored = DB::table('shop_tickets')->get()->toJson().DB::table('shop_ticket_messages')->get()->toJson();
        foreach (['ada@example.com', 'Example subject', 'Example message', 'Ada'] as $personal) {
            $this->assertStringNotContainsString($personal, $stored);
        }
        Mail::assertSent(TicketNews::class, fn (TicketNews $mail) => $mail->hasTo('ada@example.com') && str_contains($mail->render(), $ticket->number) && str_contains($mail->render(), '/shop/ticket/'.$ticket->uuid) && ! str_contains($mail->render(), 'Example message') && ! str_contains($mail->render(), 'Example subject'));
        Mail::assertSent(TicketAlert::class, fn (TicketAlert $mail) => $mail->hasTo('office@example.com') && ! str_contains($mail->render(), 'Ada') && ! str_contains($mail->render(), 'Example message'));

        // Somebody else's email address does not open an order, and nobody is told that it does not fit.
        $this->write(['order' => $order->number(), 'email' => 'other@example.com']);
        $this->assertNull(ShopTicket::query()->latest('id')->first()->order_id);
        // Everything else goes where it always went.
        foreach (array_keys(Enquiry::CATEGORIES) as $n => $category) {
            $this->travel(2)->minutes();
            $this->write(['category' => $category, 'subject' => 'For the newsroom '.$n])->assertSessionHasNoErrors();
        }
        $this->assertSame([count(Enquiry::CATEGORIES), 2], [Enquiry::query()->count(), ShopTicket::query()->count()]);
    }

    public function test_a_script_cannot_fill_somebodys_mailbox(): void
    {
        foreach (range(1, 6) as $n) {
            $this->travel(1)->minutes();
            $this->write();
        }
        $this->assertSame(6, ShopTicket::query()->count());
        Mail::assertSent(TicketNews::class, 3);
        $this->write(['website' => 'spam'])->assertRedirect();
        $this->write(['email' => ''])->assertSessionHasErrorsIn('contact', ['email']);
        $this->assertSame(6, ShopTicket::query()->count());
    }

    public function test_a_buyer_writes_from_the_order_with_photos_and_reads_the_answer(): void
    {
        $order = $this->bought($this->shirt(), ['M' => 1]);
        $page = '/shop/order/'.$order->uuid.'/question';
        $this->get('/shop/order/'.$order->uuid)->assertSee($page, false);
        $this->assertStringContainsString('no-store', (string) $this->get($page)->assertOk()->headers->get('Cache-Control'));
        $form = ['subject' => 'Where is it?', 'message' => 'Example message of the buyer.', 'form' => (string) Str::uuid(), 'photos' => [UploadedFile::fake()->image('a.png', 40, 40)]];
        $this->post($page, $form)->assertSessionHasNoErrors()->assertRedirect();
        $this->post($page, $form)->assertRedirect();
        $ticket = ShopTicket::query()->sole();
        $this->assertSame([$order->id, 'order', 1, 1], [$ticket->order_id, $ticket->source, $ticket->messages()->count(), ShopCareFile::query()->count()]);
        $at = '/shop/ticket/'.$ticket->uuid;
        $this->get($at)->assertOk()->assertSee('Example message of the buyer.')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $photo = ShopCareFile::query()->sole();
        $this->get($at.'/photo/'.$photo->uuid)->assertOk();
        $this->get('/shop/ticket/'.$this->ticket()->uuid.'/photo/'.$photo->uuid)->assertNotFound();

        $support = $this->staff(Role::CustomerSupport);
        $this->signIn($support)->get(route('admin.shop.tickets'))->assertOk()->assertSee($ticket->number);
        $note = ['kind' => 'note', 'message' => 'Secret note of the office.', 'form' => (string) Str::uuid()];
        $this->post(route('admin.shop.tickets.write', $ticket), $note)->assertSessionHasNoErrors();
        $this->assertNull($ticket->refresh()->first_answer_at);
        $answer = ['kind' => 'staff', 'message' => 'It leaves tomorrow, an example.', 'form' => (string) Str::uuid()];
        $this->post(route('admin.shop.tickets.write', $ticket), $answer)->assertSessionHasNoErrors();
        $this->post(route('admin.shop.tickets.write', $ticket), $answer)->assertRedirect();
        $this->assertSame(['waiting', 3], [$ticket->refresh()->status, $ticket->messages()->count()]);
        $this->assertNotNull($ticket->first_answer_at);
        $this->assertSame($support->id, $ticket->user_id);
        Mail::assertSent(TicketNews::class, fn (TicketNews $mail) => str_contains($mail->render(), 'It leaves tomorrow, an example.') && ! str_contains($mail->render(), 'Secret note'));
        Mail::assertNotSent(TicketNews::class, fn (TicketNews $mail) => str_contains($mail->render(), 'Secret note'));
        $this->get($at)->assertSee('It leaves tomorrow, an example.')->assertDontSee('Secret note')->assertDontSee($support->name);
        $this->get(route('admin.shop.tickets.show', $ticket))->assertSee('Secret note of the office.');
        $this->assertStringNotContainsString('Secret note', (string) DB::table('audit_logs')->get()->toJson());

        $this->post($at, ['message' => 'Thank you, an example.', 'form' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame('open', $ticket->refresh()->status);
    }

    public function test_solving_asks_one_question_and_a_no_opens_it_again(): void
    {
        $ticket = $this->ticket();
        $this->signIn($this->staff(Role::StoreManager))->put(route('admin.shop.tickets.update', $ticket), ['status' => 'solved', 'priority' => 'high', 'user_id' => ''])->assertSessionHasNoErrors();
        $this->assertSame(['solved', 'high'], [$ticket->refresh()->status, $ticket->priority]);
        $this->assertNotNull($ticket->solved_at);
        Mail::assertSent(TicketNews::class, fn (TicketNews $mail) => $mail->what === 'solved' && str_contains($mail->render(), 'Was this solved?'));
        $at = '/shop/ticket/'.$ticket->uuid;
        $this->get($at)->assertSee('Was this solved?');
        $this->post($at.'/solved', ['solved' => 'no'])->assertSessionHasNoErrors();
        $this->assertSame(['open', false, null], [$ticket->refresh()->status, $ticket->was_solved, $ticket->solved_at]);
        $this->post($at.'/solved', ['solved' => 'yes'])->assertConflict();
        $this->put(route('admin.shop.tickets.update', $ticket), ['status' => 'solved', 'priority' => 'high', 'user_id' => ''])->assertSessionHasNoErrors();
        Mail::assertSent(TicketNews::class, fn (TicketNews $mail) => $mail->what === 'solved');
        $this->assertCount(1, Mail::sent(TicketNews::class, fn (TicketNews $mail) => $mail->what === 'solved'));
        $this->get($at)->assertDontSee('Was this solved?');
    }

    public function test_a_person_in_charge_is_somebody_who_may_answer(): void
    {
        $ticket = $this->ticket();
        $support = $this->staff(Role::CustomerSupport);
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.tickets.show', $ticket))->assertOk()->assertSee($support->name);
        $change = fn (User $user) => $this->put(route('admin.shop.tickets.update', $ticket), ['status' => 'open', 'priority' => 'low', 'user_id' => $user->id]);
        $change($this->staff(Role::Author))->assertSessionHasErrors('user_id');
        $change($support)->assertSessionHasNoErrors();
        $this->assertSame($support->id, $ticket->refresh()->user_id);
    }

    public function test_ready_answers_and_times_are_the_owners(): void
    {
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.care'))->assertOk()->assertSee('Still empty');
        $this->put(route('admin.shop.care'), ['first_hours' => '24', 'solve_hours' => ''])->assertSessionHasNoErrors();
        $this->assertSame(['first_hours' => 24, 'solve_hours' => null], Tickets::times());
        $this->post(route('admin.shop.ready.store'), ['title' => 'Late parcel', 'body' => 'Example ready answer.'])->assertSessionHasNoErrors();
        $ready = ShopReadyAnswer::query()->sole();
        $ticket = $this->ticket();
        $this->signIn($this->staff(Role::CustomerSupport))->get(route('admin.shop.tickets.show', [$ticket, 'ready' => $ready->id]))->assertOk()->assertSee('Example ready answer.</textarea>', false);
        $this->get(route('admin.shop.care'))->assertForbidden();
        $this->post(route('admin.shop.ready.store'), ['title' => 'x', 'body' => 'y'])->assertForbidden();
        $this->signIn($this->staff(Role::Owner))->put(route('admin.shop.ready.update', $ready), ['title' => 'Late', 'body' => 'Changed.'])->assertSessionHasNoErrors();
        $this->delete(route('admin.shop.ready.destroy', $ready))->assertSessionHasNoErrors();
        $this->assertSame(0, ShopReadyAnswer::query()->count());
    }

    public function test_a_message_that_waits_too_long_is_reported_once(): void
    {
        Setting::put('shop.notify_email', 'office@example.com');
        [$late, $answered] = [$this->ticket(), $this->ticket()];
        app(Tickets::class)->write($answered, ShopTicketMessage::STAFF, 'Example answer.', [], (string) Str::uuid(), $this->staff(Role::Owner));
        $this->travel(30)->hours();
        $fresh = $this->ticket();
        Mail::fake();
        $this->artisan('shop:reconcile')->assertSuccessful();
        Mail::assertNothingSent(); // the owner typed no time
        Setting::put(Tickets::TIMES, ['first_hours' => 24, 'solve_hours' => 48]);
        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->artisan('shop:reconcile')->assertSuccessful();
        Mail::assertSent(TicketAlert::class, 1);
        $this->assertSame([true, 'high'], [$late->refresh()->escalated_at !== null, $late->priority]);
        $this->assertNull($fresh->refresh()->escalated_at);
        // Answered in time, but not solved: only while it waits for us, not while we wait for the buyer.
        $this->travel(30)->hours();
        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->assertNull($answered->refresh()->escalated_at);
        app(Tickets::class)->write($answered, ShopTicketMessage::CUSTOMER, 'Still not here.', [], (string) Str::uuid());
        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->assertNotNull($answered->refresh()->escalated_at);
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.tickets'))->assertOk()->assertSee('Waited too long');
    }

    public function test_the_office_writes_first_about_an_order_or_a_return(): void
    {
        $order = $this->bought($this->shirt(), ['M' => 1]);
        $return = $this->returned($order);
        $form = ['subject' => 'About your return', 'message' => 'Example question of the shop.', 'form' => (string) Str::uuid(), 'return' => $return->id];
        $this->signIn($this->staff(Role::CustomerSupport))->get(route('admin.shop.tickets.new', [$order, 'return' => $return->id]))->assertOk()->assertSee($return->number);
        $this->post(route('admin.shop.tickets.store', $order), $form)->assertSessionHasNoErrors();
        $this->post(route('admin.shop.tickets.store', $order), $form)->assertRedirect();
        $ticket = ShopTicket::query()->sole();
        $this->assertSame(['staff', $order->id, $return->id, 'waiting'], [$ticket->source, $ticket->order_id, $ticket->return_id, $ticket->status]);
        Mail::assertSent(TicketNews::class, fn (TicketNews $mail) => $mail->hasTo('ada@example.com') && str_contains($mail->render(), 'Example question of the shop.'));
        // The buyer writes from the page of the return, and it stays with the return.
        $this->get('/shop/order/'.$order->uuid.'/return/'.$return->uuid)->assertSee('/question?return='.$return->number, false);
        $this->post('/shop/order/'.$order->uuid.'/question', ['subject' => 'My return', 'message' => 'Example message.', 'return' => $return->number, 'form' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame([$return->id, 'return'], [ShopTicket::query()->latest('id')->first()->return_id, ShopTicket::query()->latest('id')->first()->source]);
    }

    public function test_only_people_who_answer_buyers_read_the_messages(): void
    {
        $ticket = $this->ticket();
        foreach ([Role::WarehouseManager, Role::Auditor, Role::FinanceManager, Role::ProductManager, Role::Editor] as $role) {
            $this->signIn($this->staff($role))->get(route('admin.shop.tickets'))->assertForbidden();
            $this->get(route('admin.shop.tickets.show', $ticket))->assertForbidden();
            $this->post(route('admin.shop.tickets.write', $ticket), ['kind' => 'staff', 'message' => 'x', 'form' => (string) Str::uuid()])->assertForbidden();
        }
    }

    public function test_switched_off_the_form_is_as_before_and_open_tickets_go_on(): void
    {
        $order = $this->bought($this->shirt(), ['M' => 1]);
        $ticket = $this->ticket();
        Setting::put('shop.switch.tickets', false);
        $this->get('/contact')->assertOk()->assertDontSee('An order in our shop');
        $this->write()->assertSessionHasErrorsIn('contact', ['category']);
        $this->get('/shop/order/'.$order->uuid)->assertDontSee('/question', false)->assertSee('Contact us');
        $this->get('/shop/order/'.$order->uuid.'/question')->assertNotFound();
        $this->get('/shop/ticket/'.$ticket->uuid)->assertOk();
        $this->post('/shop/ticket/'.$ticket->uuid, ['message' => 'Example message.', 'form' => (string) Str::uuid()])->assertSessionHasNoErrors();
        (new \ReflectionProperty(Tables::class, 'ready'))->setValue(null, []);
        (require database_path('migrations/2026_12_28_001002_create_shop_tickets.php'))->down();
        $this->get('/contact')->assertOk();
        $this->get('/shop/order/'.$order->uuid)->assertOk();
        $this->get('/shop/ticket/'.$ticket->uuid)->assertNotFound();
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        (require database_path('migrations/2026_12_28_001002_create_shop_tickets.php'))->up();
        (new \ReflectionProperty(Tables::class, 'ready'))->setValue(null, []);
    }

    public function test_messages_are_in_the_account_and_go_with_it_or_after_thirteen_months(): void
    {
        $reader = app(CommentGuard::class)->emailHash('ada@example.com');
        [$old, $mine, $theirs] = [$this->ticket(), $this->ticket(), $this->ticket('other@example.com')];
        app(Tickets::class)->write($mine, ShopTicketMessage::NOTE, 'Secret note.', [], (string) Str::uuid(), $this->staff(Role::Owner));
        app(Tickets::class)->write($mine, ShopTicketMessage::CUSTOMER, 'With a photo.', [UploadedFile::fake()->image('a.jpg', 20, 20)], (string) Str::uuid());
        $old->forceFill(['last_message_at' => now()->subMonths(14)])->save();
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        $this->assertSame([$mine->id, $theirs->id], ShopTicket::query()->orderBy('id')->pluck('id')->all());
        $this->withReader($reader)->get('/reader')->assertOk()->assertSee($mine->number)->assertDontSee($theirs->number);
        $data = json_decode($this->get('/reader/data')->streamedContent(), true);
        $this->assertSame([$mine->number], array_column($data['messages_to_the_shop'], 'number'));
        $this->assertStringNotContainsString('Secret note', (string) json_encode($data));
        $this->get('/privacy')->assertSee('If you write to us about an order');
        $this->delete('/reader', ['sure' => '1'])->assertRedirect(route('home'));
        $this->assertSame([$theirs->id], ShopTicket::query()->pluck('id')->all());
        $this->assertSame([0, []], [ShopCareFile::query()->count(), Storage::disk('local')->allFiles('shop-care')]);
    }

    private function write(array $with = []): TestResponse
    {
        return $this->post('/contact', $with + ['category' => 'order', 'name' => 'Ada', 'email' => 'ada@example.com', 'subject' => 'Example subject', 'message' => 'Example message for the shop.']);
    }

    private function ticket(string $email = 'ada@example.com'): ShopTicket
    {
        return app(Tickets::class)->open(['email' => $email, 'name' => null, 'subject' => 'Example subject', 'source' => 'form'], 'Example message for the shop.', [], (string) Str::uuid());
    }
}
