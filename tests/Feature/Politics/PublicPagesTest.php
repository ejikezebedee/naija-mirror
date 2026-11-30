<?php

namespace Tests\Feature\Politics;

use App\Enums\Role;
use App\Models\Legislation;
use App\Models\LegislationEvent;
use App\Models\PoliticalFigure;

class PublicPagesTest extends PoliticsTestCase
{
    public function test_hub_explains_the_database_and_lists_only_public_records(): void
    {
        $this->party(['name' => 'Test Party Hidden']);
        $this->party(['name' => 'Test Party Visible'], true);

        $this->get('/politics/data')->assertOk()
            ->assertSee('Political database')
            ->assertSee('official source')
            ->assertSee('Test Party Visible')
            ->assertDontSee('Test Party Hidden');
    }

    public function test_unpublished_and_unverified_records_are_404(): void
    {
        $draft = $this->party(['name' => 'Test Party Draft']);
        $unverified = $this->party(['name' => 'Test Party Unverified']);
        $unverified->forceFill(['status' => 'published', 'published_at' => now()])->save();
        $unpublished = $this->makeLive($this->party(['name' => 'Test Party Withdrawn']));
        $unpublished->forceFill(['status' => 'unpublished'])->save();

        foreach ([$draft, $unverified, $unpublished] as $party) {
            $this->get('/politics/data/parties/'.$party->slug)->assertNotFound();
        }

        $election = $this->election(['name' => 'Test Election Draft']);
        $this->get('/politics/data/elections/'.$election->slug)->assertNotFound();
        $this->get('/politics/data/people/missing')->assertNotFound();
        $this->get('/politics/data/legislation/missing')->assertNotFound();
    }

    public function test_published_record_shows_source_retrieved_date_and_verification(): void
    {
        $party = $this->makeLive($this->party(['name' => 'Test Party Alpha', 'summary' => 'A plain description.']));

        $this->get('/politics/data/parties/'.$party->slug)->assertOk()
            ->assertSee('Test Official Source')
            ->assertSee('https://example.invalid/source', false)
            ->assertSee('15 January 2026')
            ->assertSee('Verified by The Naija Mirror on')
            ->assertSee('Summary by The Naija Mirror')
            ->assertSee('<link rel="canonical" href="'.route('politics.data.party', $party->slug).'"', false);
    }

    public function test_html_in_names_is_escaped(): void
    {
        $party = $this->makeLive($this->party(['name' => '<script>alert(1)</script> Party', 'summary' => '<img src=x onerror=alert(1)>']));

        $this->get('/politics/data/parties/'.$party->slug)->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('<img src=x', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt; Party', false);
        $this->get('/politics/data')->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_unverified_results_are_hidden_and_verified_ones_show_their_status_in_words(): void
    {
        $election = $this->election(['name' => 'Test Election Alpha'], true);
        $this->electionResult($election, ['candidate_name' => 'Test Candidate Hidden'])->save();
        $this->electionResult($election, ['candidate_name' => 'Test Candidate Shown', 'votes' => 7, 'result_status' => 'provisional'])
            ->forceFill(['verified_at' => now()])->save();
        $this->electionResult($election, ['candidate_name' => 'Test Candidate Certified', 'votes' => 9, 'result_status' => 'certified'])
            ->forceFill(['verified_at' => now()])->save();

        $page = $this->get('/politics/data/elections/'.$election->slug)->assertOk();
        $page->assertSee('Test Candidate Shown')
            ->assertSee('Provisional (not final)')
            ->assertSee('Provisional figures are not final')
            ->assertSee('Certified')
            ->assertSee('Test Constituency One')
            ->assertSee('Test Result Source')
            ->assertSee('retrieved 16 January 2026')
            ->assertDontSee('Test Candidate Hidden');
    }

    public function test_election_without_verified_results_says_so(): void
    {
        $election = $this->election([], true);
        $this->electionResult($election);

        $this->get('/politics/data/elections/'.$election->slug)->assertOk()->assertSee('No verified results are published');
    }

    public function test_bill_page_shows_stage_timeline(): void
    {
        $country = $this->country();
        $bill = new Legislation(['country_id' => $country->id, 'title' => 'Test Bill Alpha', 'current_stage' => 'second_reading', 'bill_number' => 'TB-1']);
        $bill->slug = Legislation::uniqueSlug($bill->title);
        $bill->status = 'draft';
        $bill->save();
        $this->makeLive($bill);
        foreach ([['introduced', '2026-01-10'], ['first_reading', '2026-02-10']] as [$stage, $date]) {
            $event = new LegislationEvent(['stage' => $stage, 'occurred_on' => $date, 'source_name' => 'Test Event Source']);
            $event->legislation_id = $bill->id;
            $event->save();
        }

        $this->get('/politics/data/legislation/'.$bill->slug)->assertOk()
            ->assertSeeInOrder(['10 January 2026', 'Introduced', '10 February 2026', 'First reading'], false)
            ->assertSee('Second reading')
            ->assertSee('Test Event Source');
    }

    public function test_legislation_index_filters_by_country_and_stage_and_validates_input(): void
    {
        $alpha = $this->country('Test Country Alpha', 'ZA');
        $beta = $this->country('Test Country Beta', 'ZB');
        foreach ([[$alpha, 'Test Bill In Alpha', 'introduced'], [$beta, 'Test Bill In Beta', 'enacted']] as [$country, $title, $stage]) {
            $bill = new Legislation(['country_id' => $country->id, 'title' => $title, 'current_stage' => $stage]);
            $bill->slug = Legislation::uniqueSlug($title);
            $bill->status = 'draft';
            $bill->save();
            $this->makeLive($bill);
        }

        $this->get('/politics/data/legislation?country=test-country-alpha')->assertOk()
            ->assertSee('Test Bill In Alpha')->assertDontSee('Test Bill In Beta');
        $this->get('/politics/data/legislation?stage=enacted')->assertOk()
            ->assertSee('Test Bill In Beta')->assertDontSee('Test Bill In Alpha');
        $this->get('/politics/data/legislation?stage=bogus')->assertStatus(422)->assertSee('That stage is not recognised');
        $this->get('/politics/data/legislation?country='.str_repeat('x', 200))->assertStatus(422);
    }

    public function test_related_coverage_lists_only_visible_articles(): void
    {
        $author = $this->staff(Role::Editor);
        $party = $this->makeLive($this->party());
        $visible = $this->published($author, null, ['title' => 'Visible Test Story']);
        $draft = $this->article($author, null, ['title' => 'Draft Test Story']);
        $party->articles()->attach([$visible->id, $draft->id]);

        $this->get('/politics/data/parties/'.$party->slug)->assertOk()
            ->assertSee('Related coverage')->assertSee('Visible Test Story')->assertDontSee('Draft Test Story');
    }

    public function test_person_page_names_the_party_only_when_the_party_is_public(): void
    {
        $hiddenParty = $this->party(['name' => 'Test Party Hidden']);
        $person = new PoliticalFigure(['name' => 'Test Person Alpha', 'party_id' => $hiddenParty->id, 'biography' => 'A short biography.']);
        $person->slug = PoliticalFigure::uniqueSlug($person->name);
        $person->status = 'draft';
        $person->save();
        $this->makeLive($person);

        $this->get('/politics/data/people/'.$person->slug)->assertOk()
            ->assertSee('Test Person Alpha')
            ->assertSee('Biography (summary by The Naija Mirror)')
            ->assertDontSee('Test Party Hidden');
    }

    public function test_country_page_lists_public_records_and_hides_the_rest(): void
    {
        $country = $this->country();
        $this->party(['country_id' => $country->id, 'name' => 'Test Party Hidden']);
        $this->makeLive($this->party(['country_id' => $country->id, 'name' => 'Test Party Visible']));

        $this->get('/politics/data/countries/'.$country->slug)->assertOk()
            ->assertSee('Test Party Visible')->assertDontSee('Test Party Hidden');
        $this->get('/politics/data/countries/nowhere')->assertNotFound();
    }
}
