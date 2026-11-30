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
}
