<?php

namespace Tests\Feature;

use App\Enums\ArticleStatus;
use App\Enums\Role;
use App\Models\AdCampaign;
use App\Models\AdCreative;
use App\Models\AdInvoice;
use App\Models\Advertiser;
use App\Models\AdvertiserInvitation;
use App\Models\Article;
use App\Models\Media;
use App\Models\SponsoredRequest;
use App\Models\User;
use App\Services\Ads\AdServer;
use App\Services\Ads\Networks\AdNetworks;
use App\Services\Ads\RevenueReport;
use App\Services\Editorial\ArticleWorkflow;
use App\Services\Payments\Payments;
use App\Services\Payments\ProviderNotActive;
use App\Services\Security\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Advertiser portal: accounts by invitation, strict separation from the newsroom and from other advertisers,
 * self-service booking and upload, staff approval and pricing, counting limits, reports, invoices, sponsored-article
 * requests through ArticleWorkflow, revenue, and switched-off payment and ad-network providers.
 */
class AdvertiserPortalTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
    }

    private function advertiser(string $name = 'Example Bank'): Advertiser
    {
        return Advertiser::create(['name' => $name, 'contact_email' => Str::slug($name).'@example.invalid']);
    }

    /** A portal account (with an authenticator, like the staff helper) linked to the advertiser. */
    private function member(Advertiser $advertiser): User
    {
        $user = $this->staff(Role::Advertiser);
        DB::table('advertiser_users')->insert(['advertiser_id' => $advertiser->id, 'user_id' => $user->id, 'created_at' => now(), 'updated_at' => now()]);

        return $user;
    }

    private function booking(array $extra = []): array
    {
        return $extra + ['name' => 'December savings', 'budget_naira' => 50000, 'placements' => ['article-inline']];
    }

    private function upload(User $member, int $campaignId, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->signIn($member)->post("/advertiser/campaigns/{$campaignId}/adverts", $extra + [
            'name' => 'Rectangle', 'size' => '300x250', 'file' => UploadedFile::fake()->image('ad.png', 600, 500),
            'alt' => 'Example Bank: 5% savings', 'click_url' => 'https://bank.example/save',
        ]);
    }

    /** Booked and uploaded by the advertiser, priced and approved by two members of staff: running. */
    private function portalCampaignRunning(Advertiser $advertiser, User $member): AdCampaign
    {
        $this->signIn($member)->post('/advertiser/campaigns', $this->booking())->assertSessionHasNoErrors();
        $campaign = AdCampaign::query()->latest('id')->firstOrFail();
        $this->upload($member, $campaign->id)->assertSessionHasNoErrors();
        $this->signIn($member)->post("/advertiser/campaigns/{$campaign->id}/submit")->assertSessionHasNoErrors();

        $pricer = $this->staff(Role::CommercialManager);
        $this->signIn($pricer)->put("/admin/ads/campaigns/{$campaign->id}", ['advertiser_id' => $advertiser->id, 'name' => $campaign->name,
            'placements' => ['article-inline'], 'pricing' => 'cpm', 'rate_naira' => 2000, 'budget_naira' => 500, 'weight' => 1])->assertSessionHasNoErrors();
        $approver = $this->staff(Role::Owner);
        $creative = $campaign->creatives()->firstOrFail();
        $this->signIn($approver)->post("/admin/ads/creatives/{$creative->id}/approve")->assertSessionHasNoErrors();
        $this->signIn($approver)->post("/admin/ads/campaigns/{$campaign->id}/approve")->assertSessionHasNoErrors();

        return $campaign->fresh();
    }

    // ------------------------------------------------------------------ permission boundaries

    public function test_the_advertiser_role_holds_no_newsroom_permission(): void
    {
        foreach (Role::PERMISSIONS as $ability => $roles) {
            $this->assertSame($ability === 'advertisers.portal', in_array('advertiser', $roles, true), "advertiser and {$ability}");
        }
        $this->assertFalse(Role::Advertiser->isStaff());
        $this->assertNotContains(Role::Advertiser, Role::assignableBy(Role::Owner), 'advertiser accounts come only from advertiser invitations');
    }

    public function test_an_advertiser_cannot_reach_the_newsroom(): void
    {
        $member = $this->member($this->advertiser());
        foreach (['/admin', '/admin/ads', '/admin/articles', '/admin/articles/create', '/admin/media', '/admin/ads/invoices', '/admin/ads/revenue', '/admin/ads/sponsored', '/admin/staff'] as $path) {
            $this->signIn($member)->get($path)->assertForbidden();
        }
        $this->signIn($member)->post('/admin/ads/advertisers', ['name' => 'Rival'])->assertForbidden();
        $this->signIn($member)->get('/advertiser')->assertOk()->assertSee('Example Bank');
    }

    public function test_newsroom_staff_and_unlinked_accounts_cannot_use_the_portal(): void
    {
        $this->get('/advertiser')->assertRedirect('/login');
        $this->signIn($this->staff(Role::Owner))->get('/advertiser')->assertForbidden();
        $this->signIn($this->staff(Role::Advertiser))->get('/advertiser')->assertForbidden(); // not linked to an advertiser

        $advertiser = $this->advertiser();
        $member = $this->member($advertiser);
        $advertiser->forceFill(['is_active' => false])->save();
        $this->signIn($member)->get('/advertiser')->assertForbidden();
    }

    public function test_an_advertiser_sees_only_its_own_records(): void
    {
        $mine = $this->advertiser('Example Bank');
        $theirs = $this->advertiser('Rival Telecom');
        $me = $this->member($mine);
        $rival = $this->member($theirs);

        $this->signIn($rival)->post('/advertiser/campaigns', $this->booking(['name' => 'Rival secret launch']))->assertSessionHasNoErrors();
        $campaign = AdCampaign::query()->where('advertiser_id', $theirs->id)->firstOrFail();
        $this->upload($rival, $campaign->id)->assertSessionHasNoErrors();
        $creative = $campaign->creatives()->firstOrFail();
        $invoice = AdInvoice::create(['number' => 'NM-2026-0001', 'advertiser_id' => $theirs->id, 'description' => 'Rival invoice', 'amount_kobo' => 100000]);
        $invoice->forceFill(['status' => 'issued', 'issued_on' => now()])->save();
        $request = SponsoredRequest::create(['advertiser_id' => $theirs->id, 'title' => 'Rival story', 'body' => str_repeat('Text. ', 60), 'submitted_by' => $rival->id]);

        $this->signIn($me)->get('/advertiser')->assertOk()->assertDontSee('Rival secret launch');
        $this->signIn($me)->get("/advertiser/campaigns/{$campaign->id}")->assertNotFound();
        $this->signIn($me)->put("/advertiser/campaigns/{$campaign->id}", $this->booking())->assertNotFound();
        $this->signIn($me)->post("/advertiser/campaigns/{$campaign->id}/submit")->assertNotFound();
        $this->signIn($me)->post("/advertiser/campaigns/{$campaign->id}/end")->assertNotFound();
        $this->signIn($me)->get("/advertiser/campaigns/{$campaign->id}/report.csv")->assertNotFound();
        $this->upload($me, $campaign->id)->assertNotFound();
        $this->signIn($me)->delete("/advertiser/adverts/{$creative->id}")->assertNotFound();
        $this->signIn($me)->get("/advertiser/invoices/{$invoice->id}")->assertNotFound();
        $this->signIn($me)->get('/advertiser/invoices')->assertOk()->assertDontSee('NM-2026-0001');
        $this->signIn($me)->post("/advertiser/sponsored/{$request->id}/withdraw")->assertNotFound();
        $this->signIn($me)->get('/advertiser/sponsored')->assertOk()->assertDontSee('Rival story');
        $this->signIn($me)->post('/advertiser/sponsored', ['title' => 'Mine', 'body' => str_repeat('Text. ', 60), 'campaign_id' => $campaign->id])
            ->assertSessionHasErrors('campaign_id');

        $this->assertSame('draft', $campaign->fresh()->status);
        $this->assertNotNull($creative->fresh());
        $this->assertSame('submitted', $request->fresh()->status);
    }

    // ------------------------------------------------------------------ accounts

    public function test_staff_invite_a_person_who_opens_an_advertiser_account_with_two_step_verification(): void
    {
        $advertiser = $this->advertiser();
        $commercial = $this->staff(Role::CommercialManager);
        $this->signIn($this->staff(Role::Editor))->post("/admin/ads/advertisers/{$advertiser->id}/invitations", ['email' => 'ada@bank.example'])->assertForbidden();
        $this->signIn($commercial)->post("/admin/ads/advertisers/{$advertiser->id}/invitations", ['email' => 'Ada@Bank.example'])->assertSessionHasNoErrors();
        $link = session('advertiser_invitation_link');
        $this->assertNotNull($link);
        $this->assertSame('ada@bank.example', AdvertiserInvitation::query()->value('email'));
        $token = basename((string) parse_url($link, PHP_URL_PATH));
        $this->app['auth']->forgetGuards();

        $this->get('/advertiser/invitations/'.$token)->assertOk()->assertSee('Example Bank');
        $this->post('/advertiser/invitations/'.$token, ['name' => 'Ada Obi', 'password' => 'a-long-advertiser-password',
            'password_confirmation' => 'a-long-advertiser-password'])->assertSessionHasErrors('terms');
        $this->post('/advertiser/invitations/'.$token, ['name' => 'Ada Obi', 'password' => 'a-long-advertiser-password',
            'password_confirmation' => 'a-long-advertiser-password', 'terms' => '1'])->assertRedirect('/advertiser/security');

        $user = User::query()->where('email', 'ada@bank.example')->firstOrFail();
        $this->assertSame(Role::Advertiser, $user->role);
        $this->assertSame($advertiser->id, Advertiser::forUser($user)?->id);
        // Until an authenticator is set up, every portal page leads to the security page.
        $this->get('/advertiser')->assertRedirect('/advertiser/security');
        $this->get('/admin')->assertForbidden();
        // The link works once.
        auth()->logout();
        $this->get('/advertiser/invitations/'.$token)->assertStatus(410);
    }

    public function test_an_advertiser_signs_in_at_the_login_page_and_lands_in_the_portal(): void
    {
        $member = $this->member($this->advertiser());
        $this->post('/login', ['email' => $member->email, 'password' => 'a-long-test-password'])->assertRedirect('/login/verify');
        $code = app(Totp::class)->code((string) $member->mfa_secret, app(Totp::class)->currentStep());
        $this->post('/login/verify', ['code' => $code])->assertRedirect('/advertiser');
        $this->get('/login')->assertRedirect('/advertiser');
    }

    public function test_removing_access_signs_the_person_out_and_stops_sign_in(): void
    {
        $advertiser = $this->advertiser();
        $member = $this->member($advertiser);
        $this->signIn($this->staff(Role::CommercialManager))->post("/admin/ads/advertisers/{$advertiser->id}/members/{$member->id}/remove")->assertSessionHasNoErrors();
        $this->assertFalse($member->fresh()->is_active);
        // The open session (older epoch) is signed out on its next request.
        $this->actingAs($member->fresh())->withSession(['auth.epoch' => $member->session_epoch])->get('/advertiser')->assertRedirect('/login');
        $this->app['auth']->forgetGuards();
        $this->post('/login', ['email' => $member->email, 'password' => 'a-long-test-password'])->assertSessionHasErrors('email');
        // A staff account cannot be "removed" through this screen.
        $editor = $this->staff(Role::Editor);
        $this->signIn($this->staff(Role::CommercialManager))->post("/admin/ads/advertisers/{$advertiser->id}/members/{$editor->id}/remove")->assertNotFound();
        $this->assertTrue($editor->fresh()->is_active);
    }

    // ------------------------------------------------------------------ booking, upload, approval

    public function test_a_campaign_booked_in_the_portal_runs_only_after_staff_price_and_approve_it(): void
    {
        $advertiser = $this->advertiser();
        $member = $this->member($advertiser);

        // The advertiser cannot set the price, weight or frequency cap: those fields are ignored.
        $this->signIn($member)->post('/advertiser/campaigns', $this->booking(['rate_naira' => 1, 'weight' => 100, 'pricing' => 'flat', 'frequency_cap' => 1]))
            ->assertSessionHasNoErrors();
        $campaign = AdCampaign::query()->latest('id')->firstOrFail();
        $this->assertSame(['portal', 'draft', 'cpm', 0, 1, null, 5000000], [$campaign->source, $campaign->status, $campaign->pricing, $campaign->rate_kobo, $campaign->weight, $campaign->frequency_cap, $campaign->budget_kobo]);

        $this->signIn($member)->post("/advertiser/campaigns/{$campaign->id}/submit")->assertSessionHasErrors('campaign'); // no advert yet
        $this->upload($member, $campaign->id, ['size' => '728x90'])->assertSessionHasErrors('file'); // wrong shape
        $this->upload($member, $campaign->id)->assertSessionHasNoErrors();
        $creative = $campaign->creatives()->firstOrFail();
        $this->assertSame(Media::STAGING, $creative->media->status, 'nothing is public before approval');
        $this->assertSame('Example Bank', $creative->media->credit);
        $this->signIn($member)->post("/advertiser/campaigns/{$campaign->id}/submit")->assertSessionHasNoErrors();
        $this->assertSame('pending', $campaign->fresh()->status);
        $this->signIn($member)->put("/advertiser/campaigns/{$campaign->id}", $this->booking(['name' => 'Changed']))->assertSessionHasErrors('campaign');

        // Staff must enter the price first, and a second person approves.
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->post("/admin/ads/creatives/{$creative->id}/approve")->assertSessionHasNoErrors();
        $this->assertSame(Media::APPROVED, $creative->media->fresh()->status, 'approving the advert publishes its image');
        $this->signIn($owner)->post("/admin/ads/campaigns/{$campaign->id}/approve")->assertSessionHasErrors('campaign');
        $this->assertSame('pending', $campaign->fresh()->status);

        $running = $this->portalCampaignRunningFrom($campaign, $advertiser);
        $this->assertSame('approved', $running->status);
        $this->published($this->staff(Role::Editor), null, ['slug' => 'savings-story']);
        $this->get('/news/savings-story')->assertOk()->assertSee('Advertisement · Example Bank');
        $this->signIn($member)->get("/advertiser/campaigns/{$campaign->id}")->assertOk()->assertSee('Running')->assertSee('₦20.00');
    }

    private function portalCampaignRunningFrom(AdCampaign $campaign, Advertiser $advertiser): AdCampaign
    {
        $pricer = $this->staff(Role::CommercialManager);
        $this->signIn($pricer)->put("/admin/ads/campaigns/{$campaign->id}", ['advertiser_id' => $advertiser->id, 'name' => $campaign->name,
            'placements' => ['article-inline'], 'pricing' => 'cpm', 'rate_naira' => 20, 'budget_naira' => 50000, 'weight' => 1])->assertSessionHasNoErrors();
        $this->signIn($this->staff(Role::Owner))->post("/admin/ads/campaigns/{$campaign->id}/approve")->assertSessionHasNoErrors();

        return $campaign->fresh();
    }

    public function test_a_rejected_advert_deletes_its_staged_image_and_the_advertiser_sees_why(): void
    {
        $advertiser = $this->advertiser();
        $member = $this->member($advertiser);
        $this->signIn($member)->post('/advertiser/campaigns', $this->booking())->assertSessionHasNoErrors();
        $campaign = AdCampaign::query()->latest('id')->firstOrFail();
        $this->upload($member, $campaign->id)->assertSessionHasNoErrors();
        $creative = $campaign->creatives()->firstOrFail();

        $this->signIn($this->staff(Role::CommercialManager))->post("/admin/ads/creatives/{$creative->id}/reject", ['reason' => 'Claims need evidence'])->assertSessionHasNoErrors();
        $this->assertSame(Media::REJECTED, $creative->media->fresh()->status);
        $this->signIn($member)->get("/advertiser/campaigns/{$campaign->id}")->assertSee('Claims need evidence');
        $this->signIn($member)->post("/advertiser/campaigns/{$campaign->id}/submit")->assertSessionHasErrors('campaign');
    }

    public function test_an_advertiser_may_resume_only_its_own_pause(): void
    {
        $advertiser = $this->advertiser();
        $member = $this->member($advertiser);
        $campaign = $this->portalCampaignRunning($advertiser, $member);

        $this->signIn($member)->post("/advertiser/campaigns/{$campaign->id}/pause")->assertSessionHasNoErrors();
        $this->signIn($member)->post("/advertiser/campaigns/{$campaign->id}/resume")->assertSessionHasNoErrors();
        $this->assertSame('approved', $campaign->fresh()->status);

        $this->signIn($this->staff(Role::CommercialManager))->post("/admin/ads/campaigns/{$campaign->id}/pause")->assertSessionHasNoErrors();
        $this->signIn($member)->post("/advertiser/campaigns/{$campaign->id}/resume")->assertSessionHasErrors('campaign');
        $this->assertSame('paused', $campaign->fresh()->status);
        $this->signIn($member)->post("/advertiser/campaigns/{$campaign->id}/end")->assertSessionHasNoErrors();
        $this->assertSame('ended', $campaign->fresh()->status);
    }

    // ------------------------------------------------------------------ counting, fraud limits, budget

    public function test_counting_is_signed_capped_per_reader_and_billing_never_exceeds_the_budget(): void
    {
        $advertiser = $this->advertiser();
        $member = $this->member($advertiser);
        $campaign = $this->portalCampaignRunning($advertiser, $member); // CPM ₦2,000, budget ₦500 = 250 impressions
        $creative = $campaign->creatives()->firstOrFail();
        $this->published($this->staff(Role::Editor), null, ['slug' => 'counted-story']);
        $beacon = fn (string $ip, ?string $token = null, string $ua = self::PHONE) => $this->call('POST', '/hit', [], [], [], ['REMOTE_ADDR' => $ip,
            'CONTENT_TYPE' => 'application/json', 'HTTP_USER_AGENT' => $ua, 'HTTP_SEC_FETCH_SITE' => 'same-origin'],
            json_encode(['t' => 'ad', 'p' => '/news/counted-story', 'c' => $creative->id, 's' => 'article-inline', 'k' => $token ?? AdServer::token($creative->id, 'article-inline')]));

        $beacon('102.89.1.10', str_repeat('0', 32)); // forged token
        $beacon('102.89.1.11', null, 'Googlebot/2.1'); // robot
        $this->assertSame(0, (int) DB::table('ad_stats_daily')->sum('impressions'));

        for ($i = 0; $i < AdServer::MAX_COUNTED_VIEWS + 5; $i++) {
            $beacon('102.89.1.12');
        }
        $this->assertSame(AdServer::MAX_COUNTED_VIEWS, (int) DB::table('ad_stats_daily')->sum('impressions'), 'one reader is billed at most the daily ceiling');

        // Far more impressions than the budget pays for: the cost shown and billed stops at the budget.
        DB::table('ad_stats_daily')->where('creative_id', $creative->id)->update(['impressions' => 10000]);
        $this->signIn($member)->get("/advertiser/campaigns/{$campaign->id}")->assertSee('₦500.00')->assertSee('₦0.00 of ₦500.00 budget left');
        $this->assertSame(50000, $campaign->fresh()->earnedKobo(10000, 0));
        $this->assertSame(50000, RevenueReport::build()['totals']['delivered']);
    }

    public function test_click_billing_needs_a_view_first_and_counts_once_per_network_a_day(): void
    {
        $advertiser = $this->advertiser();
        $member = $this->member($advertiser);
        $campaign = $this->portalCampaignRunning($advertiser, $member);
        $creative = $campaign->creatives()->firstOrFail();
        $this->published($this->staff(Role::Editor), null, ['slug' => 'clicked-story']);
        $token = AdServer::token($creative->id, 'article-inline');
        $click = fn (string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip])->withHeaders(['User-Agent' => self::PHONE])
            ->get("/ad/{$creative->id}/article-inline/{$token}");

        $click('102.89.2.1')->assertRedirect('https://bank.example/save');
        $this->assertSame(0, (int) DB::table('ad_stats_daily')->sum('clicks'), 'no view from that network: forwarded, not billed');

        $this->call('POST', '/hit', [], [], [], ['REMOTE_ADDR' => '102.89.2.1', 'CONTENT_TYPE' => 'application/json', 'HTTP_USER_AGENT' => self::PHONE,
            'HTTP_SEC_FETCH_SITE' => 'same-origin'], json_encode(['t' => 'ad', 'p' => '/news/clicked-story', 'c' => $creative->id, 's' => 'article-inline', 'k' => $token]));
        $click('102.89.2.1');
        $click('102.89.2.1');
        $this->assertSame(1, (int) DB::table('ad_stats_daily')->sum('clicks'));
        // A paused campaign's clicks still forward but are not billed.
        $campaign->forceFill(['status' => 'paused'])->save();
        $click('102.89.2.2')->assertRedirect('https://bank.example/save');
        $this->assertSame(1, (int) DB::table('ad_stats_daily')->sum('clicks'));
    }

    public function test_the_click_and_beacon_routes_are_rate_limited(): void
    {
        $this->assertContains('throttle:analytics', app('router')->getRoutes()->getByName('ad.click')->gatherMiddleware());
        $this->assertContains('throttle:20,1', app('router')->getRoutes()->getByName('advertiser.creatives.store')->gatherMiddleware());
    }

    // ------------------------------------------------------------------ reports and invoices

    public function test_the_advertiser_downloads_its_report_and_sees_only_issued_invoices(): void
    {
        $advertiser = $this->advertiser();
        $member = $this->member($advertiser);
        $campaign = $this->portalCampaignRunning($advertiser, $member);
        $creative = $campaign->creatives()->firstOrFail();
        DB::table('ad_stats_daily')->insert(['day' => now()->toDateString(), 'creative_id' => $creative->id, 'campaign_id' => $campaign->id,
            'slot' => 'article-inline', 'impressions' => 120, 'clicks' => 3]);

        $csv = $this->signIn($member)->get("/advertiser/campaigns/{$campaign->id}/report.csv")->assertOk()->streamedContent();
        $this->assertStringContainsString('impressions_viewable', $csv);
        $this->assertStringContainsString('120,3,2.5', $csv);

        $draft = AdInvoice::create(['number' => 'NM-2026-0007', 'advertiser_id' => $advertiser->id, 'description' => 'Draft only', 'amount_kobo' => 1000]);
        $issued = AdInvoice::create(['number' => 'NM-2026-0008', 'advertiser_id' => $advertiser->id, 'campaign_id' => $campaign->id,
            'description' => 'December campaign', 'amount_kobo' => 2400000, 'vat_percent' => 7.5]);
        $issued->forceFill(['status' => 'issued', 'issued_on' => now(), 'due_on' => now()->addDays(14)])->save();

        $this->signIn($member)->get('/advertiser/invoices')->assertOk()->assertSee('NM-2026-0008')->assertDontSee('NM-2026-0007');
        $this->signIn($member)->get("/advertiser/invoices/{$draft->id}")->assertNotFound();
        $this->signIn($member)->get("/advertiser/invoices/{$issued->id}")->assertOk()->assertSee('₦25,800.00')->assertSee('Example Bank');
        $this->signIn($member)->get('/advertiser')->assertSee('Invoices to pay');
    }

    public function test_revenue_is_for_commercial_and_finance_staff_only(): void
    {
        $advertiser = $this->advertiser();
        $invoice = AdInvoice::create(['number' => 'NM-2026-0009', 'advertiser_id' => $advertiser->id, 'description' => 'Paid', 'amount_kobo' => 1000000]);
        $invoice->forceFill(['status' => 'paid', 'issued_on' => now(), 'paid_on' => now(), 'payment_reference' => 'BANK-1'])->save();

        $this->signIn($this->staff(Role::FinanceManager))->get('/admin/ads/revenue')->assertOk()->assertSee('₦10,000.00')->assertSee('Paystack')->assertSee('Off');
        $this->signIn($this->staff(Role::Editor))->get('/admin/ads/revenue')->assertForbidden();
        $this->signIn($this->member($advertiser))->get('/admin/ads/revenue')->assertForbidden();
    }

    // ------------------------------------------------------------------ sponsored articles

    public function test_a_sponsored_request_becomes_a_labelled_draft_only_through_the_editorial_workflow(): void
    {
        $advertiser = $this->advertiser();
        $member = $this->member($advertiser);
        $section = $this->category('business');
        $this->signIn($member)->post('/advertiser/sponsored', ['title' => 'Saving for school fees', 'body' => 'Too short'])->assertSessionHasErrors('body');
        $this->signIn($member)->post('/advertiser/sponsored', ['title' => 'Saving for school fees', 'body' => str_repeat('How families plan ahead. ', 20),
            'link_url' => 'https://bank.example/school'])->assertSessionHasNoErrors();
        $request = SponsoredRequest::query()->firstOrFail();
        $this->assertSame(0, Article::query()->count(), 'a request publishes nothing');

        // Commercial staff see it but cannot write articles; an editor turns it into a draft.
        $commercial = $this->staff(Role::CommercialManager);
        $this->signIn($commercial)->get('/admin/ads/sponsored')->assertOk()->assertSee('Saving for school fees');
        $this->signIn($commercial)->post("/admin/ads/sponsored/{$request->id}/draft", ['category_id' => $section->id])->assertForbidden();
        $this->assertSame('submitted', $request->fresh()->status);

        $editor = $this->staff(Role::Editor);
        $this->signIn($editor)->post("/admin/ads/sponsored/{$request->id}/draft", ['category_id' => $section->id])->assertRedirect();
        $article = Article::query()->firstOrFail();
        $this->assertSame(['sponsored', 'Example Bank', ArticleStatus::Draft, $editor->id], [$article->kind->value, $article->sponsor, $article->status, (int) $article->user_id]);
        $this->assertSame(1, $article->revisions()->count(), 'written through ArticleWorkflow (a revision is recorded)');
        $this->assertSame(['drafted', $article->id], [$request->fresh()->status, (int) $request->fresh()->article_id]);
        $this->signIn($editor)->post("/admin/ads/sponsored/{$request->id}/draft", ['category_id' => $section->id])->assertSessionHasErrors('request');

        // The advertiser cannot publish it; the newsroom publishes through the normal gates.
        $this->signIn($member)->get('/advertiser/sponsored')->assertSee('Being edited by the newsroom');
        $this->get($article->url())->assertNotFound();
        config(['newsroom.independent_approval' => false]);
        $workflow = app(ArticleWorkflow::class);
        $workflow->update($editor, $article, ['status' => 'published', 'publish_at' => now()->subMinute()] + $workflow->currentInput($article), $article->revision);

        $this->get($article->fresh()->url())->assertOk()->assertSee('Sponsored')
            ->assertSee('Sponsored content, paid for by Example Bank. Our journalists were not involved in producing it.')
            ->assertSee('data-disclosure="paid"', false);
        $this->signIn($member)->get('/advertiser/sponsored')->assertSee('Published')->assertSee($article->fresh()->url());
    }

    public function test_the_workflow_refuses_sponsored_content_without_a_sponsor(): void
    {
        $editor = $this->staff(Role::Editor);
        $this->expectException(ValidationException::class);
        app(ArticleWorkflow::class)->create($editor, ['category_id' => $this->category('business')->id, 'title' => 'Paid piece', 'excerpt' => 'x',
            'body' => 'Body', 'kind' => 'sponsored', 'status' => 'draft']);
    }

    public function test_declined_and_withdrawn_requests(): void
    {
        $advertiser = $this->advertiser();
        $member = $this->member($advertiser);
        $first = SponsoredRequest::create(['advertiser_id' => $advertiser->id, 'title' => 'First', 'body' => str_repeat('a ', 120), 'submitted_by' => $member->id]);
        $second = SponsoredRequest::create(['advertiser_id' => $advertiser->id, 'title' => 'Second', 'body' => str_repeat('a ', 120), 'submitted_by' => $member->id]);

        $this->signIn($this->staff(Role::CommercialManager))->post("/admin/ads/sponsored/{$first->id}/decline", ['reason' => 'Health claims we cannot run'])->assertSessionHasNoErrors();
        $this->signIn($member)->get('/advertiser/sponsored')->assertSee('Health claims we cannot run');
        $this->signIn($member)->post("/advertiser/sponsored/{$first->id}/withdraw")->assertSessionHasErrors('request');
        $this->signIn($member)->post("/advertiser/sponsored/{$second->id}/withdraw")->assertSessionHasNoErrors();
        $this->assertSame(['declined', 'withdrawn'], [$first->fresh()->status, $second->fresh()->status]);
    }

    /**
     * Simulates a competing transition that commits after the request was read but before it was written: the first
     * time the request is loaded, the row is moved to $status behind the loaded model's back.
     */
    private function racedBy(SponsoredRequest $request, string $status): void
    {
        $done = false;
        SponsoredRequest::retrieved(function (SponsoredRequest $loaded) use ($request, $status, &$done) {
            if (! $done && $loaded->id === $request->id) {
                $done = true;
                DB::table('sponsored_requests')->where('id', $request->id)->update(['status' => $status]);
            }
        });
    }

    public function test_a_withdrawal_never_overwrites_a_draft_an_editor_committed_meanwhile(): void
    {
        $advertiser = $this->advertiser();
        $member = $this->member($advertiser);
        $request = SponsoredRequest::create(['advertiser_id' => $advertiser->id, 'title' => 'Race', 'body' => str_repeat('a ', 120), 'submitted_by' => $member->id]);
        $this->racedBy($request, 'drafted');

        $this->signIn($member)->post("/advertiser/sponsored/{$request->id}/withdraw")->assertSessionHasErrors('request');
        $this->assertSame('drafted', $request->fresh()->status);
    }

    public function test_a_decline_never_overwrites_a_withdrawal_or_draft_committed_meanwhile(): void
    {
        $advertiser = $this->advertiser();
        $member = $this->member($advertiser);
        $commercial = $this->staff(Role::CommercialManager);
        foreach (['withdrawn', 'drafted'] as $competing) {
            $request = SponsoredRequest::create(['advertiser_id' => $advertiser->id, 'title' => 'Race '.$competing, 'body' => str_repeat('a ', 120), 'submitted_by' => $member->id]);
            $this->racedBy($request, $competing);

            $this->signIn($commercial)->post("/admin/ads/sponsored/{$request->id}/decline", ['reason' => 'Not for us'])->assertSessionHasErrors('request');
            $this->assertSame([$competing, null], [$request->fresh()->status, $request->fresh()->decline_reason]);
        }
    }

    public function test_drafting_never_takes_up_a_request_withdrawn_meanwhile(): void
    {
        $advertiser = $this->advertiser();
        $member = $this->member($advertiser);
        $request = SponsoredRequest::create(['advertiser_id' => $advertiser->id, 'title' => 'Race', 'body' => str_repeat('a ', 120), 'submitted_by' => $member->id]);
        $this->racedBy($request, 'withdrawn');

        $this->signIn($this->staff(Role::Editor))->post("/admin/ads/sponsored/{$request->id}/draft", ['category_id' => $this->category('business')->id])
            ->assertSessionHasErrors('request');
        $this->assertSame(['withdrawn', 0], [$request->fresh()->status, Article::query()->count()]);
    }

    public function test_revenue_months_keep_their_own_name_on_the_31st(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 31)->setTime(12, 0));
        $advertiser = $this->advertiser();
        $invoice = AdInvoice::create(['number' => 'NM-2026-0010', 'advertiser_id' => $advertiser->id, 'description' => 'November', 'amount_kobo' => 1234500]);
        $invoice->forceFill(['status' => 'paid', 'issued_on' => '2026-11-15', 'paid_on' => '2026-11-20', 'payment_reference' => 'BANK-2'])->save();

        $html = $this->signIn($this->staff(Role::FinanceManager))->get('/admin/ads/revenue')->assertOk()->getContent();
        foreach (['January 2026', 'February 2026', 'June 2026', 'November 2026', 'December 2026'] as $month) {
            $this->assertSame(1, substr_count($html, '<td>'.$month.'</td>'), $month.' is listed once');
        }
        $this->assertMatchesRegularExpression('#<td>November 2026</td><td>[^<]*</td><td>₦12,345\.00</td>#u', $html, 'November\'s invoice sits under November');
    }

    // ------------------------------------------------------------------ review of PR 76 (second round)

    public function test_staff_internal_notes_and_the_advertisers_own_notes_are_kept_apart(): void
    {
        $advertiser = $this->advertiser();
        $member = $this->member($advertiser);
        $this->signIn($member)->post('/advertiser/campaigns', $this->booking(['advertiser_notes' => 'PO 7781, promoting the savings plan']))->assertSessionHasNoErrors();
        $campaign = AdCampaign::query()->latest('id')->firstOrFail();

        $staff = $this->staff(Role::CommercialManager);
        $this->signIn($staff)->get("/admin/ads/campaigns/{$campaign->id}")->assertOk()->assertSee('PO 7781, promoting the savings plan');
        $this->signIn($staff)->put("/admin/ads/campaigns/{$campaign->id}", ['advertiser_id' => $advertiser->id, 'name' => $campaign->name,
            'placements' => ['article-inline'], 'pricing' => 'cpm', 'rate_naira' => 2000, 'budget_naira' => 500, 'weight' => 1,
            'notes' => 'INTERNAL: special terms 40% agency discount'])->assertSessionHasNoErrors();
        $this->assertSame(['INTERNAL: special terms 40% agency discount', 'PO 7781, promoting the savings plan'],
            [$campaign->fresh()->notes, $campaign->fresh()->advertiser_notes], 'staff never overwrite the advertiser\'s notes');

        $this->signIn($member)->get("/advertiser/campaigns/{$campaign->id}")->assertOk()
            ->assertDontSee('40% agency discount')->assertSee('PO 7781, promoting the savings plan');
        $this->signIn($member)->put("/advertiser/campaigns/{$campaign->id}", $this->booking(['advertiser_notes' => 'PO 7782']))->assertSessionHasNoErrors();
        $this->assertSame(['INTERNAL: special terms 40% agency discount', 'PO 7782'], [$campaign->fresh()->notes, $campaign->fresh()->advertiser_notes],
            'the advertiser never overwrites internal notes');
    }

    /** A request drafted by an editor and published through the workflow. */
    private function publishedSponsoredArticle(User $editor, Advertiser $advertiser): Article
    {
        $request = SponsoredRequest::create(['advertiser_id' => $advertiser->id, 'title' => 'Saving for school fees',
            'body' => str_repeat('How families plan ahead. ', 20)."\n\n# Not a heading [not a link](https://evil.example)", 'link_url' => 'https://bank.example/school']);
        $this->signIn($editor)->post("/admin/ads/sponsored/{$request->id}/draft", ['category_id' => $this->category('business')->id])->assertSessionHasNoErrors();
        $article = Article::query()->latest('id')->firstOrFail();
        config(['newsroom.independent_approval' => false]);
        $workflow = app(ArticleWorkflow::class);
        $workflow->update($editor, $article, ['status' => 'published', 'publish_at' => now()->subMinute()] + $workflow->currentInput($article), $article->revision);

        return $article->fresh();
    }

    public function test_a_sponsored_article_credits_its_sponsor_never_the_editors_byline(): void
    {
        $editor = $this->staff(Role::Editor, ['name' => 'Ada Reporter']);
        $article = $this->publishedSponsoredArticle($editor, $this->advertiser());

        $html = $this->get($article->url())->assertOk()->assertSee('Paid for by')->assertSee('Example Bank')->getContent();
        $this->assertStringNotContainsString('Ada Reporter', $html, 'no byline, schema or meta names the editor');
        $this->assertStringNotContainsString('rel="author"', $html);
        $this->assertStringNotContainsString('article:author', $html);
        $this->assertStringNotContainsString('"@type":"Person"', $html);
        $this->assertStringContainsString('"author":[{"@type":"Organization","name":"Example Bank"}]', $html);

        $this->get($editor->publicUrl())->assertNotFound();
        config(['site.indexable' => true]);
        $this->get('/feed.xml')->assertOk()->assertSee('<dc:creator>Example Bank</dc:creator>', false)->assertDontSee('Ada Reporter');

        // A news story by the same editor still carries the byline, and the author page lists only that story.
        $news = $this->article($editor, null, ['title' => 'Ordinary report', 'status' => 'published', 'publish_at' => now()->subMinutes(2)]);
        $this->get($news->url())->assertOk()->assertSee('rel="author"', false)->assertSee('Ada Reporter');
        $this->get($editor->publicUrl())->assertOk()->assertSee('Ordinary report')->assertDontSee('Saving for school fees');
    }

    public function test_paid_links_are_marked_sponsored_and_the_advertisers_link_is_a_real_link(): void
    {
        $article = $this->publishedSponsoredArticle($this->staff(Role::Editor), $this->advertiser());
        $html = $this->get($article->url())->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<a rel="sponsored nofollow noopener noreferrer" href="https://bank\.example/school">#', $html);
        $this->assertStringNotContainsString('href="https://evil.example"', $html, 'the advertiser\'s own text cannot add links');
        $this->assertStringNotContainsString('<h1>Not a heading', $html, 'or headings');
        $this->assertSame("Line\n\\# Not a heading\n\\> nor a quote", \App\Http\Controllers\Admin\SponsoredRequestController::escapeMarkdown("Line\r# Not a heading\r\n> nor a quote"),
            'a lone CR (a line ending for CommonMark) cannot slip a heading past the escaping');
    }

    public function test_the_sign_up_checkbox_does_not_refer_to_rules_that_do_not_exist(): void
    {
        $advertiser = $this->advertiser();
        [, $token] = AdvertiserInvitation::issue($advertiser, 'new.person@example.invalid', $this->staff(Role::CommercialManager));
        $this->post("/advertiser/invitations/{$token}", ['name' => 'New Person', 'password' => 'a-long-enough-password', 'password_confirmation' => 'a-long-enough-password'])
            ->assertSessionHasErrors(['terms' => 'Confirm that you act for this advertiser and that your adverts will be lawful, truthful and your own to use.']);
    }

    public function test_an_upload_never_reveals_whether_the_same_image_is_in_the_newsroom_library(): void
    {
        $advertiser = $this->advertiser();
        $member = $this->member($advertiser);
        $this->signIn($member)->post('/advertiser/campaigns', $this->booking())->assertSessionHasNoErrors();
        $campaign = AdCampaign::query()->latest('id')->firstOrFail();

        $image = UploadedFile::fake()->image('secret.png', 600, 500);
        $bytes = (string) file_get_contents($image->getRealPath());
        $newsroom = app(\App\Services\Media\MediaIngestor::class)->ingest($image, $this->staff(Role::Editor), ['alt' => 'Unpublished scoop']);

        $copy = UploadedFile::fake()->createWithContent('ad.png', $bytes);
        $this->upload($member, $campaign->id, ['file' => $copy])->assertSessionHasNoErrors();
        $creative = $campaign->creatives()->firstOrFail();
        $this->assertNotSame($newsroom->id, $creative->media_id, 'a fresh copy, separately reviewed');
        $this->assertSame($member->id, (int) $creative->media->uploaded_by);

        // Its own image again is reused, not refused.
        $this->upload($member, $campaign->id, ['file' => UploadedFile::fake()->createWithContent('again.png', $bytes), 'size' => '300x250', 'name' => 'Again'])->assertSessionHasNoErrors();
        $this->assertSame([$creative->media_id], $campaign->creatives()->pluck('media_id')->unique()->values()->all());
    }

    public function test_the_pages_sitemap_leaves_out_an_author_whose_only_story_is_sponsored(): void
    {
        $editor = $this->staff(Role::Editor, ['name' => 'Ada Reporter']);
        $this->publishedSponsoredArticle($editor, $this->advertiser());
        $this->get($editor->publicUrl())->assertNotFound();

        config(['site.indexable' => true]);
        $this->get('/sitemaps/pages.xml')->assertOk()->assertSee(route('home'), false)
            ->assertDontSee($editor->publicUrl(), false);
    }

    public function test_advertiser_text_cannot_hide_formatting_behind_a_numbered_list(): void
    {
        $renderer = app(\App\Services\Content\ContentRenderer::class);
        $render = fn (string $text): string => $renderer->render(\App\Http\Controllers\Admin\SponsoredRequestController::escapeMarkdown($text), true);

        foreach (["1. # Big heading", "2) > quoted", "1. - nested", "1. + nested", "1. 1. # deep", "3. 2) > deeper", "1. Item\n   - nested below"] as $input) {
            $html = $render($input);
            $this->assertDoesNotMatchRegularExpression('#<(h[1-6]|blockquote|ul)[ >]#', $html, "no heading, quote or bullet list from: {$input}");
        }
        // Ordinary prose keeps its punctuation untouched, and a plain numbered list still works.
        $this->assertSame("A well-known plan, 2-3 years.", \App\Http\Controllers\Admin\SponsoredRequestController::escapeMarkdown('A well-known plan, 2-3 years.'));
        $this->assertStringContainsString('<ol>', $render("1. First\n2. Second"));
    }

    public function test_an_advertisers_staged_image_never_shadows_the_newsroom_library(): void
    {
        $advertiser = $this->advertiser();
        $member = $this->member($advertiser);
        $this->signIn($member)->post('/advertiser/campaigns', $this->booking())->assertSessionHasNoErrors();
        $campaign = AdCampaign::query()->latest('id')->firstOrFail();

        $image = UploadedFile::fake()->image('artwork.png', 600, 500);
        $bytes = (string) file_get_contents($image->getRealPath());
        $this->upload($member, $campaign->id, ['file' => $image])->assertSessionHasNoErrors();
        $staged = $campaign->creatives()->firstOrFail()->media;
        $this->assertSame(Media::STAGING, $staged->status);

        $ingestor = app(\App\Services\Media\MediaIngestor::class);
        $copy = UploadedFile::fake()->createWithContent('photo.png', $bytes);
        $this->assertNull($ingestor->existingCopy($copy), 'the newsroom lookup (used for article covers) never finds an advertiser\'s upload');

        $journalist = $this->staff(Role::Editor);
        $media = $ingestor->ingest(UploadedFile::fake()->createWithContent('photo.png', $bytes), $journalist, ['alt' => 'Newsroom copy']);
        $this->assertNotSame($staged->id, $media->id, 'a journalist gets a copy of their own, not "already in the library"');
        $this->assertSame($journalist->id, (int) $media->uploaded_by);
        $this->assertSame(Media::STAGING, $staged->fresh()->status, 'the advertiser\'s copy is untouched');
    }

    public function test_removed_portal_access_can_be_given_back(): void
    {
        $advertiser = $this->advertiser();
        $member = $this->member($advertiser);
        $manager = $this->staff(Role::CommercialManager);
        $this->signIn($manager)->post("/admin/ads/advertisers/{$advertiser->id}/members/{$member->id}/remove")->assertSessionHasNoErrors();
        $this->assertFalse($member->fresh()->is_active);
        $this->signIn($manager)->get('/admin/ads')->assertSee('Give access back');

        $this->signIn($this->staff(Role::Editor))->post("/admin/ads/advertisers/{$advertiser->id}/members/{$member->id}/restore")->assertForbidden();
        $this->signIn($manager)->post("/admin/ads/advertisers/{$advertiser->id}/members/{$member->id}/restore")->assertSessionHasNoErrors();
        $this->assertTrue($member->fresh()->is_active);
        $this->signIn($member->fresh())->get('/advertiser')->assertOk();

        $other = $this->advertiser('Other Co');
        $this->signIn($manager)->post("/admin/ads/advertisers/{$other->id}/members/{$member->id}/restore")->assertNotFound();
    }

    public function test_advertising_reviewers_see_a_private_preview_of_staged_portal_artwork(): void
    {
        $advertiser = $this->advertiser();
        $member = $this->member($advertiser);
        $this->signIn($member)->post('/advertiser/campaigns', $this->booking())->assertSessionHasNoErrors();
        $campaign = AdCampaign::query()->latest('id')->firstOrFail();
        $this->upload($member, $campaign->id)->assertSessionHasNoErrors();
        $creative = $campaign->creatives()->firstOrFail();
        $this->assertSame(Media::STAGING, $creative->media->status);

        $preview = "/admin/ads/creatives/{$creative->id}/preview";
        $this->app['auth']->forgetGuards();
        $this->get($preview)->assertRedirect();
        $commercial = $this->staff(Role::CommercialManager);
        $this->signIn($commercial)->get("/admin/ads/campaigns/{$campaign->id}")->assertOk()->assertSee($preview);
        $response = $this->signIn($commercial)->get($preview)->assertOk();
        $this->assertStringStartsWith('image/', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $this->signIn($this->staff(Role::Editor))->get($preview)->assertForbidden();
        $this->signIn($member)->get($preview)->assertForbidden();
    }

    public function test_an_advert_whose_image_was_deleted_on_rejection_cannot_be_approved(): void
    {
        $advertiser = $this->advertiser();
        $member = $this->member($advertiser);
        $this->signIn($member)->post('/advertiser/campaigns', $this->booking())->assertSessionHasNoErrors();
        $campaign = AdCampaign::query()->latest('id')->firstOrFail();
        $this->upload($member, $campaign->id)->assertSessionHasNoErrors();
        $creative = $campaign->creatives()->firstOrFail();

        $approver = $this->staff(Role::Owner);
        $this->signIn($approver)->post("/admin/ads/creatives/{$creative->id}/reject", ['reason' => 'Misleading claim'])->assertSessionHasNoErrors();
        $this->assertSame(Media::REJECTED, $creative->media->fresh()->status);

        $this->signIn($approver)->get("/admin/ads/campaigns/{$campaign->id}")->assertOk()->assertDontSee('Approve advert');
        $this->signIn($approver)->post("/admin/ads/creatives/{$creative->id}/approve")->assertSessionHasErrors('creative');
        $this->assertSame('rejected', $creative->fresh()->status);
    }

    // ------------------------------------------------------------------ providers stay off

    public function test_payment_providers_and_ad_networks_are_prepared_but_switched_off(): void
    {
        $this->assertSame(['paystack', 'flutterwave', 'stripe'], array_map(fn ($p) => $p->key(), Payments::all()));
        $this->assertNull(Payments::active());
        config(['advertising.payments.provider' => 'paystack']);
        $this->assertNull(Payments::active(), 'choosing a provider in settings is not enough: it must be switched on in code with keys');

        $invoice = AdInvoice::create(['number' => 'NM-2026-0010', 'advertiser_id' => $this->advertiser()->id, 'description' => 'x', 'amount_kobo' => 1]);
        foreach (Payments::all() as $provider) {
            $this->assertFalse($provider->isActive());
            try {
                $provider->checkoutUrl($invoice);
                $this->fail($provider->label().' must refuse while switched off');
            } catch (ProviderNotActive) {
                $this->addToAssertionCount(1);
            }
        }

        config(['advertising.networks.enabled' => ['adsense', 'google_ad_manager']]);
        foreach (AdNetworks::all() as $network) {
            $this->assertTrue($network->requiresConsent());
            $this->assertFalse($network->isActive());
        }
        $this->assertSame([], AdNetworks::forReader(true));
        $this->assertSame([], AdNetworks::forReader(false));
        $this->published($this->staff(Role::Editor), null, ['slug' => 'no-network-code']);
        $this->get('/news/no-network-code')->assertOk()->assertDontSee('googlesyndication')->assertDontSee('doubleclick');
    }

    public function test_advert_creatives_from_the_portal_are_not_offered_by_the_staff_screen_as_approved_images(): void
    {
        $advertiser = $this->advertiser();
        $member = $this->member($advertiser);
        $this->signIn($member)->post('/advertiser/campaigns', $this->booking())->assertSessionHasNoErrors();
        $campaign = AdCampaign::query()->latest('id')->firstOrFail();
        $this->upload($member, $campaign->id)->assertSessionHasNoErrors();
        $this->assertSame(0, Media::query()->where('status', Media::APPROVED)->count());
        $this->assertSame(1, AdCreative::query()->where('status', 'pending')->count());
    }
}
