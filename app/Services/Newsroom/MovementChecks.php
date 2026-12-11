<?php

namespace App\Services\Newsroom;

/**
 * Text checks of the movements desk (owner decisions of 2026-12-12, docs/newsroom/COVERAGE-DECISIONS.md), used by the
 * gates G3 and G7 on movement stories. Pure functions on text: no AI, no database, no network.
 *
 *  - attributes(): whether a text carries attribution wording (said, claimed, alleged, according to, a statement ...);
 *  - unattributedSentences(): the sentences that carry a claim attributed to a movement (most of the claim's key words)
 *    without such wording, so a movement's claim is never stated as fact;
 *  - hasDisclosure(): the plain line "The Naija Mirror could not independently confirm ...";
 *  - loadedTerms(): loaded or celebratory words (config autonomist_movements.loaded_terms) in the desk's own voice.
 *
 * These are word checks, not understanding: a sentence that carries a claim in other words is not found, and the
 * newsroom's verifier still reads every sentence (newsroom-plugin/agents/verifier.md).
 */
final class MovementChecks
{
    /** Attribution wording: the claim is the movement's (or another party's), not the desk's. */
    public const ATTRIBUTION = '/(?<![\p{L}\p{N}])(?:said|says|say|saying|claim(?:s|ed|ing)?|alleg(?:e|es|ed|edly|ing|ation|ations)'
        .'|accus(?:e|es|ed|ing|ation|ations)|according\s+to|stated|statements?|told|tells|insist(?:s|ed|ing)?|maintain(?:s|ed|ing)?'
        .'|contend(?:s|ed|ing)?|assert(?:s|ed|ing)?|den(?:y|ies|ied|ying)|wrote|writes|announc(?:e|es|ed|ing)|describ(?:e|es|ed|ing)'
        .'|declar(?:e|es|ed|ing)|warn(?:s|ed|ing)?|urg(?:e|es|ed|ing)|demand(?:s|ed|ing)?)(?![\p{L}\p{N}])/iu';

    /** Common words that never identify a claim (words under four letters are ignored anyway). */
    private const STOP = ['that', 'this', 'these', 'those', 'with', 'from', 'have', 'were', 'been', 'being', 'their', 'they', 'them',
        'there', 'which', 'what', 'when', 'where', 'while', 'would', 'will', 'could', 'should', 'about', 'after', 'before', 'into',
        'onto', 'over', 'under', 'also', 'than', 'then', 'some', 'such', 'other', 'more', 'most', 'only', 'very', 'just', 'against',
        'between', 'during', 'since', 'until', 'upon', 'group', 'movement', 'movements', 'separatist', 'separatists', 'organisation'];

    /** Lines that say the desk could not confirm a movement's account (MV-4). */
    private const DISCLOSURE = '/the naija mirror (?:could not|couldn t|cannot|can not|was unable to|has been unable to|has not been able to) independently (?:confirm|verify)/';

    public static function attributes(string $text): bool
    {
        return preg_match(self::ATTRIBUTION, TextChecks::clean($text)) === 1;
    }

    /**
     * The key words of a claim: words of four or more letters and numbers, stemmed (stem()), without common words,
     * attribution wording and the words of the movement's name.
     *
     * @return list<string>
     */
    public static function keyWords(string $claim, string $movement): array
    {
        $name = array_flip(array_map(self::stem(...), explode(' ', TextChecks::normalised($movement))));
        $keys = [];
        foreach (explode(' ', TextChecks::normalised($claim)) as $word) {
            $numeric = preg_match('/\d/', $word) === 1;
            if ($word === '' || (! $numeric && (mb_strlen($word) < 4 || in_array($word, self::STOP, true) || preg_match(self::ATTRIBUTION, $word) === 1))) {
                continue;
            }
            $stem = self::stem($word);
            if (! isset($name[$stem]) && ! isset($name[$word])) {
                $keys[$stem] = true;
            }
        }

        return array_keys($keys);
    }

    /**
     * The sentences of a reader text that carry a claim attributed to a movement without attribution wording. A
     * sentence carries the claim when it holds all of the claim's key words (three or fewer) or at least three and 60%
     * of them; a claim with fewer than two key words cannot be found and is not checked here.
     *
     * @return list<string>
     */
    public static function unattributedSentences(string $claim, string $movement, string $text): array
    {
        $keys = self::keyWords($claim, $movement);
        $count = count($keys);
        if ($count < 2) {
            return [];
        }
        $needed = $count <= 3 ? $count : max(3, (int) ceil(0.6 * $count));
        $found = [];
        foreach (TextChecks::sentences($text) as $sentence) {
            $words = array_flip(array_map(self::stem(...), explode(' ', TextChecks::normalised($sentence))));
            $hits = count(array_filter($keys, fn (string $key) => isset($words[$key])));
            if ($hits >= $needed && ! self::attributes($sentence)) {
                $found[] = $sentence;
            }
        }

        return $found;
    }

    public static function hasDisclosure(string $text): bool
    {
        return preg_match(self::DISCLOSURE, TextChecks::normalised($text)) === 1;
    }

    /**
     * Loaded or celebratory words (config autonomist_movements.loaded_terms) used in the desk's own voice: in a sentence
     * without attribution wording, outside quotation marks, and not part of a watched movement name.
     *
     * @return list<string>
     */
    public static function loadedTerms(string $text): array
    {
        $names = (array) config('autonomist_movements.watch.names', []);
        $found = [];
        foreach (TextChecks::sentences($text) as $sentence) {
            foreach (TextChecks::quotations($sentence) as $quoted) {
                $sentence = str_replace($quoted, ' ', $sentence);
            }
            foreach ($names as $name) {
                $sentence = (string) preg_replace('/(?<![\p{L}\p{N}])'.preg_quote((string) $name, '/').'/iu', ' ', $sentence);
            }
            if (self::attributes($sentence)) {
                continue;
            }
            foreach ((array) config('autonomist_movements.loaded_terms', []) as $term) {
                $pattern = '/(?<![\p{L}\p{N}])'.str_replace('\ ', '\s+', preg_quote((string) $term, '/')).'(?![\p{L}\p{N}])/iu';
                if (preg_match($pattern, $sentence) === 1) {
                    $found[mb_strtolower((string) $term)] = true;
                }
            }
        }

        return array_keys($found);
    }

    /** Names compared as readers read them: lower case, punctuation dropped. */
    public static function sameName(string $a, string $b): bool
    {
        $a = TextChecks::normalised($a);

        return $a !== '' && $a === TextChecks::normalised($b);
    }

    /** A rough stem, so "arrested", "arrests" and "arrest" compare equal: -ing, -ed, -es or -s off, at least 4 letters left. */
    private static function stem(string $word): string
    {
        foreach (['ing', 'ed', 'es', 's'] as $suffix) {
            if (str_ends_with($word, $suffix) && mb_strlen($word) - mb_strlen($suffix) >= 4) {
                return mb_substr($word, 0, mb_strlen($word) - mb_strlen($suffix));
            }
        }

        return $word;
    }
}
