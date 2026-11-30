<?php

namespace App\Http\Controllers\Admin\Politics;

use App\Models\Election;
use App\Models\ElectionResult;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Result rows are verified one by one: a row is public only when it carries its own verification and source. */
class ElectionResultController extends PoliticsController
{
    public function store(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('politics.manage');
        $election = Election::query()->findOrFail($id);

        $result = $election->results()->make($this->validated($request));
        $result->created_by = $request->user()->id;
        DB::transaction(function () use ($result, $request) {
            $result->save();
            \App\Support\EditorTrail::add($result, (int) $request->user()->id);
        });

        $this->audit('politics.result.created', $election, ['result_id' => $result->id, 'status' => $result->result_status]);

        return $this->toEdit('elections', $election, 'Result added. It stays hidden until a verifier checks it against its source.');
    }

    public function edit(ElectionResult $result): View
    {
        $this->authorizeView();

        return view('admin.politics.result', ['result' => $result->load('election')]);
    }

    public function update(Request $request, ElectionResult $result): RedirectResponse
    {
        Gate::authorize('politics.manage');
        $data = $this->validated($request);

        // Under a row lock so a concurrent verification cannot interleave with the edit.
        $changed = DB::transaction(function () use ($result, $data, $request) {
            $locked = ElectionResult::query()->lockForUpdate()->findOrFail($result->id);
            $locked->fill($data);
            $changed = array_keys($locked->getDirty());
            if ($changed !== []) {
                $cleared = $locked->verified_at !== null;
                $locked->verified_at = null;
                $locked->verified_by = null;
                $locked->save();
                \App\Support\EditorTrail::add($locked, (int) $request->user()->id);
                $this->audit('politics.result.updated', $locked->election, ['result_id' => $locked->id, 'fields' => implode(',', $changed), 'verification_cleared' => $cleared]);
            }

            return $changed;
        });

        return redirect()->route('admin.politics.entity.edit', ['elections', $result->election_id])
            ->with('message', $changed === [] ? 'No changes.' : 'Result saved. It is hidden from readers until it is verified again.');
    }

    public function verify(Request $request, ElectionResult $result): RedirectResponse
    {
        Gate::authorize('politics.verify');

        DB::transaction(function () use ($result, $request) {
            $locked = ElectionResult::query()->lockForUpdate()->findOrFail($result->id);
            // Verification must be independent of whoever entered or changed the result since its last check.
            if (config('newsroom.independent_approval') && \App\Support\EditorTrail::isIneligibleVerifier($locked, (int) $request->user()->id)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['verify' => 'You entered or changed this result since it was last verified, so another colleague must verify it against its source.']);
            }
            \App\Support\EditorTrail::resetOnVerification($locked);
            $locked->forceFill(['verified_by' => $request->user()->id, 'verified_at' => now()])->save();
        });
        $this->audit('politics.result.verified', $result->election, ['result_id' => $result->id]);

        return redirect()->route('admin.politics.entity.edit', ['elections', $result->election_id])->with('message', 'Result marked as verified.');
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'candidate_name' => ['required', 'string', 'max:200'],
            'constituency' => ['nullable', 'string', 'max:160'],
            'party_id' => ['nullable', 'exists:political_parties,id'],
            'figure_id' => ['nullable', 'exists:political_figures,id'],
            'votes' => ['nullable', 'integer', 'min:0'],
            'vote_share' => ['nullable', 'numeric', 'between:0,100'],
            'result_status' => ['required', Rule::in(array_keys(ElectionResult::STATUSES))],
            'is_winner' => ['sometimes', 'boolean'],
            'declared_at' => ['nullable', 'date'],
            'source_name' => ['required', 'string', 'max:200'],
            'source_url' => ['nullable', 'url:https,http', 'max:2048'],
            'retrieved_at' => ['required', 'date', 'before_or_equal:today'],
        ]);

        $data['constituency'] ??= 'Overall';
        $data['is_winner'] = (bool) ($data['is_winner'] ?? false);

        return $data;
    }
}
