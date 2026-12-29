<?php

namespace App\Services\Newsroom;

/**
 * Pure text checks used by the server gates (G4 figures, G5 copying), ported from StoryChecks on the unmerged
 * feature/ai-desk branch, where they compared a draft with a whole fetched source. Here they compare the package's
 * story text with the short supporting excerpts the package declares:
 *
 * - copiedRun(): a run of N consecutive words shared with any excerpt fails, outside quotations attributed to a
 *   speaker in the same sentence ("said", "told", "stressed" ...); the quotations are exactly those quotations()
 *   finds, so every span exempt from the copy check is also held to the quote rules (G5); copiedRuns() gives every
 *   such run (G5 lists them all, so one revision can fix them all);
 * - unsupportedFigure(): every figure in the story, in digits or in words (with currency/unit, dates, scales such as
 *   "bn"), must appear in one excerpt with the same value and unit; vague quantity words ("dozens", "several",
 *   "majority" ...) only when an excerpt uses the same word.
 *
 * The gates give the body as readers see it (renderedText() of the rendered Markdown), so entities, emphasis and
 * link addresses read as they are shown.
 *
 * No AI, no database, no network.
 */
final class TextChecks
{
    /** A quotation counts as attributed when one of these words is in the same sentence, before or after it. */
    private const SPEECH = '/\b(?:said|says|say|saying|told|tells|tell|added|adds|stated|states|noted|notes|explained|explains|announced|announces'
        .'|declared|declares|warned|warns|stressed|stresses|insisted|insists|argued|argues|urged|urges|disclosed|discloses|maintained|maintains'
        .'|wrote|writes|asked|asks|replied|replies|responded|responds|recalled|recalls|observed|observes|remarked|remarks|emphasi[sz]ed|emphasi[sz]es'
        .'|assured|assures|promised|promises|vowed|vows|pledged|pledges|revealed|reveals|confirmed|confirms|alleged|alleges|lamented|laments'
        .'|cautioned|cautions|acknowledged|acknowledges|conceded|concedes|contended|contends|reiterated|reiterates|commented|comments|continued'
        .'|concluded|concludes|demanded|demands|testified|testifies|tweeted|tweets|posted|admitted|admits|claimed|claims|described|describes'
        .'|according to|in a statement)\b/i';

    /**
     * Titles and abbreviations whose point does not end a sentence ("Gov. Abba Yusuf said"), for the attribution window.
     * Single letters with a point ("B.", "U.S.") are handled apart.
     */
    private const ABBREVIATIONS = 'mr|mrs|ms|messrs|dr|prof|gov|govs|sen|sens|hon|rep|reps|gen|lt|col|maj|capt|cpt|brig|adm|cdr|cmdr|sgt|cpl|insp|supt'
        .'|rev|rt|st|jr|sr|engr|barr|arc|pharm|amb|comr|pres|sec|dep|asst|fr|pst|alh|mal|vs|approx|dept|govt|corp|inc|ltd';

    /**
     * Figures in digits, on lower-cased text: currency, number, scale and unit. Any currency sign (\p{Sc}) and the
     * letter codes ngn/usd/eur/gbp/us$ and the naira "n" prefix are read before the number; unit words after it, joined
     * by a space or a hyphen ("5 billion" and "5-billion" read the same; unicode hyphens are folded to "-" first).
     * Digits attached to letters count too ("Q4", "COVID19"); only the letter currency prefixes need a word start.
     * Scale abbreviations of the Nigerian and wire press ("N5trn", "$3 bln", "N4.5mln", "$3b") keep their scale.
     */
    private const DIGITS = '~(?<cur>\p{Sc}|(?<![\p{L}\p{N}])(?:(?:ngn|usd|eur|gbp)\s?|us\$|n(?=\d)))?(?<num>\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?)'
        .'(?:[\s-]?(?<scale>trillion|billion|million|thousand|trn|tn|bln|bn|mln|mn)(?![\p{L}\p{N}])|(?<short>[mkb])(?![\p{L}\p{N}]))?'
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

    private const SHORT_SCALES = ['trn' => 1e12, 'tn' => 1e12, 'bln' => 1e9, 'bn' => 1e9, 'b' => 1e9, 'mln' => 1e6, 'mn' => 1e6, 'm' => 1e6, 'k' => 1e3];

    /** Ordinal words: "twenty-first" is an ordinal, not the figure 20. */
    private const ORDINALS = ['first', 'second', 'third', 'fourth', 'fifth', 'sixth', 'seventh', 'eighth', 'ninth'];

    /** "one" is a pronoun, not the figure 1, after these words ("no one", "each one") ... */
    private const PRONOUN_ONE_AFTER = ['no', 'any', 'every', 'each', 'the', 'this', 'that', 'which'];

    /** ... before these words ("one of the", "one another", "one by one") ... */
    private const PRONOUN_ONE_BEFORE = ['of', 'another', 'by', 'after'];

    /** ... and in these hyphenated words ("one-off", "one-time", "one-on-one"). */
    private const PRONOUN_ONE_COMPOUND = ['off', 'time', 'sided', 'way', 'on', 'stop'];

    /** Month names that are also ordinary words ("20 may have died", "15 march participants"). */
    private const MONTH_HOMOGRAPHS = ['may', 'mar', 'march'];

    /**
     * The fixed AI sentence that older bodies end with (the editorial-style skill wrote it until 2026-12-13). It is not
     * required: the checks leave it out like a "Sources:" line, and readers never see it (withoutAiNote).
     */
    private const DISCLOSURE = 'This report was prepared with AI assistance and checked against the sources listed.';

    /** HTML elements that start a new block (a paragraph break in renderedText()); every other tag is inline. */
    private const BLOCK_TAGS = ['address', 'article', 'aside', 'blockquote', 'dd', 'details', 'div', 'dl', 'dt', 'figcaption', 'figure', 'footer',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'li', 'main', 'nav', 'ol', 'p', 'pre', 'section', 'summary', 'table', 'tbody', 'td',
        'tfoot', 'th', 'thead', 'tr', 'ul'];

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
     * Every run of $runLength or more consecutive words that a story text shares with a source text, in the order of
     * the story texts, read exactly as copiedRun() reads them (the same words, the same exempt quotations): the result
     * is empty exactly when copiedRun() gives null. Overlapping shared windows are joined into one maximal run, so a
     * copied 20-word sentence is one run, not nine. Each run names the story text it is in (the key of $storyTexts),
     * every source whose text holds one of its $runLength-word windows (the keys of $sourceTexts; for each window the
     * first such source, so a run stitched across two overlapping excerpts names both), and how often it is in that text.
     *
     * @param  array<string, string>  $storyTexts  label => text
     * @param  array<array-key, string>  $sourceTexts  source id => text
     * @return list<array{words: string, text: string, sources: list<string>, count: int}>
     */
    public static function copiedRuns(array $storyTexts, array $sourceTexts, int $runLength): array
    {
        $windows = [];
        foreach ($sourceTexts as $sourceId => $sourceText) {
            $words = self::words($sourceText);
            for ($i = 0; $i + $runLength <= count($words); $i++) {
                $windows[implode(' ', array_slice($words, $i, $runLength))] ??= (string) $sourceId;
            }
        }
        $found = [];
        foreach ($storyTexts as $label => $text) {
            foreach (self::unquoted($text) as $segment) {
                $words = self::words($segment);
                $window = fn (int $i): string => implode(' ', array_slice($words, $i, $runLength));
                for ($i = 0; $i + $runLength <= count($words); $i++) {
                    if (! isset($windows[$window($i)])) {
                        continue;
                    }
                    $last = $i;
                    $sources = [$windows[$window($i)]];
                    while ($last + 1 + $runLength <= count($words) && isset($windows[$window($last + 1)])) {
                        $last++;
                        $sources[] = $windows[$window($last)];
                    }
                    $run = implode(' ', array_slice($words, $i, $last - $i + $runLength));
                    $key = $label.'|'.$run;
                    $found[$key] ??= ['words' => $run, 'text' => (string) $label, 'sources' => array_values(array_unique($sources)), 'count' => 0];
                    $found[$key]['count']++;
                    $i = $last;
                }
            }
        }

        return array_values($found);
    }

    /**
     * The first figure or vague quantity in the story that no source text supports, or null when all are supported.
     * Texts are compared after clean() (NFKC, invisible characters removed, every digit as ASCII) with unicode hyphens
     * read as "-". Each source text (excerpt) is read on its own, so a number at the end of one excerpt and a scale or
     * unit at the start of the next never make a figure that no source states.
     *
     * @param  string|list<string>  $sourceTexts
     */
    public static function unsupportedFigure(string $storyText, string|array $sourceTexts): ?string
    {
        $storyOriginal = self::figureText($storyText);
        // ASCII lower-casing keeps every byte offset, so isDate() can look at the original case ("20 May", "20 may have").
        $story = strtolower($storyOriginal);
        $sources = [];
        foreach ((array) $sourceTexts as $sourceText) {
            $original = self::figureText((string) $sourceText);
            $sources[] = [strtolower($original), $original];
        }

        foreach (self::VAGUE as $word) {
            $pattern = '/(?<![\p{L}\p{N}])'.$word.'(?![\p{L}\p{N}])/u';
            if (preg_match($pattern, $story) === 1 && array_filter($sources, fn (array $s) => preg_match($pattern, $s[0]) === 1) === []) {
                return $word;
            }
        }

        $known = [];
        foreach ($sources as [$source, $original]) {
            array_push($known, ...self::figuresIn($source, $original));
        }
        foreach (self::figuresIn($story, $storyOriginal) as $figure) {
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
     * A number as pages in other languages write it, read as English does (sources with "english": false): with groups
     * and decimals ("1.234,5"), in groups ("14.000", "14 000", "14’000"; "4.125 %" and "1.375 billion" are English
     * decimals), or with a decimal comma ("9,5", "0,125"). "14,000" stays: many such pages write it for fourteen thousand.
     */
    private const FOREIGN_NUMBER = '~(?<![\d.,])(?:(?<both>(?!0)\d{1,3}(?:[.\'’ ]\d{3})+,\d+)(?!\d|,\d)'
        .'|(?<groups>(?!0)\d{1,3}(?:(?:[.\'’]\d{3})+(?!\s?(?:%|per\s?cent|por\s?ciento|por\s?cento|pour\s?cent|(?:million|billion|trillion|trn|tn|bn)\b))|(?: \d{3})+))(?!\d|[.,]\d)'
        .'|(?<decimal>0,\d+|\d+,\d{1,2})(?!\d|,\d))~u';

    /** A number before a word such as "millones", "Mrd." or "mi": "1.500 millones" is neither 1,500 nor 1.5, so it proves nothing. "MM" is millions, "mm" is millimetres. */
    private const SCALED_NUMBER = '~(?<![\d.,])\d(?:[\d.,\'’ ]*\d)?(?=[\s-]{0,2}(?:mil|mila|mille|mill[oó]n|millones|millions|millionen|mio|milh[ãa]o|milh[õo]es|milion[eiy]?|miljoen|miljoner|milliards?|milliarden?|mrd|miliard[aieoy]?|miljard(?:er)?'
        .'|bill[oó]n|billones|bilh[ãa]o|bilh[õo]es|bilioni|trill[oó]n|trillones|trilh[ãa]o|trilh[õo]es|tausend|duizend|mi|mill|mln|mn|mia|mds?|mld|bi|bln|tri|(?-i:MM))(?![\p{L}\p{N}]))~iu';

    /** An excerpt from a page that is not in English, with its numbers written the English way: "14.000" is "14,000", "9,5" is "9.5". */
    public static function englishNumbers(string $excerpt): string
    {
        return (string) preg_replace_callback(self::FOREIGN_NUMBER, function (array $m): string {
            $parts = explode(',', $m[0]);
            $parts[0] = (string) preg_replace('/\D/u', ',', $parts[0]);

            return implode('.', $parts);
        }, (string) preg_replace(self::SCALED_NUMBER, '?', self::clean($excerpt)));
    }

    /**
     * Text without bare web addresses (for the figure and copy checks, on text as readers see it: link destinations
     * are already gone from renderedText(), the shown address of an autolink is not). Numbers in addresses are not facts.
     */
    public static function withoutAddresses(string $text): string
    {
        return (string) preg_replace('/(?<![\p{L}\p{N}])(?:(?:https?|ftp):\/\/|www\.)[^\s<>()\[\]]+/iu', ' ', $text);
    }

    /**
     * Markdown body without its closing lines, which the figure and copy checks leave out: from the end, the fixed AI
     * disclosure sentence (DISCLOSURE, exactly; emphasis and punctuation do not matter) and a "Sources:" line that
     * holds only links and addresses ("Sources: [Punch](https://...), [NBS](https://...)"; G7 holds every link to the
     * package's sources). Any other line, a "Source:" sentence with facts in it included, stays and is checked.
     */
    public static function withoutClosingLines(string $markdown): string
    {
        $link = '(?:\[[^\[\]\n]+\]\(\s*<?[^()\s<>]+>?(?:\s+"[^"\n]*")?\s*\)|<(?:https?):\/\/[^>\s]+>|https?:\/\/[^\s,;]+)';
        $sources = '/^[ \t*_]*sources?[*_]*[ \t]*:[ \t*_]*'.$link.'(?:[ \t]*(?:[,;|·•]|and)[ \t]*'.$link.')*[ \t*_.]*$/iu';
        $lines = preg_split('/\r\n|\n|\r/', $markdown) ?: [$markdown];
        while ($lines !== []) {
            $last = (string) end($lines);
            if (trim($last) === '' || preg_match($sources, $last) === 1 || self::normalised($last) === self::normalised(self::DISCLOSURE)) {
                array_pop($lines);

                continue;
            }
            break;
        }

        return implode("\n", $lines);
    }

    /**
     * The text of HTML rendered from the body (ContentRenderer), as readers see it: block elements become paragraph
     * breaks (a blank line), a hard line break a line break, inline tags are dropped without a space ("fi<em>ve</em>"
     * reads "five"), attributes (link addresses, titles) are not text, and entities are decoded last ("&ldquo;" is “,
     * "&shy;" a soft hyphen that clean() removes).
     */
    public static function renderedText(string $html): string
    {
        $text = (string) preg_replace('~<br\b[^>]*+>[ \t]*\n?~i', "\n", $html);
        $text = (string) preg_replace_callback('~<(/?)([a-z][a-z0-9]*+)\b[^>]*+>~i',
            fn (array $m): string => in_array(strtolower($m[2]), self::BLOCK_TAGS, true) ? "\n\n" : '', $text);

        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * The block quotes (<blockquote>, outermost only) of rendered HTML that carry no quote marks of their own, as
     * readers see them, without a closing attribution line ("— Police spokesperson ..."): readers take a block quote as
     * a direct quotation, so G5 holds it to the quote rules. A block quote with quote marks inside is checked through
     * those quotations (quotations() of the body finds them) and through each sentence of its unquoted words that is not
     * an attribution (has no speech word such as "said" or "according to"): readers still take those words as the
     * speaker's.
     *
     * @return list<string>
     */
    public static function blockQuotes(string $html): array
    {
        preg_match_all('~<(/?)blockquote\b[^>]*+>~i', $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $found = [];
        $depth = 0;
        $start = 0;
        foreach ($tags as $tag) {
            if ($tag[1][0] === '') {
                if ($depth++ === 0) {
                    $start = $tag[0][1] + strlen($tag[0][0]);
                }
            } elseif ($depth > 0 && --$depth === 0) {
                $text = trim(self::clean(self::renderedText(substr($html, $start, $tag[0][1] - $start))));
                $text = trim((string) preg_replace('/(?:^|\n)[ \t]*[—–―-][^\n]*\s*$/u', '', $text));
                if (self::words($text) !== [] && self::quotations($text) === []) {
                    $found[] = $text;
                } else {
                    array_push($found, ...self::unquotedStatements($text));
                }
            }
        }

        return $found;
    }

    /**
     * The sentences of a block quote's text left once its quotations (with their marks) are taken out, without the ones
     * that attribute (a speech word, see SPEECH) and the ones under SINGLE_QUOTE_MIN_WORDS words (", and" between two
     * quotations). A quotation also ends a sentence, so the words on each side of it are read apart.
     *
     * @return list<string>
     */
    private static function unquotedStatements(string $text): array
    {
        $found = [];
        foreach (preg_split('/\n[ \t\r]*\n/', $text) ?: [$text] as $paragraph) {
            $spans = self::quotationSpans($paragraph);
            usort($spans, fn (array $a, array $b): int => $a[0] <=> $b[0]);
            $rest = '';
            $at = 0;
            foreach ($spans as [$offset, $length]) {
                if ($offset >= $at) {
                    $rest .= substr($paragraph, $at, $offset - $at)."\n";
                    $at = $offset + $length;
                } else {
                    $at = max($at, $offset + $length);
                }
            }
            $rest .= substr($paragraph, $at);
            foreach (preg_split('/\n|[.!?;]+(?=\s|$)/u', $rest) ?: [] as $sentence) {
                $sentence = (string) preg_replace('/^[\s,:–—-]+|[\s,:–—-]+$/u', '', $sentence);
                if (self::wordCount($sentence) >= self::SINGLE_QUOTE_MIN_WORDS && preg_match(self::SPEECH, $sentence) !== 1) {
                    $found[] = $sentence;
                }
            }
        }

        return $found;
    }

    /**
     * Quotation patterns, each capturing the quoted words. Double quotes, in matched or mixed pairs: straight, curly
     * (“…”, ”…”, “…" and "…”), low-9 („…“, „…”), reversed (‟…”), guillemets («…», »…«, ‹…›, ›…‹) and corner brackets
     * (「…」, 『…』, 〝…〞). A quotation may run over a line break inside its paragraph (Markdown shows a soft break as a
     * space). Fullwidth marks are folded by clean() first.
     */
    private const QUOTATION_PATTERNS = [
        '/"([^"]+)"/u',
        '/“([^“”]+)”/u',
        '/”([^“”]+)”/u',
        '/“([^“”"]+)"/u',
        '/"([^“”"]+)”/u',
        '/„([^„“”]+)[“”]/u',
        '/‟([^‟“”]+)”/u',
        '/«([^«»]+)»/u',
        '/»([^«»]+)«/u',
        '/‹([^‹›]+)›/u',
        '/›([^‹›]+)‹/u',
        '/「([^「」]+)」/u',
        '/『([^『』]+)』/u',
        '/〝([^〝〞〟]+)[〞〟]/u',
    ];

    /**
     * Single quotes (curly or straight), only around three or more words, opening after the start, a space or an
     * opening bracket or dash but never before a digit (the decade apostrophe of "'80s"), and closing before a space,
     * punctuation or the end, so apostrophes ("Nigeria's", "farmers' union") are not read as quotation marks; an
     * apostrophe followed by a letter may appear inside ("'Nigeria's best days'").
     */
    private const SINGLE_QUOTATION_PATTERNS = [
        '/(?<![\p{L}\p{N}])‘(?!\p{N})((?:[^‘’]|’(?=\p{L}))+)’(?![\p{L}\p{N}])/u',
        '/(?:^|(?<=[\s(\[–—-]))\'(?!\p{N})((?:[^\']|\'(?=\p{L}))+?)\'(?=[\s\p{P}]|$)/mu',
    ];

    /** Single-quoted spans count as quotations only from this many words. */
    private const SINGLE_QUOTE_MIN_WORDS = 3;

    /**
     * The quotations in a text, inside one paragraph each, without the marks (see QUOTATION_PATTERNS), read after
     * clean(). The copy check exempts exactly these spans (when attributed), so what it skips is always quote-checked.
     *
     * @return list<string>
     */
    public static function quotations(string $text): array
    {
        $found = [];
        foreach (preg_split('/\n[ \t\r]*\n/', self::clean($text)) ?: [$text] as $paragraph) {
            foreach (self::quotationSpans($paragraph) as [, , $inner]) {
                $found[] = $inner;
            }
        }

        return $found;
    }

    /**
     * The quotations in one paragraph: [byte offset, byte length of the quotation with its marks, the quoted words].
     *
     * @return list<array{0: int, 1: int, 2: string}>
     */
    private static function quotationSpans(string $paragraph): array
    {
        $spans = [];
        foreach ([[self::QUOTATION_PATTERNS, 1], [self::SINGLE_QUOTATION_PATTERNS, self::SINGLE_QUOTE_MIN_WORDS]] as [$patterns, $minWords]) {
            foreach ($patterns as $pattern) {
                preg_match_all($pattern, $paragraph, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
                foreach ($matches as $match) {
                    $inner = trim($match[1][0]);
                    if ($inner !== '' && self::wordCount($inner) >= $minWords) {
                        $spans[] = [$match[0][1], strlen($match[0][0]), $inner];
                    }
                }
            }
        }

        return $spans;
    }

    /**
     * Words in a quotation for the "under 15 words" limit: as words() counts them, except that a contraction or a
     * possessive ("don't", "it's", "we're", "Nigeria's") is one word.
     */
    public static function quoteWordCount(string $text): int
    {
        return self::wordCount((string) preg_replace("/(?<=\p{L})['’](?=(?:s|t|re|ve|ll|d|m)(?![\p{L}\p{N}]))/iu", '', self::clean($text)));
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
     * Elements whose content is never page text (G1 grounding); each is replaced by a space. The pattern finds the start
     * of the opening tag only; withoutHiddenElements() finds its ">" by string search (a pattern that ran on to the ">"
     * would rescan the rest of the page from every unclosed "<script", which takes quadratic time).
     */
    private const HIDDEN_ELEMENTS = '~<(script|style|template|svg|title)(?![\w:-])~i';

    /** The same in an XML document (a feed has its own <title>, which is text). */
    private const HIDDEN_XML_ELEMENTS = '~<(script|style|template|svg)(?![\w:-])~i';

    /**
     * A tag, comment or declaration as a browser's HTML tokenizer reads one: "<" followed by a letter, "/", "!" or "?",
     * up to the next ">". A "<" before anything else ("< 30%", "N<5,000") is text. The first character is matched by a
     * class, not an optional group, so a page full of unclosed "<" is still read in linear time.
     */
    private const TAG = '~<[a-zA-Z/!?][^>]*+>~';

    /** Inline elements: a browser adds no space for their tags, so "<span>T</span>he" reads "The" and "1<sup>st</sup>" "1st". */
    private const INLINE_TAGS = ['a', 'abbr', 'b', 'bdi', 'bdo', 'big', 'cite', 'code', 'data', 'del', 'dfn', 'em', 'font', 'i', 'ins', 'kbd',
        'mark', 'nobr', 'q', 's', 'samp', 'small', 'span', 'strike', 'strong', 'sub', 'sup', 'time', 'tt', 'u', 'var', 'wbr'];

    /** HTML5: a numeric reference to 0x80-0x9F means the Windows-1252 character (&#146; is ’); the others are dropped. */
    private const WINDOWS_1252_REFERENCES = [
        0x80 => '€', 0x82 => '‚', 0x83 => 'ƒ', 0x84 => '„', 0x85 => '…', 0x86 => '†', 0x87 => '‡', 0x88 => 'ˆ', 0x89 => '‰', 0x8A => 'Š',
        0x8B => '‹', 0x8C => 'Œ', 0x8E => 'Ž', 0x91 => '‘', 0x92 => '’', 0x93 => '“', 0x94 => '”', 0x95 => '•', 0x96 => '–', 0x97 => '—',
        0x98 => '˜', 0x99 => '™', 0x9A => 'š', 0x9B => '›', 0x9C => 'œ', 0x9E => 'ž', 0x9F => 'Ÿ',
    ];

    /**
     * The text a reader sees on an HTML page (G1 grounding): comments and inline tags removed without a space (a browser
     * shows "<span>T</span>he" as "The"), other tags replaced by a space, scripts, styles, templates, SVG and the title
     * removed (closed or not), entities decoded as HTML5 does (&#146; is ’). The encoding: valid UTF-8 as it is;
     * otherwise UTF-8 with the bad bytes dropped when $charset (the Content-Type charset), the page's own declaration or
     * its bytes say UTF-8, and Windows-1252 when they do not. Elements are cut by string search, not by a regex over
     * their content, so a script or comment of any size cannot exhaust the PCRE limits and empty the page.
     */
    public static function visibleText(string $html, ?string $charset = null): string
    {
        $html = self::utf8($html, $charset);
        $html = self::sections($html, '<!--', '-->', fn (): string => '');
        $html = self::withoutHiddenElements($html, self::HIDDEN_ELEMENTS);
        $html = (string) preg_replace_callback(self::TAG, fn (array $m): string => preg_match('~^</?([a-z][a-z0-9:-]*+)~i', $m[0], $name) === 1
            && in_array(strtolower($name[1]), self::INLINE_TAGS, true) ? '' : ' ', $html);
        $html = (string) preg_replace_callback('~&#(?:0*+(12[89]|1[3-5][0-9])(?![0-9])|[xX]0*+([89][0-9a-fA-F])(?![0-9a-fA-F]));?~', function (array $m): string {
            $code = $m[1] !== '' ? (int) $m[1] : (int) hexdec($m[2]);

            return self::WINDOWS_1252_REFERENCES[$code] ?? '';
        }, $html);

        return html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** The marks visibleBlocks() puts around a list. */
    public const LIST_OPENS = '⟦';

    public const LIST_CLOSES = '⟧';

    /**
     * visibleText() with a blank line where a paragraph, a headline or another block begins or ends, with ❝ and ❞ around
     * what the page itself marks as quoted (blockquote, q), and with LIST_OPENS and LIST_CLOSES around its lists.
     */
    public static function visibleBlocks(string $html, ?string $charset = null): string
    {
        $html = (string) preg_replace('/[ \t\r\n\f]+/', ' ', $html);
        $html = (string) preg_replace(['~<(?=(?:blockquote|q)[ >])~i', '~(?<=</blockquote>|</q>)~i', '~<(?=(?:ul|ol|dl)[ >])~i', '~(?<=</ul>|</ol>|</dl>)~i'],
            ['&#10077;<', '&#10078;', '&#10214;<', '&#10215;'], $html);

        return self::visibleText((string) preg_replace('~<(?=/?(?:'.implode('|', self::BLOCK_TAGS).')[ />])~i', "\n\n<", $html), $charset);
    }

    /**
     * The text of an RSS, Atom or other XML document (G1 grounding of feeds): CDATA sections are read as their text,
     * XML tags become spaces and XML entities are decoded; what is left is the HTML the feed carries (escaped or in
     * CDATA, as in <description> and <content type="html">), which is then read like a page by visibleText(). A plain
     * "<" that the feed escaped once ("Inflation &lt; 30%") stays text there, as only "<" before a letter, "/", "!" or
     * "?" starts a tag.
     */
    public static function feedText(string $xml, ?string $charset = null): string
    {
        $xml = self::utf8($xml, $charset);
        $xml = self::sections($xml, '<![CDATA[', ']]>', fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_XML1, 'UTF-8'));
        $xml = self::sections($xml, '<!--', '-->', fn (): string => ' ');
        $xml = self::withoutHiddenElements($xml, self::HIDDEN_XML_ELEMENTS);
        $xml = (string) preg_replace(self::TAG, ' ', $xml);

        return self::visibleText(html_entity_decode($xml, ENT_QUOTES | ENT_XML1, 'UTF-8'), 'utf-8');
    }

    /**
     * Whether $needle appears in $haystack as a contiguous run of words, after clean(), lower-casing and dropping
     * punctuation (so quote marks, dashes, apostrophes and line breaks do not matter, but word order does). A point or
     * comma between two digits is kept inside the number: "3.5", "3,5" and "3 5" are three different texts, so an
     * excerpt cannot change a figure's separator and still be found (G4 reads figures from the excerpt).
     */
    public static function containsWords(string $haystack, string $needle): bool
    {
        $words = self::groundingWords($needle);
        if ($words === []) {
            return false;
        }

        return str_contains(' '.implode(' ', self::groundingWords($haystack)).' ', ' '.implode(' ', $words).' ');
    }

    /**
     * The names a page gives itself outside its visible text (G1, for a source's title and outlet): the text of its
     * <title> and the content of its og:title, twitter:title, og:site_name, application-name and
     * apple-mobile-web-app-title meta tags, entities decoded, one per line. Read from the first LABEL_BYTES of the page
     * (the head), with patterns that cannot run past a closing ">" or the next tag.
     */
    public static function pageLabels(string $html, ?string $charset = null): string
    {
        $head = self::utf8(substr($html, 0, self::LABEL_BYTES), $charset);
        $labels = [];
        if (preg_match_all('~<title\b[^>]*+>([^<]*+)~i', $head, $titles) > 0) {
            array_push($labels, ...$titles[1]);
        }
        preg_match_all('~<meta\b[^>]*+>~i', $head, $metas);
        foreach ($metas[0] as $meta) {
            if (preg_match('~\b(?:property|name)\s*=\s*["\']?\s*(?:og:title|twitter:title|og:site_name|application-name|apple-mobile-web-app-title)\s*["\'\s/>]~i', $meta) === 1
                && preg_match('~\bcontent\s*=\s*(?:"([^"]*+)"|\'([^\']*+)\')~i', $meta, $content) === 1) {
                $labels[] = $content[1] !== '' ? $content[1] : ($content[2] ?? '');
            }
        }

        return html_entity_decode(implode("\n", $labels), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** How much of a page pageLabels() reads: the head of any real page fits. */
    private const LABEL_BYTES = 262_144;

    /**
     * Why a short reader-visible text shown as plain text (a source's title or outlet, the cover's caption or alt text)
     * is not plain text, or null: it may not carry HTML tags, web addresses or Markdown links or images, which readers
     * would see as raw markup or as an address that the link rules (G7) never checked.
     */
    public static function plainTextProblem(string $text): ?string
    {
        $text = self::clean($text);

        return match (true) {
            preg_match('~<\s*/?\s*[a-z!?][^>]*>~i', $text) === 1 => 'it contains HTML markup',
            preg_match('/(?<![\p{L}\p{N}])(?:(?:https?|ftp):\/\/|www\.)/iu', $text) === 1 => 'it contains a web address',
            preg_match('/\]\s*\(|!\[/', $text) === 1 => 'it contains a Markdown link or image',
            default => null,
        };
    }

    /**
     * A cover caption for the figure check, without the years that date the photo. A four-digit number from 1900 to
     * 2100 is read as that year only where its form says so: after "in", "during" or "since", or after a month name
     * written with a capital ("in 2021", "during 2022", "May 2023"), when the caption or a clause ends there or a
     * preposition follows ("taken in 2019 at the rally", "in Abuja in 2021."); alone in parentheses ("(2018)"); or after a
     * comma at the very end of the caption ("File photo, 2019"). Any other such number counts something and is kept and
     * checked like any figure: "2000 protesters", "the 2023 inauguration", "Police killed 1999 in Lagos", "the crowd
     * reached 2000.", "displaced in 2000 homes" (review R2-37: the position of a number, not what follows it alone).
     */
    public static function withoutPhotoYears(string $caption): string
    {
        $year = '(?:19\d\d|20\d\d|2100)(?![\p{L}\p{N}]|[.,]\d)';
        $ends = '(?=\s*(?:$|[).,;:!?\]])|\s+(?i:at|in|on|by|during|when|while|after|before|outside|inside|near|with)(?![\p{L}\p{N}]))';
        $text = (string) preg_replace('/(?<![\p{L}\p{N}])((?i:in|during|since)\s+|(?=[A-Z])(?i:'.self::MONTH.')\.?\s+)'.$year.$ends.'/u', '$1 ', self::figureText($caption));

        return (string) preg_replace('/\(\s*'.$year.'\s*\)|,\s*'.$year.'(?=\s*\.?\s*$)/u', ' ', $text);
    }

    /** @return list<string> lower-cased words as words() reads them, but "3.5" and "1,500" stay one word each */
    private static function groundingWords(string $text): array
    {
        $text = (string) preg_replace('/(?<![0-9])[.,]|[.,](?![0-9])/', ' ', mb_strtolower(self::clean($text)));
        $words = preg_split('/[^\p{L}\p{N}.,]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false) {
            throw new \UnexpectedValueException('The text could not be split into words.');
        }

        return $words;
    }

    /** The page as UTF-8 (see visibleText()). */
    private static function utf8(string $html, ?string $charset): string
    {
        if (mb_check_encoding($html, 'UTF-8')) {
            return $html;
        }
        if ($charset === null || trim($charset) === '') {
            $head = substr($html, 0, 4096);
            $charset = preg_match('~<meta[^>]*?charset\s*=\s*["\']?\s*([a-z0-9_.:-]+)~i', $head, $m) === 1
                || preg_match('~<\?xml[^>]*?encoding\s*=\s*["\']([a-z0-9_.:-]+)~i', $head, $m) === 1 ? $m[1] : '';
        }
        $charset = strtolower(trim($charset, " \t\"'"));
        // Bytes that are not part of a valid UTF-8 sequence, against all non-ASCII bytes: a UTF-8 page with a stray
        // byte (a sidebar excerpt cut in the middle of a character) is still mostly valid sequences.
        $high = (int) preg_match_all('/[\x80-\xFF]/', $html);
        $invalid = (int) preg_match_all('/[\x80-\xFF]/', (string) preg_replace('/[\xC2-\xDF][\x80-\xBF]|[\xE0-\xEF][\x80-\xBF]{2}|[\xF0-\xF4][\x80-\xBF]{3}/', '', $html));
        if (in_array($charset, ['utf-8', 'utf8'], true) || $invalid * 2 < $high) {
            return mb_scrub($html, 'UTF-8');
        }

        return (string) mb_convert_encoding($html, 'UTF-8', 'Windows-1252');
    }

    /**
     * Replaces every section from $open to $close (case-insensitive; an unclosed one runs to the end) with $with(text
     * inside). String search only, so the size of a section does not matter.
     *
     * @param  \Closure(string): string  $with
     */
    private static function sections(string $text, string $open, string $close, \Closure $with): string
    {
        $out = '';
        $at = 0;
        while (($start = stripos($text, $open, $at)) !== false) {
            $from = $start + strlen($open);
            $end = stripos($text, $close, $from);
            $out .= substr($text, $at, $start - $at).$with($end === false ? substr($text, $from) : substr($text, $from, $end - $from));
            if ($end === false) {
                return $out;
            }
            $at = $end + strlen($close);
        }

        return $out.substr($text, $at);
    }

    /**
     * Removes the elements whose opening tag $pattern finds (the start of the tag; it ends at the next ">"), with their
     * content (to the end of the page when one is not closed). Linear in the page: when no ">" follows a match, no later
     * match can be a tag either, so the search stops.
     */
    private static function withoutHiddenElements(string $html, string $pattern): string
    {
        $out = '';
        $at = 0;
        while (preg_match($pattern, $html, $m, PREG_OFFSET_CAPTURE, $at) === 1) {
            $start = $m[0][1];
            $tagEnd = strpos($html, '>', $start);
            if ($tagEnd === false) {
                break;
            }
            $out .= substr($html, $at, $start - $at).' ';
            $at = self::afterClosingTag($html, strtolower($m[1][0]), $tagEnd + 1);
            if ($at === null) {
                return $out;
            }
        }

        return $out.substr($html, $at);
    }

    /** The offset just after </$name ...>, searching from $from, or null when the element is never closed. */
    private static function afterClosingTag(string $html, string $name, int $from): ?int
    {
        while (($pos = stripos($html, '</'.$name, $from)) !== false) {
            $next = $html[$pos + strlen($name) + 2] ?? '';
            if ($next === '>' || $next === '/' || ($next !== '' && ctype_space($next))) {
                $end = strpos($html, '>', $pos);

                return $end === false ? null : $end + 1;
            }
            $from = $pos + 1;
        }

        return null;
    }

    /** Words in a text, as copiedRun() counts them. */
    public static function wordCount(string $text): int
    {
        return count(self::words($text));
    }

    /**
     * The body as readers see it: every line that is only the fixed AI sentence (DISCLOSURE; emphasis and punctuation do
     * not matter) is left out. Owner decision of 2026-12-13: stories carry no "prepared with AI" wording for readers.
     * Display and search only: the stored body and its revisions are not changed.
     */
    public static function withoutAiNote(string $text): string
    {
        $note = self::normalised(self::DISCLOSURE);
        if (! str_contains(self::normalised($text), 'ai assistance')) {
            return $text;
        }
        $lines = preg_split('/\r\n|\n|\r/', $text) ?: [$text];
        $kept = array_filter($lines, fn (string $line) => self::normalised($line) !== $note);

        return rtrim(implode("\n", $kept));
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

    /** A text for the figure check: clean(), with unicode hyphens and the minus sign read as "-" ("5‑billion"). */
    private static function figureText(string $text): string
    {
        return (string) preg_replace('/[\x{2010}-\x{2013}\x{2212}]/u', '-', self::clean($text));
    }

    /**
     * The figures in lower-cased text ($original: the same text before ASCII lower-casing, byte for byte).
     *
     * @return list<array{text: string, value: float, unit: ?string, date: bool}>
     */
    private static function figuresIn(string $text, string $original): array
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
                'date' => $plain && self::isDate($text, $original, $number, $match['num'][1]),
            ];
        }

        return array_merge($figures, self::figuresInWords($text));
    }

    /**
     * Whether a plain number is part of a date: a day number 1-31 next to a month name ("december 10", "10 december",
     * "10th of december"), or a four-digit year from 1900 to 2100. "may", "mar" and "march" are also ordinary words
     * ("20 may have died", "15 march participants"): they count as the month only capitalised in $original ("20 May")
     * or after an ordinal or "of" ("20th of may").
     */
    private static function isDate(string $text, string $original, string $number, int $offset): bool
    {
        if (preg_match('/^\d{4}$/', $number) === 1) {
            return (int) $number >= 1900 && (int) $number <= 2100;
        }
        if (preg_match('/^\d{1,2}$/', $number) !== 1 || (int) $number < 1 || (int) $number > 31) {
            return false;
        }
        // Byte-based context without the u flag: month names are ASCII, and a cut multibyte character cannot match.
        $beforeStart = max(0, $offset - 20);
        $before = substr($text, $beforeStart, $offset - $beforeStart);
        $afterStart = $offset + strlen($number);
        $after = substr($text, $afterStart, 30);
        $month = fn (string $name, int $at, bool $marked): bool => $marked || ! in_array($name, self::MONTH_HOMOGRAPHS, true) || ($original[$at] ?? '') === 'M';

        if (preg_match('/(?<![a-z])('.self::MONTH.')\.?\s*$/', $before, $m, PREG_OFFSET_CAPTURE) === 1 && $month($m[1][0], $beforeStart + $m[1][1], false)) {
            return true;
        }

        return preg_match('/^((?:st|nd|rd|th)?\s*(?:of\s+)?)('.self::MONTH.')(?![a-z])/', $after, $m, PREG_OFFSET_CAPTURE) === 1
            && $month($m[2][0], $afterStart + $m[2][1], trim($m[1][0]) !== '');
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
            // "twenty-first" is an ordinal; "no one", "one of", "one another", "one-off" use "one" as a pronoun.
            if (($last === 'ten' && $joined($j) && in_array($tokens[$j][0], self::ORDINALS, true))
                || ($j === $i + 1 && $tokens[$i][0] === 'one' && $suffix === null && self::pronounOne($text, $tokens, $i))) {
                $i = $j;

                continue;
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
     * Whether the lone "one" at token $i is a pronoun or part of a fixed phrase, not a count: after "no", "any",
     * "every", "each", "the", "this", "that", "which"; before "of", "another", "by", "after"; or in "one-off",
     * "one-time", "one-sided", "one-way", "one-on-one", "one-stop".
     *
     * @param  list<array{0: string, 1: int}>  $tokens
     */
    private static function pronounOne(string $text, array $tokens, int $i): bool
    {
        $gap = fn (int $j): ?string => $j > 0 && $j < count($tokens)
            ? substr($text, $tokens[$j - 1][1] + strlen($tokens[$j - 1][0]), $tokens[$j][1] - $tokens[$j - 1][1] - strlen($tokens[$j - 1][0])) : null;
        $before = $gap($i);
        $after = $gap($i + 1);

        return ($before !== null && preg_match('/^\s+$/', $before) === 1 && in_array($tokens[$i - 1][0], self::PRONOUN_ONE_AFTER, true))
            || ($after !== null && preg_match('/^\s+$/', $after) === 1 && in_array($tokens[$i + 1][0], self::PRONOUN_ONE_BEFORE, true))
            || ($after === '-' && in_array($tokens[$i + 1][0], self::PRONOUN_ONE_COMPOUND, true))
            || ($before === '-' && $tokens[$i - 1][0] === 'on' && $gap($i - 1) === '-' && ($tokens[$i - 2][0] ?? '') === 'one');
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
     * The parts of a text (after clean()) outside quotations attributed to a speaker. The quotations are exactly
     * those quotations() finds (every quote style, inside one paragraph, over soft line breaks), so every exempt span
     * is also held to G5's quote rules (under 15 words, a declared quote or in an excerpt): a stray quote mark that
     * pairs with a later one makes a long "quotation" that those rules refuse. A quotation is exempt when a speech
     * word such as "said" or "stressed" is in the same sentence, just before or just after it; the point of a title
     * or initial ("Gov.", "Dr.", "B.", "U.S.") does not end that sentence. Segments are split only at exempt
     * quotations, so a copied run that crosses a paragraph break is still found.
     *
     * @return list<string>
     */
    private static function unquoted(string $text): array
    {
        $text = self::clean($text);
        $paragraphs = preg_split('/\n[ \t\r]*\n/', $text, -1, PREG_SPLIT_OFFSET_CAPTURE);
        if ($paragraphs === false) {
            return [$text];
        }

        $exempt = [];
        foreach ($paragraphs as [$paragraph, $start]) {
            foreach (self::quotationSpans($paragraph) as [$offset, $length]) {
                $before = self::withoutAbbreviationPoints(mb_strcut($paragraph, max(0, $offset - 150), min($offset, 150), 'UTF-8'));
                $before = (string) preg_replace('/^.*[.!?]/su', '', $before);
                $after = self::withoutAbbreviationPoints(mb_strcut($paragraph, $offset + $length, 150, 'UTF-8'));
                $after = (string) preg_replace('/[.!?].*$/su', '', $after);
                if (preg_match(self::SPEECH, $before) === 1 || preg_match(self::SPEECH, $after) === 1) {
                    $exempt[] = [$start + $offset, $start + $offset + $length];
                }
            }
        }
        sort($exempt);

        $segments = [];
        $from = 0;
        foreach ($exempt as [$begin, $end]) {
            if ($begin > $from) {
                $segments[] = substr($text, $from, $begin - $from);
            }
            $from = max($from, $end);
        }
        $segments[] = substr($text, $from);

        return $segments;
    }

    /**
     * The sentences of a text (after clean()), for checks that read sentence by sentence (MovementChecks): split at
     * paragraph and line breaks and after ".", "!" or "?" followed by a space; the point of a title, abbreviation or
     * single letter ("Gov.", "U.S.") does not end a sentence (it is removed from the returned text).
     *
     * @return list<string>
     */
    public static function sentences(string $text): array
    {
        $text = self::withoutAbbreviationPoints(self::clean($text));
        $parts = preg_split('/\R+|(?<=[.!?])["\x{201D}\x{2019})\]]*\s+/u', $text) ?: [$text];

        return array_values(array_filter(array_map('trim', $parts), fn (string $s) => $s !== ''));
    }

    /** The text with the point after a title, abbreviation or single letter removed ("Gov. Abba" reads "Gov Abba"). */
    private static function withoutAbbreviationPoints(string $text): string
    {
        $text = (string) preg_replace('/(?<![\p{L}\p{N}])('.self::ABBREVIATIONS.')\./iu', '$1', $text);

        return (string) preg_replace_callback('/(?<![\p{L}\p{N}])(?:\p{L}\.)+/u', fn (array $m): string => str_replace('.', '', $m[0]), $text);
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
