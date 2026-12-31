<?php

namespace App\Services\Newsroom;

/**
 * Additional evidence checks after the desk's mandatory source, rights and verification gates.
 * The short, grounded excerpts are clues to missing corroboration, never proof of a claim's truth.
 * Only identical substantive copy can hold a story. All other matches are prompts for an editor.
 *
 * @phpstan-type Finding array{code: string, message: string, weight: int, hold: bool}
 */
final class EvidenceQuality
{
    private const STOP = 'the and but with from said says was were has have are for that this its his her their will would about into after before had according reported also over per cent percent more than';

    /**
     * @param  array<string, mixed>  $p  Normalised newsroom package
     * @param  list<array{id: int, title: string, excerpt: string, body: string}>  $recent
     * @return list<Finding>
     */
    public static function findings(array $p, array $recent, array $evidence = []): array
    {
        $findings = [];
        if (! empty($p['claims'])) {
            $findings = self::corroboration($p, $evidence);
        }
        if ($recent !== [] && ($overlap = self::overlap($p, $recent)) !== null) {
            $findings[] = $overlap;
        }

        return $findings;
    }

    /**
     * Count distinct evidence for each specific claim, not every outlet that appears in the story.
     * Retain only the first example of each concern so a long package does not lose points repeatedly.
     *
     * @param  array<string, mixed>  $p
     * @return list<Finding>
     */
    private static function corroboration(array $p, array $evidence): array
    {
        $sources = $issues = [];
        $checked = 0;
        $gaps = [];
        $pageCounts = array_count_values(array_map(static fn (string $text) => hash('sha256', $text), $evidence));
        $movements = DeskSections::movementDomainsOf($p);
        foreach ($p['sources'] ?? [] as $source) {
            $domain = RegistrableDomain::ofUrl((string) ($source['url'] ?? ''));
            if ($domain === null || DeskSections::isMovementSourceIn($source, $movements)) {
                continue;
            }
            $english = $source['english'] ?? true;
            $excerpt = (string) ($source['excerpt'] ?? '');
            $words = TextChecks::normalised($excerpt);
            $page = $evidence[$source['id']] ?? '';
            $sources[$source['id']] = [
                'domain' => $domain,
                'outlet' => TextChecks::normalised((string) ($source['outlet'] ?? '')),
                'phrases' => self::phrases($words),
                'terms' => $english ? self::terms($words.' '.TextChecks::normalised((string) ($source['title'] ?? ''))) : null,
                'excerpt' => $english ? $excerpt : TextChecks::englishNumbers($excerpt),
                'counts' => $english ? self::counts($excerpt) : [],
                'sentences' => $english && $page !== '' && $pageCounts[hash('sha256', $page)] === 1 ? self::sentences($page) : [],
            ];
        }

        foreach ($p['claims'] as $claim) {
            // An attributed statement is not represented as an independently established fact.
            if (trim((string) ($claim['attributed_to'] ?? '')) !== '') {
                continue;
            }
            $id = (string) $claim['id'];
            $checked++;
            $cited = array_intersect_key($sources, array_flip($claim['source_ids'] ?? []));
            $needed = ($claim['consequential'] ?? false) ? 2 : 1;
            $text = (string) $claim['text'];
            $terms = self::terms(TextChecks::normalised($text));
            $counts = self::counts($text);
            $numeric = $counts !== [] || preg_match('/\d/u', $text);
            $independent = $support = $reported = [];

            foreach ($cited as $key => $source) {
                foreach ($independent as $other) {
                    if ($other['domain'] === $source['domain']
                        || ($source['outlet'] !== '' && $other['outlet'] === $source['outlet'])
                        || self::sharedCopy($source['phrases'], $other['phrases'], 8, 0.75)) {
                        continue 2;
                    }
                }
                $independent[] = $source;
                $nearby = self::matchingSentence($terms, $text, $numeric, $source['sentences']);
                // Do not infer a subject mismatch from different languages or a very short claim.
                if (! $nearby && $source['terms'] !== null && count($terms) >= 3 && ! array_intersect_key($terms, $source['terms'])) {
                    continue;
                }
                foreach ($counts as $unit => $values) {
                    $seen = $source['counts'][$unit] ?? [];
                    if (count($values) === 1 && count($seen) === 1) {
                        $reported[$unit][$key] = array_key_first($seen);
                    }
                }
                if ($nearby || ! $numeric || TextChecks::unsupportedFigure($text, $source['excerpt']) === null) {
                    $support[] = $key;
                }
            }

            foreach ($reported as $unit => $values) {
                if (count(array_unique($values)) > 1) {
                    $issues['conflict'] ??= self::finding('source_conflict', 'Claim '.$id.' has different '.$unit.' figures in sources '.implode(', ', array_keys($values)).'. Check the dates, scope and attribution.', 20);
                }
            }
            if (count($independent) < $needed) {
                $issues['independence'] ??= self::finding('source_independence', "Claim $id lacks distinct reporting. Check for a shared outlet, syndicated wording or a missing independent source.", 14);
            } elseif (count($support) < $needed) {
                $gaps[] = ['id' => $id, 'priority' => 2 * (int) ($needed === 2) + (int) $numeric];
            }
        }

        if ($gaps !== []) {
            usort($gaps, static fn (array $a, array $b) => $b['priority'] <=> $a['priority']);
            $count = count($gaps);
            $examples = implode(', ', array_column(array_slice($gaps, 0, 3), 'id'));
            $weight = max(1, (int) round(12 * $count / $checked));
            $issues['support'] = self::finding('source_support', "Limited matching evidence for $count of $checked claims. Compare the full reports for $examples. Consequential claims need two independent sources.", $weight);
        }

        return array_values($issues);
    }

    /** @return list<array{string,array<string,true>}> */
    private static function sentences(string $page): array
    {
        $out = [];
        foreach (preg_split('/(?<=[.!?])\s+|\R+/u', $page, 130) ?: [] as $sentence) {
            $length = mb_strlen($sentence);
            if ($length >= 25 && $length <= 700) {
                $out[] = [$sentence, self::terms(TextChecks::normalised($sentence))];
            }
        }

        return $out;
    }

    /** Extra evidence must place the subject and figures together, away from unrelated page furniture. */
    private static function matchingSentence(array $terms, string $text, bool $numeric, array $sentences): bool
    {
        $minimum = max(3, (int) ceil(count($terms) * 0.55));
        foreach ($sentences as [$sentence, $words]) {
            if (count(array_intersect_key($terms, $words)) >= $minimum
                && (! $numeric || TextChecks::unsupportedFigure($text, $sentence) === null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Compare like quantities only. A score of eight goals in nineteen matches is not a disagreement.
     * Ignore ambiguous totals, ranges and dates. The existing figure check separately handles currency and scale.
     *
     * @return array<string, array<int, true>>
     */
    private static function counts(string $text): array
    {
        $numbers = explode(' ', 'zero one two three four five six seven eight nine ten eleven twelve thirteen fourteen fifteen sixteen seventeen eighteen nineteen twenty');
        $pattern = '/(?<![\pL\pN.,-])(\d{1,9}(?:,\d{3})*|'.implode('|', $numbers).')\s+(?:people\s+(?:were\s+)?)?(deaths?|dead|died|killed|injured|wounded|goals?|assists?|matches|votes?|seats?|cases?|arrests?|passengers?|students?|houses?|families|points?)\b/iu';
        preg_match_all($pattern, mb_strtolower($text), $matches, PREG_SET_ORDER);
        $counts = [];
        foreach ($matches as [, $number, $unit]) {
            $unit = match ($unit) {
                'death', 'deaths', 'dead', 'died', 'killed' => 'death',
                'injured', 'wounded' => 'injury',
                default => rtrim($unit, 's'),
            };
            $value = is_numeric($number[0]) ? (int) str_replace(',', '', $number) : (int) array_search($number, $numbers, true);
            $counts[$unit][$value] = true;
        }

        return $counts;
    }

    /** @param  array<string, mixed>  $p
     * @param  list<array{id: int, title: string, excerpt: string, body: string}>  $recent
     * @return Finding|null
     */
    private static function overlap(array $p, array $recent): ?array
    {
        $body = self::copy((string) ($p['body'] ?? ''));
        if ($body === '') {
            return null;
        }
        $title = (string) ($p['headline'] ?? $p['title'] ?? '');
        $summary = (string) ($p['summary'] ?? $p['excerpt'] ?? '');
        $intro = TextChecks::normalised(mb_substr($body, 0, 1500));
        $phrases = self::phrases($intro);
        $topic = self::terms(TextChecks::normalised($title.' '.$summary));
        $lead = self::terms($intro);
        $warning = null;

        foreach ($recent as $article) {
            $id = (int) $article['id'];
            if ($id === (int) ($p['change']['story'] ?? 0)) {
                continue;
            }
            $other = (string) $article['body'];
            $opening = TextChecks::normalised(TextChecks::withoutAddresses(mb_substr($other, 0, 1500)));
            $shared = count(array_intersect_key($topic, self::terms(TextChecks::normalised($article['title'].' '.$article['excerpt']))));
            // An update can repeat background. Compare the entire body before considering a hold.
            if ($shared >= 3 && count($lead) >= 25 && empty($p['change']) && mb_strlen($other) <= 40000 && $body === self::copy($other)) {
                return self::finding('story_duplicate', "Same full article text and matching topic as story #$id. Review before publishing a second copy.", 45, true);
            }
            if ($warning !== null) {
                continue;
            }
            $related = $shared >= 4 && count(array_intersect_key($lead, self::terms($opening))) >= max(6, count($lead) * 0.35);
            if ($related || self::sharedCopy($phrases, self::phrases($opening), 25, 0.55)) {
                $warning = self::finding('story_overlap', "Substantial overlap with story #$id. Check whether this adds new reporting or belongs in an update.", 10);
            }
        }

        return $warning;
    }

    private static function copy(string $body): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', TextChecks::withoutClosingLines($body)));
    }

    /** @return array<string, true> */
    private static function terms(string $normalised): array
    {
        $terms = preg_split('/\s+/', $normalised) ?: [];

        return array_fill_keys(array_diff(array_filter($terms, static fn (string $word) => strlen($word) >= 3 && ! is_numeric($word)), explode(' ', self::STOP)), true);
    }

    /** @return array<string, true> Sets of four consecutive words, insensitive to punctuation. */
    private static function phrases(string $normalised): array
    {
        $words = explode(' ', $normalised);
        $phrases = [];
        for ($i = 3, $end = count($words); $i < $end; $i++) {
            $phrases[implode(' ', array_slice($words, $i - 3, 4))] = true;
        }

        return $phrases;
    }

    /**
     * @param  array<string, true>  $a
     * @param  array<string, true>  $b
     */
    private static function sharedCopy(array $a, array $b, int $minimum, float $fraction): bool
    {
        $shorter = min(count($a), count($b));

        return $shorter >= $minimum && count(array_intersect_key($a, $b)) >= $shorter * $fraction;
    }

    /** @return Finding */
    private static function finding(string $code, string $message, int $weight, bool $hold = false): array
    {
        return compact('code', 'message', 'weight', 'hold');
    }
}
