<?php

namespace App\Services\Newsroom;

/**
 * Text checks of the movements desk (owner decisions of 2026-12-12, docs/newsroom/COVERAGE-DECISIONS.md), used by the
 * gates G3 and G7 on movement stories. Pure functions on text: no AI, no database, no network.
 *
 *  - attributes() / attributesTo(): whether a text uses a true attribution verb (said, claimed, alleged, according to,
 *    reported ...) and, for attributesTo(), names the movement (or refers back to it after a sentence that does);
 *  - headlineAttributes(): "<Movement>: ..." or a headline naming the movement with an attribution verb;
 *  - unattributedSentences(): the sentences that carry a claim attributed to a movement (most of the claim's key words)
 *    without attributing it to that movement, so a movement's claim is never stated as fact (the disclosure line is
 *    never counted);
 *  - hasDisclosure(): the plain line "The Naija Mirror could not independently confirm ...";
 *  - loadedTerms(): loaded or celebratory words (config autonomist_movements.loaded_terms) in the desk's own voice.
 *
 * These are word checks, not understanding: a sentence that carries a claim in other words is not found, and the
 * newsroom's verifier still reads every sentence (newsroom-plugin/agents/verifier.md).
 */
final class MovementChecks
{
    /**
     * True attribution verbs: the words are someone's claim, not the desk's (review round 1, findings 5 and 7: verbs that
     * do not attribute a claim, such as urge, warn, demand, announce and declare, are not here).
     */
    public const ATTRIBUTION = '/(?<![\p{L}\p{N}])(?:said|says|say|saying|claim(?:s|ed|ing)?|alleg(?:e|es|ed|edly|ing)|according\s+to'
        .'|accus(?:e|es|ed|ing)|report(?:s|ed|ing)?|stated|posted|wrote|writes|added|adds|insist(?:s|ed)|told|tells)(?![\p{L}\p{N}])/iu';

    /** Words that report how someone labelled others; together with ATTRIBUTION they attribute a loaded word to its speaker. */
    private const LABELLING = '/(?<![\p{L}\p{N}])(?:describ(?:e|es|ed|ing)|call(?:s|ed|ing)?|label(?:s|led|ling)|brand(?:s|ed|ing)|designat(?:e|es|ed|ing))(?![\p{L}\p{N}])/iu';

    /** Words that refer back to a movement named in the previous sentence ("the group said ..."). */
    private const BACK_REFERENCE = '/(?<![\p{L}\p{N}])(?:the\s+(?:group|movement|organi[sz]ation|statement|separatists)|it|its|they|their)(?![\p{L}\p{N}])/iu';

    /** Common words that never identify a claim (words under four letters are ignored anyway). */
    private const STOP = ['that', 'this', 'these', 'those', 'with', 'from', 'have', 'were', 'been', 'being', 'their', 'they', 'them',
        'there', 'which', 'what', 'when', 'where', 'while', 'would', 'will', 'could', 'should', 'about', 'after', 'before', 'into',
        'onto', 'over', 'under', 'also', 'than', 'then', 'some', 'such', 'other', 'more', 'most', 'only', 'very', 'just', 'against',
        'between', 'during', 'since', 'until', 'upon', 'group', 'movement', 'movements', 'separatist', 'separatists', 'organisation'];

    /** Lines that say the desk could not confirm a movement's account (MV-4). */
    private const DISCLOSURE = '/the naija mirror (?:could not|couldn t|cannot|can not|was unable to|has been unable to|has not been able to) independently (?:confirm|verify)/';

    /** Whether a text uses an attribution verb (anyone's words, not the desk's). */
    public static function attributes(string $text): bool
    {
        return preg_match(self::ATTRIBUTION, TextChecks::clean($text)) === 1;
    }

    /** Whether a text names the movement (its name as words, compared as readers read it). */
    public static function namesMovement(string $text, string $movement): bool
    {
        $name = TextChecks::normalised($movement);

        return $name !== '' && str_contains(' '.TextChecks::normalised($text).' ', ' '.$name.' ');
    }

    /**
     * Whether a sentence attributes what it says to the movement: an attribution verb, and the movement named in the
     * sentence or, when $referent (the previous sentence named it or referred back to it), referred back to with "the
     * group", "it" and the like (findings 5 and 7); or a sentence of the form "<Movement>: ...".
     */
    public static function attributesTo(string $sentence, string $movement, bool $referent = false): bool
    {
        // The headline form "<Movement>: ..." gives what follows to the movement.
        if (trim($movement) !== '' && preg_match('/^\W*'.preg_quote(trim($movement), '/').'\W*:/iu', TextChecks::clean($sentence)) === 1) {
            return true;
        }
        if (! self::attributes($sentence)) {
            return false;
        }

        return self::namesMovement($sentence, $movement) || ($referent && preg_match(self::BACK_REFERENCE, TextChecks::clean($sentence)) === 1);
    }

    /**
     * Whether a headline attributes a movement's claim: "<Movement>: ..." or a headline that names the movement with an
     * attribution verb ("IPOB says ...", "... , IPOB claims").
     *
     * @param  list<string>  $movements
     */
    public static function headlineAttributes(string $headline, array $movements): bool
    {
        foreach ($movements as $movement) {
            if (trim($movement) === '') {
                continue;
            }
            if (self::attributesTo($headline, $movement)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The sentences of a text that $select picks but that do not attribute what they say to the movement (attributesTo,
     * following back-references from sentence to sentence; $referent: an earlier text the reader has just read, such as
     * the headline before the summary, named the movement). The disclosure line is never one of them.
     *
     * @param  callable(string): bool  $select
     * @return list<string>
     */
    public static function unattributedTo(string $text, string $movement, callable $select, bool $referent = false): array
    {
        $found = [];
        foreach (TextChecks::sentences($text) as $sentence) {
            $attributed = self::attributesTo($sentence, $movement, $referent);
            $names = self::namesMovement($sentence, $movement);
            if ($select($sentence) && ! $attributed && ! self::hasDisclosure($sentence)) {
                $found[] = $sentence;
            }
            $referent = $names || ($referent && $attributed);
        }

        return $found;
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
    public static function unattributedSentences(string $claim, string $movement, string $text, bool $referent = false): array
    {
        $keys = self::keyWords($claim, $movement);
        $count = count($keys);
        if ($count < 2) {
            return [];
        }
        $needed = $count <= 3 ? $count : max(3, (int) ceil(0.6 * $count));

        return self::unattributedTo($text, $movement, function (string $sentence) use ($keys, $needed): bool {
            $words = array_flip(array_map(self::stem(...), explode(' ', TextChecks::normalised($sentence))));

            return count(array_filter($keys, fn (string $key) => isset($words[$key]))) >= $needed;
        }, $referent);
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
            if (self::attributes($sentence) || preg_match(self::LABELLING, TextChecks::clean($sentence)) === 1) {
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

    /**
     * The first of $domains whose address a text names, or null (review round 1, findings 2, 3, 9 and 14): any
     * subdomain ("news.ipob.org", "massob.biafranet.com"), after HTML entities are decoded ("ipob&#46;org") and Markdown
     * backslash escapes removed ("ipob\.org"), on the text as NFKC-cleaned by TextChecks::clean.
     *
     * @param  list<string>  $domains
     */
    public static function namedAddress(string $text, array $domains): ?string
    {
        $text = TextChecks::clean($text);
        for ($i = 0; $i < 3; $i++) {
            $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decoded === $text) {
                break;
            }
            $text = $decoded;
        }
        $text = TextChecks::clean((string) preg_replace('/\\\\(?=[\p{P}\p{S}])/u', '', $text));
        foreach ($domains as $domain) {
            if (trim($domain) === '') {
                continue;
            }
            if (preg_match('/(?<![\p{L}\p{N}-])(?:[\p{L}\p{N}-]+\.)*'.preg_quote($domain, '/').'(?![\p{L}\p{N}-])/iu', $text) === 1) {
                return $domain;
            }
        }

        return null;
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
