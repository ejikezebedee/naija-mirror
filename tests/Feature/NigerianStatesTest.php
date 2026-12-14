<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Tag;
use App\Support\NigerianStates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Nigeria's 36 states and the FCT (SEO programme, phase 8): pages built on the existing topics, noindex and out of
 * the sitemap until they have three public stories; a state topic forwards to its state page.
 */
class NigerianStatesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['site.indexable' => true]);
    }

    private function tag(string $slug, string $name): Tag
    {
        return Tag::query()->firstOrCreate(['slug' => $slug], ['name' => $name]);
    }

    private function stories(int $count, Tag $tag): void
    {
        $author = $this->staff(Role::Editor);
        for ($i = 0; $i < $count; $i++) {
            $this->published($author, $this->category('states-desk'), ['title' => 'State story '.$tag->slug.' '.$i])->tags()->attach($tag);
        }
    }

    public function test_all_thirty_six_states_and_the_fct_have_a_page_that_is_noindex_while_empty(): void
    {
        $this->assertCount(37, NigerianStates::all());
        foreach (array_keys(NigerianStates::all()) as $slug) {
            $this->get(route('nigeria.state', $slug))->assertOk()->assertSee('noindex,follow', false);
        }
        $this->get(route('nigeria.state', 'fct'))->assertSee('Federal Capital Territory');
        $this->get(route('nigeria.state', 'imo'))->assertSee('Imo State');
        $this->get('/countries/nigeria/atlantis')->assertNotFound();

        $list = $this->get(route('nigeria.states'))->assertOk()->assertSee('noindex,follow', false)->assertSee('no stories yet');
        $list->assertSee('Akwa Ibom State')->assertSee('Zamfara State');
        $xml = $this->get('/sitemaps/pages.xml')->assertOk()->getContent();
        $this->assertStringNotContainsString('/countries/nigeria/', $xml);
    }

    public function test_a_state_page_becomes_indexable_and_listed_with_three_real_stories(): void
    {
        $imo = $this->tag('imo-state', 'Imo State');
        $this->stories(2, $imo);
        $this->get(route('nigeria.state', 'imo'))->assertSee('noindex,follow', false)->assertSee('State story imo-state 1');

        $this->stories(1, $this->tag('imo', 'Imo'));
        $page = $this->get(route('nigeria.state', 'imo'))->assertOk();
        $page->assertDontSee('noindex', false)->assertSee('index,follow', false);
        $this->get(route('nigeria.states'))->assertDontSee('noindex', false)->assertSee('3 stories');

        $xml = $this->get('/sitemaps/pages.xml')->assertOk()->getContent();
        $this->assertStringContainsString(route('nigeria.state', 'imo'), $xml);
        $this->assertStringContainsString(route('nigeria.states'), $xml);
        $this->assertStringNotContainsString(route('nigeria.state', 'lagos'), $xml);
        // Listed once, as the state page, never also as a topic page.
        $this->assertStringNotContainsString('/topics/imo', $xml);
    }

    public function test_state_topics_forward_to_the_state_page_and_shared_slugs_stay_put(): void
    {
        $this->get('/topics/'.$this->tag('lagos', 'Lagos')->slug)->assertRedirect(route('nigeria.state', 'lagos'))->assertStatus(301);
        $this->get('/topics/'.$this->tag('niger-state', 'Niger State')->slug)->assertRedirect(route('nigeria.state', 'niger'));
        $this->get('/topics/'.$this->tag('abuja', 'Abuja')->slug)->assertRedirect(route('nigeria.state', 'fct'));

        // "niger" is the country; a topic that only shares a state's slug keeps its own page.
        $this->assertNull(NigerianStates::stateOfTag($this->tag('niger', 'Niger')));
        $this->get('/topics/'.$this->tag('delta', 'Delta Airlines')->slug)->assertOk();
    }

    public function test_the_nigeria_page_links_to_the_states(): void
    {
        $this->get(route('country', 'nigeria'))->assertOk()->assertSee(route('nigeria.states'), false);
        $this->get(route('country', 'ghana'))->assertOk()->assertDontSee(route('nigeria.states'), false);
    }
}
