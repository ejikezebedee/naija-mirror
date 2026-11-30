<?php

namespace App\Http\Controllers\Politics;

use App\Models\Election;
use Illuminate\Contracts\View\View;

class ElectionController
{
    public function show(string $slug): View
    {
        $election = Election::query()->live()->where('slug', $slug)->with(['country', 'sources'])->firstOrFail();

        // Only rows a named staff member has verified against their own source are shown.
        $results = $election->results()->verified()->with(['party', 'figure'])
            ->orderBy('constituency')->orderByDesc('votes')->orderBy('id')->get()
            ->groupBy('constituency');

        return view('politics.election', ['election' => $election, 'results' => $results, 'coverage' => $election->coverage()]);
    }
}
