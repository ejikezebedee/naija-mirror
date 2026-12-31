<?php

namespace App\Services\Newsroom;

use App\Models\Article;
use App\Models\NewsroomPackage;
use Throwable;

/**
 * An assessment of a specific package, never a probability of truth. No network calls.
 * The existing gates always run. A broken supplementary check cannot approve a failed gate.
 *
 * @phpstan-type Finding array{code:string,message:string,weight:int,hold:bool}
 * @phpstan-type Review array{score:?int,findings:list<Finding>,version:int,checked_at:string}
 */
final class EditorialQuality
{
    /** @return list<array{id:int,title:string,excerpt:string,body:string}> */
    public static function recent(): array
    {
        // Keep work and memory bounded even if a large feature or a video transcript appears.
        $days = min(3, (int) config('newsroom_api.gates.duplicate_days', 3));
        if ($days <= 0) {
            return [];
        }

        return Article::query()->visible()->where('publish_at', '>=', now()->subDays($days))
            ->orderByDesc('publish_at')->orderByDesc('id')->limit(160)
            ->select(['id', 'title', 'excerpt'])->selectRaw('CASE WHEN LENGTH(body) <= 32000 THEN body ELSE NULL END AS body')
            ->get()->map(static fn (Article $a): array => [
                'id' => $a->id, 'title' => (string) $a->title,
                'excerpt' => (string) $a->excerpt, 'body' => (string) $a->body,
            ])->values()->all();
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string, GateResult> $gates
     * @return array{passed:bool,gates:array<string,array{pass:bool,reasons:list<string>,grounding?:array<string,string>}>,quality:Review}
     */
    public static function assess(array $payload, array $gates, array $evidence = [], ?array $submitted = null): array
    {
        $report = array_map(static fn (GateResult $g) => $g->toArray(), $gates);
        $review = self::review($payload, $report, null, $evidence, $submitted);
        $blocks = [];
        foreach ($review['findings'] as $finding) {
            if ($finding['hold']) {
                $blocks[] = $finding['message'];
            }
        }
        // A definitive contradiction or duplicate affects this story alone. Existing failures
        // keep their own reasons and refusal rules, even when both sets of checks find a problem.
        if ($blocks !== [] && ! in_array(false, array_column($report, 'pass'), true)) {
            $report['quality'] = GateResult::from($blocks)->toArray();
        }

        return ['passed' => ! in_array(false, array_column($report, 'pass'), true), 'gates' => $report, 'quality' => $review];
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $gates
     * @param list<array{id:int,title:string,excerpt:string,body:string}>|null $recent
     * @return Review
     */
    public static function review(array $payload, array $gates, ?array $recent = null, array $evidence = [], ?array $submitted = null): array
    {
        $meta = ['version' => 2, 'checked_at' => now()->toIso8601String()];
        try {
            $saved = [];
            if (($submitted['version'] ?? 0) === 2 && isset($submitted['score'])) {
                $saved = array_filter($submitted['findings'], static fn (array $f) => str_starts_with($f['code'], 'source_'));
                unset($payload['claims']);
            }
            $findings = array_merge(CopyQuality::findings($payload), $saved, EvidenceQuality::findings($payload, $recent ?? self::recent(), $evidence));
            foreach ($gates as $name => $gate) {
                if (($gate['pass'] ?? null) === false && $name !== 'quality') {
                    $findings[] = ['code' => 'gate_'.$name, 'message' => 'Check '.$name.' failed. See the gate report.', 'weight' => 30, 'hold' => false];
                }
            }
            $score = max(0, 100 - array_sum(array_column($findings, 'weight')));

            return $meta + ['score' => $score, 'findings' => $findings];
        } catch (Throwable $e) {
            error_log('Supplementary editorial assessment unavailable: '.$e::class);

            return $meta + ['score' => null, 'findings' => [
                ['code' => 'unavailable', 'message' => 'Quality checks unavailable. Inspect the gate report.', 'weight' => 0, 'hold' => false],
            ]];
        }
    }

    /**
     * A read-only view of the original package. Old submissions have no saved quality report.
     * @param list<array{id:int,title:string,excerpt:string,body:string}>|null $recent
     * @return array<string,mixed>
     */
    public static function forPackage(NewsroomPackage $package, ?array &$recent = null): array
    {
        $report = $package->gate_report ?? [];
        $stage = $report['publication'] ?? $report['submission'] ?? [];
        if (isset($stage['quality'])) {
            $review = $stage['quality'] + ['historical' => false];
        } else {
            $recent ??= self::recent();
            $others = array_values(array_filter($recent, static fn (array $a) => $a['id'] !== $package->article_id));
            $review = self::review($package->payload, $stage['gates'] ?? [], $others) + ['historical' => true];
        }
        if (($report['verification']['pass'] ?? null) === false && ! isset($report['publication'])) {
            $review['findings'][] = ['code' => 'verification', 'message' => 'Independent verification failed.', 'weight' => 30, 'hold' => false];
            if ($review['score'] !== null) {
                $review['score'] = max(0, $review['score'] - 30);
            }
        }

        return $review;
    }
}
