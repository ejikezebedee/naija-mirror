<?php

namespace App\Support;

use App\Models\Country;
use App\Models\Election;
use App\Models\Legislation;
use App\Models\PoliticalFigure;
use App\Models\PoliticalInstitution;
use App\Models\PoliticalParty;
use DateTimeInterface;

/** Sitemap entries for the political database: the hub plus every published AND verified record. */
final class PoliticsSitemap
{
    /** @return iterable<int, array{loc: string, lastmod: ?DateTimeInterface}> */
    public static function urls(): iterable
    {
        // The hub and the legislation list are listed only once they show a verified record: an empty reference page is
        // kept out of search results (noindex) and out of the sitemap (SEO programme baseline, 2026-12-14).
        $legislation = Legislation::query()->live()->exists();
        if ($legislation || self::hasRecords()) {
            yield ['loc' => route('politics.data'), 'lastmod' => null];
        }
        if ($legislation) {
            yield ['loc' => route('politics.data.legislation'), 'lastmod' => null];
        }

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

    /** Whether the political database hub shows at least one verified record (the rule its robots tag uses too). */
    public static function hasRecords(): bool
    {
        foreach ([PoliticalParty::class, PoliticalFigure::class, PoliticalInstitution::class, Legislation::class, Election::class] as $model) {
            if ($model::query()->live()->exists()) {
                return true;
            }
        }

        return false;
    }
}
