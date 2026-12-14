<?php

namespace App\Services\Newsroom;

use App\Enums\ArticleStatus;
use App\Models\ArticleSource;
use App\Models\Category;
use App\Models\Media;
use App\Models\NewsroomPackage;
use App\Models\NewsroomToken;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Editorial\ArticleWorkflow;
use App\Support\CountryTags;
use App\Support\IgboSection;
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
            $desk = $this->account->find();
            if ($desk === null) {
                throw new NewsroomRefusal('The newsroom system account does not exist. The owner must run php artisan newsroom:account.', 'no_account', 503);
            }
            if (! in_array($package->status, [NewsroomPackage::VERIFIED, NewsroomPackage::HELD], true)) {
                throw new NewsroomRefusal('Only a verified (or held) package can be published; this one is '.$package->status.'.', 'wrong_status', 409);
            }

            $report = $this->gates->publicationReport($package, $token->id);
            $gateReport = (array) $package->gate_report;
            $gateReport['publication'] = $report;
            if (! $report['passed']) {
                $package->forceFill(['status' => NewsroomPackage::REFUSED, 'gate_report' => $gateReport, 'reason' => $this->firstReason($report)])->save();
                $this->audit->record('newsroom.refused', 'Newsroom package #'.$package->id, ['stage' => 'publish', 'token' => $token->id, 'reason' => $package->reason], $desk);
                $this->desk->recordRefusal('publish', 'publish of package #'.$package->id);

                return ['outcome' => 'refused', 'package' => $package];
            }

            $block = $this->desk->publishBlock($package->payload);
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

            DB::transaction(function () use ($package, $token, $desk, $status, $p, $category, $cover, $gateReport, $submissionGrounding) {
                // Topics: the places the story is about, and the Igbo pages that also list it (`also_in`).
                $tagIds = array_values(array_unique([...(CountryTags::forPackage($p)['tag_ids'] ?? []), ...IgboSection::tagIdsForPackage($p)]));
                $article = $this->workflow->create($desk, ($tagIds !== [] ? ['tag_ids' => $tagIds] : []) + [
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
            $this->desk->resetRefusals('publish');

            return ['outcome' => $status === ArticleStatus::Published ? 'published' : 'review', 'package' => $package->fresh() ?? $package];
        });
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
