<?php

namespace App\Http\Controllers\Politics;

use App\Models\PoliticalFigure;
use Illuminate\Contracts\View\View;

class PersonController
{
    public function show(string $slug): View
    {
        $person = PoliticalFigure::query()->live()->where('slug', $slug)->with(['country', 'party', 'sources'])->firstOrFail();

        return view('politics.person', [
            'person' => $person,
            'sponsored' => $person->sponsoredLegislation()->live()->orderByDesc('introduced_on')->get(),
            'offices' => $person->offices()->live()->with('institution')->orderByRaw('ended_on is null desc')->orderByDesc('started_on')->get(),
            'coverage' => $person->coverage(),
        ]);
    }
}
