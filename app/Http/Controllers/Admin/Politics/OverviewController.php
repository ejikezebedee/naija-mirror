<?php

namespace App\Http\Controllers\Admin\Politics;

use App\Models\ElectionResult;
use Illuminate\Contracts\View\View;

class OverviewController extends PoliticsController
{
    public function index(): View
    {
        $this->authorizeView();

        $types = [];
        foreach (Entities::TYPES as $type) {
            $def = Entities::get($type);
            $model = $def['model'];
            $entry = ['type' => $type, 'def' => $def, 'total' => $model::query()->count(), 'byStatus' => [], 'awaiting' => collect()];

            if ($def['editorial']) {
                $entry['byStatus'] = $model::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all();
                // Anything without a verification stamp: new drafts and records edited since they were verified.
                $entry['awaiting'] = $model::query()->whereNull('verified_at')->orderBy('updated_at')->limit(10)->get();
            }
            $types[] = $entry;
        }

        $resultsAwaiting = ElectionResult::query()->with('election')->whereNull('verified_at')->orderBy('updated_at')->limit(10)->get();

        return view('admin.politics.index', ['types' => $types, 'resultsAwaiting' => $resultsAwaiting]);
    }
}
