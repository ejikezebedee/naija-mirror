<?php

namespace App\Http\Controllers\Admin\Politics;

use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Generic create / edit for countries, parties, people, legislation and elections. There is no delete: records are corrected, not erased. */
class EntityController extends PoliticsController
{
    public function index(Request $request, string $type): View
    {
        $this->authorizeView();
        $def = Entities::get($type);
        $status = $request->query('status');

        $records = $def['model']::query()
            ->when($def['editorial'] && is_string($status) && in_array($status, $def['model']::STATUSES, true), fn ($q) => $q->where('status', $status))
            ->when($def['editorial'], fn ($q) => $q->orderByDesc('updated_at'), fn ($q) => $q->orderBy('position')->orderBy('name'))
            ->paginate(25)
            ->withQueryString();

        return view('admin.politics.list', ['type' => $type, 'def' => $def, 'records' => $records, 'status' => $status]);
    }

    public function create(string $type): View
    {
        Gate::authorize('politics.manage');

        return view('admin.politics.form', ['type' => $type, 'def' => Entities::get($type), 'record' => null]);
    }

    public function store(Request $request, string $type): RedirectResponse
    {
        Gate::authorize('politics.manage');
        $def = Entities::get($type);

        $request->merge(Entities::normalise($type, $request->all()));
        $data = $request->validate(Entities::rules($type, null));

        $record = new $def['model']();
        $record->fill($data);
        $record->slug = $def['model']::uniqueSlug($data[$def['title']]);
        if ($def['editorial']) {
            $record->status = 'draft';
            $record->created_by = $request->user()->id;
        }
        DB::transaction(function () use ($record, $def, $request) {
            $record->save();
            if ($def['editorial']) {
                \App\Support\EditorTrail::add($record, (int) $request->user()->id);
            }
        });

        $this->audit("politics.{$def['singular']}.created", $record, ['title' => $data[$def['title']]]);

        return $this->toEdit($type, $record, $def['label'].' created as a draft. Add its sources, then verify and publish it.');
    }

    public function edit(string $type, int $id): View
    {
        $this->authorizeView();
        $def = Entities::get($type);
        $record = Entities::find($type, $id);
        $record->load(['sources', 'articles']);

        $extra = match ($type) {
            'legislation' => ['events' => $record->events()->get()],
            'elections' => ['results' => $record->results()->with('party')->orderBy('constituency')->orderBy('id')->get()],
            'projects', 'promises', 'budgets' => ['updates' => Entities::findAccountability($type, $id)->updates()->with('author')->get()],
            default => [],
        };

        return view('admin.politics.form', ['type' => $type, 'def' => $def, 'record' => $record] + $extra);
    }

    public function update(Request $request, string $type, int $id): RedirectResponse
    {
        Gate::authorize('politics.manage');
        $def = Entities::get($type);
        $request->merge(Entities::normalise($type, $request->all()));
        $data = $request->validate(Entities::rules($type, Entities::find($type, $id)));

        [$record, $cleared, $changed] = DB::transaction(fn () => $this->applyUpdate($request, $type, $id, $data));

        $message = $cleared ? $def['label'].' saved. Verification was cleared and it is hidden from readers until it is verified again.' : $def['label'].' saved.';

        return $this->toEdit($type, $record, $message);
    }

    /** Runs under a row lock so a concurrent verification cannot interleave with the edit. */
    private function applyUpdate(Request $request, string $type, int $id, array $data): array
    {
        $def = Entities::get($type);
        $record = Entities::find($type, $id, lock: true);
        $record->fill($data);

        $changed = array_keys($record->getDirty());
        $cleared = false;

        if ($def['editorial']) {
            // The slug follows the title only until first publication; public URLs never change afterwards.
            if ($record->published_at === null && $record->isDirty($def['title'])) {
                $record->slug = $def['model']::uniqueSlug($record->{$def['title']}, $record->getKey());
            }
            // A substantive edit invalidates the earlier check: the record must be verified again.
            if ($changed !== [] && $record->verified_at !== null) {
                $record->clearVerification();
                $cleared = true;
            }
        }

        if ($changed !== []) {
            $record->save();
            if ($def['editorial']) {
                \App\Support\EditorTrail::add($record, (int) $request->user()->id);
            }
            $this->audit("politics.{$def['singular']}.updated", $record, ['fields' => implode(',', $changed), 'verification_cleared' => $cleared]);
        }

        return [$record, $cleared, $changed];
    }
}
