<?php

namespace Tests\Feature\Politics;

use App\Enums\Role;
use App\Models\PoliticalParty;

class AdminAccessTest extends PoliticsTestCase
{
    public function test_guests_are_sent_to_sign_in(): void
    {
        $this->get('/admin/politics')->assertRedirect('/login');
        $this->post('/admin/politics/parties', ['name' => 'x'])->assertRedirect('/login');
    }

    public function test_readers_and_authors_cannot_open_the_newsroom_politics_pages(): void
    {
        $this->signIn($this->staff(Role::Reader))->get('/admin/politics')->assertForbidden();

        $this->signIn($this->staff(Role::Author))
            ->get('/admin/politics')->assertForbidden();
        $this->get('/admin/politics/parties/create')->assertForbidden();
        $this->post('/admin/politics/parties', ['name' => 'Test Party Alpha'])->assertForbidden();
        $this->assertSame(0, PoliticalParty::count());
    }

    public function test_editor_can_create_a_party_as_a_draft_and_it_is_audited(): void
    {
        $country = $this->country();
        $editor = $this->staff(Role::Editor);

        $this->signIn($editor)->get('/admin/politics')->assertOk()->assertSee('Political database');
        $this->post('/admin/politics/parties', ['country_id' => $country->id, 'name' => 'Test Party Alpha', 'abbreviation' => 'TPA'])
            ->assertRedirect();

        $party = PoliticalParty::firstOrFail();
        $this->assertSame('draft', $party->status);
        $this->assertSame('test-party-alpha', $party->slug);
        $this->assertSame($editor->id, $party->created_by);
        $this->assertDatabaseHas('audit_logs', ['event' => 'politics.party.created']);
    }

    public function test_every_newsroom_page_renders_for_an_editor(): void
    {
        $election = $this->election();
        $result = $this->electionResult($election);
        $bill = new \App\Models\Legislation(['country_id' => $election->country_id, 'title' => 'Test Bill Alpha', 'current_stage' => 'introduced']);
        $bill->slug = 'test-bill-alpha';
        $bill->status = 'draft';
        $bill->save();
        $party = $this->party();
        $person = new \App\Models\PoliticalFigure(['name' => 'Test Person Alpha']);
        $person->slug = 'test-person-alpha';
        $person->status = 'draft';
        $person->save();

        $this->signIn($this->staff(Role::Editor));
        foreach (['countries', 'parties', 'people', 'legislation', 'elections'] as $type) {
            $this->get("/admin/politics/{$type}")->assertOk();
            $this->get("/admin/politics/{$type}/create")->assertOk();
        }
        $this->get("/admin/politics/countries/{$election->country_id}/edit")->assertOk();
        $this->get("/admin/politics/parties/{$party->id}/edit")->assertOk();
        $this->get("/admin/politics/people/{$person->id}/edit")->assertOk();
        $this->get("/admin/politics/legislation/{$bill->id}/edit")->assertOk()->assertSee('Stage timeline');
        $this->get("/admin/politics/elections/{$election->id}/edit")->assertOk()->assertSee('Test Candidate Alpha');
        $this->get("/admin/politics/results/{$result->id}/edit")->assertOk();
        $this->get('/admin/politics/unknown')->assertNotFound();
    }

    public function test_party_form_validates_lengths_and_urls(): void
    {
        $country = $this->country();
        $this->signIn($this->staff(Role::Editor))
            ->post('/admin/politics/parties', ['country_id' => $country->id, 'name' => str_repeat('a', 201), 'official_url' => 'javascript:alert(1)'])
            ->assertSessionHasErrors(['name', 'official_url']);
    }

    public function test_slug_follows_the_name_until_first_publication_then_freezes(): void
    {
        $editor = $this->staff(Role::Editor);
        $party = $this->party();
        $payload = fn (string $name) => ['country_id' => $party->country_id, 'name' => $name];

        $this->signIn($editor)->put("/admin/politics/parties/{$party->id}", $payload('Test Party Beta'))->assertRedirect();
        $this->assertSame('test-party-beta', $party->fresh()->slug);

        $this->makeLive($party->fresh());
        $this->put("/admin/politics/parties/{$party->id}", $payload('Test Party Gamma'))->assertRedirect();
        $this->assertSame('test-party-beta', $party->fresh()->slug);
    }

    public function test_countries_are_created_by_editors_only_and_not_seeded(): void
    {
        $this->assertDatabaseCount('countries', 0);

        $this->signIn($this->staff(Role::FactChecker))
            ->post('/admin/politics/countries', ['name' => 'Test Country Alpha', 'iso_code' => 'zz', 'position' => 0])
            ->assertForbidden();

        $this->signIn($this->staff(Role::Editor))
            ->post('/admin/politics/countries', ['name' => 'Test Country Alpha', 'iso_code' => 'zz', 'position' => 0])
            ->assertRedirect();
        $this->assertDatabaseHas('countries', ['iso_code' => 'ZZ', 'slug' => 'test-country-alpha']);
    }
}
