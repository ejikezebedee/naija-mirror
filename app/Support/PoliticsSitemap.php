<?php

namespace App\Support;

use App\Models\Country;
use App\Models\Election;
use App\Models\Legislation;
use App\Models\PoliticalFigure;
use App\Models\PoliticalParty;
use DateTimeInterface;

/** Sitemap entries for the political database: the hub plus every published AND verified record. */
final class PoliticsSitemap
{
    /** @return iterable<int, array{loc: string, lastmod: ?DateTimeInterface}> */
    public static function urls(): iterable
    {
        yield ['loc' => route('politics.data'), 'lastmod' => null];
        yield ['loc' => route('politics.data.legislation'), 'lastmod' => null];

        // cursor() keeps memory flat however large the database grows.
        foreach (Country::query()->orderBy('id')->cursor() as $country) {
            yield ['loc' => $country->url(), 'lastmod' => $country->updated_at];
        }

        foreach ([PoliticalParty::class, PoliticalFigure::class, Legislation::class, Election::class] as $model) {
            foreach ($model::query()->live()->orderBy('id')->cursor() as $record) {
                yield ['loc' => $record->url(), 'lastmod' => $record->updated_at];
            }
        }
    }
}
