<?php

namespace Tests\Feature\Politics;

use App\Enums\Role;
use App\Models\Legislation;

class WorkflowTest extends PoliticsTestCase
{
    public function test_fact_checker_can_verify_but_not_publish(): void
    {
        $party = $this->party(['official_url' => 'https://example.invalid/party']);
        $checker = $this->staff(Role::FactChecker);

        $this->signIn($checker)->get("/admin/politics/parties/{$party->id}/edit")->assertOk();
        $this->post("/admin/politics/parties/{$party->id}/verify")->assertRedirect();
        $party->refresh();
        $this->assertNotNull($party->verified_at);
        $this->assertSame($checker->id, $party->verified_by);
        $this->assertDatabaseHas('audit_logs', ['event' => 'politics.party.verified']);

        $this->post("/admin/politics/parties/{$party->id}/publish")->assertForbidden();
        $this->put("/admin/politics/parties/{$party->id}", ['country_id' => $party->country_id, 'name' => 'Changed'])->assertForbidden();
        $this->assertSame('draft', $party->fresh()->status);
    }

    public function test_editor_cannot_publish_an_unverified_record(): void
    {
        $party = $this->party(['official_url' => 'https://example.invalid/party']);

        $this->signIn($this->staff(Role::Editor))
            ->post("/admin/politics/parties/{$party->id}/publish")
            ->assertSessionHasErrors('publish');
        $this->assertSame('draft', $party->fresh()->status);
    }

    public function test_editor_cannot_publish_without_any_provenance(): void
    {
        $party = $this->party();
        $party->forceFill(['verified_at' => now()])->save();

        $this->signIn($this->staff(Role::Editor))
            ->post("/admin/politics/parties/{$party->id}/publish")
            ->assertSessionHasErrors('publish');
        $this->assertSame('draft', $party->fresh()->status);
    }

    public function test_publish_succeeds_once_verified_and_sourced_via_a_source_record(): void
    {
        $party = $this->party();
        $editor = $this->staff(Role::Editor);

        $this->signIn($editor)->post("/admin/politics/parties/{$party->id}/sources", [
            'source_name' => 'Test Official Source', 'url' => 'https://example.invalid/doc', 'retrieved_on' => '2026-01-01',
        ])->assertRedirect();
        $this->assertDatabaseHas('data_sources', ['source_name' => 'Test Official Source', 'sourceable_id' => $party->id]);

        $this->post("/admin/politics/parties/{$party->id}/verify")->assertRedirect();
        $this->post("/admin/politics/parties/{$party->id}/publish")->assertRedirect()->assertSessionHasNoErrors();

        $party->refresh();
        $this->assertSame('published', $party->status);
        $this->assertNotNull($party->published_at);
        $this->get('/politics/data/parties/'.$party->slug)->assertOk();

        $this->post("/admin/politics/parties/{$party->id}/unpublish")->assertRedirect();
        $this->get('/politics/data/parties/'.$party->slug)->assertNotFound();
    }

    public function test_substantive_edit_after_verification_clears_it_and_hides_the_page(): void
    {
        $party = $this->makeLive($this->party());
        $this->get('/politics/data/parties/'.$party->slug)->assertOk();

        $this->signIn($this->staff(Role::Editor))
            ->put("/admin/politics/parties/{$party->id}", ['country_id' => $party->country_id, 'name' => $party->name, 'summary' => 'A changed summary.'])
            ->assertRedirect();

        $party->refresh();
        $this->assertNull($party->verified_at);
        $this->assertNull($party->verified_by);
        $this->get('/politics/data/parties/'.$party->slug)->assertNotFound();
    }

    public function test_saving_without_changes_keeps_the_verification(): void
    {
        $party = $this->makeLive($this->party());

        $this->signIn($this->staff(Role::Editor))
            ->put("/admin/politics/parties/{$party->id}", ['country_id' => $party->country_id, 'name' => $party->name])
            ->assertRedirect();

        $this->assertNotNull($party->fresh()->verified_at);
    }

    public function test_adding_a_timeline_event_clears_the_bill_verification(): void
    {
        $country = $this->country();
        $bill = new Legislation(['country_id' => $country->id, 'title' => 'Test Bill Alpha', 'current_stage' => 'introduced']);
        $bill->slug = Legislation::uniqueSlug($bill->title);
        $bill->status = 'draft';
        $bill->save();
        $this->makeLive($bill);

        $this->signIn($this->staff(Role::Editor))->post("/admin/politics/legislation/{$bill->id}/events", [
            'stage' => 'first_reading', 'occurred_on' => '2026-02-01', 'source_name' => 'Test Official Source',
        ])->assertRedirect();

        $this->assertDatabaseHas('legislation_events', ['legislation_id' => $bill->id, 'stage' => 'first_reading']);
        $this->assertNull($bill->fresh()->verified_at);
    }

    public function test_editing_a_result_clears_only_that_rows_verification_and_fact_checker_can_reverify(): void
    {
        $election = $this->election([], true);
        $result = $this->electionResult($election);
        $result->forceFill(['verified_at' => now()])->save();

        $editor = $this->staff(Role::Editor);
        $this->signIn($editor)->put("/admin/politics/results/{$result->id}", [
            'candidate_name' => 'Test Candidate Alpha', 'constituency' => 'Test Constituency One', 'votes' => 2,
            'result_status' => 'provisional', 'source_name' => 'Test Result Source', 'retrieved_at' => '2026-01-16',
        ])->assertRedirect();
        $this->assertNull($result->fresh()->verified_at);
        $this->assertNotNull($election->fresh()->verified_at);

        $this->signIn($this->staff(Role::FactChecker))->post("/admin/politics/results/{$result->id}/verify")->assertRedirect();
        $this->assertNotNull($result->fresh()->verified_at);
    }

    public function test_articles_can_be_linked_and_unlinked(): void
    {
        $editor = $this->staff(Role::Editor);
        $article = $this->published($editor);
        $party = $this->party();

        $this->signIn($editor)->post("/admin/politics/parties/{$party->id}/articles", ['article_id' => $article->id])->assertRedirect();
        $this->assertDatabaseHas('article_politics', ['article_id' => $article->id, 'politicable_id' => $party->id]);

        $this->delete("/admin/politics/parties/{$party->id}/articles/{$article->id}")->assertRedirect();
        $this->assertDatabaseMissing('article_politics', ['article_id' => $article->id]);
    }

    public function test_overview_lists_records_awaiting_verification(): void
    {
        $this->party(['name' => 'Test Party Awaiting']);

        $this->signIn($this->staff(Role::FactChecker))->get('/admin/politics')->assertOk()->assertSee('Test Party Awaiting');
    }
}
