<?php

namespace App\Http\Controllers\Politics;

use App\Models\Country;
use App\Models\Election;
use App\Models\Legislation;
use App\Models\PoliticalFigure;
use App\Models\PoliticalInstitution;
use App\Models\PoliticalParty;
use Illuminate\Contracts\View\View;

class HubController
{
    /** Each list is capped; the counts show the full size and country pages list everything. */
    private const LIST_LIMIT = 100;

    public function index(): View
    {
        $sections = [
            'parties' => PoliticalParty::query()->live()->orderBy('name'),
            'people' => PoliticalFigure::query()->live()->orderBy('name'),
            'institutions' => PoliticalInstitution::query()->live()->orderBy('name'),
            'legislation' => Legislation::query()->live()->orderByDesc('introduced_on')->orderBy('title'),
            'elections' => Election::query()->live()->orderByDesc('election_date')->orderBy('name'),
        ];

        $counts = [];
        $lists = [];
        foreach ($sections as $key => $query) {
            $counts[$key] = (clone $query)->count();
            $lists[$key] = $query->limit(self::LIST_LIMIT)->get();
        }

        return view('politics.hub', [
            'countries' => Country::query()->orderBy('position')->orderBy('name')->get(),
            'counts' => $counts,
            'lists' => $lists,
        ]);
    }
}
