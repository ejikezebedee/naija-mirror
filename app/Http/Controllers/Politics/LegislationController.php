<?php

namespace App\Http\Controllers\Politics;

use App\Models\Country;
use App\Models\Legislation;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class LegislationController
{
    public function index(Request $request): Response
    {
        $validator = Validator::make($request->query(), [
            'country' => ['nullable', 'string', 'max:140', 'exists:countries,slug'],
            'stage' => ['nullable', Rule::in(array_keys(Legislation::STAGES))],
        ], ['country.exists' => 'That country is not in the database.', 'stage.in' => 'That stage is not recognised.']);

        // Invalid filters are reported and ignored; the page still renders the unfiltered list.
        $filters = $validator->fails() ? [] : $validator->validated();

        $bills = Legislation::query()->live()->with('country')
            ->when($filters['country'] ?? null, fn ($q, $slug) => $q->whereHas('country', fn ($c) => $c->where('slug', $slug)))
            ->when($filters['stage'] ?? null, fn ($q, $stage) => $q->where('current_stage', $stage))
            ->orderByDesc('introduced_on')->orderBy('title')
            ->paginate(20)->withQueryString();

        return response()->view('politics.legislation-index', [
            'bills' => $bills,
            'countries' => Country::query()->orderBy('name')->get(['name', 'slug']),
            'filters' => $filters,
            'filterErrors' => $validator->errors(),
        ], $validator->fails() ? 422 : 200);
    }

    public function show(string $slug): View
    {
        $bill = Legislation::query()->live()->where('slug', $slug)->with(['country', 'sponsor', 'events', 'sources'])->firstOrFail();

        return view('politics.bill', ['bill' => $bill, 'coverage' => $bill->coverage()]);
    }
}
