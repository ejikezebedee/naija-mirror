<?php

namespace Tests\Feature;

use App\Enums\MembershipPlan;
use App\Enums\Role;
use App\Mail\MembershipGiftReceived;
use App\Mail\MembershipReceipt;
use App\Models\AdPlacement;
use App\Models\Article;
use App\Models\Category;
use App\Models\Media;
use App\Models\Membership;
use App\Models\MembershipGift;
use App\Models\MembershipOrder;
use App\Models\Setting;
use App\Models\User;
use App\Services\Comments\CommentGuard;
use App\Services\ContentCache;
use App\Services\Membership\MembershipService;
use App\Services\Seo\SchemaBuilder;
use App\Support\Members;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Membership and gifts (owner, 2026-12-22): joining, giving, what members get, and the newsroom's screen. */
class MembershipTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'Only members read this sentence.';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['membership.gateway' => 'practice']);
        Setting::put('membership.price_month', 200000);
        Setting::put('membership.price_year', 2000000);
    }

    private function story(array $with = []): Article
    {
        $category = Category::query()->firstOrCreate(['slug' => 'culture'], ['name' => 'Culture', 'description' => 'Culture.']);
        $story = Article::query()->create($with + ['user_id' => (User::query()->first() ?? $this->staff(Role::Owner))->id, 'category_id' => $category->id,
            'title' => 'The long film', 'slug' => 'the-long-film', 'excerpt' => 'Public summary.', 'body' => self::SECRET, 'status' => 'published', 'kind' => 'news',
            'publish_at' => now()->subHour(), 'first_published_at' => now()->subHour(), 'content_updated_at' => now()->subHour(), 'indexable' => true,
            'video_url' => 'https://www.youtube.com/watch?v=aqz-KE-bpKQ', 'members_only' => true]);
        app(ContentCache::class)->bump();

        return $story;
    }

    private function service(): MembershipService
    {
        return app(MembershipService::class);
    }

    private function asReader(string $email): static
    {
        return $this->withReader(app(CommentGuard::class)->emailHash($email));
    }

    private function joinOrder(string $plan = 'month', string $email = 'ada@example.com'): MembershipOrder
    {
        $this->post('/membership/join', ['plan' => $plan, 'email' => $email])->assertRedirect();

        return MembershipOrder::query()->latest('id')->firstOrFail();
    }

    public function test_a_reader_joins_pays_and_is_a_member_until_the_paid_day(): void
    {
        $this->freezeSecond();
        $this->get('/membership')->assertOk()->assertSee('₦2,000')->assertSee('₦20,000');
        // A price sent by the browser is ignored: the amount is the newsroom's.
        $this->post('/membership/join', ['plan' => 'month', 'email' => 'ada@example.com', 'amount_minor' => 1])->assertRedirect();
        $order = MembershipOrder::query()->firstOrFail();
        $this->assertSame([200000, 'NGN', 'pending'], [$order->amount_minor, $order->currency, $order->status]);
        $this->assertSame(0, Membership::query()->count());

        $this->get('/membership/order/'.$order->uuid)->assertOk()->assertSee('Pay ₦2,000')->assertDontSee('ada@example.com');
        $pay = Members::gateway()->payUrl($order);
        $this->get($pay)->assertOk()->assertSee('No money moves');
        $this->post('/membership/practice/'.$order->uuid)->assertForbidden();
        $this->post($pay)->assertRedirect('/membership/order/'.$order->uuid);

        $membership = Membership::query()->firstOrFail();
        $this->assertTrue($membership->renews);
        $this->assertTrue($membership->ends_at->equalTo(now()->addMonthNoOverflow()));
        Mail::assertSent(MembershipReceipt::class, fn ($mail) => $mail->hasTo('ada@example.com'));
        $this->assertStringNotContainsString('ada@example.com', (string) json_encode(DB::table('memberships')->get()).json_encode(DB::table('membership_orders')->get()));

        $this->get('/reader')->assertOk()->assertSee($membership->ends_at->format('j F Y'))->assertSee('Stop the renewal');
        $this->post('/membership/stop')->assertRedirect('/reader');
        $this->assertFalse($membership->refresh()->renews);
        $this->assertTrue($membership->isActive());

        $this->travelTo($membership->ends_at->copy()->addSecond());
        $this->get('/reader')->assertSee('has no membership now');
    }

    public function test_a_payment_reported_twice_counts_once_and_a_new_one_adds_to_the_time_left(): void
    {
        $this->freezeSecond();
        $order = $this->joinOrder();
        $this->service()->markPaid($order, 'ref-1');
        $this->service()->markPaid($order, 'ref-1');
        $end = now()->addMonthNoOverflow();
        $this->assertTrue(Membership::query()->firstOrFail()->ends_at->equalTo($end));

        $this->service()->markPaid($this->joinOrder('year', 'ADA@example.com'), 'ref-2');
        $this->assertSame(1, Membership::query()->count());
        $this->assertTrue(Membership::query()->firstOrFail()->ends_at->equalTo($end->copy()->addYearNoOverflow()));
        Mail::assertSentCount(2);
    }

    public function test_gifts_are_priced_per_friend_emailed_after_payment_and_start_once(): void
    {
        $this->freezeSecond();
        $form = ['plan' => 'year', 'friends' => "obi@example.com\nzainab@example.com, OBI@example.com", 'from' => 'Ada & Sons', 'note' => 'Read well', 'email' => 'ada@example.com'];
        $this->post('/membership/gift', $form)->assertRedirect();
        $order = MembershipOrder::query()->firstOrFail();
        $this->assertSame([2, 4000000], [$order->quantity, $order->amount_minor]);
        $this->get('/membership/order/'.$order->uuid)->assertSee('₦40,000')->assertDontSee('obi@example.com');
        Mail::assertNothingSent();

        $links = $this->service()->markPaid($order, 'ref-1');
        $this->assertCount(2, $links);
        $this->assertSame(0, Membership::query()->count());
        Mail::assertSent(MembershipGiftReceived::class, 2);
        Mail::assertSent(MembershipGiftReceived::class, function ($mail) use ($links) {
            $mail->assertSeeInText('Ada & Sons gave you');

            return $mail->hasTo('obi@example.com') && $mail->link === reset($links);
        });

        $link = reset($links);
        $this->get($link)->assertOk()->assertSee('Read well');
        $this->assertSame(0, Membership::query()->count(), 'Opening the link alone starts nothing');
        $this->post($link)->assertRedirect('/reader');
        $member = Membership::query()->firstOrFail();
        $this->assertSame(['obi@example.com', 'gift', false], [$member->email, $member->source, $member->renews]);
        $this->assertTrue($member->ends_at->equalTo(now()->addYear()));
        $this->post($link)->assertRedirect($link);
        $this->get($link)->assertSee('has been started');
        $this->assertTrue($member->refresh()->ends_at->equalTo(now()->addYear()));
        $this->get('/membership/gift/start/'.str_repeat('x', 48))->assertNotFound();
    }

    public function test_gift_addresses_are_checked(): void
    {
        $form = ['plan' => 'month', 'from' => 'Ada', 'email' => 'ada@example.com'];
        $many = implode("\n", array_map(fn ($n) => "f{$n}@example.com", range(1, 11)));
        foreach (['not an address', $many, ',;'] as $friends) {
            $this->post('/membership/gift', $form + ['friends' => $friends])->assertSessionHasErrors('friends');
        }
        $this->post('/membership/gift', ['from' => "Ada\nBcc: x@example.com", 'friends' => 'obi@example.com'] + $form)->assertSessionHasErrors('from');
        $this->assertSame(0, MembershipOrder::query()->count());
    }

    public function test_a_story_for_members_is_sent_only_to_members_and_staff(): void
    {
        $story = $this->story();
        $page = $this->get('/news/the-long-film')->assertOk()->assertSee('Public summary.')->assertSee('This video is for members')
            ->assertDontSee(self::SECRET)->assertDontSee('aqz-KE-bpKQ');
        $this->assertStringContainsString('"isAccessibleForFree":false', (string) $page->getContent());
        $this->get('/')->assertSee('For members')->assertDontSee(self::SECRET);
        $this->getJson('/api/v1/articles/the-long-film')->assertOk()->assertDontSee(self::SECRET);
        $this->asReader('obi@example.com')->get('/news/the-long-film')->assertDontSee(self::SECRET);

        $this->service()->grant('ada@example.com', MembershipPlan::Month);
        $this->asReader('ada@example.com')->get('/news/the-long-film')->assertSee(self::SECRET)->assertSee('aqz-KE-bpKQ')->assertDontSee('is for members');
        $this->flushSession();
        $this->get('/news/the-long-film')->assertDontSee(self::SECRET);

        // Early access: the same story opens for everyone at its time.
        $story->update(['members_until' => now()->addDay()]);
        $this->get('/news/the-long-film')->assertSee('It opens for everyone on')->assertDontSee(self::SECRET);
        $this->travel(25)->hours();
        $this->get('/news/the-long-film')->assertSee(self::SECRET);
        $this->assertStringContainsString('"isAccessibleForFree":true', (string) json_encode(app(SchemaBuilder::class)->article($story->refresh())));
        $this->travelBack();

        $this->signIn($this->staff(Role::Editor))->get('/news/the-long-film')->assertSee(self::SECRET);
    }

    public function test_a_members_page_is_never_kept_in_the_shared_page_cache(): void
    {
        config(['site.page_cache' => true]);
        $this->story();
        $this->service()->grant('ada@example.com', MembershipPlan::Month);
        $this->asReader('ada@example.com')->get('/news/the-long-film')->assertSee(self::SECRET);
        $this->flushSession();
        $this->get('/news/the-long-film')->assertDontSee(self::SECRET);
        $this->get('/news/the-long-film')->assertHeader('X-Page-Cache', 'hit')->assertDontSee(self::SECRET);
        $this->asReader('ada@example.com')->get('/news/the-long-film')->assertSee(self::SECRET);
    }

    public function test_members_see_no_adverts(): void
    {
        $photo = Media::query()->create(['uuid' => (string) Str::uuid(), 'status' => Media::APPROVED, 'original_name' => 'ad.jpg', 'mime' => 'image/jpeg',
            'size' => 10, 'width' => 800, 'height' => 200, 'sha256' => str_repeat('a', 64), 'alt' => 'Advert', 'credit' => 'Shop', 'scan_status' => 'clean', 'uploaded_by' => $this->staff(Role::Owner)->id,
            'variants' => [['format' => 'webp', 'width' => 800, 'height' => 200, 'path' => 'media/ad-800.webp']]]);
        $placement = (new AdPlacement(['sponsor' => 'Shop', 'link_url' => 'https://ad.example.test']))->setRelation('media', $photo);
        $slot = fn () => view('partials.placement', ['slot' => null, 'placement' => $placement])->render();
        $this->service()->grant('ada@example.com', MembershipPlan::Month);
        $request = \Illuminate\Http\Request::create('/');
        $request->setLaravelSession($session = app('session')->driver());
        app()->instance('request', $request);
        $this->assertStringContainsString('ad.example.test', $slot());
        $this->withReader(app(CommentGuard::class)->emailHash('ada@example.com'));
        $session->put('reader_hash', app(CommentGuard::class)->emailHash('ada@example.com'));
        $this->assertStringNotContainsString('ad.example.test', $slot());
    }

    public function test_nothing_is_sold_or_locked_without_a_payment_company_a_price_or_the_switch(): void
    {
        $this->story();
        $closed = function (int $page): void {
            app(ContentCache::class)->bump();
            $this->get('/')->assertOk()->assertDontSee('member-panel', false);
            $this->get('/membership')->assertStatus($page);
            $this->get('/membership/gift')->assertNotFound();
            $this->post('/membership/join', ['plan' => 'month', 'email' => 'a@example.com'])->assertNotFound();
            $this->get('/news/the-long-film')->assertSee(self::SECRET);
        };
        config(['membership.gateway' => null]);
        $closed(200);
        config(['membership.gateway' => 'practice']);
        $this->get('/')->assertSee('member-panel', false);
        Setting::put('membership.price_month', 0);
        Setting::put('membership.price_year', 0);
        $closed(200);
        Setting::put('membership.price_month', 200000);
        Setting::put('features.membership', false);
        $closed(404);
    }

    public function test_old_unpaid_orders_and_friends_details_are_deleted_as_the_privacy_page_says(): void
    {
        $this->get('/privacy')->assertOk()->assertSee('Membership and gifts')->assertSee('never paid after 30 days')->assertSee('13 months after you pay');
        $gift = ['to' => ['obi@example.com'], 'from' => 'Ada', 'note' => 'Hi'];
        $unpaid = $this->service()->order(MembershipPlan::Month, 'ada@example.com', $gift);
        $paid = $this->service()->order(MembershipPlan::Month, 'ada@example.com', $gift);
        $this->service()->markPaid($paid, 'ref-1');
        $this->travel(29)->days();
        $this->artisan('membership:reconcile --all')->assertSuccessful();
        $this->assertNotNull($unpaid->fresh());
        $this->travel(2)->days();
        $this->artisan('membership:reconcile')->assertSuccessful();
        $this->assertNotNull($unpaid->fresh(), 'only the nightly run deletes');
        $this->artisan('membership:reconcile --all')->assertSuccessful();
        $this->assertNull($unpaid->fresh());
        $this->assertSame(['obi@example.com'], $paid->fresh()?->gift['to'] ?? null);
        $this->travel(13)->months();
        $this->artisan('membership:reconcile --all')->assertSuccessful();
        $this->assertSame([null, 'paid', 200000, 0], [$paid->fresh()?->gift, $paid->fresh()?->status, $paid->fresh()?->amount_minor, MembershipGift::query()->count()]);
        $this->signIn($this->staff(Role::Owner))->get('/admin/membership')->assertOk();
        $this->get('/membership/order/'.$paid->uuid)->assertOk();

        Setting::put('features.membership', false);
        $this->get('/privacy')->assertOk()->assertDontSee('Membership and gifts');
    }

    private function worldPrices(): void
    {
        Setting::put('membership.charge_usd', true);
        foreach (['_usd' => [500, 5000], '_eur' => [450, 4500]] as $currency => [$month, $year]) {
            Setting::put('membership.price_month'.$currency, $month);
            Setting::put('membership.price_year'.$currency, $year);
        }
    }

    public function test_buyers_choose_dollars_euros_or_naira_and_see_what_they_are_charged(): void
    {
        $this->worldPrices();
        $this->assertSame(['USD', 'EUR', 'NGN'], Members::currencies());
        $this->assertSame('$5, about €4.50 or ₦2,000 a month', Members::plans()['month']);
        $this->get('/membership')->assertOk()->assertSee('name="currency" value="USD" required checked', false)->assertSee('About €4.50')
            ->assertSee('Euros: you are charged in US dollars, $5 a month or $50 a year.');
        $charged = function (array $with): array {
            $this->travel(2)->minutes(); // the limit on orders is not what this test is about
            $this->post('/membership/join', $with + ['plan' => 'month', 'email' => 'ada@example.com'])->assertRedirect()->assertSessionHasNoErrors();
            $order = MembershipOrder::query()->latest('id')->firstOrFail();

            return [$order->amount_minor, $order->currency];
        };
        $this->assertSame([500, 'USD'], $charged(['currency' => 'USD']));
        $this->assertSame([500, 'USD'], $charged(['currency' => 'EUR']));
        $this->assertSame([200000, 'NGN'], $charged(['currency' => 'NGN']));
        $this->assertSame([500, 'USD'], $charged([]));
        $this->post('/membership/join', ['plan' => 'month', 'email' => 'ada@example.com', 'currency' => 'GBP'])->assertSessionHasErrors('currency');
        $this->post('/membership/gift', ['plan' => 'year', 'friends' => "obi@example.com\nada@example.com", 'from' => 'Ada', 'email' => 'ada@example.com', 'currency' => 'EUR'])->assertRedirect();
        $this->assertSame([10000, 'USD'], [MembershipOrder::query()->latest('id')->firstOrFail()->amount_minor, MembershipOrder::query()->latest('id')->firstOrFail()->currency]);

        // The payment account cannot take dollars: everyone still can buy, charged in naira, and is told.
        Setting::put('membership.charge_usd', false);
        $this->assertSame([200000, 'NGN'], $charged(['currency' => 'USD']));
        $this->get('/membership')->assertSee('US dollars: you are charged in naira, ₦2,000 a month');
    }

    public function test_a_currency_that_cannot_be_charged_or_is_half_priced_is_not_offered(): void
    {
        Setting::put('membership.price_month_usd', 500);
        $this->assertSame(['NGN'], Members::currencies());
        $this->signIn($this->staff(Role::Owner));
        $save = fn (array $prices, string $usd = '1') => $this->put('/admin/membership', ['enabled' => '1', 'charge_usd' => $usd, 'prices' => $prices]);
        $save(['USD' => ['month' => '5', 'year' => ''], 'NGN' => ['month' => '2000', 'year' => '20000']])->assertSessionHasErrors('prices');
        $save(['EUR' => ['month' => '5', 'year' => '']])->assertSessionHasErrors('prices');
        $save(['USD' => ['month' => '5', 'year' => '']], '0')->assertSessionHasErrors('prices');
        $save(['USD' => ['month' => '5', 'year' => '50']])->assertSessionHasNoErrors();
        $this->assertSame(['USD'], Members::currencies());
    }

    public function test_practice_payments_cannot_run_on_the_live_site(): void
    {
        $order = $this->joinOrder();
        $pay = Members::gateway()->payUrl($order);
        app()->detectEnvironment(fn () => 'production');
        $this->assertNull(Members::gateway());
        $this->get($pay)->assertNotFound();
        $this->withSession(['_token' => 'known'])->post($pay, ['_token' => 'known'])->assertNotFound();
        app()->detectEnvironment(fn () => 'testing');
        $this->assertSame('pending', $order->refresh()->status);
    }

    public function test_the_newsroom_sets_the_price_and_benefits_and_manages_members_and_gifts(): void
    {
        $this->signIn($this->staff(Role::Editor))->get('/admin/membership')->assertForbidden();
        $this->signIn($this->staff(Role::Owner));
        $form = ['enabled' => '1', 'charge_usd' => '1', 'prices' => ['USD' => ['month' => '6.50', 'year' => ''], 'EUR' => ['month' => '6', 'year' => ''], 'NGN' => ['month' => '', 'year' => '']], 'headline' => 'Stand with us', 'intro' => 'Why.', 'benefits' => "One\r\nTwo\r\n"];
        $this->put('/admin/membership', $form)->assertRedirect('/admin/membership');
        $this->assertSame([['month' => '$6.50 or about €6 a month'], ['One', 'Two'], 'Stand with us'], [Members::plans(), Members::benefits(), Members::headline()]);
        $this->post('/admin/membership/grant', ['email' => 'ada@example.com', 'plan' => 'year'])->assertRedirect('/admin/membership');

        $order = $this->service()->order(MembershipPlan::Month, 'ada@example.com', ['to' => ['obi@example.com'], 'from' => 'Ada', 'note' => '']);
        $old = $this->service()->markPaid($order, 'ref-1');
        $gift = MembershipGift::query()->firstOrFail();
        $this->get('/admin/membership')->assertOk()->assertSee('ada@example.com')->assertSee('obi@example.com')->assertSee('$6.50');
        $this->post('/admin/membership/gifts/'.$gift->id.'/resend')->assertRedirect('/admin/membership');
        $this->get(reset($old))->assertNotFound();
        Mail::assertSent(MembershipGiftReceived::class, 2);

        $member = Membership::query()->firstOrFail();
        $this->post('/admin/membership/'.$member->id.'/end')->assertRedirect('/admin/membership');
        $this->assertFalse($member->refresh()->isActive());
        $this->put('/admin/membership', ['enabled' => null] + $form);
        $this->assertFalse(Members::enabled());
    }

    public function test_the_membership_picture_is_uploaded_on_its_own_screen(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $this->signIn($this->staff(Role::Owner));
        $form = ['enabled' => '1', 'charge_usd' => '1', 'prices' => ['NGN' => ['month' => '2000']], 'picture' => \Illuminate\Http\UploadedFile::fake()->image('me.jpg', 1000, 1000)];
        $this->put('/admin/membership', $form)->assertSessionHasErrors('picture_alt');
        $this->put('/admin/membership', $form + ['picture_alt' => 'The editor in a striped cap'])->assertSessionHasNoErrors();
        $media = Media::query()->findOrFail(Setting::get('membership.photo_media_id'));
        $media->update(['status' => Media::APPROVED]);
        $this->get('/membership')->assertOk()->assertSee('alt="The editor in a striped cap"', false);
    }

    public function test_an_editor_marks_a_story_for_members_in_the_story_editor_and_an_author_cannot(): void
    {
        $story = $this->story(['members_only' => false, 'video_url' => null, 'status' => 'draft', 'publish_at' => null, 'first_published_at' => null]);
        $form = fn () => ['title' => $story->title, 'excerpt' => 'Public summary.', 'body' => 'Text.', 'body_format' => 'text', 'kind' => 'news', 'status' => 'draft',
            'category_id' => $story->category_id, 'version' => $story->refresh()->revision];
        $author = $this->staff(Role::Author);
        $story->update(['user_id' => $author->id]);
        $this->signIn($author)->put('/admin/articles/'.$story->id, $form() + ['members_only' => '1'])->assertSessionHasNoErrors();
        $this->assertFalse($story->refresh()->members_only);
        $this->signIn($this->staff(Role::Editor))->put('/admin/articles/'.$story->id, $form() + ['members_only' => '1', 'members_until' => '2027-01-05T08:00'])->assertSessionHasNoErrors();
        $this->assertTrue($story->refresh()->members_only);
        $this->assertSame('2027-01-05 08:00', $story->members_until->format('Y-m-d H:i'));
        $this->get('/admin/articles/'.$story->id.'/edit')->assertOk()->assertSee('2027-01-05T08:00');
    }
}
