<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\BudgetLine;
use App\Models\CommunityReport;
use App\Models\PublicCommitment;
use App\Models\PublicProject;
use App\Support\Accountability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Government Accountability Centre: verified trackers, public pages, and moderated community reports. */
class AccountabilityCentreTest extends TestCase
{
    use RefreshDatabase;

    private function projectInput(array $extra = []): array
    {
        return $extra + ['title' => 'Ikot Ekpene–Aba road rehabilitation', 'sector' => 'roads', 'state' => 'Akwa Ibom', 'lga' => 'Ikot Ekpene',
            'agency' => 'Federal Ministry of Works', 'project_status' => 'stalled', 'budget_ngn' => 12500000000, 'released_ngn' => 4000000000,
            'spent_ngn' => 3100000000, 'expected_completion_on' => '2024-06-30', 'summary' => 'Work stopped in 2024.',
            'official_url' => 'https://works.gov.ng/projects/ikot-ekpene-aba', 'amount_source_url' => 'https://works.gov.ng/projects/ikot-ekpene-aba/award.pdf'];
    }

    /** A record saved directly (fillable fields + slug), live or draft. */
    private function record(string $class, array $attributes, string $slug, bool $live = true): \Illuminate\Database\Eloquent\Model
    {
        $record = new $class($attributes);
        $record->forceFill(['slug' => $slug, 'status' => $live ? 'published' : 'draft', 'verified_at' => $live ? now() : null, 'published_at' => $live ? now() : null])->save();

        return $record;
    }

    /** Create through the newsroom screens, verified by a second person, then published. */
    private function publishedProject(array $extra = []): PublicProject
    {
        $editor = $this->staff(Role::Editor);
        $checker = $this->staff(Role::FactChecker);
        $this->signIn($editor)->post('/admin/politics/projects', $this->projectInput($extra))->assertSessionHasNoErrors();
        $project = PublicProject::query()->latest('id')->firstOrFail();
        $this->signIn($checker)->post("/admin/politics/projects/{$project->id}/verify")->assertSessionHasNoErrors();
        $this->signIn($editor)->post("/admin/politics/projects/{$project->id}/publish")->assertSessionHasNoErrors();

        return $project->fresh();
    }

    public function test_a_project_is_public_only_after_independent_verification(): void
    {
        $editor = $this->staff(Role::Editor);
        $this->signIn($editor)->post('/admin/politics/projects', $this->projectInput())->assertSessionHasNoErrors();
        $project = PublicProject::query()->firstOrFail();
        $this->assertSame('draft', $project->status);
        $this->get('/accountability/projects/'.$project->slug)->assertNotFound();

        // The person who entered it cannot verify it, and it cannot be published unverified.
        $this->signIn($editor)->post("/admin/politics/projects/{$project->id}/publish")->assertSessionHasErrors('publish');
        $this->signIn($editor)->post("/admin/politics/projects/{$project->id}/verify")->assertSessionHasErrors('verify');

        $this->signIn($this->staff(Role::FactChecker))->post("/admin/politics/projects/{$project->id}/verify")->assertSessionHasNoErrors();
        $this->signIn($editor)->post("/admin/politics/projects/{$project->id}/publish")->assertSessionHasNoErrors();

        $this->get('/accountability/projects/'.$project->slug)->assertOk()
            ->assertSee('Ikot Ekpene–Aba road rehabilitation')->assertSee('Stalled')->assertSee('₦12.5bn')->assertSee('25% of budget')
            ->assertSee('Past the promised completion date')->assertSee('works.gov.ng');
    }

    public function test_an_update_shows_on_the_timeline_and_needs_verification_again(): void
    {
        $project = $this->publishedProject();
        $editor = $this->staff(Role::Editor);

        $this->signIn($editor)->post("/admin/politics/projects/{$project->id}/updates", [
            'happened_on' => now()->subDay()->toDateString(), 'title' => 'Reporters found the site abandoned', 'source_url' => 'https://example.org/photos',
        ])->assertSessionHasNoErrors();
        $this->assertNull($project->fresh()->verified_at);
        $this->get('/accountability/projects/'.$project->slug)->assertNotFound();

        $this->signIn($this->staff(Role::FactChecker))->post("/admin/politics/projects/{$project->id}/verify")->assertSessionHasNoErrors();
        $this->get('/accountability/projects/'.$project->slug)->assertOk()->assertSee('Reporters found the site abandoned')->assertSee('Timeline');

        $this->signIn($editor)->post("/admin/politics/projects/{$project->id}/updates", ['happened_on' => now()->addDay()->toDateString(), 'title' => 'Future'])
            ->assertSessionHasErrors('happened_on');

        // An update entered by mistake can be removed; the record then needs verifying again.
        $update = $project->updates()->firstOrFail();
        $this->signIn($editor)->delete("/admin/politics/projects/{$project->id}/updates/{$update->id}")->assertSessionHasNoErrors();
        $this->assertSame(0, $project->updates()->count());
        $this->assertNull($project->fresh()->verified_at);
        $this->signIn($this->staff(Role::Author))->delete("/admin/politics/projects/{$project->id}/updates/999")->assertForbidden();
    }

    public function test_hub_trackers_and_filters_show_only_live_records(): void
    {
        $this->publishedProject();
        $this->record(PublicProject::class, $this->projectInput(['title' => 'Draft clinic', 'sector' => 'health']), 'draft-clinic', live: false);

        $this->get('/accountability')->assertOk()->assertSee('Government Accountability Centre')->assertSee('Road infrastructure')->assertSee('Report a problem');
        $this->get('/accountability/projects?sector=roads')->assertOk()->assertSee('Road infrastructure')->assertSee('Ikot Ekpene–Aba road rehabilitation');
        $this->get('/accountability/projects')->assertOk()->assertDontSee('Draft clinic');
        $this->get('/accountability/projects?sector=nonsense')->assertSessionHasErrors('sector');
        $this->get('/sections/accountability')->assertRedirect('/accountability');
    }

    public function test_promise_and_budget_trackers(): void
    {
        $this->record(PublicCommitment::class, ['title' => 'Free maternal care in general hospitals', 'made_by' => 'Governor of Example State',
            'made_on' => '2023-06-01', 'sector' => 'health', 'state' => 'Lagos', 'commitment_status' => 'broken', 'quote' => 'Every mother will deliver for free.',
            'official_url' => 'https://example.gov.ng/speech'], 'free-maternal-care');
        foreach ([['Primary health centres', 'health', 2000000000, 500000000], ['Rural roads', 'roads', 1000000000, 900000000]] as [$title, $sector, $approved, $spent]) {
            $this->record(BudgetLine::class, ['title' => $title, 'fiscal_year' => 2025, 'state' => 'Lagos', 'sector' => $sector, 'approved_ngn' => $approved, 'spent_ngn' => $spent,
                'official_url' => 'https://example.gov.ng/budget-2025'], \Illuminate\Support\Str::slug($title));
        }

        $this->get('/accountability/promises')->assertOk()->assertSee('Free maternal care in general hospitals')->assertSee('Broken');
        $this->get('/accountability/promises/free-maternal-care')->assertOk()->assertSee('Every mother will deliver for free.')->assertSee('Where this was said');
        $this->get('/accountability/budgets?year=2025&state=Lagos')->assertOk()->assertSee('Primary health centres')->assertSee('₦2bn')->assertSee('25%')->assertSee('90%');
        $this->get('/accountability/evidence')->assertOk()->assertSee('example.gov.ng');
        $this->assertSame('₦12.5bn', Accountability::naira(12_500_000_000));
        $this->assertSame('₦75,000', Accountability::naira(75_000));
    }

    public function test_readers_can_send_a_report_that_is_never_published_automatically(): void
    {
        $project = $this->publishedProject();

        $this->post('/accountability/report', ['title' => 'Work stopped', 'state' => 'Akwa Ibom', 'description' => 'No workers on site since March; the bridge is unfinished.',
            'project_id' => $project->id, 'reporter_name' => 'Ada', 'contact' => '0803 000 0000', 'understood' => 1])
            ->assertRedirect('/accountability/report')->assertSessionHas('report');

        $report = CommunityReport::query()->firstOrFail();
        $this->assertSame('new', $report->status);
        $this->assertSame('0803 000 0000', $report->contact);
        $this->assertStringNotContainsString('0803', (string) DB::table('community_reports')->value('contact'), 'contact details are encrypted at rest');
        $this->get('/accountability/projects/'.$project->slug)->assertOk()->assertDontSee('No workers on site since March');

        $this->post('/accountability/report', ['title' => 'x', 'state' => 'Akwa Ibom', 'description' => 'short'])->assertSessionHasErrorsIn('report', ['description', 'understood']);
        $unverified = $this->record(PublicProject::class, $this->projectInput(['title' => 'Published but unverified']), 'unverified', live: false);
        $unverified->forceFill(['status' => 'published'])->save();
        $this->post('/accountability/report', ['title' => 'About it', 'state' => 'Lagos', 'description' => 'Linking a project that is not verified yet.', 'project_id' => $unverified->id, 'understood' => 1])
            ->assertSessionHasErrorsIn('report', ['project_id']);
        $this->post('/accountability/report', ['title' => 'Bot', 'state' => 'Lagos', 'description' => str_repeat('spam ', 10), 'understood' => 1, 'website' => 'http://spam'])->assertRedirect();
        $this->assertSame(1, CommunityReport::query()->count());
    }

    public function test_moderators_handle_reports_and_contacts_expire(): void
    {
        $report = CommunityReport::query()->create(['reference' => 'CR-TEST01', 'title' => 'Clinic closed', 'state' => 'Kano', 'description' => 'The clinic has been closed for two months.',
            'contact' => 'reader@example.org', 'status' => 'new']);
        $moderator = $this->staff(Role::Moderator);

        $this->signIn($moderator)->get('/admin/community-reports')->assertOk()->assertSee('CR-TEST01');
        $this->signIn($moderator)->get('/admin/community-reports/'.$report->id)->assertOk()->assertSee('reader@example.org');
        $this->signIn($moderator)->put('/admin/community-reports/'.$report->id, ['status' => 'checking', 'staff_note' => 'Called the LGA office.', 'forget_contact' => 1])->assertSessionHasNoErrors();
        $this->assertNull($report->fresh()->contact);
        $this->assertSame('checking', $report->fresh()->status);
        $this->signIn($this->staff(Role::Author))->get('/admin/community-reports')->assertForbidden();

        $old = CommunityReport::query()->create(['reference' => 'CR-OLD001', 'title' => 'Old', 'state' => 'Kano', 'description' => 'Old report text here.', 'contact' => 'x@example.org', 'status' => 'verified']);
        DB::table('community_reports')->where('id', $old->id)->update(['created_at' => now()->subDays(CommunityReport::CONTACT_RETENTION_DAYS + 1)]);
        $rejected = CommunityReport::query()->create(['reference' => 'CR-REJ001', 'title' => 'Rejected', 'state' => 'Kano', 'description' => 'Not confirmed text.', 'status' => 'rejected']);
        DB::table('community_reports')->where('id', $rejected->id)->update(['updated_at' => now()->subDays(CommunityReport::CLOSED_RETENTION_DAYS + 1)]);

        $this->artisan('accountability:prune-reports')->assertExitCode(0);
        $this->assertNull($old->fresh()->contact);
        $this->assertNull($rejected->fresh());
    }
    public function test_amounts_need_the_document_that_states_them_and_a_promise_needs_its_source(): void
    {
        $editor = $this->staff(Role::Editor);
        $this->signIn($editor)->post('/admin/politics/projects', $this->projectInput(['amount_source_url' => null]))
            ->assertSessionHasErrors('amount_source_url');
        $this->signIn($editor)->post('/admin/politics/projects', $this->projectInput(['promise_text' => 'Finished by December.']))
            ->assertSessionHasErrors('promise_source_url');
        $this->assertSame(0, PublicProject::query()->count());

        $project = $this->publishedProject(['promise_text' => 'The road will be finished by December.', 'promise_source_url' => 'https://example.gov.ng/budget-speech']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'politics.public project.created']);
        $this->get('/accountability/projects/'.$project->slug)->assertOk()
            ->assertSee('What was promised')->assertSee('The road will be finished by December.')->assertSee('https://example.gov.ng/budget-speech')
            ->assertSee('₦12.5bn')->assertSee('this official document')->assertSee('Responsible office')->assertSee('Latest documented update')
            ->assertSee($project->url());

        // A record whose amounts have no document (for example one entered before this rule) shows no figure.
        $legacy = $this->record(PublicProject::class, ['title' => 'Legacy clinic', 'sector' => 'health', 'state' => 'Imo', 'project_status' => 'ongoing', 'budget_ngn' => 900_000_000,
            'official_url' => 'https://example.gov.ng/clinic'], 'legacy-clinic');
        $this->get('/accountability/projects/legacy-clinic')->assertOk()->assertSee('Not verified')->assertDontSee('₦900m');
        $this->get('/accountability/projects?state=Imo')->assertOk()->assertSee($legacy->title)->assertSee('Not verified')->assertDontSee('₦900m');
    }

    public function test_the_tracker_table_is_accessible_and_shows_the_latest_documented_update(): void
    {
        $project = $this->publishedProject();
        $project->updates()->create(['happened_on' => '2026-11-02', 'title' => 'Ministry statement: work resumed', 'source_url' => 'https://works.gov.ng/news/1']);
        $project->updates()->create(['happened_on' => '2026-03-01', 'title' => 'Older site visit']);

        $page = $this->get('/accountability/projects')->assertOk()
            ->assertSee('<caption>', false)->assertSee('<th scope="row">', false)->assertSee('<th scope="col">Responsible office</th>', false)
            ->assertSee('<th scope="col">Latest documented update</th>', false)
            ->assertSee('Ministry statement: work resumed')->assertDontSee('Older site visit')
            ->assertSee('Federal Ministry of Works')->assertSee('₦12.5bn')->assertSee('Official record');
        $this->assertStringContainsString('role="region"', $page->getContent());
    }

    public function test_an_empty_tracker_says_records_are_being_added_and_stays_out_of_the_index(): void
    {
        $this->record(PublicProject::class, $this->projectInput(['title' => 'Unverified Owerri road']), 'unverified-owerri-road', live: false);

        $this->get('/accountability/projects')->assertOk()
            ->assertSee('The first verified records are being added.')->assertDontSee('Unverified Owerri road')
            ->assertSee('<meta name="robots" content="noindex,follow">', false);
        $this->get('/accountability/projects?state=Imo')->assertOk()->assertSee('No verified projects match these filters yet.');
        $this->get('/accountability/projects/unverified-owerri-road')->assertNotFound();
    }
}
