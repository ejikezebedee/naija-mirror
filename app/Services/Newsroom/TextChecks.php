<?php

namespace App\Services\Newsroom;

/**
 * Pure text checks used by the server gates (G4 figures, G5 copying), ported from StoryChecks on the unmerged
 * feature/ai-desk branch, where they compared a draft with a whole fetched source. Here they compare the package's
 * story text with the short supporting excerpts the package declares:
 *
 * - copiedRun(): a run of N consecutive words shared with any excerpt fails, outside quotations attributed to a
 *   speaker in the same sentence ("said", "told" ...);
 * - unsupportedFigure(): every figure in the story, in digits or in words (with currency/unit, dates, scales such as
 *   "bn"), must appear in an excerpt with the same value and unit; vague quantity words ("dozens", "several",
 *   "majority" ...) only when an excerpt uses the same word.
 *
 * No AI, no database, no network.
 */
final class TextChecks
{
    /** A quotation counts as attributed when one of these words is in the same sentence, before or after it. */
    private const SPEECH = '/\b(?:said|says|say|told|tells|added|adds|stated|noted|explained|explains|announced|announces|declared|declares|warned|warns|according to)\b/i';

    /** A quotation inside one paragraph (paragraphs are checked one at a time, see unquoted()). */
    private const QUOTATION = '/"[^"]*"|“[^”]*”/u';

    /**
     * Figures in digits, on lower-cased text: currency, number, scale and unit. Any currency sign (\p{Sc}) and the
     * letter codes ngn/usd/eur/gbp/us$ and the naira "n" prefix are read before the number; unit words after it, joined
     * by a space or a hyphen ("5 billion" and "5-billion" read the same).
     * Digits attached to letters count too ("Q4", "COVID19"); only the letter currency prefixes need a word start.
     */
    private const DIGITS = '~(?<cur>\p{Sc}|(?<![\p{L}\p{N}])(?:(?:ngn|usd|eur|gbp)\s?|us\$|n(?=\d)))?(?<num>\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?)'
        .'(?:[\s-]?(?<scale>trillion|billion|million|thousand|tn|bn|mn)(?![\p{L}\p{N}])|(?<short>[mk])(?![\p{L}\p{N}]))?'
        .'(?:[\s-]?(?<suf>%|(?:per\s?cent|'.self::UNIT_WORDS.')(?![\p{L}])))?~u';

    /** Unit and currency words read after a figure. */
    private const UNIT_WORDS = 'percent|naira|kobo|dollars?|euros?|pounds?|cents?|francs?|cfa|yuan|yen|rand|rupees?|cedis?|riyals?|dirhams?';

    private const UNIT_WORD = '/^(?:'.self::UNIT_WORDS.')$/';

    /** Known currency and unit markers. Any other marker is its own unit ("other:<marker>") and matches only itself. */
    private const UNIT_MARKERS = [
        '₦' => 'naira', 'ngn' => 'naira', 'n' => 'naira', 'naira' => 'naira',
        'kobo' => 'kobo',
        '$' => 'dollar', 'us$' => 'dollar', 'usd' => 'dollar', 'dollar' => 'dollar', 'dollars' => 'dollar',
        '€' => 'euro', 'eur' => 'euro', 'euro' => 'euro', 'euros' => 'euro',
        '£' => 'pound', 'gbp' => 'pound', 'pound' => 'pound', 'pounds' => 'pound',
        '%' => 'percent', 'percent' => 'percent',
    ];

    private const MONTH = '(?:jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sept?(?:ember)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?)';

    private const UNITS = [
        'zero' => 0, 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8,
        'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15,
        'sixteen' => 16, 'seventeen' => 17, 'eighteen' => 18, 'nineteen' => 19,
    ];

    private const TENS = ['twenty' => 20, 'thirty' => 30, 'forty' => 40, 'fifty' => 50, 'sixty' => 60, 'seventy' => 70, 'eighty' => 80, 'ninety' => 90];

    private const SCALES = ['thousand' => 1e3, 'million' => 1e6, 'billion' => 1e9, 'trillion' => 1e12];

    private const SHORT_SCALES = ['tn' => 1e12, 'bn' => 1e9, 'mn' => 1e6, 'm' => 1e6, 'k' => 1e3];

    /** Vague quantity words: allowed only if the source uses the same word ("few" covers "a few"). */
    private const VAGUE = [
        'dozen', 'dozens', 'tens', 'hundreds', 'thousands', 'millions', 'billions', 'trillions',
        'scores', 'several', 'numerous', 'few', 'many', 'handful', 'countless', 'half', 'halved', 'majority', 'most',
        'double', 'doubled', 'triple', 'tripled', 'quadruple', 'quadrupled', 'twice', 'thrice',
    ];

    /**
     * The first run of $runLength consecutive words that a story text shares with a source text, or null.
     *
     * @param  list<string>  $storyTexts
     * @param  list<string>  $sourceTexts
     */
    public static function copiedRun(array $storyTexts, array $sourceTexts, int $runLength): ?string
    {
        $runs = [];
        foreach ($sourceTexts as $sourceText) {
            $words = self::words($sourceText);
            for ($i = 0; $i + $runLength <= count($words); $i++) {
                $runs[implode(' ', array_slice($words, $i, $runLength))] = true;
            }
        }
        foreach ($storyTexts as $text) {
            foreach (self::unquoted($text) as $segment) {
                $words = self::words($segment);
                for ($i = 0; $i + $runLength <= count($words); $i++) {
                    $run = implode(' ', array_slice($words, $i, $runLength));
                    if (isset($runs[$run])) {
                        return $run;
                    }
                }
            }
        }

        return null;
    }

    /**
     * The first figure or vague quantity in the story that no source text supports, or null when all are supported.
     * Both texts are compared after clean() (NFKC, invisible characters removed, every digit as ASCII).
     */
    public static function unsupportedFigure(string $storyText, string $sourceText): ?string
    {
        $story = mb_strtolower(self::clean($storyText));
        $source = mb_strtolower(self::clean($sourceText));

        foreach (self::VAGUE as $word) {
            $pattern = '/(?<![\p{L}\p{N}])'.$word.'(?![\p{L}\p{N}])/u';
            if (preg_match($pattern, $story) === 1 && preg_match($pattern, $source) !== 1) {
                return $word;
            }
        }

        $known = self::figuresIn($source);
        foreach (self::figuresIn($story) as $figure) {
            $found = false;
            foreach ($known as $candidate) {
                if (self::licenses($candidate, $figure)) {
                    $found = true;
                    break;
                }
            }
            if (! $found) {
                return $figure['text'];
            }
        }

        return null;
    }

    /**
     * Story text without web addresses and the closing lines, for the figure check (G4): Markdown link destinations
     * ("[text](address)" keeps the text), reference definitions, autolinks and bare URLs, the "Sources:" line and the
     * AI disclosure line ("This report was prepared with AI assistance ..."). Numbers in addresses are not facts.
     */
    public static function withoutAddresses(string $markdown): string
    {
        $text = (string) preg_replace('/^[ \t>*_]*sources?\s*:.*$/mi', ' ', $markdown);
        $text = (string) preg_replace('/^[ \t>*_]*this (?:report|story|article) was (?:prepared|written|produced|generated)\b[^\n]*\bAI\b[^\n]*$/mi', ' ', $text);
        $text = (string) preg_replace('/^[ \t]{0,3}\[[^\]\n]+\]:[ \t]*\S.*$/m', ' ', $text);
        $text = (string) preg_replace('/\]\(\s*<?[^)\s>]*>?(?:\s+"[^"\n]*")?\s*\)/', '] ', $text);
        $text = (string) preg_replace('/<(?:https?|ftp|mailto):[^>\s]*>/i', ' ', $text);

        return (string) preg_replace('/(?<![\p{L}\p{N}])(?:https?:\/\/|www\.)[^\s<>()\[\]]+/iu', ' ', $text);
    }

    /**
     * Quotation patterns for quotations(), each capturing the quoted words. Double quotes: straight, curly, low-9
     * („…“ or „…”) and guillemets. Single quotes (curly or straight) only around three or more words, opening after
     * the start, a space or an opening bracket or dash, and closing before a space, punctuation or the end, so
     * apostrophes ("Nigeria's", "farmers' union") are not read as quotation marks; an apostrophe followed by a letter
     * may appear inside ("'Nigeria's best days'").
     */
    private const QUOTATION_PATTERNS = [
        '/"([^"\n]+)"/u',
        '/“([^“”\n]+)”/u',
        '/„([^„“”\n]+)[“”]/u',
        '/«([^«»\n]+)»/u',
        '/(?<![\p{L}\p{N}])‘((?:[^‘’\n]|’(?=\p{L}))+)’(?![\p{L}\p{N}])/u',
        '/(?:^|(?<=[\s(\[–—-]))\'((?:[^\'\n]|\'(?=\p{L}))+?)\'(?=[\s\p{P}]|$)/mu',
    ];

    /** Single-quoted spans count as quotations only from this many words. */
    private const SINGLE_QUOTE_MIN_WORDS = 3;

    /**
     * The quotations in a text, inside one paragraph each, without the marks (see QUOTATION_PATTERNS).
     *
     * @return list<string>
     */
    public static function quotations(string $text): array
    {
        $found = [];
        foreach (preg_split('/\n[ \t\r]*\n/', self::clean($text)) ?: [$text] as $paragraph) {
            foreach (self::QUOTATION_PATTERNS as $index => $pattern) {
                preg_match_all($pattern, $paragraph, $matches);
                foreach ($matches[1] as $quotation) {
                    $inner = trim($quotation);
                    $single = $index >= 4;
                    if ($inner !== '' && (! $single || self::wordCount($inner) >= self::SINGLE_QUOTE_MIN_WORDS)) {
                        $found[] = $inner;
                    }
                }
            }
        }

        return $found;
    }

    /**
     * The text in a canonical form for comparisons: valid UTF-8, Unicode NFKC (compatibility forms such as full-width
     * letters, ligatures and non-breaking spaces folded), invisible characters removed (zero-width spaces and joiners,
     * direction marks and embeddings, word joiner, byte-order mark, soft hyphen) and every decimal digit as an ASCII
     * digit (Arabic-Indic, Devanagari ... digits are not folded by NFKC). Without this, "5\u{200B}0" or "٥٠" would hide
     * a figure from the checks.
     */
    public static function clean(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $normal = \Normalizer::normalize($text, \Normalizer::FORM_KC);
        $text = is_string($normal) ? $normal : $text;
        $text = (string) preg_replace('/[\x{00AD}\x{180E}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}]/u', '', $text);

        return (string) preg_replace_callback('/(?![0-9])\p{Nd}/u', function (array $m): string {
            $digit = \IntlChar::charDigitValue(mb_ord($m[0], 'UTF-8'));

            return $digit >= 0 && $digit <= 9 ? (string) $digit : $m[0];
        }, $text);
    }

    /**
     * The text a reader sees on an HTML page: scripts, styles, templates, SVG, comments and the head removed, tags
     * replaced by spaces, entities decoded. A page that is not valid UTF-8 is read as Windows-1252.
     */
    public static function visibleText(string $html): string
    {
        if (! mb_check_encoding($html, 'UTF-8')) {
            $html = (string) mb_convert_encoding($html, 'UTF-8', 'Windows-1252');
        }
        $html = (string) preg_replace('~<!--.*?(?:-->|\z)~s', ' ', $html);
        $html = (string) preg_replace('~<(script|style|template|svg|head)\b[^>]*>.*?(?:</\1\s*>|\z)~is', ' ', $html);
        $html = (string) preg_replace('~<[^>]*>~', ' ', $html);

        return html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Whether $needle appears in $haystack as a contiguous run of words, after clean(), lower-casing and dropping
     * punctuation (so quote marks, dashes, apostrophes and line breaks do not matter, but word order does).
     */
    public static function containsWords(string $haystack, string $needle): bool
    {
        $words = self::words($needle);
        if ($words === []) {
            return false;
        }

        return str_contains(' '.implode(' ', self::words($haystack)).' ', ' '.implode(' ', $words).' ');
    }

    /** Words in a text, as copiedRun() counts them. */
    public static function wordCount(string $text): int
    {
        return count(self::words($text));
    }

    /** Lower-cased words joined by single spaces, punctuation dropped (for "is this text inside that one" checks). */
    public static function normalised(string $text): string
    {
        return implode(' ', self::words($text));
    }

    /**
     * Whether a source figure allows a story figure: the same value, and
     * - a story figure with a unit needs the same unit in the source;
     * - a figure with an unknown currency or unit ("other:…") matches only the same marker, never a different or no unit;
     * - a source date (day of a month, or a year) allows only a date in the story (controller ruling T5-7).
     *
     * @param  array{text: string, value: float, unit: ?string, date: bool}  $source
     * @param  array{text: string, value: float, unit: ?string, date: bool}  $story
     */
    private static function licenses(array $source, array $story): bool
    {
        if (! self::sameValue($story['value'], $source['value'])) {
            return false;
        }
        if ($source['date'] && ! $story['date']) {
            return false;
        }
        if (str_starts_with((string) $source['unit'], 'other:') || str_starts_with((string) $story['unit'], 'other:')) {
            return $story['unit'] === $source['unit'];
        }

        return $story['unit'] === null || $story['unit'] === $source['unit'];
    }

    /**
     * The figures in lower-cased text.
     *
     * @return list<array{text: string, value: float, unit: ?string, date: bool}>
     */
    private static function figuresIn(string $text): array
    {
        $figures = [];
        preg_match_all(self::DIGITS, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        foreach ($matches as $match) {
            $number = (string) $match['num'][0];
            $value = (float) str_replace(',', '', $number);
            $scale = $match['scale'][0] ?? $match['short'][0] ?? null;
            if ($scale !== null) {
                $value *= self::SCALES[$scale] ?? self::SHORT_SCALES[$scale];
            }
            $unit = self::unit($match['cur'][0] ?? null, $match['suf'][0] ?? null);
            $plain = $scale === null && $unit === null;
            $figures[] = [
                'text' => trim((string) $match[0][0]),
                'value' => $value,
                'unit' => $unit,
                'date' => $plain && self::isDate($text, $number, $match['num'][1]),
            ];
        }

        return array_merge($figures, self::figuresInWords($text));
    }

    /**
     * Whether a plain number is part of a date: a day number 1-31 next to a month name ("december 10", "10 december",
     * "10th of december"), or a four-digit year from 1900 to 2100.
     */
    private static function isDate(string $text, string $number, int $offset): bool
    {
        if (preg_match('/^\d{4}$/', $number) === 1) {
            return (int) $number >= 1900 && (int) $number <= 2100;
        }
        if (preg_match('/^\d{1,2}$/', $number) !== 1 || (int) $number < 1 || (int) $number > 31) {
            return false;
        }
        // Byte-based context without the u flag: month names are ASCII, and a cut multibyte character cannot match.
        $before = substr($text, max(0, $offset - 20), min($offset, 20));
        $after = substr($text, $offset + strlen($number), 30);

        return preg_match('/(?<![a-z])'.self::MONTH.'\.?\s*$/', $before) === 1
            || preg_match('/^(?:st|nd|rd|th)?\s*(?:of\s+)?'.self::MONTH.'(?![a-z])/', $after) === 1;
    }

    /**
     * Numbers written in words ("five", "twenty-five", "two hundred and fifty", "a million", "five per cent").
     *
     * @return list<array{text: string, value: float, unit: ?string, date: bool}>
     */
    private static function figuresInWords(string $text): array
    {
        preg_match_all('/\p{L}+/u', $text, $matches, PREG_OFFSET_CAPTURE);
        $tokens = $matches[0];
        $count = count($tokens);
        // Two tokens belong to one number only when separated by spaces or a hyphen.
        $joined = fn (int $j) => $j > 0 && $j < $count
            && preg_match('/^[\s\-]+$/u', substr($text, $tokens[$j - 1][1] + strlen($tokens[$j - 1][0]), $tokens[$j][1] - $tokens[$j - 1][1] - strlen($tokens[$j - 1][0]))) === 1;
        $isNumberWord = fn (string $word) => isset(self::UNITS[$word]) || isset(self::TENS[$word]);

        $figures = [];
        $i = 0;
        while ($i < $count) {
            $word = $tokens[$i][0];
            $startsWithA = $word === 'a' && $joined($i + 1) && ($tokens[$i + 1][0] === 'hundred' || isset(self::SCALES[$tokens[$i + 1][0]]));
            if (! $isNumberWord($word) && ! $startsWithA) {
                $i++;

                continue;
            }

            $total = 0.0;
            $current = 0.0;
            $last = null;
            $j = $i;
            while ($j < $count && ($j === $i || $joined($j))) {
                $word = $tokens[$j][0];
                if ($j === $i && $word === 'a') {
                    $current = 1.0;
                    $last = 'unit';
                } elseif (isset(self::UNITS[$word])) {
                    if ($last === 'unit' || ($last === 'ten' && self::UNITS[$word] >= 10) || ($last === 'ten' && $word === 'zero')) {
                        break;
                    }
                    $current += self::UNITS[$word];
                    $last = 'unit';
                } elseif (isset(self::TENS[$word])) {
                    if ($last === 'unit' || $last === 'ten') {
                        break;
                    }
                    $current += self::TENS[$word];
                    $last = 'ten';
                } elseif ($word === 'hundred' && $last !== null && $last !== 'hundred') {
                    $current = max($current, 1.0) * 100;
                    $last = 'hundred';
                } elseif (isset(self::SCALES[$word]) && $last !== null && $last !== 'scale') {
                    $total += max($current, 1.0) * self::SCALES[$word];
                    $current = 0.0;
                    $last = 'scale';
                } elseif ($word === 'and' && ($last === 'hundred' || $last === 'scale') && $joined($j + 1) && $isNumberWord($tokens[$j + 1][0])) {
                    // "two hundred and fifty"
                } else {
                    break;
                }
                $j++;
            }

            $end = $tokens[$j - 1][1] + strlen($tokens[$j - 1][0]);
            $suffix = null;
            if ($joined($j)) {
                $next = $tokens[$j][0];
                $suffix = match (true) {
                    preg_match(self::UNIT_WORD, $next) === 1 => $next,
                    $next === 'per' && $joined($j + 1) && $tokens[$j + 1][0] === 'cent' => 'per cent',
                    default => null,
                };
            }
            $figures[] = [
                'text' => substr($text, $tokens[$i][1], $end - $tokens[$i][1]),
                'value' => $total + $current,
                'unit' => self::unit(null, $suffix),
                'date' => false,
            ];
            $i = $j;
        }

        return $figures;
    }

    /**
     * The unit of a figure from the marker before it and the word after it: a known unit from UNIT_MARKERS,
     * "other:<marker>" for any other currency or unit, or null when there is none. A marker before and a word after
     * that disagree ("$5 naira") make an unknown unit, which matches nothing else.
     */
    private static function unit(?string $currency, ?string $suffix): ?string
    {
        $units = [];
        foreach ([$currency, $suffix] as $marker) {
            if ($marker !== null) {
                $marker = preg_replace('/\s+/u', '', $marker) ?? '?';
                $units[] = self::UNIT_MARKERS[$marker] ?? 'other:'.$marker;
            }
        }

        return match (count(array_unique($units))) {
            0 => null,
            1 => $units[0],
            default => 'other:'.implode('+', $units),
        };
    }

    private static function sameValue(float $a, float $b): bool
    {
        return abs($a - $b) <= 1e-9 * max(1.0, abs($a), abs($b));
    }

    /**
     * The parts of a text outside quotations attributed to a speaker. A quotation is exempt only when it is opened
     * and closed inside one paragraph (paragraphs are separated by a blank line) and a speech word such as "said" is
     * in the same sentence, just before or just after it. A paragraph whose quote marks do not balance (an odd number
     * of straight quotes, or unequal curly opening and closing quotes) exempts nothing, so a stray quote mark cannot
     * pair with a later one across narrative text. Segments are split only at exempt quotations, so a copied run
     * that crosses a paragraph break is still found.
     *
     * @return list<string>
     */
    private static function unquoted(string $text): array
    {
        $paragraphs = preg_split('/\n[ \t\r]*\n/', $text, -1, PREG_SPLIT_OFFSET_CAPTURE);
        if ($paragraphs === false) {
            return [$text];
        }

        $segments = [];
        $from = 0;
        foreach ($paragraphs as [$paragraph, $start]) {
            if (substr_count($paragraph, '"') % 2 !== 0 || substr_count($paragraph, '“') !== substr_count($paragraph, '”')) {
                continue;
            }
            preg_match_all(self::QUOTATION, $paragraph, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[0] as [$quotation, $offset]) {
                $before = substr($paragraph, max(0, $offset - 150), min($offset, 150));
                $before = (string) preg_replace('/^.*[.!?]/s', '', $before);
                $after = (string) preg_replace('/[.!?].*$/s', '', substr($paragraph, $offset + strlen($quotation), 150));
                if (preg_match(self::SPEECH, $before) === 1 || preg_match(self::SPEECH, $after) === 1) {
                    $segments[] = substr($text, $from, $start + $offset - $from);
                    $from = $start + $offset + strlen($quotation);
                }
            }
        }
        $segments[] = substr($text, $from);

        return $segments;
    }

    /** @return list<string> lower-cased words, punctuation dropped */
    private static function words(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(self::clean($text)), -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false) {
            throw new \UnexpectedValueException('The text could not be split into words.');
        }

        return $words;
    }
}
