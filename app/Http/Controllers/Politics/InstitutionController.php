<?php

namespace App\Http\Controllers\Politics;

use App\Models\PoliticalFigure;
use App\Models\PoliticalInstitution;
use Illuminate\Contracts\View\View;

class InstitutionController
{
    public function show(string $slug): View
    {
        $institution = PoliticalInstitution::query()->live()->where('slug', $slug)->with(['country', 'sources'])->firstOrFail();
        // Only terms whose own record AND officeholder are published are shown.
        $offices = $institution->offices()->live()->whereIn('figure_id', PoliticalFigure::query()->live()->select('id'))->with('figure')
            ->orderByRaw('ended_on is null desc')->orderByDesc('started_on')->get();

        return view('politics.institution', [
            'institution' => $institution,
            'current' => $offices->filter->isCurrent()->values(),
            'past' => $offices->reject->isCurrent()->values(),
            'coverage' => $institution->coverage(),
        ]);
    }
}
