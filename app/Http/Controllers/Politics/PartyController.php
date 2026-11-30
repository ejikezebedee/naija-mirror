<?php

namespace App\Http\Controllers\Politics;

use App\Models\PoliticalParty;
use Illuminate\Contracts\View\View;

class PartyController
{
    public function show(string $slug): View
    {
        // Anything that is not published AND verified is a 404, never a "not available" page.
        $party = PoliticalParty::query()->live()->where('slug', $slug)->with(['country', 'sources'])->firstOrFail();

        return view('politics.party', [
            'party' => $party,
            'members' => $party->figures()->live()->orderBy('name')->get(),
            'coverage' => $party->coverage(),
        ]);
    }
}
