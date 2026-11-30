<?php

namespace App\Http\Controllers\Admin\Politics;

use App\Models\Legislation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Stage timeline entries for a bill. Each entry carries its own source. */
class LegislationEventController extends PoliticsController
{
    public function store(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('politics.manage');
        Legislation::query()->findOrFail($id);

        $data = $request->validate([
            'stage' => ['required', Rule::in(array_keys(Legislation::STAGES))],
            'occurred_on' => ['required', 'date'],
            'description' => ['nullable', 'string', 'max:2000'],
            'source_name' => ['required', 'string', 'max:200'],
            'source_url' => ['nullable', 'url:https,http', 'max:2048'],
        ]);

        [$bill, $cleared] = \Illuminate\Support\Facades\DB::transaction(function () use ($id, $data, $request) {
            $bill = Legislation::query()->lockForUpdate()->findOrFail($id);
            $event = $bill->events()->make($data);
            $event->created_by = $request->user()->id;
            $event->save();

            // The timeline is factual content, so adding to it invalidates the earlier verification.
            $cleared = $bill->verified_at !== null;
            if ($cleared) {
                $bill->clearVerification();
                $bill->save();
            }
            \App\Support\EditorTrail::add($bill, (int) $request->user()->id);

            return [$bill, $cleared];
        });
        $this->audit('politics.bill.event_added', $bill, ['stage' => $data['stage'], 'verification_cleared' => $cleared]);

        return $this->toEdit('legislation', $bill, 'Timeline entry added.'.($cleared ? ' The bill must be verified again before it is public.' : ''));
    }
}
