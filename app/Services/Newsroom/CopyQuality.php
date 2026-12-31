<?php

namespace App\Services\Newsroom;

/**
 * Local checks of the copy a reader gets. A source may repeat an impossible statistic.
 * Only direct arithmetic contradictions can hold a story. A change of subject, a paraphrase
 * or missing context always needs editorial judgement.
 */
final class CopyQuality
{
    private const SMALL = ['zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten',
        'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen', 'twenty'];

    private const COMMON = 'about after also amid among another before being between could during first from have into more '
        .'news other over said says saying some that their them there these they this those through told under were what when '
        .'where which while will with would year yesterday today according reports reported confirms confirmed officials';

    /** Related words for the same event, even when the headline and summary use different terms. */
    private const EVENTS = [
        'collision' => 'crash(?:es|ed)?|accidents?|collisions?|collide[ds]?|wreck(?:ed)?|somersault(?:ed)?|overturn(?:ed)?',
        'injury' => 'hurt|injur(?:y|ies|ed)|wound(?:s|ed)?|hospitali[sz]ed',
        'abduction' => 'kidnap(?:s|ped|ping)?|abduct(?:s|ed|ion)?|hostages?',
        'election' => 'elections?|electoral|polls?|ballots?|votes?|voting',
        'resignation' => 'resign(?:s|ed|ation)?|quits?|step(?:s|ped)? down',
        'death' => 'kill(?:s|ed|ing)?|die[sd]?|dead|deaths?|fatalities|fatal',
        'detention' => 'arrest(?:s|ed)?|detain(?:s|ed)?|held|custody',
    ];

    /**
     * @param  array<string,mixed>  $p  news package or article fields
     * @return list<array{code:string,message:string,weight:int,hold:bool}>
     */
    public static function findings(array $p): array
    {
        $headline = self::plain($p['headline'] ?? $p['title'] ?? '');
        $summary = self::plain($p['summary'] ?? $p['excerpt'] ?? '');
        $body = self::plain($p['body'] ?? '');
        $findings = [];
        foreach ([$headline, $summary, $body] as $copy) {
            $problem = self::arithmetic($copy);
            if ($problem !== null) {
                $findings[] = ['code' => 'math', 'message' => $problem, 'weight' => 35, 'hold' => true];
                break;
            }
        }
        if ($findings === [] && ($warning = self::scoring($body)) !== null) {
            $findings[] = ['code' => 'math', 'message' => $warning, 'weight' => 25, 'hold' => false];
        }
        if (($alignment = self::alignment($headline, $summary, $body)) !== null) {
            $findings[] = ['code' => 'alignment', 'message' => $alignment, 'weight' => 15, 'hold' => false];
        }
        if (($context = self::missingContext($headline."\n".$summary."\n".$body)) !== null) {
            $findings[] = ['code' => 'context', 'message' => $context, 'weight' => 15, 'hold' => false];
        }

        return $findings;
    }

    private static function plain(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }
        $text = TextChecks::withoutAddresses(TextChecks::withoutClosingLines(TextChecks::clean($value)));
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return mb_strtolower(str_replace(['*', '_', '[', ']', '()', chr(96)], '', $text));
    }

    private static function counts(string $text): string
    {
        return (string) preg_replace_callback('/\b(?:'.implode('|', self::SMALL).')\b/u',
            static fn (array $m): string => (string) array_search($m[0], self::SMALL, true), $text);
    }

    private static function arithmetic(string $text): ?string
    {
        $text = self::counts($text);
        // Never start at the tail of a decimal, compound number or scoreline.
        $number = '(?<![\w,.\-\/\x{2010}-\x{2015}\x{2212}])(\d{1,8})';
        $units = '(goals?|matches|games|seats|votes|ballots|players|members|students|cases|patients|passengers|teams|states|fixtures|districts|respondents)';
        preg_match_all('/'.$number.' (?:out )?of (?:the |his |her |their )?(\d{1,8}) (?:league |away |home |available |total )?'.$units.'\b/u', $text, $matches, PREG_SET_ORDER);
        foreach ($matches as $m) {
            if ((int) $m[1] > (int) $m[2]) {
                return "The count of {$m[1]} exceeds the stated total of {$m[2]} {$m[3]}. Check the source figures.";
            }
        }
        preg_match_all('/'.$number.' (?:out )?of (\d{1,8})\s*\((\d{1,3}(?:\.\d{1,2})?)\s*(?:%|per ?cent)\)/u', $text, $ratios, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($ratios as $m) {
            $prefix = substr($text, max(0, $m[1][1] - 25), min(25, $m[1][1]));
            if (preg_match('/(?:\d|hundred|thousand|million|[a-z]+ty)(?: and)?\s+$/', $prefix)) {
                continue;
            }
            if ((int) $m[2][0] > 0 && abs(100 * (int) $m[1][0] / (int) $m[2][0] - (float) $m[3][0]) > 1) {
                return "The percentage {$m[3][0]}% does not match {$m[1][0]} out of {$m[2][0]}. Reconcile the figures.";
            }
        }

        return null;
    }

    /** A player can score seven goals in seven appearances, but a brace rules out scoring in all seven. */
    private static function scoring(string $body): ?string
    {
        $body = self::counts($body);
        if (! preg_match('/\b(\d{1,3}) (?:away goals?|of (?:his |her |their )?\d{1,3} (?:league )?goals? (?:have |had |were )?(?:come |came |scored |recorded )?(?:away from home|on the road))\b/u', $body, $goals, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $passage = mb_strcut($body, $goals[0][1], 600, 'UTF-8');
        if (! preg_match('/\b(?:scored|scoring|found the (?:back of the )?net) in (\d{1,3}) (?:of [^.!?\n]{0,60}?\d{1,3} )?(?:different |separate )?away (?:matches|fixtures|games)\b/u', $passage, $games)) {
            return null;
        }
        $extra = (int) (bool) preg_match('/\b(?:a brace|scored twice|conceded (?:to \w+ )?twice|2 goals in 1 (?:game|match))\b/u', $passage);
        $minimum = (int) $games[1] + $extra;
        if ($minimum > (int) $goals[1][0]) {
            $detail = $extra ? ' with two goals in one' : '';

            return "Check the away record. Scoring in {$games[1]} away games{$detail} requires at least {$minimum} goals, but the stated total is {$goals[1][0]}.";
        }

        return null;
    }

    /** @return list<string> */
    private static function topics(string $text): array
    {
        $words = explode(' ', TextChecks::normalised($text));
        $important = array_filter($words, static fn (string $word): bool => mb_strlen($word) >= 4 && ! is_numeric($word));

        return array_values(array_unique(array_diff($important, explode(' ', self::COMMON))));
    }

    /** @return list<string> */
    private static function events(string $text): array
    {
        $events = [];
        foreach (self::EVENTS as $event => $pattern) {
            if (preg_match('/\b(?:'.$pattern.')\b/u', $text)) {
                $events[] = $event;
            }
        }

        return $events;
    }

    private static function alignment(string $headline, string $summary, string $body): ?string
    {
        if ($headline === '' || $summary === '' || $body === '') {
            return null;
        }
        $title = self::topics($headline);
        $standfirst = self::topics($summary);
        $lead = mb_substr($body, 0, 900);
        $event = array_intersect(self::events($headline), self::events($lead));
        if ($event !== [] && ! array_intersect($event, self::events($summary)) && count(array_intersect($title, $standfirst)) <= 1) {
            return 'Check the summary. It may omit the main event described in the headline and opening paragraph.';
        }
        $bodyWords = self::topics($lead);
        if (count($bodyWords) >= 5 && count($title) >= 3 && count($standfirst) >= 3) {
            if (! array_intersect($title, $bodyWords) && $event === []) {
                return 'Check that the opening paragraph supports the headline.';
            }
            if (! array_intersect($standfirst, [...$title, ...$bodyWords]) && ! array_intersect($event, self::events($summary))) {
                return 'Check the summary. Its subject appears unrelated to the headline and opening paragraph.';
            }
        }

        return null;
    }

    private static function missingContext(string $text): ?string
    {
        // A phrase such as "disowned the order on his behalf" describes the speaker, not the order.
        $text = (string) preg_replace('/\bon (?:(?:his|her|their|our|my|your|its) behalf|behalf of)\b/u', '', $text);
        // A named or explained antecedent anywhere in the article can resolve a shorthand reference.
        foreach (['order|directive|decree', 'bill|legislation', 'scheme|programme|program', 'treaty|agreement|pact'] as $group) {
            $noun = '(?:'.$group.')';
            if (! preg_match('/\b(?:the|that|this|said) ('.$group.')\b/u', $text, $reference)) {
                continue;
            }
            if (preg_match('/\b(?:an?|another|new|proposed|issued|signed|introduced|imposed|approved) '.$noun.'\b|\b'.$noun.' (?:of|to|on|for|by|that|which|about|between|requires?|requiring|bans?|banning|directing|signed|issued|calling|imposed|mandating|known|titled|named)\b/u', $text)) {
                continue;
            }
            $bare = (string) preg_replace('/\b(?:the|that|this|said) '.$noun.'\b/u', '', $text);
            if (! preg_match('/\b'.$noun.'\b/u', $bare)) {
                return "Identify what “the {$reference[1]}” refers to before relying on that shorthand.";
            }
        }

        return null;
    }
}
