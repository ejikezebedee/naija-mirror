<?php

namespace Tests\Feature\Politics;

use App\Enums\Role;
use App\Models\DataSource;
use App\Models\PoliticalFigure;
use App\Models\PoliticalInstitution;
use App\Models\PoliticalOffice;
use Illuminate\Database\Eloquent\Model;

class DirectoryTest extends PoliticsTestCase
{
    private function live(Model $record): Model
    {
        $source = new DataSource(['source_name' => 'Test Official Source', 'url' => 'https://example.invalid/source', 'retrieved_on' => '2026-01-15']);
        $source->sourceable()->associate($record);
        $source->save();
        $record->forceFill(['status' => 'published', 'published_at' => now(), 'verified_at' => now()])->save();

        return $record;
    }

    private function person(string $name, array $attributes = []): PoliticalFigure
    {
        $person = new PoliticalFigure($attributes + ['country_id' => $this->country()->id, 'name' => $name]);
        $person->slug = PoliticalFigure::uniqueSlug($name);
        $person->status = 'draft';
        $person->save();

        return $person;
    }

    private function institution(string $name, string $branch = 'legislature'): PoliticalInstitution
    {
        $institution = new PoliticalInstitution(['country_id' => $this->country()->id, 'name' => $name, 'branch' => $branch]);
        $institution->slug = PoliticalInstitution::uniqueSlug($name);
        $institution->status = 'draft';
        $institution->save();

        return $institution;
    }

    private function office(PoliticalFigure $person, ?PoliticalInstitution $institution, string $title, ?string $from, ?string $to): PoliticalOffice
    {
        $office = new PoliticalOffice(['figure_id' => $person->id, 'institution_id' => $institution?->id, 'title' => $title, 'started_on' => $from, 'ended_on' => $to]);
        $office->slug = PoliticalOffice::uniqueSlug($title);
        $office->status = 'draft';
        $office->save();

        return $office;
    }

    public function test_institution_page_lists_current_and_former_officeholders_that_are_published(): void
    {
        $house = $this->live($this->institution('Test Assembly Alpha'));
        $current = $this->live($this->person('Test Person Current'));
        $former = $this->live($this->person('Test Person Former'));
        $hidden = $this->person('Test Person Unverified');
        $this->live($this->office($current, $house, 'Speaker of Test Assembly', '2023-06-13', null));
        $this->live($this->office($former, $house, 'Speaker of Test Assembly', '2019-06-11', '2023-06-12'));
        $this->live($this->office($hidden, $house, 'Clerk of Test Assembly', '2020-01-01', null));
        $this->office($current, $house, 'Draft office', '2018-01-01', '2019-01-01');

        $this->get('/politics/data/institutions/'.$house->slug)->assertOk()
            ->assertSeeInOrder(['Current officeholders', 'Test Person Current', 'Since 13 Jun 2023', 'Former officeholders', 'Test Person Former', '11 Jun 2019 – 12 Jun 2023'])
            ->assertDontSee('Test Person Unverified')->assertDontSee('Draft office');

        $this->get('/politics/data/people/'.$current->slug)->assertOk()->assertSee('Current offices')->assertSee('Speaker of Test Assembly');
        $this->get('/politics/data/institutions/'.$this->institution('Unpublished Body')->slug)->assertNotFound();
    }

    public function test_search_finds_only_live_records_and_applies_filters(): void
    {
        $party = $this->party(['name' => 'Test Party Gamma'], live: true);
        $this->live($this->person('Test Person Searchable', ['party_id' => $party->id, 'current_role' => 'Senator']));
        $this->person('Test Person Searchable Draft');
        $this->live($this->institution('Test Electoral Commission', 'electoral'));
        $this->live($this->institution('Test Supreme Court', 'judiciary'));

        $this->get('/politics/data/search?q=Searchable')->assertOk()
            ->assertSee('Test Person Searchable')->assertDontSee('Test Person Searchable Draft');
        $this->get('/politics/data/search?type=people&party='.$party->slug)->assertOk()->assertSee('Test Person Searchable');
        $this->get('/politics/data/search?type=institutions&branch=judiciary')->assertOk()
            ->assertSee('Test Supreme Court')->assertDontSee('Test Electoral Commission');
        $this->get('/politics/data/search?q=%25')->assertOk()->assertSee('No verified records match');
        $this->get('/politics/data/search?type=bogus')->assertStatus(422)->assertSee('were not recognised');

        // A draft party answers exactly like a party that does not exist.
        $draft = $this->party(['name' => 'Test Party Draft']);
        $this->get('/politics/data/search?party='.$draft->slug)->assertStatus(422);
        $this->get('/politics/data/search?party=no-such-party')->assertStatus(422);
        $this->get('/politics/data')->assertOk()->assertSee('Search people, parties, institutions');
    }

    public function test_newsroom_can_create_institutions_and_terms_through_the_generic_editor(): void
    {
        $editor = $this->staff(Role::Editor);
        $person = $this->person('Test Person Officeholder');

        $this->signIn($editor)->post('/admin/politics/institutions', [
            'country_id' => $this->country()->id, 'name' => 'Test Ministry of Records', 'branch' => 'executive',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $institution = PoliticalInstitution::query()->where('name', 'Test Ministry of Records')->sole();
        $this->assertSame('draft', $institution->status);

        $this->post('/admin/politics/offices', [
            'figure_id' => $person->id, 'title' => 'Minister of Records', 'institution_id' => $institution->id,
            'started_on' => '2024-01-02', 'ended_on' => '2023-01-01',
        ])->assertSessionHasErrors('ended_on');
        $this->post('/admin/politics/offices', [
            'figure_id' => $person->id, 'title' => 'Minister of Records', 'institution_id' => $institution->id, 'started_on' => '2024-01-02',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue(PoliticalOffice::query()->where('title', 'Minister of Records')->sole()->isCurrent());

        $this->get('/admin/politics/institutions')->assertOk()->assertSee('Test Ministry of Records');
        $this->get('/admin/politics/offices')->assertOk()->assertSee('Minister of Records');
    }
}
