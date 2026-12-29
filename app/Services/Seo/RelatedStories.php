<?php

namespace App\Services\Seo;

use App\Enums\ArticleKind;
use App\Models\Article;
use App\Services\Content\AlsoRead\AlsoRead;
use App\Services\ContentCache;
use App\Support\TransferMirror;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Automatic internal links between related stories (register item ENG-08).
 *
 * The method is the weighted related-posts scoring long used by publishing systems (WordPress's YARPP: shared tags and
 * categories with weights and a match threshold) on the site's own topics and sections, with these limits:
 *  - Score: TOPIC_WEIGHT for every topic two stories share, SECTION_WEIGHT when they are in the same section; ties go to
 *    the newer story. Candidates: the newest TOPIC_POOL stories sharing a topic and the newest SECTION_POOL of the section.
 *  - In the text ("Also read:", App\Services\Content\AlsoRead\AlsoRead): at most IN_BODY links, only to a strong match
 *    (two shared topics, or one plus the same section) that search engines may index (Article::indexable(): never a
 *    story an editor set to noindex), only where the story has room between its paragraphs, and never in paid, live,
 *    fact-check or podcast stories.
 *  - Under the text ("Related reporting"): at most GRID more stories, never one already linked in the text.
 *  - So a story carries at most IN_BODY + GRID automatic links, each to a different story.
 *  - The link text is always the other story's full headline: no keyword anchors, no keyword lists, nothing added to the
 *    story's words (Google's link guidance: descriptive anchor text, no keyword stuffing).
 *  - Never linked: the story itself, a story the reporter already links in the text, paid content, podcast episodes and
 *    anything that is not public (Article::visible()).
 */
class RelatedStories
{
    public const IN_BODY = 2;

    public const GRID = 4;

    public const TOPIC_WEIGHT = 3;

    public const SECTION_WEIGHT = 1;

    public const TOPIC_POOL = 40;

    public const SECTION_POOL = 20;

    /** Stories that are never a target. */
    public const NOT_LINKED = [ArticleKind::Sponsored, ArticleKind::Podcast];

    /** Stories whose text never gets an automatic link (paid content stays as the sponsor approved it). */
    public const NO_LINKS_IN_TEXT = [ArticleKind::Sponsored, ArticleKind::Live, ArticleKind::FactCheck, ArticleKind::Podcast];

    public function __construct(private readonly ContentCache $cache, private readonly ArticleSeoInspector $inspector) {}

    /**
     * The story's automatic links, kept for the current content version (a publish, edit or unpublish anywhere starts
     * a new one, so a link never outlives its target's publication).
     *
     * @return array{in_body: Collection<int, Article>, grid: Collection<int, Article>}
     */
    public function for(Article $article): array
    {
        return $this->cache->remember('related:v4:'.$article->id, fn () => $this->choose($article));
    }

    /**
     * The links in the form ContentRenderer::renderArticle places them.
     *
     * @param  Collection<int, Article>  $stories
     * @return list<array{url: string, title: string}>
     */
    public static function asLinks(Collection $stories): array
    {
        return $stories->map(fn (Article $a) => ['url' => $a->url(), 'title' => (string) $a->title])->values()->all();
    }

    /**
     * For the SEO page: how the automatic links cover the newest $sample stories that can carry them (counted with the
     * same choice the story pages make, never estimated).
     *
     * @return array{stories: int, with_related: int, with_text_links: int, without: int}
     */
    public function coverage(int $sample = 50): array
    {
        $stories = TransferMirror::hideWhenOff(Article::query()->visible())->whereNotIn('kind', array_map(fn (ArticleKind $k) => $k->value, self::NOT_LINKED))
            ->with(['category', 'tags'])->orderByDesc('publish_at')->orderByDesc('id')->limit($sample)->get();
        $withRelated = $withText = 0;
        foreach ($stories as $story) {
            $links = $this->for($story);
            $withText += $links['in_body']->isNotEmpty() ? 1 : 0;
            $withRelated += $links['in_body']->isNotEmpty() || $links['grid']->isNotEmpty() ? 1 : 0;
        }

        return ['stories' => $stories->count(), 'with_related' => $withRelated, 'with_text_links' => $withText, 'without' => $stories->count() - $withRelated];
    }

    /** @return array{in_body: Collection<int, Article>, grid: Collection<int, Article>} */
    private function choose(Article $article): array
    {
        $topicIds = $article->relationLoaded('tags') ? $article->tags->modelKeys() : $article->tags()->pluck('tags.id')->all();
        $linked = $this->inspector->outgoingSlugs($article);
        $base = fn (): Builder => TransferMirror::hideWhenOff(Article::query()->visible())
            ->whereNotIn('articles.kind', array_map(fn (ArticleKind $k) => $k->value, self::NOT_LINKED))
            ->whereKeyNot($article->id)
            ->when($linked !== [], fn (Builder $q) => $q->whereNotIn('articles.slug', $linked))
            ->with(['category.parent', 'author', 'leadMedia', 'audio'])
            ->when($topicIds !== [], fn (Builder $q) => $q->withCount(['tags as shared_topics' => fn (Builder $t) => $t->whereIn('tags.id', $topicIds)]))
            ->orderByDesc('publish_at')->orderByDesc('id');

        $byTopic = $topicIds === [] ? collect() : $base()->whereHas('tags', fn (Builder $t) => $t->whereIn('tags.id', $topicIds))->limit(self::TOPIC_POOL)->get();
        $bySection = $base()->where('category_id', $article->category_id)->limit(self::SECTION_POOL)->get();

        $scored = $byTopic->concat($bySection)->unique('id')
            ->map(fn (Article $candidate) => [
                'story' => $candidate,
                'topics' => (int) ($candidate->shared_topics ?? 0),
                'section' => $candidate->category_id === $article->category_id,
            ])
            ->sort(function (array $a, array $b) {
                return [self::score($b), $b['story']->publish_at?->getTimestamp() ?? 0, $b['story']->id]
                    <=> [self::score($a), $a['story']->publish_at?->getTimestamp() ?? 0, $a['story']->id];
            })->values();

        $room = in_array($article->kind, self::NO_LINKS_IN_TEXT, true) ? 0 : AlsoRead::slots(AlsoRead::paragraphs($article), self::IN_BODY);
        $inBody = $scored->filter(fn (array $c) => (bool) $c['story']->indexable && ! self::unfinished($c['story']) && ($c['topics'] >= 2 || ($c['topics'] >= 1 && $c['section'])))
            ->take($room)->pluck('story');
        $grid = $scored->pluck('story')->reject(fn (Article $a) => $inBody->contains('id', $a->id))->take(self::GRID);

        return ['in_body' => $inBody->values(), 'grid' => $grid->values()];
    }

    /** A transfer that is not at its end: a link in the text is a bare headline and cannot carry the sign, so it goes to the grid, which prints it. */
    private static function unfinished(Article $story): bool
    {
        return ! in_array($story->transferSign(), [null, ...TransferMirror::FINISHED], true);
    }

    /** @param array{topics: int, section: bool} $candidate */
    private static function score(array $candidate): int
    {
        return self::TOPIC_WEIGHT * $candidate['topics'] + ($candidate['section'] ? self::SECTION_WEIGHT : 0);
    }
}
