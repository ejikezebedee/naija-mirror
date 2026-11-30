<?php

namespace App\Http\Controllers\Politics;

use App\Models\Country;
use App\Models\Election;
use App\Models\Legislation;
use App\Models\PoliticalFigure;
use App\Models\PoliticalInstitution;
use App\Models\PoliticalOffice;
use App\Models\PoliticalParty;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Search and filter the published, verified political records. Only live records are searched;
 * filters that do not apply to a record type are ignored for it.
 */
class DirectoryController
{
    public const TYPES = [
        'people' => 'People',
        'parties' => 'Parties',
        'institutions' => 'Institutions',
        'offices' => 'Officeholders',
        'legislation' => 'Legislation',
        'elections' => 'Elections',
    ];

    public function index(Request $request): Response
    {
        $validator = Validator::make($request->query(), [
            'q' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(array_keys(self::TYPES))],
            'country' => ['nullable', 'string', 'max:140', 'exists:countries,slug'],
            // Only live parties count: a draft party's slug must not be confirmed by the filter's answer.
            'party' => ['nullable', 'string', 'max:220', Rule::exists('political_parties', 'slug')->where(fn ($q) => $q->where('status', 'published')->whereNotNull('verified_at'))],
            'branch' => ['nullable', Rule::in(array_keys(PoliticalInstitution::BRANCHES))],
            'year' => ['nullable', 'integer', 'min:1900', 'max:2100'],
            'status' => ['nullable', Rule::in(['current', 'former'])],
        ]);
        $filters = $validator->fails() ? [] : array_filter($validator->validated(), fn ($v) => $v !== null && $v !== '');
        $searching = array_diff_key($filters, ['type' => true]) !== [];

        $results = [];
        $counts = [];
        $selected = $filters['type'] ?? null;
        foreach (array_keys(self::TYPES) as $type) {
            if ($selected !== null && $selected !== $type) {
                continue;
            }
            $query = $this->query($type, $filters);
            if ($selected !== null) {
                $results[$type] = $query->paginate(20)->withQueryString();
                $counts[$type] = $results[$type]->total();
            } elseif ($searching) {
                $counts[$type] = (clone $query)->count();
                $results[$type] = $query->limit(10)->get();
            }
        }

        return response()->view('politics.search', [
            'filters' => $filters,
            'results' => $results,
            'counts' => $counts,
            'searching' => $searching || $selected !== null,
            'countries' => Country::query()->orderBy('name')->get(['name', 'slug']),
            'parties' => PoliticalParty::query()->live()->orderBy('name')->get(['name', 'slug']),
            'filterErrors' => $validator->errors(),
        ], $validator->fails() ? 422 : 200);
    }

    /** @return Builder<\Illuminate\Database\Eloquent\Model> */
    private function query(string $type, array $f): Builder
    {
        $like = isset($f['q']) ? '%'.addcslashes($f['q'], '%_\\').'%' : null;
        $country = fn ($q, string $slug) => $q->whereHas('country', fn ($c) => $c->where('slug', $slug));

        $query = match ($type) {
            'people' => PoliticalFigure::query()->live()->with('party')->when($f['country'] ?? null, $country)
                ->when($like, fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('current_role', 'like', $like)))
                ->when($f['party'] ?? null, fn ($q, $slug) => $q->whereHas('party', fn ($p) => $p->live()->where('slug', $slug)))
                ->orderBy('name'),
            'parties' => PoliticalParty::query()->live()->when($f['country'] ?? null, $country)
                ->when($like, fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('abbreviation', 'like', $like)))
                ->orderBy('name'),
            'institutions' => PoliticalInstitution::query()->live()->when($f['country'] ?? null, $country)
                ->when($like, fn ($q) => $q->where('name', 'like', $like))
                ->when($f['branch'] ?? null, fn ($q, $b) => $q->where('branch', $b))
                ->orderBy('name'),
            'offices' => PoliticalOffice::query()->live()->whereIn('figure_id', PoliticalFigure::query()->live()->select('id'))->with(['figure', 'institution'])
                ->when($like, fn ($q) => $q->where(fn ($w) => $w->where('title', 'like', $like)->orWhere('jurisdiction', 'like', $like)
                    ->orWhereHas('figure', fn ($p) => $p->where('name', 'like', $like))))
                ->when($f['country'] ?? null, fn ($q, $slug) => $q->whereHas('figure.country', fn ($c) => $c->where('slug', $slug)))
                ->when($f['party'] ?? null, fn ($q, $slug) => $q->whereIn('figure_id', PoliticalFigure::query()
                    ->whereIn('party_id', PoliticalParty::query()->live()->where('slug', $slug)->select('id'))->select('id')))
                ->when(($f['status'] ?? null) === 'current', fn ($q) => $q->whereNull('ended_on'))
                ->when(($f['status'] ?? null) === 'former', fn ($q) => $q->whereNotNull('ended_on'))
                ->when($f['year'] ?? null, fn ($q, $y) => $q->where(fn ($w) => $w->whereNull('started_on')->orWhereYear('started_on', '<=', $y))
                    ->where(fn ($w) => $w->whereNull('ended_on')->orWhereYear('ended_on', '>=', $y)))
                ->orderByRaw('ended_on is null desc')->orderByDesc('started_on'),
            'legislation' => Legislation::query()->live()->when($f['country'] ?? null, $country)
                ->when($like, fn ($q) => $q->where(fn ($w) => $w->where('title', 'like', $like)->orWhere('bill_number', 'like', $like)))
                ->when($f['year'] ?? null, fn ($q, $y) => $q->whereYear('introduced_on', $y))
                ->orderByDesc('introduced_on')->orderBy('title'),
            'elections' => Election::query()->live()->when($f['country'] ?? null, $country)
                ->when($like, fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('scope', 'like', $like)))
                ->when($f['year'] ?? null, fn ($q, $y) => $q->whereYear('election_date', $y))
                ->orderByDesc('election_date')->orderBy('name'),
            default => throw new \InvalidArgumentException('Unknown record type '.$type),
        };

        return $query;
    }
}
