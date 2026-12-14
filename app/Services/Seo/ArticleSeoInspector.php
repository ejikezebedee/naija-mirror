<?php

namespace App\Services\Seo;

use App\Enums\ArticleKind;
use App\Models\Article;
use App\Models\Media;
use App\Services\Content\ContentRenderer;
use Illuminate\Support\Facades\DB;

/**
 * Search checks for one story, shown to editors beside the story and summed up on the
 * SEO page. They are advice: nothing here holds, blocks or changes a story, and the
 * automatic newsroom publishes exactly as before (owner decision, 2026-12-13).
 *
 * Levels: "error" (shown as "Must fix": readers or Google get something broken or
 * misleading), "warn" ("Recommendation") and "info" ("Note").
 */
class ArticleSeoInspector
{
    /**
     * Length of the whole title shown in results (the story's title plus " | The Naija Mirror"), above which it may be
     * cut short. Google sets no fixed limit (it cuts titles to fit the screen width); this is our own guide, and the
     * editor's search preview uses the same number.
     */
    public const TITLE_MAX = 65;

    /** All-capital words this long or longer count as shouting; shorter ones (INEC, APC, NNPC, IPOB) are acronyms. */
    private const SHOUTED_WORD_MIN = 6;

    /** Shown under the checks: the lengths and word counts are the newsroom's own guides. */
    public const HOUSE_GUIDELINES_NOTE = 'Title and description lengths, the 250-word mark and the photo width are our own house guidelines, not Google requirements.';

    public const DESCRIPTION_MIN = 70;

    public const DESCRIPTION_MAX = 170;

    public const THIN_WORDS = 250;

    public const DISCOVER_WIDTH = 1200;

    /** Phrases that promise more than a news headline should. Matched case-insensitively. */
    private const BAIT = ["you won't believe", 'you will not believe', 'will shock you', 'shocking', 'jaw-dropping', 'what happened next', 'mind-blowing', 'here is why you'];

    public const LABELS = ['error' => 'Must fix', 'warn' => 'Recommendation', 'info' => 'Note'];

    /** The label shown for a level, on the editor's checks and on the SEO page ("Fine" for a passed site check). */
    public static function label(string $level): string
    {
        return self::LABELS[$level] ?? ($level === 'ok' ? 'Fine' : ucfirst($level));
    }

    /** What the public page adds after the story's title in its <title> (see article.blade.php). */
    public static function titleSuffix(): string
    {
        return ' | '.config('app.name');
    }

    /** The longest story title (or SEO title) whose full result title stays within TITLE_MAX. */
    public static function titleBudget(): int
    {
        return max(1, self::TITLE_MAX - mb_strlen(self::titleSuffix()));
    }

    /**
     * @param  array{titleTaken?: bool, descriptionTaken?: bool, visibleSlugs?: array<string, mixed>}  $context
     *                                                                                                          Site-wide facts the SEO page already knows; when absent they are looked up.
     * @return list<array{0: string, 1: string}> [level, message]
     */
    public function inspect(Article $article, array $context = []): array
    {
        $issues = [];
        $title = self::searchTitle($article);
        $description = self::searchDescription($article);

        if ($title === '') {
            $issues[] = ['error', 'The story has no headline.'];
        } elseif (mb_strlen($full = $title.self::titleSuffix()) > self::TITLE_MAX) {
            $issues[] = ['warn', 'The title in search results ("'.mb_strimwidth($full, 0, 40, '…').'") is '.mb_strlen($full).' characters and may be cut short (Google cuts titles to fit the screen width). An SEO title of up to about '.self::titleBudget().' characters avoids that.'];
        }
        if ($title !== '' && ($context['titleTaken'] ?? $this->titleTaken($article, $title))) {
            $issues[] = ['error', 'Another public story has the same title. Give this one its own SEO title.'];
        }
        foreach ($this->baitSignals($title) as $signal) {
            $issues[] = ['warn', $signal];
        }

        if ($description === '') {
            $issues[] = ['warn', 'No meta description or standfirst: Google will pick a sentence from the page.'];
        } elseif (mb_strlen($description) < self::DESCRIPTION_MIN) {
            $issues[] = ['warn', 'Meta description is short ('.mb_strlen($description).' characters).'];
        } elseif (mb_strlen($description) > self::DESCRIPTION_MAX) {
            $issues[] = ['warn', 'Meta description is long ('.mb_strlen($description).' characters).'];
        }
        if ($description !== '' && ($context['descriptionTaken'] ?? $this->descriptionTaken($article, $description))) {
            $issues[] = ['warn', 'Another public story has the same meta description.'];
        }

        if ($article->word_count > 0 && $article->word_count < self::THIN_WORDS && ! in_array($article->kind, [ArticleKind::Live, ArticleKind::Podcast], true)) {
            $issues[] = ['warn', 'Short story: '.$article->word_count.' words.'];
        }
        if (in_array($article->kind, [ArticleKind::News, ArticleKind::Analysis, ArticleKind::FactCheck, ArticleKind::Explainer], true)
            && blank($article->sources) && ! $this->hasSourceRecords($article)) {
            $issues[] = ['error', 'No sources cited.'];
        }

        $lead = $article->leadMedia;
        if (! $lead || ! $lead->isPublic()) {
            $issues[] = ['warn', 'No approved lead photo. A large photo helps the story show in Top stories and Discover.'];
        } else {
            if ($lead->width < self::DISCOVER_WIDTH) {
                $issues[] = ['warn', 'Lead photo is '.$lead->width.' px wide; Google Discover asks for at least '.self::DISCOVER_WIDTH.' px.'];
            }
            if (blank($lead->alt)) {
                $issues[] = ['warn', 'Lead photo has no alt text.'];
            }
            if (blank($lead->credit) || blank($lead->license)) {
                $issues[] = ['warn', 'Lead photo is missing its credit or licence.'];
            }
        }

        if (! $article->indexable) {
            $issues[] = ['info', 'Kept out of Google (noindex) by the newsroom.'];
        }
        if ($article->relationLoaded('tags') ? $article->tags->isEmpty() : ! $article->tags()->exists()) {
            $issues[] = ['info', 'No topic tags (tags power topic pages and related links).'];
        }

        foreach ($this->outgoingSlugs($article) as $slug) {
            if (! isset($context['visibleSlugs'][$slug]) && ! Article::query()->visible()->where('slug', $slug)->exists()) {
                $issues[] = ['error', 'Links to a story that is not public: /news/'.$slug];
            }
        }
        if ($article->body_format === 'markdown') {
            foreach (ContentRenderer::referencedMediaIds((string) $article->body) as $mediaId) {
                if (! Media::query()->whereKey($mediaId)->where('status', Media::APPROVED)->exists()) {
                    $issues[] = ['error', 'Body image media:'.$mediaId.' is not approved and will not display.'];
                }
            }
        }

        return $issues;
    }

    /** The title used in search: the SEO title, or the headline when the SEO title is empty or only spaces. */
    public static function searchTitle(Article $article): string
    {
        return self::firstFilled($article->seo_title, $article->title);
    }

    /** The meta description: the SEO description, or the standfirst when it is empty or only spaces. */
    public static function searchDescription(Article $article): string
    {
        return self::firstFilled($article->seo_description, $article->excerpt);
    }

    private static function firstFilled(?string $preferred, ?string $fallback): string
    {
        $preferred = trim((string) $preferred);

        return $preferred !== '' ? $preferred : trim((string) $fallback);
    }

    /**
     * How two titles (or descriptions) are compared for "the same": spaces collapsed, ends trimmed, lower case. Exact
     * otherwise: accented letters stay distinct (Ọ̀yọ́ is not Oyo). Used by the editor's checks and the SEO page alike.
     */
    public static function duplicateKey(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }

    /**
     * How many public stories use each title and each description (by duplicateKey), across ALL public stories: the
     * scope of the duplicate checks in the editor and on the SEO page.
     *
     * @return array{titles: array<string, int>, descriptions: array<string, int>}
     */
    public static function duplicateCounts(?int $exceptId = null): array
    {
        $counts = ['titles' => [], 'descriptions' => []];
        $rows = Article::query()->visible()->when($exceptId !== null, fn ($q) => $q->whereKeyNot($exceptId))
            ->toBase()->select(['id', 'seo_title', 'title', 'seo_description', 'excerpt'])->lazyById(1000, 'id');
        foreach ($rows as $row) {
            $title = self::duplicateKey(self::firstFilled($row->seo_title, $row->title));
            $description = self::duplicateKey(self::firstFilled($row->seo_description, $row->excerpt));
            if ($title !== '') {
                $counts['titles'][$title] = ($counts['titles'][$title] ?? 0) + 1;
            }
            if ($description !== '') {
                $counts['descriptions'][$description] = ($counts['descriptions'][$description] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /** @return list<string> slugs of stories this story links to, after following earlier addresses */
    public function outgoingSlugs(Article $article): array
    {
        $host = preg_quote((string) parse_url((string) config('app.url'), PHP_URL_HOST), '#');
        preg_match_all('#\]\((?:https?://'.$host.')?/(?:news|article)/([a-z0-9-]+)#i', (string) $article->body, $m);
        $slugs = array_values(array_unique($m[1]));
        // A link to an earlier address forwards to the story's current one: check that story instead.
        $moved = $slugs === [] ? collect() : DB::table('article_slug_history')
            ->join('articles', 'articles.id', '=', 'article_slug_history.article_id')
            ->whereIn('article_slug_history.slug', $slugs)->pluck('articles.slug', 'article_slug_history.slug');

        return array_values(array_unique(array_map(fn ($slug) => $moved[$slug] ?? $slug, $slugs)));
    }

    /** @return list<string> */
    private function baitSignals(string $title): array
    {
        $signals = [];
        if (str_contains($title, '!')) {
            $signals[] = 'Headline uses an exclamation mark; news headlines read as more trustworthy without one.';
        }
        // Shouting: a headline with no small letters at all, or three or more long words in capitals. Capital words of
        // two to five letters are acronyms (IPOB, ESN, DSS, NNPC, CEO, APC) and never count.
        preg_match_all('/\b\p{Lu}{'.self::SHOUTED_WORD_MIN.',}\b/u', $title, $shouted);
        $words = preg_split('/\s+/u', trim($title)) ?: [];
        $noSmallLetters = count($words) >= 3 && $shouted[0] !== [] && preg_match('/\p{Ll}/u', $title) !== 1;
        if ($noSmallLetters || count($shouted[0]) >= 3) {
            $signals[] = 'Headline has several words in capitals.';
        }
        $lower = mb_strtolower($title);
        foreach (self::BAIT as $phrase) {
            if (str_contains($lower, $phrase)) {
                $signals[] = 'Headline uses "'.$phrase.'", which reads as clickbait. Say what happened instead.';
                break;
            }
        }

        return $signals;
    }

    /** @var array{titles: array<string, int>, descriptions: array<string, int>}|null counts for the story being checked */
    private ?array $others = null;

    private ?int $othersFor = null;

    private function titleTaken(Article $article, string $title): bool
    {
        return ($this->otherStories($article)['titles'][self::duplicateKey($title)] ?? 0) > 0;
    }

    private function descriptionTaken(Article $article, string $description): bool
    {
        return ($this->otherStories($article)['descriptions'][self::duplicateKey($description)] ?? 0) > 0;
    }

    /** @return array{titles: array<string, int>, descriptions: array<string, int>} the other public stories' titles and descriptions */
    private function otherStories(Article $article): array
    {
        $id = (int) ($article->getKey() ?? 0);
        if ($this->others === null || $this->othersFor !== $id) {
            [$this->others, $this->othersFor] = [self::duplicateCounts($id), $id];
        }

        return $this->others;
    }

    private function hasSourceRecords(Article $article): bool
    {
        if (isset($article->source_records_count)) {
            return $article->source_records_count > 0;
        }
        if (! $article->exists) {
            return false;
        }

        return $article->relationLoaded('sourceRecords') ? $article->sourceRecords->isNotEmpty() : $article->sourceRecords()->exists();
    }
}
