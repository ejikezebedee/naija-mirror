<?php

namespace App\Http\Controllers\Admin\Politics;

use App\Support\EditorTrail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Dated updates on projects, promises and budget lines (a site visit, a fund release, a statement).
 * Like a bill's timeline, an update is factual content: adding one clears the record's verification.
 */
class AccountabilityUpdateController extends PoliticsController
{
    public function store(Request $request, string $type, int $id): RedirectResponse
    {
        Gate::authorize('politics.manage');
        abort_unless(in_array($type, Entities::ACCOUNTABILITY, true), 404);
        $def = Entities::get($type);

        $data = $request->validate([
            'happened_on' => ['required', 'date', 'before_or_equal:today'],
            'title' => ['required', 'string', 'max:250'],
            'note' => ['nullable', 'string', 'max:3000'],
            'source_url' => ['nullable', 'url:https,http', 'max:2048'],
        ], [
            'title.required' => 'Say what happened in one line.',
            'happened_on.before_or_equal' => 'An update records something that has already happened.',
        ]);

        [$record, $cleared] = DB::transaction(function () use ($type, $id, $data, $request) {
            $record = Entities::findAccountability($type, $id, lock: true);
            $record->updates()->create($data + ['created_by' => $request->user()->id]);
            $cleared = $record->verified_at !== null;
            if ($cleared) {
                $record->clearVerification();
                $record->save();
            }
            EditorTrail::add($record, (int) $request->user()->id);

            return [$record, $cleared];
        });
        $this->audit("politics.{$def['singular']}.update_added", $record, ['verification_cleared' => $cleared]);

        return $this->toEdit($type, $record, 'Update added.'.($cleared ? ' The record must be verified again before it is public.' : ''));
    }

    /** Remove an update entered by mistake. Like adding one, this changes the record: it must be verified again. */
    public function destroy(Request $request, string $type, int $id, int $update): RedirectResponse
    {
        Gate::authorize('politics.manage');
        $def = Entities::get($type);

        [$record, $title] = DB::transaction(function () use ($type, $id, $update, $request) {
            $record = Entities::findAccountability($type, $id, lock: true);
            $row = $record->updates()->whereKey($update)->firstOrFail();
            $title = $row->title;
            $row->delete();
            if ($record->verified_at !== null) {
                $record->clearVerification();
                $record->save();
            }
            EditorTrail::add($record, (int) $request->user()->id);

            return [$record, $title];
        });
        $this->audit("politics.{$def['singular']}.update_removed", $record, ['title' => mb_substr($title, 0, 120)]);

        return $this->toEdit($type, $record, 'Update removed. The record must be verified again before it is public.');
    }
}
