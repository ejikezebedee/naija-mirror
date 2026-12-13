<?php

namespace Tests\Feature\Newsroom;

use App\Models\Article;
use App\Services\Search\SearchIndex;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Owner decision of 2026-12-13: readers see no "written by AI" or "prepared with AI assistance" wording on a story, in its
 * feed entry or in its structured data. The internal ai_generated flag and the stored body stay as they are.
 */
class NoAiReaderLabelTest extends TestCase
{
    use NewsroomApiHelpers;
    use RefreshDatabase;

    private const AI_SENTENCE = 'This report was prepared with AI assistance and checked against the sources listed.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNewsroom();
        $this->fakeWeb();
        config(['site.indexable' => true]);
    }

    private function assertNoAiWording(string $text, string $where): void
    {
        foreach (['written by AI', 'help of AI', 'prepared with AI assistance', 'AI assistance'] as $phrase) {
            $this->assertStringNotContainsStringIgnoringCase($phrase, $text, $where.' contains "'.$phrase.'"');
        }
    }

    public function test_a_published_newsroom_story_its_feed_and_its_structured_data_carry_no_ai_wording(): void
    {
        $body = self::BODY."\n\n*".self::AI_SENTENCE.'*';
        $id = $this->verifiedPackage(['body' => $body]);
        $response = $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertOk();
        $article = Article::query()->findOrFail($response->json('article.id'));
        $this->assertTrue($article->ai_generated, 'the internal flag stays');
        $this->assertStringContainsString(self::AI_SENTENCE, (string) $article->body, 'the stored body is not rewritten');

        $page = $this->get(route('article', $article->slug))->assertOk()->getContent();
        $this->assertNoAiWording($page, 'the story page');
        $this->assertStringContainsString('The Naija Mirror Newsroom', $page, 'the newsroom byline stays');
        $this->assertStringContainsString('Spotted an error?', $page);
        $this->assertStringContainsString('lending benchmark', $page);
        $this->assertGreaterThan(0, preg_match_all('#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $page, $m), 'the page has structured data');
        $this->assertNoAiWording(implode("\n", $m[1]), 'the structured data');

        $feed = $this->get(route('feed'))->assertOk()->getContent();
        $this->assertStringContainsString($article->title, $feed);
        $this->assertNoAiWording($feed, 'the RSS feed');

        $this->assertNoAiWording(json_encode(app(SearchIndex::class)->document($article), JSON_THROW_ON_ERROR), 'the search document');
    }

    public function test_an_older_ai_story_in_plain_text_shows_no_ai_sentence_either(): void
    {
        $story = $this->published($this->desk, null, ['slug' => 'older-ai-story', 'ai_generated' => true, 'body_format' => 'text',
            'body' => "First paragraph of the report.\n\n".self::AI_SENTENCE]);

        $page = $this->get(route('article', $story->slug))->assertOk()->getContent();
        $this->assertNoAiWording($page, 'the story page');
        $this->assertStringContainsString('First paragraph of the report.', $page);
    }

    public function test_the_sentence_inside_a_paragraph_with_other_text_is_not_removed(): void
    {
        $text = "Reporters said the sentence \"".self::AI_SENTENCE."\" appeared in a leaked memo.";
        $this->assertSame($text, \App\Services\Newsroom\TextChecks::withoutAiNote($text));
        $this->assertSame('Story.', \App\Services\Newsroom\TextChecks::withoutAiNote("Story.\n\n_".self::AI_SENTENCE.'_'));
        // Emphasis inside the sentence or doubled spaces do not keep it on the page.
        $this->assertSame('Story.', \App\Services\Newsroom\TextChecks::withoutAiNote("Story.\n\nThis report was prepared with *AI* assistance and  checked against the sources listed."));
        $this->assertSame('Story.', \App\Services\Newsroom\TextChecks::withoutAiNote("Story.\n\n**This report was prepared with AI\u{00A0}assistance and checked against the sources listed.**"));
    }
}
