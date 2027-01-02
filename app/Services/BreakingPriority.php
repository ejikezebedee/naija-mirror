<?php

namespace App\Services;

use App\Enums\ArticleKind;
use App\Models\Article;
use App\Models\BreakingAlert;
use App\Models\Category;
use App\Models\NewsroomPackage;
use App\Services\NewsEngine\EngineTrouble;
use App\Services\NewsEngine\NewsEngine;
use App\Services\Newsroom\IndependentOutlets;
use App\Services\Newsroom\NewsroomAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Connect the existing news engine's breaking flags to the public front page. No new
 * publisher, source fetch, article write, permission, or override of editorial gates.
 * The scheduled check also catches a small set of high-impact, confirmed headlines
 * if the engine's own flag or connection is missing.
 */
final class BreakingPriority
{
    public const FRESH_HOURS = 12;

    public const ALERT_HOURS = 3;

    public const DELAY_MINUTES = 30;

    private const CANDIDATE_LIMIT = 150;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ContentCache $cache,
        private readonly NewsroomAccount $account,
        private readonly NewsroomNotifier $notifier,
    ) {}

    /** @return array{promoted: int, delayed: int} */
    public function run(): array
    {
        if (! config('site.auto_breaking_news', true)) {
            return ['promoted' => 0, 'delayed' => 0];
        }

        $engine = new NewsEngine(NewsEngine::NEWS);
        $chosen = [];
        if ($engine->connected()) {
            try {
                $state = $engine->state();
                $chosen = is_array($state['chosen']) ? $state['chosen'] : [];
            } catch (EngineTrouble) {
                // A failed read cannot stop the independent local safety check or alter the engine's switches.
                if (Cache::add('newsroom:breaking:engine-unavailable', true, 3600)) {
                    Log::warning('Breaking-news priority check could not read the news engine.');
                }
            }
        }

        return ['promoted' => $this->promote($chosen), 'delayed' => $this->warnDelayed($engine, $chosen)];
    }

    /** @param  array<mixed>  $chosen  the engine's existing chosen-stories list */
    public function promote(array $chosen = []): int
    {
        if (! config('site.auto_breaking_news', true) || ($actor = $this->account->find()) === null) {
            return 0;
        }

        $urls = [];
        foreach ($chosen as $event) {
            // Match the exact canonical local article URL, never visit a URL supplied by the engine.
            if (is_array($event) && ($event['breaking'] ?? null) === true && ($event['site'] ?? null) === 'live'
                && is_string($event['url'] ?? null)) {
                $urls[$event['url']] = true;
            }
        }

        $pool = self::publicNews(Article::query())
            ->where('publish_at', '>=', now()->subHours(self::FRESH_HOURS))
            ->whereNotIn('id', BreakingAlert::query()->whereNotNull('article_id')->select('article_id'))
            ->with('category.parent')
            ->latest('publish_at')->latest('id')->limit(self::CANDIDATE_LIMIT)->get();

        // Engine-designated events get first place; the fallback is deliberately narrow.
        $pool = $pool->sortByDesc(fn (Article $article) => (int) isset($urls[$article->url()]))->values();
        $promoted = 0;
        foreach ($pool as $article) {
            if ($promoted >= BreakingAlert::MAX_SHOWN) {
                break;
            }
            $marked = isset($urls[$article->url()]);
            if (! self::eligibleHeadline($article->title, $marked, (string) $article->excerpt) || ! self::editorialDesk($article)) {
                continue;
            }

            // Preserve a previously ended alert and prevent simultaneous scheduled runs creating duplicates.
            $created = DB::transaction(function () use ($article, $actor, $marked): bool {
                $fresh = self::publicNews(Article::query())->whereKey($article->id)->lockForUpdate()->first();
                if ($fresh === null || $fresh->publish_at === null || ! self::editorialDesk($fresh)
                    || ! self::eligibleHeadline($fresh->title, $marked, (string) $fresh->excerpt)
                    || BreakingAlert::query()->where('article_id', $article->id)->exists()) {
                    return false;
                }

                $deadline = $fresh->publish_at->copy()->addHours(self::FRESH_HOURS);
                if ($deadline->lte(now()) || ! self::hasEvidence($fresh, $marked ? 2 : 3)) {
                    return false;
                }

                $until = now()->addHours(self::ALERT_HOURS);
                $alert = BreakingAlert::query()->create([
                    'headline' => Str::limit($fresh->title, 160, ''),
                    'level' => 'breaking',
                    'article_id' => $fresh->id,
                    'starts_at' => now(),
                    'expires_at' => $deadline->lt($until) ? $deadline : $until,
                    'created_by' => $actor->id,
                ]);
                $this->audit->record('breaking.automatic', $alert, [
                    'article_id' => $fresh->id, 'reason' => $marked ? 'news_engine_breaking' : 'high_impact_headline',
                ], $actor, false);
                $this->cache->bump();

                return true;
            });
            $promoted += (int) $created;
        }

        return $promoted;
    }

    /**
     * @param  Builder<Article>  $query
     * @return Builder<Article>
     */
    public static function publicNews(Builder $query): Builder
    {
        return $query->visible()->where('kind', ArticleKind::News->value)
            ->where(fn (Builder $q) => $q->whereNull('members_only')->orWhere('members_only', false)->orWhere('members_until', '<=', now()))
            ->whereDoesntHave('corrections', fn (Builder $q) => $q->where('type', 'retraction'));
    }

    private static function editorialDesk(Article $article): bool
    {
        $category = $article->category;
        $parent = $category->parent;
        $section = $parent instanceof Category ? $parent->slug : $category->slug;

        return ! in_array($section, ['sports', 'football', 'entertainment', 'opinion'], true)
            && $article->football_format === null;
    }

    /** A headline about a possible or denied development must not be automatically escalated. */
    public static function eligibleHeadline(string $headline, bool $engineMarked, string $excerpt = ''): bool
    {
        if (preg_match('~\b(?:may|might|could|would|consider(?:s|ing)?|plan(?:s|ning)?|weigh(?:s|ing)?|threaten(?:s|ed)?|den(?:y|ies|ied)|unconfirmed|hoax|false report)\b|\bto\s+(?:launch|resume|begin)\b~iu', $headline)) {
            return false;
        }
        if ($engineMarked) {
            return true;
        }

        // Deliberately demand an actual development, not words like "war", "crisis" or "breaking" by themselves.
        return (preg_match('~\b(?:launch(?:es|ed)?|resume[sd]?|begin(?:s)?|began)\s+(?:[\p{L}\d\p{Pd}]+\s+){0,4}(?:air\s*strikes?|missile\s+strikes?|military\s+strikes?|(?:new|joint|fresh|renewed)\s+strikes?)\s+(?:on|against|in)\b~iu', $headline) === 1
                && preg_match('~\b(?:military|army|air\s*strikes?|missiles?|blasts?|bombardment|explosions?|air force)\b~iu', $headline.' '.$excerpt) === 1)
            || preg_match('~\b(?:major|powerful|devastating|magnitude\s+\d+(?:\.\d+)?)\s+earthquake\s+(?:hits?|strikes?|rocks?)\b~iu', $headline) === 1
            || preg_match('~\b(?:WHO|World Health Organization)\s+declares?\b.{0,80}\b(?:global|public health)\s+emergency\b~iu', $headline) === 1
            || preg_match('~\b(?:closes?|blocks?|shuts?)\s+(?:the\s+)?(?:Strait of Hormuz|Suez Canal|Panama Canal)\b~iu', $headline) === 1;
    }

    /**
     * The site's normal publication gates remain authoritative. Count distinct registered
     * media domains as an extra promotion threshold (not proof of independent reporting).
     * For staff-written articles count only individually verified sources. For automation,
     * require the current headline to match the latest published, separately verified package.
     */
    private static function hasEvidence(Article $article, int $minimum): bool
    {
        $package = NewsroomPackage::query()->where('article_id', $article->id)
            ->where('status', NewsroomPackage::PUBLISHED)->latest('id')->first();
        $checked = $package !== null
            && $package->verified_by_token_id !== null
            && $package->verified_by_token_id !== $package->newsroom_token_id
            && ($package->gate_report['publication']['passed'] ?? null) === true
            && trim((string) ($package->payload['headline'] ?? '')) === $article->title;

        $packageUrls = $checked ? collect($package?->payload['sources'] ?? [])->pluck('url')->filter()->all() : [];
        $domains = [];
        foreach ($article->sourceRecords as $source) {
            if ($source->source_type !== 'media' || $source->on_movement_site === true
                || ! is_string($source->url) || (! in_array($source->url, $packageUrls, true) && ($source->verified_at === null || $source->verified_by === null))) {
                continue;
            }
            $domain = IndependentOutlets::of($source->url);
            if ($domain !== null) {
                $domains[$domain] = true;
            }
        }

        return count($domains) >= $minimum;
    }

    /** @param array<mixed> $chosen */
    private function warnDelayed(NewsEngine $engine, array $chosen): int
    {
        $count = 0;
        foreach ($chosen as $event) {
            if (! is_array($event) || ($event['breaking'] ?? null) !== true
                || ! is_numeric($event['event'] ?? null) || ! is_numeric($event['chosen_at'] ?? null)
                || in_array($event['site'] ?? null, ['live', 'withdrawn'], true)
                || ($event['wish'] ?? null) === 'no') {
                continue;
            }
            $id = (int) $event['event'];
            $age = now()->timestamp - (int) $event['chosen_at'];
            if ($id < 1 || $age < self::DELAY_MINUTES * 60 || $age > 86400
                || ! Cache::add('newsroom:breaking:delay:'.$id, true, 86400)) {
                continue;
            }
            // This is a notice, never a request to bypass review, an owner decision, or a pause.
            $this->notifier->toAbility('newsroom.manage', 'newsroom_ai',
                'Breaking story has not reached the public site after 30 minutes. Review its status.',
                $engine->to('story', $id));
            $count++;
        }

        return $count;
    }
}
