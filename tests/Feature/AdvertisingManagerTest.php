<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AdCampaign;
use App\Models\AdCreative;
use App\Models\AdInvoice;
use App\Models\Advertiser;
use App\Models\Media;
use App\Services\Ads\AdServer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Advertising manager: booking, approval, contextual serving, caps, viewable impressions, clicks, invoices. */
class AdvertisingManagerTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36';

    private function image(int $width, int $height): Media
    {
        $id = Str::random(8);

        return Media::create([
            'uuid' => (string) Str::uuid(), 'status' => 'approved', 'original_name' => 'ad.jpg', 'mime' => 'image/jpeg', 'size' => 1,
            'width' => $width, 'height' => $height, 'sha256' => hash('sha256', $id), 'alt' => 'Bank advert', 'credit' => 'Advertiser', 'license' => 'Supplied',
            'scan_status' => 'clean', 'uploaded_by' => $this->staff(Role::Owner)->id,
            'variants' => [['format' => 'jpeg', 'width' => $width, 'height' => $height, 'path' => "media/{$id}/{$width}.jpg"]],
        ]);
    }

    /** An approved, running campaign with one approved 300×250 advert, booked through the screens. */
    private function runningCampaign(array $booking = []): AdCampaign
    {
        $commercial = $this->staff(Role::CommercialManager);
        $this->signIn($commercial)->post('/admin/ads/advertisers', ['name' => 'Example Bank'])->assertSessionHasNoErrors();
        $advertiser = Advertiser::query()->latest('id')->firstOrFail();
        $this->signIn($commercial)->post('/admin/ads/campaigns', $booking + ['advertiser_id' => $advertiser->id, 'name' => 'December offer',
            'pricing' => 'cpm', 'rate_naira' => 2500, 'weight' => 1])->assertSessionHasNoErrors();
        $campaign = AdCampaign::query()->latest('id')->firstOrFail();
        $this->signIn($commercial)->post("/admin/ads/campaigns/{$campaign->id}/creatives", ['name' => 'Rectangle', 'size' => '300x250',
            'media_id' => $this->image(600, 500)->id, 'click_url' => 'https://bank.example/offer'])->assertSessionHasNoErrors();
        $creative = AdCreative::query()->latest('id')->firstOrFail();
        $this->signIn($commercial)->post("/admin/ads/campaigns/{$campaign->id}/submit")->assertSessionHasNoErrors();
        // Approval by a second person (independent approval is on by default).
        $approver = $this->staff(Role::Owner);
        $this->signIn($approver)->post("/admin/ads/creatives/{$creative->id}/approve")->assertSessionHasNoErrors();
        $this->signIn($approver)->post("/admin/ads/campaigns/{$campaign->id}/approve")->assertSessionHasNoErrors();

        return $campaign->fresh();
    }

    private function adBeacon(int $creativeId, string $slot, string $page, ?string $token = null): TestResponse
    {
        return $this->call('POST', '/hit', [], [], [], ['REMOTE_ADDR' => '102.89.1.10', 'CONTENT_TYPE' => 'application/json', 'HTTP_USER_AGENT' => self::PHONE,
            'HTTP_SEC_FETCH_SITE' => 'same-origin'], json_encode(['t' => 'ad', 'p' => $page, 'c' => $creativeId, 's' => $slot, 'k' => $token ?? AdServer::token($creativeId, $slot)]));
    }

    public function test_a_booked_and_approved_campaign_appears_next_to_stories(): void
    {
        $campaign = $this->runningCampaign();
        $story = $this->published($this->staff(Role::Editor), null, ['slug' => 'budget-passes']);

        $this->assertSame('approved', $campaign->status);
        $this->get('/news/budget-passes')->assertOk()->assertSee('Advertisement · Example Bank')->assertSee('data-ad=', false)->assertSee('rel="sponsored noopener"', false);
        $this->assertNotNull($story);
    }

    public function test_wrong_image_shape_and_unapproved_steps_are_refused(): void
    {
        $commercial = $this->staff(Role::CommercialManager);
        $advertiser = Advertiser::create(['name' => 'Shop']);
        $this->signIn($commercial)->post('/admin/ads/campaigns', ['advertiser_id' => $advertiser->id, 'name' => 'C', 'pricing' => 'flat', 'rate_naira' => 100000, 'weight' => 1]);
        $campaign = AdCampaign::query()->firstOrFail();

        $this->signIn($commercial)->post("/admin/ads/campaigns/{$campaign->id}/submit")->assertSessionHasErrors('campaign');
        $this->signIn($commercial)->post("/admin/ads/campaigns/{$campaign->id}/creatives", ['name' => 'Wide', 'size' => '300x250', 'media_id' => $this->image(1600, 900)->id,
            'click_url' => 'https://shop.example'])->assertSessionHasErrors('media_id');
        $this->signIn($commercial)->post("/admin/ads/campaigns/{$campaign->id}/creatives", ['name' => 'Insecure', 'size' => '728x90', 'media_id' => $this->image(1456, 180)->id,
            'click_url' => 'http://shop.example'])->assertSessionHasErrors('click_url');
        $this->signIn($commercial)->post("/admin/ads/campaigns/{$campaign->id}/approve")->assertSessionHasErrors('campaign');
        $this->get('/')->assertOk()->assertDontSee('Advertisement · Shop');
    }

    public function test_independent_approval_requires_a_second_person(): void
    {
        config(['newsroom.independent_approval' => true]);
        $commercial = $this->staff(Role::CommercialManager);
        $advertiser = Advertiser::create(['name' => 'Shop']);
        $this->signIn($commercial)->post('/admin/ads/campaigns', ['advertiser_id' => $advertiser->id, 'name' => 'C', 'pricing' => 'cpm', 'rate_naira' => 1000, 'weight' => 1]);
        $campaign = AdCampaign::query()->firstOrFail();
        $this->signIn($commercial)->post("/admin/ads/campaigns/{$campaign->id}/creatives", ['name' => 'R', 'size' => '300x250', 'media_id' => $this->image(300, 250)->id, 'click_url' => 'https://shop.example']);
        $creative = AdCreative::query()->firstOrFail();

        $this->signIn($commercial)->post("/admin/ads/creatives/{$creative->id}/approve")->assertSessionHasErrors('creative');
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->post("/admin/ads/creatives/{$creative->id}/approve")->assertSessionHasNoErrors();

        // Whoever last changed the terms cannot approve them either.
        $this->signIn($commercial)->post("/admin/ads/campaigns/{$campaign->id}/submit")->assertSessionHasNoErrors();
        $this->signIn($owner)->put("/admin/ads/campaigns/{$campaign->id}", ['advertiser_id' => $advertiser->id, 'name' => 'C', 'pricing' => 'cpm', 'rate_naira' => 5, 'weight' => 1])->assertSessionHasNoErrors();
        $this->signIn($owner)->post("/admin/ads/campaigns/{$campaign->id}/approve")->assertSessionHasErrors('campaign');
        $this->signIn($commercial)->post("/admin/ads/campaigns/{$campaign->id}/approve")->assertSessionHasErrors('campaign');
        // Someone else touching only the notes does not make the terms' author eligible.
        $this->signIn($commercial)->put("/admin/ads/campaigns/{$campaign->id}", ['advertiser_id' => $advertiser->id, 'name' => 'C', 'pricing' => 'cpm', 'rate_naira' => 5, 'weight' => 1, 'notes' => 'PO 123'])->assertSessionHasNoErrors();
        $this->signIn($owner)->post("/admin/ads/campaigns/{$campaign->id}/approve")->assertSessionHasErrors('campaign');
        $this->signIn($this->staff(Role::Administrator))->post("/admin/ads/campaigns/{$campaign->id}/approve")->assertSessionHasNoErrors();

        // Changing the price of an approved campaign sends it back for approval.
        $this->signIn($commercial)->put("/admin/ads/campaigns/{$campaign->id}", ['advertiser_id' => $advertiser->id, 'name' => 'C', 'pricing' => 'cpm', 'rate_naira' => 1, 'weight' => 1])->assertSessionHasNoErrors();
        $this->assertSame('pending', $campaign->fresh()->status);
    }

    public function test_targeting_by_section_only_shows_where_booked(): void
    {
        $business = $this->category('business');
        $this->runningCampaign(['section_ids' => [$business->id]]);
        $editor = $this->staff(Role::Editor);
        $this->published($editor, $this->category('politics'), ['slug' => 'politics-story']);
        $this->published($editor, $business, ['slug' => 'business-story']);

        $this->get('/news/politics-story')->assertOk()->assertDontSee('Advertisement · Example Bank');
        $this->get('/news/business-story')->assertOk()->assertSee('Advertisement · Example Bank');
    }

    public function test_viewable_impressions_and_clicks_are_counted_and_signed(): void
    {
        $campaign = $this->runningCampaign();
        $creative = $campaign->creatives()->firstOrFail();
        $this->published($this->staff(Role::Editor), null, ['slug' => 'budget-passes']);

        $this->adBeacon($creative->id, 'article-inline', '/news/budget-passes')->assertNoContent();
        $this->adBeacon($creative->id, 'article-inline', '/news/budget-passes', str_repeat('0', 32))->assertNoContent();
        $this->assertSame(1, (int) DB::table('ad_stats_daily')->sum('impressions'));

        $token = AdServer::token($creative->id, 'article-inline');
        // A click from a network that never had the advert on screen is forwarded but not billed.
        $this->withServerVariables(['REMOTE_ADDR' => '41.58.9.9'])->withHeaders(['User-Agent' => self::PHONE])
            ->get("/ad/{$creative->id}/article-inline/{$token}")->assertRedirect('https://bank.example/offer');
        $this->assertSame(0, (int) DB::table('ad_stats_daily')->sum('clicks'), 'a click without a viewable impression is not billed');
        $this->withServerVariables(['REMOTE_ADDR' => '102.89.1.10']);
        $this->withHeaders(['User-Agent' => self::PHONE])->get("/ad/{$creative->id}/article-inline/{$token}")->assertRedirect('https://bank.example/offer');
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (iPhone) Safari/604.1'])->get("/ad/{$creative->id}/article-inline/{$token}")->assertRedirect('https://bank.example/offer');
        $this->withHeaders(['User-Agent' => 'Googlebot/2.1'])->get("/ad/{$creative->id}/article-inline/{$token}")->assertRedirect('https://bank.example/offer');
        $this->get("/ad/{$creative->id}/article-inline/".str_repeat('a', 32))->assertNotFound();
        $this->assertSame(1, (int) DB::table('ad_stats_daily')->sum('clicks'), 'repeat clicks by the same reader and robots are not counted');

        // Tokens expire: one from three days ago is refused.
        $old = AdServer::token($creative->id, 'article-inline', now()->subDays(3)->toDateString());
        $this->get("/ad/{$creative->id}/article-inline/{$old}")->assertNotFound();
        $this->adBeacon($creative->id, 'article-inline', '/news/budget-passes', $old);
        $this->assertSame(1, (int) DB::table('ad_stats_daily')->sum('impressions'));

        // A paused campaign's views are not counted.
        $campaign->forceFill(['status' => 'paused'])->save();
        $this->adBeacon($creative->id, 'article-inline', '/news/budget-passes');
        $this->assertSame(1, (int) DB::table('ad_stats_daily')->sum('impressions'));
        $campaign->forceFill(['status' => 'approved'])->save();

        $admin = $this->staff(Role::Owner);
        $this->signIn($admin)->get("/admin/ads/campaigns/{$campaign->id}")->assertOk()->assertSee('Viewable impressions')->assertSee('₦2.50');
        $csv = $this->signIn($admin)->get("/admin/ads/campaigns/{$campaign->id}/report.csv")->assertOk()->streamedContent();
        $this->assertStringContainsString('article-inline,1,1', $csv);
        config(['site.indexable' => true]);
        $this->get('/robots.txt')->assertSee('Disallow: /ad/');
    }

    public function test_caps_stop_delivery_and_the_house_ad_returns(): void
    {
        $campaign = $this->runningCampaign(['impression_cap' => 5, 'frequency_cap' => 2]);
        $creative = $campaign->creatives()->firstOrFail();
        $this->published($this->staff(Role::Editor), null, ['slug' => 'budget-passes']);

        // Frequency: after two views by the same reader today, this reader no longer gets it.
        $this->adBeacon($creative->id, 'article-inline', '/news/budget-passes');
        $this->adBeacon($creative->id, 'article-inline', '/news/budget-passes');
        app(\App\Services\ContentCache::class)->bump();
        $this->withServerVariables(['REMOTE_ADDR' => '102.89.1.10'])->withHeaders(['User-Agent' => self::PHONE])->get('/news/budget-passes')->assertDontSee('Advertisement · Example Bank');
        $this->withServerVariables(['REMOTE_ADDR' => '41.58.2.2'])->withHeaders(['User-Agent' => self::PHONE])->get('/news/budget-passes')->assertSee('Advertisement · Example Bank');

        // Total cap reached: nobody gets it.
        DB::table('ad_stats_daily')->update(['impressions' => 5]);
        app(\App\Services\ContentCache::class)->bump();
        $this->withServerVariables(['REMOTE_ADDR' => '41.58.2.2'])->get('/news/budget-passes')->assertDontSee('Advertisement · Example Bank');
    }

    public function test_a_page_whose_advert_depends_on_the_reader_is_never_kept_for_other_readers(): void
    {
        config(['site.page_cache' => true]); // switched on (CacheAnonymousPages; off by default)
        $campaign = $this->runningCampaign(['frequency_cap' => 2]);
        $creative = $campaign->creatives()->firstOrFail();
        $this->published($this->staff(Role::Editor), null, ['slug' => 'budget-passes']);
        $this->adBeacon($creative->id, 'article-inline', '/news/budget-passes');
        $this->adBeacon($creative->id, 'article-inline', '/news/budget-passes');
        app(\App\Services\ContentCache::class)->bump();
        \Illuminate\Support\Facades\Auth::logout(); // readers who are not signed in: the pages the cache keeps

        // Another reader, still under the cap, gets the advert; that page is not stored ...
        $this->flushSession();
        $other = $this->withServerVariables(['REMOTE_ADDR' => '41.58.2.2'])->withHeaders(['User-Agent' => self::PHONE])->get('/news/budget-passes');
        $other->assertSee('Advertisement · Example Bank');
        $this->assertSame('bypass', $other->headers->get('X-Page-Cache'), 'built for this reader, not kept');
        // ... so the reader who has reached the cap never gets it from a ready-made copy.
        $this->flushSession();
        $capped = $this->withServerVariables(['REMOTE_ADDR' => '102.89.1.10'])->withHeaders(['User-Agent' => self::PHONE])->get('/news/budget-passes');
        $capped->assertDontSee('Advertisement · Example Bank');
        $this->assertNotSame('hit', $capped->headers->get('X-Page-Cache'));
    }

    public function test_an_ipv6_network_counts_as_one_address(): void
    {
        $a = \Illuminate\Http\Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '2001:db8:1:2::1']);
        $b = \Illuminate\Http\Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '2001:db8:1:2:ffff::9']);
        $c = \Illuminate\Http\Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '2001:db8:1:3::1']);
        $this->assertSame(\App\Services\Analytics\VisitorId::forAddress($a), \App\Services\Analytics\VisitorId::forAddress($b));
        $this->assertNotSame(\App\Services\Analytics\VisitorId::forAddress($a), \App\Services\Analytics\VisitorId::forAddress($c));

        // IPv4 in IPv6 form and NAT64 addresses keep their own IPv4 identity.
        $v = \App\Services\Analytics\VisitorId::class;
        $this->assertSame('102.89.1.10', $v::network('::ffff:102.89.1.10'));
        $this->assertSame('102.89.1.10', $v::network('64:ff9b::102.89.1.10'));
        $this->assertNotSame($v::network('::ffff:102.89.1.10'), $v::network('::ffff:102.89.1.11'));
        $this->assertSame('102.89.1.10', $v::network('102.89.1.10'));
    }

    public function test_invoices_are_numbered_issued_and_paid_with_a_reference(): void
    {
        $finance = $this->staff(Role::FinanceManager);
        $advertiser = Advertiser::create(['name' => 'Example Bank', 'billing_address' => '1 Marina, Lagos']);

        $this->signIn($finance)->post('/admin/ads/invoices', ['advertiser_id' => $advertiser->id, 'description' => 'Leaderboard, December', 'amount_naira' => 500000, 'vat_percent' => 7.5])->assertSessionHasNoErrors();
        $this->signIn($finance)->post('/admin/ads/invoices', ['advertiser_id' => $advertiser->id, 'description' => 'Second', 'amount_naira' => 1000])->assertSessionHasNoErrors();
        $invoices = AdInvoice::query()->orderBy('id')->get();
        $this->assertSame(['NM-'.now()->format('Y').'-0001', 'NM-'.now()->format('Y').'-0002'], $invoices->pluck('number')->all());
        $first = $invoices->first();
        $this->assertSame(50000000, $first->amount_kobo);
        $this->assertSame(53750000, $first->totalKobo());

        $this->signIn($finance)->post("/admin/ads/invoices/{$first->id}/paid", ['payment_reference' => 'X'])->assertSessionHasErrors('invoice');
        $this->signIn($finance)->post("/admin/ads/invoices/{$first->id}/issue")->assertSessionHasNoErrors();
        $this->signIn($finance)->post("/admin/ads/invoices/{$first->id}/paid", [])->assertSessionHasErrors('payment_reference');
        $this->signIn($finance)->post("/admin/ads/invoices/{$first->id}/paid", ['payment_reference' => 'GTB-12345'])->assertSessionHasNoErrors();
        $this->signIn($finance)->get("/admin/ads/invoices/{$first->id}")->assertOk()->assertSee('₦537,500.00')->assertSee('GTB-12345')->assertSee('1 Marina, Lagos');

        $this->signIn($finance)->get('/admin/ads')->assertForbidden();
        $this->signIn($this->staff(Role::Editor))->get('/admin/ads/invoices')->assertForbidden();
    }
}
