<?php

namespace App\Http\Controllers\Politics;

use App\Models\Country;
use Illuminate\Contracts\View\View;

class CountryController
{
    public function show(Country $country): View
    {
        $country->load('sources');

        return view('politics.country', [
            'country' => $country,
            'parties' => $country->parties()->live()->orderBy('name')->get(),
            'people' => $country->figures()->live()->orderBy('name')->get(),
            'legislation' => $country->legislation()->live()->orderByDesc('introduced_on')->orderBy('title')->get(),
            'elections' => $country->elections()->live()->orderByDesc('election_date')->orderBy('name')->get(),
            'coverage' => $country->coverage(),
        ]);
    }
}
