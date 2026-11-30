<?php

namespace App\Http\Controllers\Admin\Politics;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Provenance: where a record's facts came from and when they were retrieved. */
class SourceController extends PoliticsController
{
    public function store(Request $request, string $type, int $id): RedirectResponse
    {
        Gate::authorize('politics.manage');
        $def = Entities::get($type);
        $record = Entities::find($type, $id);

        $data = $request->validate([
            'source_name' => ['required', 'string', 'max:200'],
            'url' => ['nullable', 'url:https,http', 'max:2048'],
            'document_title' => ['nullable', 'string', 'max:300'],
            'retrieved_on' => ['required', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $source = $record->sources()->make($data);
        $source->created_by = $request->user()->id;
        $source->save();

        $this->audit("politics.{$def['singular']}.source_added", $record, ['source' => $data['source_name']]);

        return $this->toEdit($type, $record, 'Source added.');
    }
}
