<?php

namespace App\Http\Controllers\Admin\Politics;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Verify, publish and unpublish. Verification and publication are separate abilities on purpose. */
class WorkflowController extends PoliticsController
{
    public function verify(Request $request, string $type, int $id): RedirectResponse
    {
        Gate::authorize('politics.verify');
        $def = Entities::get($type);
        abort_unless($def['editorial'], 404);

        $record = Entities::find($type, $id);
        // Verification must be independent of whoever entered or last changed the record.
        $authors = [(int) $record->getAttribute('created_by'), (int) $record->getAttribute('last_edited_by')];
        if (config('newsroom.independent_approval') && in_array((int) $request->user()->id, $authors, true)) {
            throw ValidationException::withMessages(['verify' => 'You entered or last changed this record, so another colleague must verify it against its source.']);
        }
        $record->forceFill(['verified_by' => $request->user()->id, 'verified_at' => now()])->save();
        $this->audit("politics.{$def['singular']}.verified", $record);

        return $this->toEdit($type, $record, $def['label'].' marked as verified.');
    }

    public function publish(string $type, int $id): RedirectResponse
    {
        Gate::authorize('politics.manage');
        $def = Entities::get($type);
        abort_unless($def['editorial'], 404);

        $record = Entities::find($type, $id);

        if ($record->verified_at === null) {
            throw ValidationException::withMessages(['publish' => 'This record has not been verified (or was edited since). Ask a verifier to check it against its source first.']);
        }
        if (! $record->hasProvenance()) {
            throw ValidationException::withMessages(['publish' => 'Add at least one official source (an official URL or a source record) before publishing.']);
        }

        $record->forceFill(['status' => 'published', 'published_at' => $record->published_at ?? now()])->save();
        $this->audit("politics.{$def['singular']}.published", $record);

        return $this->toEdit($type, $record, $def['label'].' published.');
    }

    public function unpublish(string $type, int $id): RedirectResponse
    {
        Gate::authorize('politics.manage');
        $def = Entities::get($type);
        abort_unless($def['editorial'], 404);

        $record = Entities::find($type, $id);
        $record->forceFill(['status' => 'unpublished'])->save();
        $this->audit("politics.{$def['singular']}.unpublished", $record);

        return $this->toEdit($type, $record, $def['label'].' withdrawn from the public site.');
    }
}
