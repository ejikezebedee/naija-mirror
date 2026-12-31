<?php

namespace App\Services\Newsroom;

use App\Enums\ArticleStatus;
use App\Models\Article;
use App\Models\ArticleSource;
use App\Models\Category;
use App\Models\Correction;
use App\Models\Media;
use App\Models\NewsroomPackage;
use App\Models\NewsroomToken;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Editorial\ArticleWorkflow;
use App\Services\NewsEngine\NewsEngine;
use App\Support\CountryTags;
use App\Support\IgboSection;
use App\Support\TransferMirror;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Gate G8 (automatic, owner decision NR-D1): publishes a verified package, or holds or refuses it. Serialised by a
 * lock so two publish calls cannot both pass the daily limit or the minimum gap.
 *
 * Publication is one database transaction through ArticleWorkflow, as the system account: create the story as a draft
 * (flagged ai_generated), add its source records, then publish it, so the direct approval is recorded against the final
 * content hash, sources included. When independent approval is on (NEWSROOM_INDEPENDENT_APPROVAL=true) the story is
 * submitted for review by a human editor instead (package status "review"). The cover is attached only if the image is
 * approved.
 */
class NewsroomPublisher
{
    public function __construct(
        private readonly ArticleWorkflow $workflow,
        private readonly EditorialGates $gates,
        private readonly NewsroomDesk $desk,
        private readonly NewsroomAccount $account,
        private readonly AuditLogger $audit,
        private readonly ContentCache $cache,
    ) {}

    /**
     * @return array{outcome: 'published'|'review'|'held'|'refused', package: NewsroomPackage, block?: array{code: string, message: string, retry_after: int|null}}
     */
    public function publish(NewsroomPackage $package, NewsroomToken $token): array
    {
        return Cache::lock('newsroom-publish', 120)->block(15, function () use ($package, $token) {
            $package->refresh();

            // A change of a live story holds the lock of corrections and restores too, from before its gates until the end.
            return isset($package->payload['change'])
                ? Cache::lock('newsroom-corrections', 60)->block(5, fn () => $this->publishLocked($package, $token))
                : $this->publishLocked($package, $token);
        });
    }

    /**
     * @return array{outcome: 'published'|'review'|'held'|'refused', package: NewsroomPackage, block?: array{code: string, message: string, retry_after: int|null}}
     */
    private function publishLocked(NewsroomPackage $package, NewsroomToken $token): array
    {
        $desk = $this->account->find();
        if ($desk === null) {
            throw new NewsroomRefusal('The newsroom system account does not exist. The owner must run php artisan newsroom:account.', 'no_account', 503);
        }
        if (! in_array($package->status, [NewsroomPackage::VERIFIED, NewsroomPackage::HELD], true)) {
            throw new NewsroomRefusal('Only a verified (or held) package can be published; this one is '.$package->status.'.', 'wrong_status', 409);
        }

        $limits = $this->desk->for(NewsEngine::behind($token->name));
        $report = $this->gates->publicationReport($package, $token->id);
        $gateReport = (array) $package->gate_report;
        $gateReport['publication'] = $report;
        if (! $report['passed']) {
            $package->forceFill(['status' => NewsroomPackage::REFUSED, 'gate_report' => $gateReport, 'reason' => $this->firstReason($report)])->save();
            $this->audit->record('newsroom.refused', 'Newsroom package #'.$package->id, ['stage' => 'publish', 'token' => $token->id, 'reason' => $package->reason], $desk);
            if (! EditorialGates::nobodysFault($report, NewsEngine::behind($token->name)->id === NewsEngine::FOOTBALL)) {
                $limits->recordRefusal('publish', 'publish of package #'.$package->id);
            }

            return ['outcome' => 'refused', 'package' => $package];
        }

        $changes = isset($package->payload['change']);
        $block = $changes ? $limits->changeBlock() : $limits->publishBlock($package->payload);
        if ($block !== null) {
            $package->forceFill(['status' => NewsroomPackage::HELD, 'gate_report' => $gateReport, 'reason' => $block['message']])->save();
            $this->audit->record('newsroom.held', 'Newsroom package #'.$package->id, ['token' => $token->id, 'reason' => $block['code']], $desk);

            return ['outcome' => 'held', 'package' => $package, 'block' => $block];
        }

        $p = $package->payload;
        // A movement story waits for a person's approval only while movement_human_review is on (owner decision of
        // 2026-12-12: automatic by default; DeskSections::needsHumanReview).
        $status = config('newsroom.independent_approval') || DeskSections::needsHumanReview($p) ? ArticleStatus::Review : ArticleStatus::Published;
        $category = Category::query()->where('slug', $p['section'])->firstOrFail();
        $cover = ($p['image_media_id'] ?? null) !== null
            ? Media::query()->whereKey((int) $p['image_media_id'])->where('status', Media::APPROVED)->value('id') : null;

        // What G1 found at submission, by source id (and "public_url:<id>" for a statement's public copy).
        $submissionGrounding = (array) ($gateReport['submission']['gates']['G1']['grounding'] ?? []);

        if ($changes) {
            DB::transaction(fn () => $this->change($package, $token, $desk, $cover === null ? null : (int) $cover, $gateReport, $submissionGrounding));
            $this->cache->bump();
            $limits->resetRefusals('publish');

            return ['outcome' => 'published', 'package' => $package->fresh() ?? $package];
        }

        DB::transaction(function () use ($package, $token, $desk, $status, $p, $category, $cover, $gateReport, $submissionGrounding) {
            $tagIds = self::placeTags($p);
            $article = $this->workflow->create($desk, ($tagIds !== [] ? ['tag_ids' => $tagIds] : []) + self::footballFields($p) + [
                'category_id' => $category->id,
                'title' => trim((string) $p['headline']),
                'excerpt' => trim((string) $p['summary']),
                'body' => (string) $p['body'],
                'body_format' => 'markdown',
                'kind' => $p['kind'],
                'status' => ArticleStatus::Draft->value,
                'indexable' => true,
                'comments_enabled' => true,
                'lead_media_id' => $cover,
                'slug' => $p['slug'] ?? null,
            ]);

            $position = $this->writeSources($article, $p, $submissionGrounding);
            $fresh = $article->fresh() ?? $article;
            $this->workflow->snapshot($desk, $fresh, 'source_added');
            $this->audit->record('article.source_added', $fresh, ['sources' => $position] + ($position < count($p['sources']) ? ['repeats_skipped' => count($p['sources']) - $position] : []), $desk);

            $input = $this->workflow->currentInput($fresh);
            $input['status'] = $status->value;
            $article = $this->workflow->update($desk, $fresh, $input, $fresh->revision);

            $package->forceFill([
                'status' => $status === ArticleStatus::Published ? NewsroomPackage::PUBLISHED : NewsroomPackage::REVIEW,
                'article_id' => $article->id,
                'published_at' => now(),
                'reason' => null,
                'gate_report' => $gateReport,
            ])->save();
            $this->audit->record('newsroom.published', $article, [
                'package' => $package->id, 'token' => $token->id, 'status' => $article->status->value, 'cover' => $cover === null ? 'none' : 'media #'.$cover,
            ], $desk);
        });

        $this->cache->bump();
        $limits->resetRefusals('publish');

        if ($status === ArticleStatus::Published) {
            NewsroomMonitor::afterPublication($limits, NewsEngine::behind($token->name));
        }

        return ['outcome' => $status === ArticleStatus::Published ? 'published' : 'review', 'package' => $package->fresh() ?? $package];
    }

    /**
     * The live story gets the package's text and sources and the open note, all or nothing, at its old address. A person's
     * edit since the gates ran makes ArticleWorkflow refuse (revision), so it is never overwritten. Without a new picture
     * the old one stays, except our own drawing with a headline that is no longer the story's.
     *
     * @param  array<string, mixed>  $gateReport
     * @param  array<string, string>  $grounding
     */
    private function change(NewsroomPackage $package, NewsroomToken $token, User $desk, ?int $cover, array $gateReport, array $grounding): void
    {
        $p = $package->payload;
        // Staff write corrections under this row lock (ArticleExtrasController), so a note filed since the gates ran is seen.
        $article = Article::query()->lockForUpdate()->findOrFail((int) $p['change']['story']);
        if ($article->correctedByStaff() || $article->corrections()->where('type', 'retraction')->exists()) {
            throw new NewsroomRefusal('A person wrote a note on this story after it was checked. Check it again first.', 'conflict', 409);
        }
        $old = $article->lead_media_id === null ? null : Media::query()->find($article->lead_media_id);
        $title = trim((string) $p['headline']);
        // A graphic tells facts that the change may have changed, so it stays only when the package names it again.
        if ($cover === null && $old !== null && ! DrawnCovers::isGraphic($old) && ($title === $article->title || ! DrawnCovers::isOurs($old))) {
            $cover = (int) $old->id;
        }

        $sources = ArticleSource::query()->where('article_id', $article->id)->orderBy('position');
        $replaced = $sources->get()->map(fn (ArticleSource $s) => $s->publisher.': '.$s->title.' '.$s->url)->implode("\n");
        $sources->delete();
        $this->writeSources($article, $p, $grounding);
        // Places and extra lists follow the new text; topics given by anybody else stay.
        $before = (array) (NewsroomPackage::query()->where('article_id', $article->id)->latest('id')->first()->payload ?? []);
        $tagIds = [...array_diff($article->tags()->pluck('tags.id')->all(), self::placeTags($before)), ...self::placeTags($p)];
        $input = ['tag_ids' => $tagIds, 'title' => $title, 'excerpt' => trim((string) $p['summary']), 'body' => (string) $p['body'], 'body_format' => 'markdown', 'lead_media_id' => $cover]
            + self::footballFields($p) + $this->workflow->currentInput($article);
        $article = $this->workflow->update($desk, $article->fresh() ?? $article, $input, (int) $p['change']['revision']);

        Correction::query()->create(['article_id' => $article->id, 'user_id' => $desk->id, 'type' => $p['change']['type'], 'note' => $p['change']['note'], 'published_at' => now()]);
        $package->forceFill(['status' => NewsroomPackage::PUBLISHED, 'article_id' => $article->id, 'changes_article_id' => $article->id,
            'published_at' => now(), 'reason' => null, 'gate_report' => $gateReport])->save();
        $this->audit->record('article.correction_added', $article, ['type' => $p['change']['type'], 'token' => $token->id], $desk);
        $this->audit->record('newsroom.story_changed', $article, ['package' => $package->id, 'token' => $token->id, 'type' => $p['change']['type'], 'revision' => $article->revision, 'replaced_sources' => $replaced], $desk);
    }

    /**
     * What a football package says about its story (App\Support\TransferMirror). Without a format it says nothing; with one a
     * change replaces all three. A change of a story that has a format is refused without one (EditorialGates::change), so an
     * old "Deal sealed" never stays on a text that was not checked for it.
     *
     * @param  array<string, mixed>  $p
     * @return array{}|array{football_format: string, transfer_status: ?string, transfer_deal: ?string}
     */
    public static function footballFields(array $p): array
    {
        return ! isset($p['format']) ? [] : [
            'football_format' => (string) $p['format'],
            'transfer_status' => $p['transfer_status'] ?? null,
            'transfer_deal' => TransferMirror::encode($p['deal'] ?? null),
        ];
    }

    /**
     * Topics: the places the story is about, and the Igbo pages that also list it (`also_in`).
     *
     * @param  array<string, mixed>  $p
     * @return list<int>
     */
    private static function placeTags(array $p): array
    {
        return array_values(array_unique([...(CountryTags::forPackage($p)['tag_ids'] ?? []), ...IgboSection::tagIdsForPackage($p)]));
    }

    /**
     * @param  array<string, mixed>  $p
     * @param  array<string, string>  $submissionGrounding
     */
    private function writeSources(Article $article, array $p, array $submissionGrounding): int
    {
        // An entry repeated word for word in the package (same address, title, outlet and type) is recorded
        // once (audit brief 2026-12-13, P0): repeats are not separate evidence. Distinct entries are all kept.
        $seen = [];
        $position = 0;
        foreach (array_values($p['sources']) as $source) {
            $statement = DeskSections::isMovementStatement($source);
            $key = ArticleSource::entryKey((string) $source['url'], (string) $source['title'],
                (string) ($statement ? ($source['movement'] ?? $source['outlet']) : $source['outlet']), (string) ($source['type'] ?? 'media'));
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $position++;
            // A movement's own statement keeps its address on the server (audit, verification) but is shown to
            // readers as "Statement by <movement> (not linked)" (ArticleSource::isMovementStatement).
            // Traceable unlinked sources (owner, 2026-12-13): a statement carried by an independent outlet names that
            // outlet (never the movement's own website's name), and a public copy is kept only when G1 found it
            // carries the statement's words (EditorialGates::publicCopyGrounding).
            $onMovementSite = $statement && DeskSections::statementOnMovementSite($source);
            $copyFound = ($submissionGrounding['public_url:'.$source['id']] ?? null) === 'found';
            ArticleSource::query()->create([
                'article_id' => $article->id,
                'title' => Str::limit((string) $source['title'], 250, ''),
                'url' => (string) $source['url'],
                'public_url' => $statement && $copyFound && is_string($source['public_url'] ?? null) ? (string) $source['public_url'] : null,
                'publisher' => Str::limit((string) ($statement ? ($source['movement'] ?? $source['outlet']) : $source['outlet']), 155, ''),
                'outlet' => $statement && ! $onMovementSite ? Str::limit((string) $source['outlet'], 155, '') : null,
                'source_type' => $source['type'] ?? 'media',
                'accessed_on' => now()->toDateString(),
                'published_on' => self::day($source['published_at'] ?? null),
                // Round 2, finding 1: a source whose outlet names a movement is on the movement's site too.
                'on_movement_site' => $statement ? $onMovementSite : (DeskSections::outletNamesMovement($source) ? true : null),
                'position' => $position,
            ]);
        }

        return $position;
    }

    /**
     * Withdraws a package that is not yet published (submitted, verified or held): it becomes final and never counts as
     * a duplicate. Taken under the publish lock, so a publication and a withdrawal of the same package cannot overlap;
     * the change is conditional on the status, so of two racing calls only one wins. False when it cannot be withdrawn.
     */
    public function withdraw(NewsroomPackage $package, string $reason): bool
    {
        return Cache::lock('newsroom-publish', 120)->block(15, fn () => NewsroomPackage::query()->whereKey($package->id)
            ->whereIn('status', NewsroomPackage::WITHDRAWABLE)
            ->update(['status' => NewsroomPackage::WITHDRAWN, 'reason' => Str::limit('Withdrawn by the submitter: '.$reason, 480), 'updated_at' => now()]) === 1);
    }

    /** The calendar day of a source's ISO 8601 published_at (already checked by G2), or null. */
    private static function day(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}/', trim($value)) !== 1) {
            return null;
        }
        try {
            return \Illuminate\Support\Carbon::parse(trim($value))->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array{passed: bool, gates: array<string, array{pass: bool, reasons: list<string>, grounding?: array<string, string>}>} $report */
    public function firstReason(array $report): ?string
    {
        foreach ($report['gates'] as $name => $gate) {
            if (! $gate['pass']) {
                return Str::limit($name.': '.($gate['reasons'][0] ?? 'failed'), 480);
            }
        }

        return null;
    }
}
