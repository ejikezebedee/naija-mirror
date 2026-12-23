<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Correction;
use App\Models\Enquiry;
use App\Models\NewsletterSubscriber;
use App\Models\Setting;
use App\Models\SettingRevision;
use App\Support\PublisherPages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

class FooterPagesTest extends TestCase
{
    use RefreshDatabase;

    private const FOOTER = [
        'About' => '/about',
        'Editorial policy' => '/editorial-policy',
        'Corrections' => '/corrections',
        'Contact' => '/contact',
        'Privacy' => '/privacy',
        'Political database' => '/politics/data',
        'RSS' => '/feed.xml',
        'Cookie settings' => '/cookies',
    ];

    public function test_footer_lists_all_eight_destinations_in_order_and_each_one_works(): void
    {
        $html = $this->get('/')->assertOk()->getContent();
        preg_match('~<nav aria-label="Footer">(.*?)</nav>~s', $html, $footer);
        $this->assertNotEmpty($footer, 'footer navigation present');
        preg_match_all('~<a href="([^"]+)">([^<]+)</a>~', $footer[1], $links, PREG_SET_ORDER);

        $found = [];
        foreach ($links as [, $href, $label]) {
            $found[html_entity_decode($label)] = parse_url($href, PHP_URL_PATH);
        }
        $this->assertSame(self::FOOTER, $found);

        foreach (self::FOOTER as $path) {
            $this->get($path)->assertOk();
        }
    }

    public function test_standard_texts_are_installed_and_rendered_with_a_last_updated_date(): void
    {
        $this->get('/about')->assertOk()->assertSee('Our mission')->assertSee('Reflecting Reality. Informing Society.')->assertSee('Last updated');
        $this->get('/editorial-policy')->assertOk()->assertSee('Technology and AI-assisted journalism')->assertSee('An AI tool is not an independent source of factual verification.');
        $this->get('/corrections')->assertOk()->assertSee('Material corrections')->assertSee('Report an error or request a reply')
            ->assertSee(route('contact', ['category' => 'corrections']), false);
        $this->get('/privacy')->assertOk()->assertSee('Information we process and why')->assertSee('Embedded videos')
            ->assertSee('full legal name and postal address will be added here')
            ->assertDontSee('[verified', false);
    }

    public function test_installing_defaults_never_replaces_existing_text_and_undo_keeps_edits(): void
    {
        Setting::put('page.about', 'Our own about text.');
        Setting::query()->whereKey('page.editorial_policy')->delete();

        $filled = PublisherPages::installDefaults();

        $this->assertSame(['page.editorial_policy'], $filled);
        $this->assertSame('Our own about text.', Setting::get('page.about'));
        $this->assertSame(PublisherPages::default('page.editorial_policy'), Setting::get('page.editorial_policy'));

        PublisherPages::removeUnchangedDefaults();
        $this->assertSame('Our own about text.', Setting::get('page.about'), 'edited text survives a rollback');
        $this->assertNull(Setting::get('page.editorial_policy'), 'unchanged standard text is removed on rollback');
    }

    public function test_privacy_notice_shows_the_publisher_and_privacy_contact_once_configured(): void
    {
        Setting::put('publisher.legal_name', 'Example Media Ltd');
        Setting::put('publisher.address', "1 Example Street\nLagos");
        Setting::put('contact.privacy_email', 'privacy@example.org');

        $this->get('/privacy')->assertOk()->assertSee('Example Media Ltd')->assertSee('1 Example Street')
            ->assertSee('mailto:privacy@example.org', false)->assertDontSee('will be added here');
        $this->get('/contact')->assertSee('privacy@example.org');
    }

    public function test_every_policy_edit_keeps_the_previous_version_and_only_administrators_see_history(): void
    {
        $owner = $this->staff(Role::Owner);
        $original = Setting::get('page.about');

        $this->signIn($owner)->put('/admin/settings', ['page__about' => 'Revised about text.'])->assertRedirect();

        $this->assertSame('Revised about text.', Setting::get('page.about'));
        $revision = SettingRevision::query()->where('key', 'page.about')->sole();
        $this->assertSame($original, $revision->value);
        $this->assertSame($owner->id, $revision->user_id);
        $this->assertTrue(AuditLog::query()->where('event', 'settings.updated')->exists());

        $this->get('/admin/settings')->assertOk()->assertSee('History (1 earlier version)');
        $this->get('/admin/settings/history/page.about')->assertOk()->assertSee('Our mission');
        $this->get('/admin/settings/history/page.unknown')->assertNotFound();

        $this->signIn($this->staff(Role::Editor))->get('/admin/settings/history/page.about')->assertForbidden();
    }

    public function test_saving_unchanged_texts_with_browser_line_breaks_records_no_false_revision(): void
    {
        $owner = $this->staff(Role::Owner);
        $form = [];
        foreach (array_keys(\App\Http\Controllers\Admin\SettingsController::FIELDS) as $key) {
            $value = Setting::get($key);
            // Browsers submit textarea line breaks as CRLF.
            $form[str_replace('.', '__', $key)] = is_string($value) ? str_replace("\n", "\r\n", $value) : $value;
        }
        $form['contact__phone'] = '+234 1 000 0000';

        $this->signIn($owner)->put('/admin/settings', $form)->assertRedirect();

        $this->assertSame('+234 1 000 0000', Setting::get('contact.phone'));
        $this->assertSame(0, SettingRevision::query()->where('key', 'like', 'page.%')->count(), 'policy texts were not changed');
        $this->assertNull(Setting::lastChange('page.about')->updated_by, 'still attributed to the installed standard text');
    }

    public function test_contact_form_stores_the_enquiry_and_shows_a_reference(): void
    {
        $this->get('/contact?category=corrections')->assertOk()->assertSee('<option value="corrections" selected', false);
        $this->get('/contact?category=bogus')->assertOk()->assertSee('<option value="" selected>', false);

        $response = $this->post('/contact', [
            'category' => 'corrections',
            'name' => 'A Reader',
            'email' => 'Reader@Example.org',
            'subject' => "Wrong date\r\nBcc: someone@example.org",
            'message' => 'The article gives the wrong year for the election.',
            'article_url' => 'https://thenaijamirror.com/article/example',
        ]);

        $enquiry = Enquiry::query()->sole();
        $response->assertRedirect('/contact')->assertSessionHas('enquiry_sent', $enquiry->reference);
        $this->assertMatchesRegularExpression('/^NM-[A-Z2-9]{8}$/', $enquiry->reference);
        $this->assertSame('reader@example.org', $enquiry->email);
        $this->assertStringNotContainsString("\n", $enquiry->subject, 'subjects are single-line');
        $this->assertSame('new', $enquiry->status);
        $this->assertNotNull($enquiry->fingerprint);
        $this->assertStringNotContainsString('127.0.0.1', (string) $enquiry->fingerprint);

        $this->get('/contact')->assertSee($enquiry->reference);
    }

    public function test_contact_form_validation_and_honeypot(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->post('/contact', ['category' => 'privacy', 'subject' => 'Delete my data', 'message' => 'Please delete my newsletter address.'])
            ->assertSessionHasErrors('email', null, 'contact');
        $this->post('/contact', ['category' => 'nonsense', 'subject' => 'Hello', 'message' => 'A message long enough.'])
            ->assertSessionHasErrors('category', null, 'contact');
        $this->post('/contact', ['category' => 'news_tip', 'subject' => 'Tip', 'message' => 'Anonymous tip with enough words.', 'article_url' => 'javascript:alert(1)'])
            ->assertSessionHasErrors('article_url', null, 'contact');
        $this->assertSame(0, Enquiry::query()->count());

        $this->post('/contact', ['category' => 'general', 'subject' => 'Bot', 'message' => 'Buy things now please.', 'website' => 'spam'])
            ->assertRedirect('/contact')->assertSessionHas('enquiry_sent');
        $this->assertSame(0, Enquiry::query()->count(), 'honeypot submissions are not stored');
    }

    public function test_new_enquiry_alert_is_queued_without_private_content(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $form = ['category' => 'privacy', 'name' => 'Private Person', 'email' => 'person@example.org',
            'subject' => 'Delete my data please', 'message' => 'My secret details are here.'];

        // No alert address configured: nothing is sent.
        $this->post('/contact', $form)->assertRedirect('/contact');
        \Illuminate\Support\Facades\Mail::assertNothingQueued();

        Setting::put('notifications.enquiries_email', 'newsroom@example.org');
        $this->post('/contact', $form)->assertRedirect('/contact');
        $enquiry = Enquiry::query()->latest('id')->first();

        \Illuminate\Support\Facades\Mail::assertQueued(\App\Mail\NewEnquiryAlert::class, function ($mail) use ($enquiry) {
            $this->assertTrue($mail->hasTo('newsroom@example.org'));
            $text = $mail->render();
            $this->assertStringContainsString($enquiry->reference, $text);
            $this->assertStringContainsString(route('admin.enquiries.show', $enquiry), $text);
            foreach (['Private Person', 'person@example.org', 'Delete my data', 'secret details'] as $private) {
                $this->assertStringNotContainsString($private, $text.$mail->envelope()->subject);
            }

            return true;
        });

        // Bots caught by the honeypot never trigger an alert.
        \Illuminate\Support\Facades\Mail::fake();
        $this->post('/contact', $form + ['website' => 'spam']);
        \Illuminate\Support\Facades\Mail::assertNothingQueued();
    }

    public function test_contact_form_is_rate_limited(): void
    {
        $statuses = [];
        for ($i = 0; $i < 4; $i++) {
            $statuses[] = $this->post('/contact', ['category' => 'news_tip', 'subject' => 'Tip '.$i, 'message' => 'An anonymous tip, no reply needed.'])->getStatusCode();
        }
        $this->assertSame(429, end($statuses));
    }

    public function test_newsroom_inbox_permissions_escaping_and_handling(): void
    {
        $enquiry = Enquiry::query()->create([
            'reference' => Enquiry::newReference(), 'category' => 'news_tip', 'subject' => '<b>Tip</b>',
            'message' => '<script>alert(1)</script> details', 'article_url' => 'https://evil.example/phish', 'status' => 'new',
        ]);

        $this->signIn($this->staff(Role::Author))->get('/admin/enquiries')->assertForbidden();

        $editor = $this->staff(Role::Editor);
        $this->signIn($editor)->get('/admin/enquiries')->assertOk()->assertSee($enquiry->reference)->assertSee('1 new');
        $this->get('/admin/enquiries/'.$enquiry->id)->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;', false)
            ->assertDontSee('href="https://evil.example/phish"', false)->assertSee('external address, shown as text');

        $this->put('/admin/enquiries/'.$enquiry->id, ['status' => 'closed', 'internal_note' => 'Passed to the politics desk.'])->assertRedirect();
        $enquiry->refresh();
        $this->assertSame('closed', $enquiry->status);
        $this->assertNotNull($enquiry->closed_at);
        $this->assertSame($editor->id, $enquiry->handled_by);
        $this->assertTrue(AuditLog::query()->where('event', 'enquiry.updated')->exists());

        $this->put('/admin/enquiries/'.$enquiry->id, ['status' => 'in_progress'])->assertRedirect();
        $this->assertNull($enquiry->fresh()->closed_at, 'reopening clears the closing date');
    }

    public function test_enquiries_are_deleted_after_their_retention_period(): void
    {
        $make = fn (string $status, ?int $closedDaysAgo) => Enquiry::query()->create([
            'reference' => Enquiry::newReference(), 'category' => 'general', 'subject' => 'S', 'message' => 'M',
            'status' => $status, 'closed_at' => $closedDaysAgo === null ? null : now()->subDays($closedDaysAgo),
        ]);
        $oldClosed = $make('closed', 400);
        $recentClosed = $make('closed', 100);
        $oldSpam = $make('spam', 40);
        $recentSpam = $make('spam', 5);
        $open = $make('new', null);

        Artisan::call('enquiries:prune');

        $this->assertModelMissing($oldClosed);
        $this->assertModelMissing($oldSpam);
        $this->assertModelExists($recentClosed);
        $this->assertModelExists($recentSpam);
        $this->assertModelExists($open);
    }

    public function test_unconfirmed_newsletter_sign_ups_are_deleted_after_thirty_days(): void
    {
        $old = NewsletterSubscriber::query()->create(['email' => 'old@example.org', 'status' => 'pending', 'consent_text' => 'x']);
        $old->forceFill(['updated_at' => now()->subDays(31)])->saveQuietly();
        $fresh = NewsletterSubscriber::query()->create(['email' => 'fresh@example.org', 'status' => 'pending', 'consent_text' => 'x']);
        $confirmed = NewsletterSubscriber::query()->create(['email' => 'reader@example.org', 'status' => 'confirmed', 'consent_text' => 'x']);
        $confirmed->forceFill(['updated_at' => now()->subYear()])->saveQuietly();

        Artisan::call('newsletter:prune-pending');

        $this->assertModelMissing($old);
        $this->assertModelExists($fresh);
        $this->assertModelExists($confirmed);
    }

    public function test_cookie_settings_without_optional_technologies_shows_no_banner_or_switches(): void
    {
        config(['services.ga4_measurement_id' => null]);

        $this->get('/')->assertOk()->assertDontSee('data-consent', false)->assertDontSee('consent-config', false);
        $this->get('/cookies')->assertOk()
            ->assertSee('does not currently use any optional cookies')
            ->assertSee(config('session.cookie'))->assertSee('XSRF-TOKEN')->assertSee('mirror-theme')
            ->assertDontSee('data-consent-choice', false)->assertDontSee('_ga', false);
        // The offline page's store, under the name the service worker gives it now.
        $this->assertSame(1, preg_match("/^var VERSION = '(\w+)';$/m", (string) file_get_contents(public_path('sw.js')), $version));
        $this->get('/cookies')->assertSee('<code>mirror-offline-'.$version[1].'</code>', false);
        $this->get('/cookie-settings')->assertRedirect('/cookies');
    }

    public function test_cookie_settings_with_analytics_offers_equal_choices(): void
    {
        config(['services.ga4_measurement_id' => 'G-TEST123']);

        $this->get('/')->assertOk()->assertSee('data-consent', false)->assertSee(route('cookies'), false);
        $this->get('/cookies')->assertOk()
            ->assertSee('data-consent-choice="reject"', false)->assertSee('data-consent-choice="accept"', false)
            ->assertSee('mirror-consent-v1')->assertSee('_ga');
    }

    public function test_feed_aliases_conditional_requests_and_publication_rules(): void
    {
        config(['site.indexable' => true]);
        $editor = $this->staff();
        $live = $this->published($editor, null, ['slug' => 'live-story', 'content_updated_at' => now()->subHour()]);
        $this->article($editor, null, ['slug' => 'draft-story']);
        $this->published($editor, null, ['slug' => 'future-story', 'status' => 'scheduled', 'publish_at' => now()->addDay()]);
        $this->published($editor, null, ['slug' => 'embargoed-story', 'embargo_until' => now()->addDay()]);
        $this->published($editor, null, ['slug' => 'withdrawn-story', 'status' => 'archived']);

        $this->get('/rss.xml')->assertStatus(301)->assertRedirect('/feed.xml');

        $response = $this->get('/feed.xml')->assertOk();
        $xml = simplexml_load_string($response->getContent());
        $this->assertNotFalse($xml);
        $this->assertSame(config('site.feed_description'), (string) $xml->channel->description);
        $links = array_map('strval', $xml->xpath('//item/link'));
        $this->assertSame([$live->url()], $links);
        $etag = $response->headers->get('ETag');
        $this->assertNotNull($etag);
        $this->get('/feed.xml', ['If-None-Match' => $etag])->assertStatus(304);

        // Removing an item must change the validator, so readers do not keep a withdrawn article.
        $live->forceFill(['status' => 'archived'])->save();
        app(\App\Services\ContentCache::class)->bump();
        $this->get('/feed.xml', ['If-None-Match' => $etag])->assertOk()->assertDontSee('live-story');
        $this->get('/')->assertSee('type="application/rss+xml"', false);
    }

    public function test_political_database_alias_disclaimer_and_truthful_empty_state(): void
    {
        $this->get('/political-database')->assertStatus(301)->assertRedirect('/politics/data');
        $this->get('/politics/data')->assertOk()
            ->assertSee('not a voting recommendation')
            ->assertSee('No verified records are currently available. This database will be updated as records are reviewed.');
    }

    public function test_retraction_notice_is_shown_at_the_top_of_the_article(): void
    {
        $article = $this->published($this->staff(), null, ['slug' => 'retracted-story']);
        Correction::query()->create(['article_id' => $article->id, 'user_id' => $article->user_id, 'type' => 'retraction', 'note' => 'The documents were forged.', 'published_at' => now()]);

        $html = $this->get('/news/retracted-story')->assertOk()->assertSee('Retracted')->assertSee('The documents were forged.')->getContent();
        $this->assertLessThan(strpos($html, '<h1>'), strpos($html, 'Retracted'));
    }
}
