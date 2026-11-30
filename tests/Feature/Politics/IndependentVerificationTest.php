<?php

namespace Tests\Feature\Politics;

use App\Enums\Role;

/** A political record cannot be verified by the person who entered it or last changed it. */
class IndependentVerificationTest extends PoliticsTestCase
{
    public function test_last_editor_cannot_verify_their_own_change(): void
    {
        $creator = $this->staff(Role::Editor);
        $editor = $this->staff(Role::Editor);
        $checker = $this->staff(Role::FactChecker);

        $party = $this->party();
        $party->forceFill(['created_by' => $creator->id, 'last_edited_by' => $editor->id])->save();

        $this->signIn($creator)->post(route('admin.politics.entity.verify', ['parties', $party->id]))->assertSessionHasErrors('verify');
        $this->signIn($editor)->post(route('admin.politics.entity.verify', ['parties', $party->id]))->assertSessionHasErrors('verify');
        $this->assertNull($party->fresh()->verified_at);

        $this->signIn($checker)->post(route('admin.politics.entity.verify', ['parties', $party->id]))->assertSessionHasNoErrors();
        $this->assertNotNull($party->fresh()->verified_at);
    }

    public function test_editing_a_result_makes_the_editor_ineligible_to_verify_it(): void
    {
        $creator = $this->staff(Role::Editor);
        $editor = $this->staff(Role::Editor);
        $election = $this->election();
        $result = $this->electionResult($election);
        $result->forceFill(['created_by' => $creator->id, 'last_edited_by' => $creator->id])->save();

        $this->signIn($editor)->put(route('admin.politics.results.update', $result), [
            'candidate_name' => 'Test Candidate Changed', 'result_status' => $result->result_status,
            'source_name' => $result->source_name, 'retrieved_at' => now()->subDay()->toDateString(),
        ])->assertRedirect();
        $this->assertSame($editor->id, (int) $result->fresh()->last_edited_by);

        $this->post(route('admin.politics.results.verify', $result))->assertSessionHasErrors('verify');
        $this->signIn($this->staff(Role::FactChecker))->post(route('admin.politics.results.verify', $result))->assertSessionHasNoErrors();
    }

    public function test_any_editor_since_last_verification_is_ineligible_not_just_the_latest(): void
    {
        $creator = $this->staff(Role::Editor);
        $b = $this->staff(Role::Editor);
        $c = $this->staff(Role::Editor);
        $party = $this->party();
        $party->forceFill(['created_by' => $creator->id])->save();

        $this->signIn($b)->put(route('admin.politics.entity.update', ['parties', $party->id]), ['country_id' => $party->country_id, 'name' => 'Test Party Alpha (edited by B)'])->assertRedirect();
        $this->signIn($c)->put(route('admin.politics.entity.update', ['parties', $party->id]), ['country_id' => $party->country_id, 'name' => 'Test Party Alpha (edited by C)'])->assertRedirect();
        $this->assertSame($c->id, (int) $party->fresh()->last_edited_by);

        // B edited before C, so B is still ineligible even though C was the last editor.
        $this->signIn($b)->post(route('admin.politics.entity.verify', ['parties', $party->id]))->assertSessionHasErrors('verify');
        $checker = $this->staff(Role::FactChecker);
        $this->signIn($checker)->post(route('admin.politics.entity.verify', ['parties', $party->id]))->assertSessionHasNoErrors();
        $this->assertSame([], \App\Support\EditorTrail::editors($party->fresh()));
        $this->assertDatabaseCount('political_record_editors', 0);
    }
}
