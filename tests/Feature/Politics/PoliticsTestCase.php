<?php

namespace Tests\Feature\Politics;

use App\Models\Country;
use App\Models\DataSource;
use App\Models\Election;
use App\Models\ElectionResult;
use App\Models\PoliticalParty;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Shared fixtures. Every name here is an obvious placeholder created inside the test;
 * nothing resembles real political data and nothing is seeded.
 */
abstract class PoliticsTestCase extends TestCase
{
    use RefreshDatabase;

    protected function country(string $name = 'Test Country Alpha', string $iso = 'ZZ'): Country
    {
        // Reused by name so a test that never names a country gets one shared placeholder.
        $country = Country::query()->where('name', $name)->first();
        if ($country === null) {
            $country = new Country(['name' => $name, 'iso_code' => $iso]);
            $country->slug = Country::uniqueSlug($name);
            $country->save();
        }

        return $country;
    }

    protected function party(array $attributes = [], bool $live = false): PoliticalParty
    {
        $party = new PoliticalParty($attributes + ['country_id' => ($attributes['country_id'] ?? $this->country()->id), 'name' => 'Test Party Alpha']);
        $party->slug = PoliticalParty::uniqueSlug($party->name);
        $party->status = 'draft';
        $party->save();

        return $live ? $this->makeLive($party) : $party;
    }

    protected function election(array $attributes = [], bool $live = false): Election
    {
        $election = new Election($attributes + ['country_id' => $this->country()->id, 'name' => 'Test Election Alpha', 'election_type' => 'other']);
        $election->slug = Election::uniqueSlug($election->name);
        $election->status = 'draft';
        $election->save();

        return $live ? $this->makeLive($election) : $election;
    }

    /** Give a record an official source, verify it and publish it, the way the newsroom workflow would. */
    protected function makeLive(PoliticalParty|Election|\App\Models\PoliticalFigure|\App\Models\Legislation $record): PoliticalParty|Election|\App\Models\PoliticalFigure|\App\Models\Legislation
    {
        $source = new DataSource(['source_name' => 'Test Official Source', 'url' => 'https://example.invalid/source', 'retrieved_on' => '2026-01-15']);
        $source->sourceable()->associate($record);
        $source->save();
        $record->forceFill(['status' => 'published', 'published_at' => now(), 'verified_at' => now()])->save();

        return $record;
    }

    protected function electionResult(Election $election, array $attributes = []): ElectionResult
    {
        $result = new ElectionResult($attributes + [
            'candidate_name' => 'Test Candidate Alpha',
            'constituency' => 'Test Constituency One',
            'votes' => 1,
            'result_status' => 'provisional',
            'source_name' => 'Test Result Source',
            'retrieved_at' => '2026-01-16 00:00:00',
        ]);
        $result->election_id = $election->id;
        $result->save();

        return $result;
    }
}
