<?php

namespace App\Console\Commands;

use App\Models\Article;
use App\Models\ArticleSource;
use App\Services\HomePage;
use App\Support\Disclosure;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * The owner-reviewed re-check list for stories already on the site (audit brief 2026-12-13, P0 item 3). READ ONLY: it
 * changes nothing, deletes nothing, hides nothing from search and never changes a publication date. It lists, most
 * urgent first, the stories now on the home page and recent public stories on high-risk subjects (elections, health,
 * money, allegations, safety), with why each is listed, so an editor can re-check them and, where a real error is found,
 * publish a dated correction through the newsroom.
 *
 * The subject flags come from words in the headline, standfirst and section name: a way to sort the list, not a finding
 * that a story is wrong.
 */
class EditorialRecheckBacklogCommand extends Command
{
    protected $signature = 'editorial:recheck-backlog
        {--days=30 : public stories first published in the last N days (home page stories are always included)}
        {--limit=100 : at most this many rows}
        {--all : also list recent stories by the automated newsroom that have no high-risk subject}
        {--csv : print CSV instead of a table}';

    protected $description = 'List published stories an editor should re-check first (home page, high-risk subjects); read only';

    /** @var array<string, string> subject => pattern (words in the headline, standfirst or section) */
    public const SUBJECTS = [
        'elections' => '/\b(elections?|electoral|inec|ballots?|polls?|polling|votes?|voters?|voting|candidates?|primar(?:y|ies)|governorship|presidential|campaign|bye-?election|rerun)\b/iu',
        'health' => '/\b(health|disease|outbreak|cholera|lassa|mpox|measles|meningitis|diphtheria|vaccines?|vaccination|hospitals?|doctors?|medic(?:al|ine|ines)|drugs?|virus|epidemic|pandemic|ncdc|nafdac|malaria|hiv)\b/iu',
        'finance' => '/\b(naira|budget|loans?|debts?|cbn|central bank|banks?|banking|fraud|billion|million|trillion|taxe?s?|tariffs?|inflation|bonds?|stocks?|shares|forex|exchange rate|subsidy|pension|salar(?:y|ies)|crypto)\b/iu',
        'allegations' => '/\b(alleg\w*|accus\w*|corrupt\w*|efcc|icpc|arrest\w*|charged|charges|arraign\w*|court|lawsuit|sue[sd]?|suing|scandal|probe[sd]?|investigat\w*|embezzl\w*|bribe\w*|indict\w*|convict\w*|detain\w*)\b/iu',
        'safety' => '/\b(attacks?|attacked|kill(?:ed|ings?|s)?|dead|deaths?|bandits?|gunmen|kidnap\w*|abduct\w*|explosions?|bomb\w*|floods?|flooding|fires?|collapse[sd]?|crash(?:es|ed)?|clash(?:es|ed)?|terror\w*|insurgen\w*|boko haram|iswap|militants?|curfew|stampede|shooting|shot)\b/iu',
    ];

    /** What an editor re-checks on each listed story (the brief's list). */
    public const CHECKS = 'headline and framing; date; identity of the people named; direct quotes; images (no synthetic image shown as a photo); where each fact comes from (an original statement or record, or reports repeating it); right of reply where someone is accused.';

    public function handle(HomePage $home): int
    {
        $days = max(1, (int) $this->option('days'));
        $limit = max(1, (int) $this->option('limit'));

        $front = $home->build();
        $leadId = $front['lead']?->id;
        $topIds = collect($front['briefing'] ?? [])->pluck('id')->map(fn ($id) => (int) $id)->all();

        $candidates = Article::query()->visible()
            ->with(['category', 'sourceRecords', 'leadMedia'])
            ->where(fn ($q) => $q->where('first_published_at', '>=', now()->subDays($days))
                ->orWhere(fn ($r) => $r->whereNull('first_published_at')->where('publish_at', '>=', now()->subDays($days)))
                ->orWhereIn('id', array_filter([$leadId, ...$topIds])))
            ->orderByDesc('publish_at')
            ->limit(5000)
            ->get();

        $rows = $candidates->map(fn (Article $article) => $this->row($article, $leadId, $topIds))
            ->filter(fn (?array $row) => $row !== null)
            ->sortBy([['score', 'desc'], ['published', 'desc']])
            ->take($limit)
            ->values();

        $this->render($rows);

        return self::SUCCESS;
    }

    /**
     * @param  list<int>  $topIds
     * @return array{score: int, id: int, published: string, headline: string, section: string, disclosure: string, reasons: string, url: string}|null
     */
    private function row(Article $article, ?int $leadId, array $topIds): ?array
    {
        $reasons = [];
        $score = 0;
        $onHome = false;
        if ($article->id === $leadId) {
            [$reasons[], $score, $onHome] = ['home page lead', $score + 50, true];
        } elseif (in_array($article->id, $topIds, true)) {
            [$reasons[], $score, $onHome] = ['home page top story', $score + 30, true];
        }
        if ($article->featured) {
            [$reasons[], $score] = ['featured', $score + 10];
        }

        $text = $article->title.' '.$article->excerpt.' '.($article->category->name ?? '');
        $subjects = array_keys(array_filter(self::SUBJECTS, fn (string $pattern) => preg_match($pattern, $text) === 1));
        foreach ($subjects as $subject) {
            [$reasons[], $score] = ['subject: '.$subject, $score + 20];
        }

        // Listed: home page stories, high-risk subjects, and (with --all) every recent story by the automated newsroom.
        // Decided before the costlier checks below (editedByStaff reads every revision), so they run for listed stories only.
        if (! $onHome && $subjects === [] && ! ($this->option('all') && $article->ai_generated)) {
            return null;
        }

        if ($article->ai_generated && ! $article->editedByStaff()) {
            [$reasons[], $score] = ['by the automated newsroom, not edited by staff', $score + 15];
        }
        $distinct = ArticleSource::distinctForReaders($article->sourceRecords);
        $hosts = $distinct->map(fn (ArticleSource $s) => strtolower((string) parse_url((string) $s->url, PHP_URL_HOST)))->filter()->unique();
        if ($article->sourceRecords->isNotEmpty() && $hosts->count() <= 1) {
            [$reasons[], $score] = ['one source website only', $score + 10];
        }
        if ($article->sourceRecords->count() > $distinct->count()) {
            [$reasons[], $score] = ['reference entries repeated ('.$article->sourceRecords->count().' listed, '.$distinct->count().' distinct)', $score + 5];
        }
        if ($distinct->isNotEmpty() && $distinct->every(fn (ArticleSource $s) => ! $s->isPrimary())) {
            $reasons[] = 'reports only, no original statement or record';
        }
        $media = $article->leadMedia;
        if ($media !== null && preg_match('/\b(ai|generated|synthetic|illustration|artist\'?s impression)\b/iu', $media->credit.' '.$media->caption.' '.$media->alt) === 1) {
            [$reasons[], $score] = ['cover may be an illustration or generated image: check its label', $score + 5];
        }

        return [
            'score' => $score,
            'id' => $article->id,
            'published' => ($article->first_published_at ?? $article->publish_at)?->toIso8601String() ?? '',
            'headline' => (string) $article->title,
            'section' => (string) ($article->category->name ?? ''),
            'disclosure' => Disclosure::for($article)->type,
            'reasons' => implode('; ', $reasons),
            'url' => $article->url(),
        ];
    }

    /** @param Collection<int, array{score: int, id: int, published: string, headline: string, section: string, disclosure: string, reasons: string, url: string}> $rows */
    private function render(Collection $rows): void
    {
        if ($this->option('csv')) {
            $out = fopen('php://temp', 'w+');
            fputcsv($out, ['priority', 'id', 'first_published', 'headline', 'section', 'disclosure', 'why_listed', 'url'], ',', '"', '');
            foreach ($rows as $row) {
                fputcsv($out, array_values($row), ',', '"', '');
            }
            rewind($out);
            foreach (preg_split('/\R/', rtrim((string) stream_get_contents($out))) ?: [] as $line) {
                $this->line($line);
            }
            fclose($out);

            return;
        }

        $this->info('Stories to re-check, most urgent first (read only: nothing was changed).');
        $this->line('For each story check: '.self::CHECKS);
        $this->line('Fix a real error with a dated correction in the newsroom; an editor signs off any retraction or change to a published story.');
        if ($rows->isEmpty()) {
            $this->line('No stories match.');

            return;
        }
        $this->table(['Priority', 'ID', 'First published (UTC)', 'Headline', 'Section', 'Disclosure', 'Why listed', 'Address'],
            $rows->map(fn (array $r) => [$r['score'], $r['id'], $r['published'], \Illuminate\Support\Str::limit($r['headline'], 70), $r['section'], $r['disclosure'], $r['reasons'], $r['url']])->all());
        $this->line($rows->count().' story(ies) listed.');
    }
}
