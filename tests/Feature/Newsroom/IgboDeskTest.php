<?php

namespace Tests\Feature\Newsroom;

use App\Models\Article;
use App\Models\NewsroomPackage;
use App\Services\Newsroom\DeskSections;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Igbo desk on the automated newsroom (owner's request of 2026-12-12): the igbo section and its sub-sections are
 * open under the ordinary rules, no editorials there, neutrality for Igbo politics and courts, and `also_in` cross-lists
 * a story filed elsewhere. SIMULATION: source pages come from Http::fake.
 */
class IgboDeskTest extends TestCase
{
    use NewsroomApiHelpers;
    use RefreshDatabase;

    private const NEUTRAL = ['claims_attributed' => true, 'sides_represented' => true, 'no_loaded_language' => true, 'facts_separate_from_analysis' => true];

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->setUpNewsroom();
        $this->fakeWeb();
    }

    /** @return array<string, mixed> */
    private function check(array $overrides): array
    {
        return $this->api('POST', '/packages/check', $this->validPackage($overrides), $this->researchSecret)->assertOk()->json();
    }

    public function test_desk_sections_accept_igbo_and_its_sub_sections(): void
    {
        $this->assertContains('igbo', DeskSections::allowed());
        $this->assertSame([], DeskSections::problems(['section' => 'igbo', 'kind' => 'news']));
        $this->assertSame([], DeskSections::problems(['section' => 'igbo-heritage', 'kind' => 'news']));
        $this->assertContains('igbo', $this->api('GET', '/status', [], $this->researchSecret)->assertOk()->json('sections.allowed'));

        $this->assertTrue($this->check(['section' => 'igbo-heritage'])['gates']['G7']['pass']);
        $this->assertTrue($this->check(['section' => 'south-east'])['ok']);
        // Igbo politics and courts need the neutrality checklist, like Politics.
        $this->assertFalse($this->check(['section' => 'igbo-politics'])['gates']['G7']['pass']);
        $this->assertTrue($this->check(['section' => 'igbo-politics', 'neutrality' => self::NEUTRAL])['gates']['G7']['pass']);
        // News only: no editorials in the Igbo section.
        $opinion = $this->check(['section' => 'igbo-culture', 'kind' => 'opinion', 'neutrality' => self::NEUTRAL]);
        $this->assertStringContainsString('writes no editorials in section "igbo-culture"', implode(' ', $opinion['gates']['G7']['reasons']));
    }

    public function test_an_opinion_piece_cannot_reach_a_news_only_igbo_page_through_also_in(): void
    {
        $this->assertSame([], DeskSections::problems(['section' => 'politics', 'kind' => 'news', 'also_in' => ['igbo']]));
        $reasons = DeskSections::problems(['section' => 'politics', 'kind' => 'opinion', 'also_in' => ['igbo-culture']]);
        $this->assertNotSame([], $reasons);
        $this->assertStringContainsString('no editorials', implode(' ', $reasons));
    }

    public function test_also_in_is_checked_and_needs_neutrality_for_igbo_politics(): void
    {
        $this->api('POST', '/packages/check', $this->validPackage(['also_in' => ['business']]), $this->researchSecret)
            ->assertStatus(422)->assertJsonValidationErrors('also_in.0');
        $this->api('POST', '/packages/check', $this->validPackage(['also_in' => ['igbo', 'south-east', 'igbo-diaspora']]), $this->researchSecret)
            ->assertStatus(422)->assertJsonValidationErrors('also_in');
        $this->assertFalse($this->check(['also_in' => ['igbo-politics']])['gates']['G7']['pass']);
        $this->assertTrue($this->check(['also_in' => ['igbo-politics'], 'neutrality' => self::NEUTRAL])['gates']['G7']['pass']);
        // Without also_in the package (and its content hash) is what it was before the field existed.
        $id = $this->verifiedPackage();
        $this->assertArrayNotHasKey('also_in', NewsroomPackage::query()->findOrFail($id)->payload);
    }

    public function test_also_in_puts_a_published_story_on_the_igbo_pages(): void
    {
        $id = $this->verifiedPackage(['also_in' => ['south-east']]);
        $articleId = (int) $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertOk()->json('article.id');

        $article = Article::query()->with(['tags', 'category'])->findOrFail($articleId);
        $this->assertSame('business', $article->category->slug);
        $this->assertSame(['south-east'], $article->tags->pluck('slug')->all());
        $this->get('/sections/south-east')->assertOk()->assertSee($article->title);
        $this->get('/sections/igbo')->assertOk()->assertSee($article->title);
        $this->get('/sections/business')->assertOk()->assertSee($article->title);
        $this->get('/sections/igbo-diaspora')->assertOk()->assertDontSee($article->title);
    }
}
