<?php

namespace App\Services\Newsroom;

/**
 * Text checks of the movements desk (owner decisions of 2026-12-12, docs/newsroom/COVERAGE-DECISIONS.md), used by the
 * gates G3 and G7 on movement stories. Pure functions on text: no AI, no database, no network.
 *
 * The attribution rule (review round 2, findings 3 to 7; MV-10: the checks make a story credit a claim to the movement,
 * they never keep a movement's news out). A sentence attributes what it says to a movement when the movement (one of
 * its names or a demonym with a group word, config autonomist_movements.aliases, or after a sentence that named it a
 * back-reference: "the group", "the separatist group", "the proscribed group", "its spokesman") is the speaker of an
 * attribution verb:
 *  - speaker first: the movement opens a clause (sentence start, after a comma, colon, dash or bracket, or after a word
 *    that does not make it an object: not after "on", "of", "against", "and" in mid-sentence, "who", "not", "anti-"),
 *    then at most a possessive, a role ("spokesman Emma Powerful"), one comma-enclosed aside and a few adverbs, then
 *    the verb: "IPOB says", "The Indigenous People of Biafra (IPOB) said", "IPOB's spokesman, Emma Powerful, said",
 *    "A spokesman for IPOB said";
 *  - verb first, after a comma or at the start, with the movement right after it and the clause ending there:
 *    "..., said IPOB." ("..., said Emma Powerful, IPOB's spokesman.");
 *  - "according to <movement>" (not after a mid-sentence "and" or "but"); "<Movement>: ..." at the start;
 *  - "it" or "they" only right before the verb ("it said"), after a sentence that named the movement.
 * A speaker with a negation or an opposing role next to the name ("anti-IPOB", "an IPOB critic", "not IPOB", "former
 * IPOB members", "critics of IPOB") is not the movement. A headline attributes only in its main clause: "<Movement>
 * says ..." or "<Movement>: ..." or "According to <movement>, ..." at the start, or ", <movement> says" at the end.
 *
 *  - unattributedSentences(): the sentences that carry a claim attributed to a movement (most of the key words of the
 *    claim's core assertion, coreAssertion()) without attributing it to that movement (the disclosure line is never
 *    counted), so a movement's claim is never stated as fact;
 *  - hasDisclosure(): the plain line "The Naija Mirror could not independently confirm ...";
 *  - loadedTerms(): loaded or celebratory words (config autonomist_movements.loaded_terms) in the desk's own voice;
 *    quoted or attributed, a movement's own language is allowed (MV-10);
 *  - namedAddress(): a movement website's address in any written form.
 *
 * These are word checks, not understanding: a sentence that carries a claim in other words, or an odd sentence shape,
 * is not judged correctly every time, and the newsroom's verifier still reads every sentence.
 */
final class MovementChecks
{
    /**
     * Letters of other scripts that look like Latin ones (Unicode confusables, the common ones), read as the Latin letter
     * in an address (seventh review of PR 64, F5: "fаcebook.com" with a Cyrillic "а"). Used only to compare text with
     * addresses (readableText()), never to change what readers see.
     */
    private const LOOK_ALIKES = ['а' => 'a', 'е' => 'e', 'о' => 'o', 'р' => 'p', 'с' => 'c', 'у' => 'y', 'х' => 'x', 'і' => 'i', 'ј' => 'j', 'ѕ' => 's', 'ԁ' => 'd', 'ӏ' => 'l', 'һ' => 'h', 'ԛ' => 'q', 'ԝ' => 'w', 'к' => 'k', 'в' => 'b', 'м' => 'm', 'т' => 't', 'н' => 'h', 'ɡ' => 'g', 'А' => 'A', 'В' => 'B', 'Е' => 'E', 'К' => 'K', 'М' => 'M', 'Н' => 'H', 'О' => 'O', 'Р' => 'P', 'С' => 'C', 'Т' => 'T', 'Х' => 'X', 'У' => 'Y', 'І' => 'I', 'Ј' => 'J', 'Ѕ' => 'S', 'Ԁ' => 'D', 'Ԛ' => 'Q', 'Ԝ' => 'W', 'α' => 'a', 'ο' => 'o', 'ρ' => 'p', 'ν' => 'v', 'ι' => 'i', 'κ' => 'k', 'υ' => 'u', 'χ' => 'x', 'τ' => 't', 'ε' => 'e', 'Α' => 'A', 'Β' => 'B', 'Ε' => 'E', 'Ζ' => 'Z', 'Η' => 'H', 'Ι' => 'I', 'Κ' => 'K', 'Μ' => 'M', 'Ν' => 'N', 'Ο' => 'O', 'Ρ' => 'P', 'Τ' => 'T', 'Υ' => 'Y', 'Χ' => 'X', 'օ' => 'o', 'ս' => 'u', 'հ' => 'h', 'ı' => 'i', 'ɑ' => 'a', 'ȷ' => 'j',
        // Latin letters that look like others, and small capitals (eighth review of PR 64, R7-6).
        'ƅ' => 'b', 'Ƅ' => 'b', 'ᴏ' => 'o', 'ᴄ' => 'c', 'ᴜ' => 'u', 'ᴠ' => 'v', 'ᴡ' => 'w', 'ᴢ' => 'z', 'ꜱ' => 's', 'ᴋ' => 'k', 'ᴍ' => 'm', 'ᴛ' => 't', 'ᴀ' => 'a', 'ᴇ' => 'e'];

    /**
     * True attribution verbs: the words are someone's claim, not the desk's (review round 1, findings 5 and 7: verbs that
     * do not attribute a claim, such as urge, warn, demand, announce and declare, are not here).
     */
    public const ATTRIBUTION = '/(?<![\p{L}\p{N}])(?:said|says|say|saying|claim(?:s|ed|ing)?|alleg(?:e|es|ed|edly|ing)|according\s+to'
        .'|accus(?:e|es|ed|ing)|report(?:s|ed|ing)?|stated|posted|wrote|writes|added|adds|insist(?:s|ed)|told|tells)(?![\p{L}\p{N}])/iu';

    /** The attribution verbs that take a speaker (ATTRIBUTION without "according to", "allegedly" and "reporting"). */
    private const VERB = '(?:said|says|say|saying|claim(?:s|ed|ing)?|alleg(?:e|es|ed|ing)|accus(?:e|es|ed|ing)|report(?:s|ed)?|stated|states|posted'
        .'|wrote|writes|added|adds|insist(?:s|ed)?|told|tells)(?![\p{L}\p{N}])';

    /** The verbs after which a reported clause starts ("X said [that] IPOB claimed ..."), for opensClause(). */
    private const REPORTING = '(?:said|says|reported|reports|stated|states|wrote|writes|added|adds)';

    /**
     * Verbs of speaking that open a list of the speaker's statements ("Mahrang Baloch pointed to reports ..., alleged that
     * ..."): a credit verb later in the same list credits the speaker (attributesTo, $coordinated). Verbs of doing
     * ("attacked", "seized") are not here, so "IPOB attacked the village and said ..." still states the attack as fact.
     */
    private const STATEMENT = '(?:point(?:s|ed)\s+to|referr?(?:s|ed)\s+to|cit(?:e|es|ed)|describ(?:es|ed)|call(?:s|ed)|urg(?:es|ed)|warn(?:s|ed)'
        .'|demand(?:s|ed)|den(?:ies|ied)|condemn(?:s|ed)|reject(?:s|ed)|not(?:es|ed)|argu(?:es|ed)|criticis(?:es|ed)|criticiz(?:es|ed)'
        .'|welcom(?:es|ed)|appeal(?:s|ed)|ask(?:s|ed)|announc(?:es|ed)|highlight(?:s|ed)|question(?:s|ed)|recall(?:s|ed)|recount(?:s|ed)'
        .'|list(?:s|ed)|blam(?:es|ed)|prais(?:es|ed)|vow(?:s|ed)|pledg(?:es|ed)|promis(?:es|ed)|repeat(?:s|ed)|reiterat(?:es|ed)'
        .'|maintain(?:s|ed)|explain(?:s|ed)|stress(?:es|ed)|emphasis(?:es|ed)|emphasiz(?:es|ed)|complain(?:s|ed)|lament(?:s|ed))(?![\p{L}\p{N}])';

    /**
     * Job titles before a credited name in a headline ("Minister Natalius Pigai says", "Governor Soludo says", "Spokesman
     * Emma Powerful says"); a title with a negation or an opposing word ("Former Minister", "Ex-Governor") is never one.
     */
    private const TITLES = '(?:prime\s+minister|minister|governor|president|premier|chancellor|spokes(?:man|woman|person)|senator|sen'
        .'|chair(?:man|woman|person)?|commissioner|secretary(?:-general)?|mayor|ambassador|king|queen|prince|princess|emir|sultan|oba|obi'
        .'|eze|igwe|chief|leader|commander|general|gen|colonel|col|major|maj|captain|capt|lieutenant|lt|dr|doctor|prof|professor|rev'
        .'|reverend|bishop|archbishop|imam|pastor|sheikh|cleric|judge|justice|lawmaker|legislator|mp|speaker|director|coordinator'
        .'|activist|lawyer|official)(?:\.|(?![\p{L}\p{N}]))';

    /**
     * Words that may stand before a job title ("Deputy Governor", "Human Rights Minister", "Indonesian Minister", "Taliban
     * Spokesman"): a list of ranks and portfolios, or a capitalised demonym; never a verb ("Police Arrest Minister X").
     */
    private const TITLE_MODIFIERS = '(?:deputy|vice|acting|chief|senior|federal|regional|provincial|state|prime|foreign|interior|defen[cs]e'
        .'|information|justice|finance|health|education|security|home|internal|affairs|human|rights|police|army|military|party|group'
        .'|movement|(?-i:\p{Lu})\p{L}+(?:an|ese|ish|i))(?![\p{L}\p{N}])';

    /** Words that report how someone labelled others; together with ATTRIBUTION they attribute a loaded word to its speaker. */
    private const LABELLING = '/(?<![\p{L}\p{N}])(?:describ(?:e|es|ed|ing)|call(?:s|ed|ing)?|label(?:s|led|ling)|brand(?:s|ed|ing)|designat(?:e|es|ed|ing))(?![\p{L}\p{N}])/iu';

    /** Roles of the movement's people between its name and the verb ("IPOB's spokesman said", "IPOB members said"). */
    private const ROLES = '(?:publicity\s+secretary|spokes(?:man|woman|person|persons|men|women)|leaders?|leadership|secretary|statements?|members?'
        .'|officials?|commanders?|chairman|president|head)';

    /** The roles a declared quotation speaker may have after the movement's name (finding 4). */
    private const SPEAKER_ROLES = '(?:publicity\s+secretary|spokes(?:man|woman|person)|leader|secretary|statement)';

    /** Words that make a demonym stand for the movement ("Biafran separatists", "Ambazonian group"). */
    private const GROUP_WORDS = '(?:separatist\s+(?:groups?|movements?|leaders|fighters)|separatists|secessionists|groups?|movements?|activists'
        .'|nationalists|fighters|agitators)';

    /** Back-references to a movement named just before ("the group", "the proscribed group", "its spokesman"). */
    private const BACK_REFERENCE = 'the\s+(?:(?:separatist|secessionist|proscribed|banned|outlawed|armed|pro-independence|self-determination'
        .'|rights|human\s+rights|news|online|exiled|opposition|rebel|militant|advocacy|campaign)\s+){0,2}'
        .'(?:group|movement|organi[sz]ation|separatists|secessionists|statement|commission|collective|alliance|coalition|council|front'
        .'|party|union|association|federation|network|committee|outlet|newspaper|paper|website|site|broadcaster|station|channel'
        .'|agency)|its\s+'.self::ROLES;

    /** Words between the speaker and the verb that keep the movement as the speaker ("IPOB on Monday said"). */
    private const ADVERBS = '(?:also|has|have|had|further|again|later|earlier|previously|now|then|itself|themselves|separately|repeatedly'
        .'|additionally|subsequently|likewise|similarly|meanwhile|reportedly|publicly|formally|officially|initially|recently|first'
        .'|in\s+(?:a|its|their)\s+(?:statement|post|video|message|letter|communiqu[eé]|report)|in\s+statements'
        .'|on\s+(?:its\s+website|x|telegram|social\s+media|monday|tuesday|wednesday|thursday|friday|saturday|sunday)'
        .'|last\s+(?:week|month|year|night)|on\s+\d{1,2}\s+\p{L}+|on\s+\p{L}+\s+\d{1,2})';

    /** Negations and opposing roles: a speaker described with one of them is not the movement. */
    private const NEGATION = ['not', 'non', 'anti', 'ex', 'former', 'rival', 'rivals', 'critic', 'critics', 'opponent', 'opponents', 'enemy', 'enemies',
        'foe', 'foes', 'detractor', 'detractors', 'against', 'pro'];

    /** Words right before a name that make it an object or a subordinate clause, not the speaker of the main clause. */
    private const NOT_A_SPEAKER = ['on', 'against', 'by', 'with', 'about', 'at', 'for', 'from', 'to', 'into', 'of', 'over', 'upon', 'under', 'among',
        'between', 'than', 'like', 'toward', 'towards', 'via', 'without', 'within', 'behind', 'beyond', 'near', 'including', 'following', 'regarding',
        'concerning', 'during', 'targeting', 'involving', 'excluding', 'opposing', 'fighting', 'supporting', 'backing', 'unlike', 'besides', 'despite',
        'and', 'but', 'or', 'nor', 'while', 'whereas', 'as', 'if', 'because', 'though', 'although', 'unless', 'whether', 'since', 'until', 'after',
        'before', 'when', 'where', 'who', 'whom', 'whose', 'which', 'that', 'is', 'was', 'are', 'were', 'be', 'been'];

    /** Words before a name that describe it and are skipped when finding what comes before it. */
    private const DESCRIBERS = '(?:a|an|the|this|proscribed|banned|outlawed|armed|so-called|self-styled)';

    /** Common words that never identify a claim (words under four letters are ignored anyway). */
    private const STOP = ['that', 'this', 'these', 'those', 'with', 'from', 'have', 'were', 'been', 'being', 'their', 'they', 'them',
        'there', 'which', 'what', 'when', 'where', 'while', 'would', 'will', 'could', 'should', 'about', 'after', 'before', 'into',
        'onto', 'over', 'under', 'also', 'than', 'then', 'some', 'such', 'other', 'more', 'most', 'only', 'very', 'just', 'against',
        'between', 'during', 'since', 'until', 'upon', 'group', 'movement', 'movements', 'separatist', 'separatists', 'organisation',
        // Round 2, finding 5: how and when a claim was made is not the claim.
        'statement', 'statements', 'signed', 'sign', 'spokesman', 'spokeswoman', 'spokesperson', 'publicity', 'secretary', 'monday', 'tuesday',
        'wednesday', 'thursday', 'friday', 'saturday', 'sunday', 'website', 'posted', 'issued'];

    /** Lines that say the desk could not confirm a movement's account (MV-4). */
    private const DISCLOSURE = '/the naija mirror (?:could not|couldn t|cannot|can not|was unable to|has been unable to|has not been able to) independently (?:confirm|verify)/';

    /** Whether a text uses an attribution verb (anyone's words, not the desk's). */
    public static function attributes(string $text): bool
    {
        return preg_match(self::ATTRIBUTION, TextChecks::clean($text)) === 1;
    }

    /**
     * The other names of a movement (config autonomist_movements.aliases, finding 7): the names of the entry that has
     * this name, with the movement's own name; its demonyms. A movement not listed has only its own name.
     *
     * @return array{names: list<string>, demonyms: list<string>}
     */
    public static function aliases(string $movement): array
    {
        $names = [trim($movement), ...self::translatedName($movement)];
        $demonyms = [];
        foreach ((array) config('autonomist_movements.aliases', []) as $entry) {
            $entryNames = array_map('strval', (array) ($entry['names'] ?? []));
            foreach ($entryNames as $name) {
                if (self::sameName($name, $movement)) {
                    array_push($names, ...$entryNames);
                    array_push($demonyms, ...array_map('strval', (array) ($entry['demonyms'] ?? [])));
                    break;
                }
            }
        }
        $clean = fn (array $list) => array_values(array_unique(array_filter(array_map('trim', $list), fn (string $n) => $n !== '')));

        return ['names' => $clean($names), 'demonyms' => $clean($demonyms)];
    }

    /**
     * The two parts of a name written as "<name in Latin letters> (<the name in its own script>)" or the other way round:
     * "Sudan Founding Alliance (تحالف السودان التأسيسي)" is credited by either part (movements desk fix of 2026-12-13: a
     * source that names a party only in Arabic, Amharic or Tigrinya can be credited in English). Only a pair in two
     * different scripts, one in Latin letters and one with none, is split, or a name and the acronym of its initials
     * ("Sudanese Relief and Rehabilitation Agency (SRRA)"); "IPOB (Amnesty International)" is one name.
     *
     * @return list<string>
     */
    public static function translatedName(string $name): array
    {
        if (preg_match('/^\s*([^()]+?)\s*\(([^()]+)\)\s*$/u', TextChecks::clean($name), $m) !== 1) {
            return [];
        }
        $latin = fn (string $s): bool => preg_match('/\p{Latin}/u', $s) === 1;
        $other = fn (string $s): bool => preg_match('/[^\p{Latin}\p{Common}\p{Inherited}]/u', $s) === 1;
        $parts = [trim($m[1]), trim($m[2])];
        // "Sudanese Relief and Rehabilitation Agency (SRRA)", "Indigenous People of Biafra (IPOB)": an acronym made of the
        // initials of the name's capitalised words, or of all its words.
        foreach ([[0, 1], [1, 0]] as [$full, $short]) {
            if (preg_match('/^\p{Lu}{2,10}$/u', $parts[$short]) === 1) {
                $words = preg_split('/[\s-]+/u', $parts[$full]) ?: [];
                $initials = fn (array $list): string => mb_strtoupper(implode('', array_map(fn (string $w) => mb_substr($w, 0, 1), $list)));
                $capitalised = array_filter($words, fn (string $w) => preg_match('/^\p{Lu}/u', $w) === 1);

                return in_array($parts[$short], [$initials($capitalised), $initials($words)], true) ? $parts : [];
            }
        }
        if (($latin($parts[0]) && ! $other($parts[0]) && $other($parts[1]) && ! $latin($parts[1]))
            || ($latin($parts[1]) && ! $other($parts[1]) && $other($parts[0]) && ! $latin($parts[0]))) {
            return $parts;
        }

        return [];
    }

    /** Whether two names are the same movement: the same name, or names of one config aliases entry ("IPOB", "Indigenous People of Biafra"). */
    public static function sameMovement(string $a, string $b): bool
    {
        if (self::sameName($a, $b)) {
            return true;
        }
        foreach (self::aliases($a)['names'] as $name) {
            if (self::sameName($name, $b)) {
                return true;
            }
        }

        return false;
    }

    /** Whether a text names the movement: one of its names, or a demonym with a group word, as whole words. */
    public static function namesMovement(string $text, string $movement): bool
    {
        return trim($movement) !== '' && preg_match('/'.self::mention($movement, false).'/iu', TextChecks::clean($text)) === 1;
    }

    /**
     * Whether a sentence attributes what it says to the movement (the rule in the class comment). $referent: the sentence
     * before named the movement, so a back-reference ("the group said", "it said") counts. $headline: the main-clause
     * rule of headlines.
     */
    public static function attributesTo(string $sentence, string $movement, bool $referent = false, bool $headline = false): bool
    {
        if (trim($movement) === '') {
            return false;
        }
        $text = trim((string) preg_replace('/\s+/u', ' ', str_replace('’', "'", TextChecks::clean($sentence))));
        $m = self::mention($movement, $referent, $headline);
        $lead = '(?:(?:the|an?)\s+)?';
        $by = '(?:(?:the|an?)\s+)?(?:'.self::ROLES.'\s+(?:for|of)\s+(?:the\s+)?)?';
        $roleName = '(?:\s+'.self::ROLES.'(?:\s+(?-i:\p{Lu})[\p{L}\'.-]*){0,3}(?:\s*,)?)?';
        $tail = '(?:\s*\([^()]{1,60}\))?(?:\'s?)?'.$roleName.'(?:\s*,(?<aside>[^,;:!?"“”]{1,120}),)?(?:\s+'.self::ADVERBS.'){0,3}';
        $subject = '(?<m>'.$m.')'.$tail.'\s+'.self::VERB;
        $verbFirst = self::VERB.'\s+(?:(?:(?-i:\p{Lu})[\p{L}\'.-]*\s*){1,3},\s+)?'.$lead.'(?<m>'.$m.')(?:\'s?)?(?:\s+'.self::ROLES.'(?:\s+(?-i:\p{Lu})[\p{L}\'.-]*){0,3})?';
        $according = 'according\s+to\s+'.$by.'(?<m>'.$m.')';
        // "The Sahrawi National Human Rights Commission (CONASADH) said": the full name, then the credited name in brackets.
        // No word of the full name may be a negation or an opposing role ("Critics of the ... (IPOB) said" is not IPOB).
        $word = '(?!(?:'.implode('|', self::NEGATION).')(?![\p{L}\p{N}]))(?-i:\p{Lu})[\p{L}\p{M}\'.-]*';
        $fullName = '(?<m>'.$word.'(?:\s+(?:'.$word.'|of|in|for|and|the|on|de|du|des|la|le|el|al)){0,12})'
            .'\s*\((?:'.$m.')\)'.$tail.'\s+'.self::VERB;
        // "Mahrang Baloch pointed to reports ..., alleged that ...": a verb of speaking, then a credit verb in the same list
        // (", and alleged", "and said", or ", alleged that"; a bare ", said police" names another speaker).
        $coordinated = '(?<m>'.$m.')'.$tail.'\s+'.self::STATEMENT.'[^,;:.!?"“”()\[\]]{0,160}?'
            .'(?:,\s+and\s+|\s+and\s+|,\s+(?='.self::VERB.'\s+that(?![\p{L}\p{N}])))'.self::VERB;

        if ($headline) {
            // A job title before the name ("Minister Natalius Pigai says"); no word of it may be a negation (matchesSpeaker).
            $word = '(?!(?:'.implode('|', self::NEGATION).')(?![\p{L}\p{N}]))';
            $titled = '(?:(?:'.$word.self::TITLE_MODIFIERS.'\s+){0,3}'.$word.self::TITLES.'\s*)?';
            // The main clause only: at the start, or a closing attribution after a comma, colon or dash.
            foreach (['/^\W*'.$lead.$titled.$subject.'/iu', '/^\W*'.$lead.$titled.'(?<m>'.$m.')\s*:/iu', '/^\W*'.$according.'/iu',
                '/[,;:–—-]\s*'.$lead.$titled.$subject.'\W*$/iu', '/[,;:–—-]\s*'.$verbFirst.'\W*$/iu', '/[,;:–—-]\s*'.$according.'\W*$/iu'] as $pattern) {
                if (self::matchesSpeaker($pattern, $text, false)) {
                    return true;
                }
            }

            return false;
        }

        return self::matchesSpeaker('/^\W*'.$lead.'(?<m>'.$m.')\s*:/iu', $text, false)
            || self::matchesSpeaker('/(?<![\p{L}\p{N}\'-])'.$subject.'/iu', $text, true)
            || self::matchesSpeaker('/(?<![\p{L}\p{N}\'-])'.$fullName.'/iu', $text, true)
            || self::matchesSpeaker('/(?<![\p{L}\p{N}\'-])'.$coordinated.'/iu', $text, true)
            || ($referent && self::matchesSpeaker('/(?<![\p{L}\p{N}\'-])(?<m>it|they)\s+'.self::VERB.'/iu', $text, true))
            || self::matchesSpeaker('/(?<v>(?<![\p{L}\p{N}])'.$verbFirst.')(?=\s*(?:[,.;:!?"”)\]]|$))/iu', $text, false, true)
            || self::matchesSpeaker('/(?<v>(?<![\p{L}\p{N}])'.$according.')/iu', $text, false, false, true);
    }

    /**
     * Whether a headline attributes a movement's claim in its main clause (attributesTo with $headline): "<Movement>
     * says ...", "<Movement>: ...", "According to <movement>, ..." or "..., <movement> says". A headline that names the
     * movement may refer back to it at the end (", group says").
     *
     * @param  list<string>  $movements
     */
    public static function headlineAttributes(string $headline, array $movements): bool
    {
        foreach ($movements as $movement) {
            if (trim($movement) !== '' && self::attributesTo($headline, $movement, self::namesMovement($headline, $movement), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a declared quotation speaker is the movement (finding 4): the movement itself (any of its names), or its
     * name followed by an allowed role ("IPOB spokesman Emma Powerful", "the Indigenous People of Biafra's leader").
     * A speaker with a negation or an opposing role ("IPOB critic", "Not IPOB", "former IPOB spokesman") is not.
     */
    public static function speakerIsMovement(string $speaker, string $movement): bool
    {
        $text = str_replace('’', "'", TextChecks::clean($speaker));
        if (trim($movement) === '' || self::hasNegation($text)) {
            return false;
        }
        if (self::sameMovement($movement, $speaker)) {
            return true;
        }
        $names = implode('|', array_map(self::phrase(...), self::byLength(self::aliases($movement)['names'])));

        return preg_match('/^\W*(?:the\s+)?(?:'.$names.')(?![\p{L}\p{N}])(?:\s*\([^()]{1,60}\))?(?:\'s)?\s+'.self::SPEAKER_ROLES.'(?![\p{L}\p{N}])/iu', $text) === 1;
    }

    /**
     * The sentences of a text that $select picks but that do not attribute what they say to the movement (attributesTo,
     * following back-references from sentence to sentence; $referent: an earlier text the reader has just read, such as
     * the headline before the summary, named the movement). The disclosure line is never one of them. $headline: the
     * text is a headline (main-clause rule).
     *
     * @param  callable(string): bool  $select
     * @return list<string>
     */
    public static function unattributedTo(string $text, string $movement, callable $select, bool $referent = false, bool $headline = false): array
    {
        $found = [];
        foreach ($headline ? [trim(TextChecks::clean($text))] : TextChecks::sentences($text) as $sentence) {
            if ($sentence === '') {
                continue;
            }
            $attributed = self::attributesTo($sentence, $movement, $headline ? ($referent || self::namesMovement($sentence, $movement)) : $referent, $headline);
            $names = self::namesMovement($sentence, $movement);
            if ($select($sentence) && ! $attributed && ! self::hasDisclosure($sentence)) {
                $found[] = $sentence;
            }
            $referent = $names || ($referent && $attributed);
        }

        return $found;
    }

    /**
     * The key words of a claim (finding 5): the words of its core assertion (coreAssertion()) of four or more letters,
     * and numbers, stemmed (stem()), without common words, attribution wording, the words of how and when it was said
     * (statement, signed, spokesman, weekdays) and the words of the movement's names.
     *
     * @return list<string>
     */
    public static function keyWords(string $claim, string $movement): array
    {
        $name = [];
        foreach (self::aliases($movement)['names'] as $alias) {
            foreach (explode(' ', TextChecks::normalised($alias)) as $word) {
                $name[$word] = true;
                $name[self::stem($word)] = true;
            }
        }
        $keys = [];
        foreach (explode(' ', TextChecks::normalised(self::coreAssertion($claim))) as $word) {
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
     * The core assertion of a claim text (finding 5): the proposition, not its framing. "IPOB said in a statement signed
     * by its spokesman Emma Powerful on Monday that soldiers arrested 12 members" gives "soldiers arrested 12 members";
     * "IPOB said soldiers ..." gives what follows the verb; "Soldiers arrested ..., IPOB said." what precedes it. A role
     * followed by a person's name ("spokesman Emma Powerful") is left out.
     */
    public static function coreAssertion(string $claim): string
    {
        $text = (string) preg_replace('/(?<![\p{L}\p{N}])'.self::ROLES.'(?:\s+(?-i:\p{Lu})[\p{L}\'’.-]*){1,3}/iu', ' ', TextChecks::clean($claim));
        if (preg_match('/(?<![\p{L}\p{N}])(?:'.self::VERB.'|according\s+to)/iu', $text, $verb, PREG_OFFSET_CAPTURE) !== 1) {
            return $text;
        }
        $before = substr($text, 0, $verb[0][1]);
        $after = ltrim(substr($text, $verb[0][1] + strlen($verb[0][0])));
        $framing = '(?:(?:in|on|via|through|at|by|a|an|the|its|their|his|her|statement|statements|signed|posted|issued|published|released|website'
            .'|video|broadcast|message|(?-i:\p{Lu})[\p{L}\'’.-]*|\d[\p{L}\p{N}]*)[\s,]+){0,20}';
        if (preg_match('/^'.$framing.'that\s+(.+)$/isu', $after, $that) === 1) {
            return $that[1];
        }

        return count(array_filter(explode(' ', TextChecks::normalised($after)), fn (string $w) => mb_strlen($w) >= 4)) >= 2 ? $after : $before;
    }

    /**
     * The sentences of a reader text that carry a claim attributed to a movement without attributing it. A sentence
     * carries the claim when it holds all of the claim's key words (three or fewer) or at least three and 60% of them;
     * a claim with fewer than two key words cannot be found and is not checked here.
     *
     * @return list<string>
     */
    public static function unattributedSentences(string $claim, string $movement, string $text, bool $referent = false, bool $headline = false): array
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
        }, $referent, $headline);
    }

    public static function hasDisclosure(string $text): bool
    {
        return preg_match(self::DISCLOSURE, TextChecks::normalised($text)) === 1;
    }

    /**
     * Loaded or celebratory words (config autonomist_movements.loaded_terms) used in the desk's own voice: in a sentence
     * without attribution wording, outside quotation marks, and not part of a watched movement name. A movement's own
     * language, quoted or attributed to it, is allowed (MV-10).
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
     * A text as namedAddress() reads it: HTML entities decoded, Markdown backslash escapes removed, compatibility forms
     * folded (NFKD: full-width "ｆｂ.com" is "fb.com"), invisible characters and combining marks removed, the ideographic
     * and small full stops and defanged dots ("[.]", "(dot)", " dot ") read as dots, and a dot written with spaces joined
     * ("ipob . org", "ipob. org", but not the sentence break "IPOB. Org"). Shared with ReaderText::deobfuscate(), so every
     * check reads one text the same way.
     */
    public static function readableText(string $text): string
    {
        $text = TextChecks::clean($text);
        for ($i = 0; $i < 3; $i++) {
            $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decoded === $text) {
                break;
            }
            $text = $decoded;
        }
        $text = TextChecks::clean(preg_replace('/\\\\(?=[\p{P}\p{S}])/u', '', $text) ?? $text);
        $decomposed = \Normalizer::normalize($text, \Normalizer::FORM_KD);
        $text = is_string($decomposed) ? $decomposed : $text;
        // Combining marks and default-ignorable code points (Unicode DerivedCoreProperties) that display as nothing.
        $text = preg_replace('/[\p{Mn}\x{00AD}\x{034F}\x{061C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{200B}-\x{200F}\x{202A}-\x{202E}'
            .'\x{2060}-\x{206F}\x{3164}\x{FE00}-\x{FE0F}\x{FEFF}\x{FFA0}\x{1BCA0}-\x{1BCA3}\x{1D173}-\x{1D17A}\x{E0000}-\x{E0FFF}]/u', '', $text) ?? $text;
        // Full stops of other scripts and dot-like signs (middle dots, the bullet operator, Syriac stops; R7-6) read as dots.
        $text = str_replace(["\u{3002}", "\u{FF61}", "\u{FE52}", "\u{00B7}", "\u{30FB}", "\u{FF65}", "\u{2219}", "\u{0701}", "\u{0702}", "\u{2E31}"], '.', $text);
        // Look-alike slashes (seventh review of PR 64, F5) and letters of other scripts that look like Latin ones in an
        // address ("fаcebook.com" with a Cyrillic "а"): read as the slash and letters they show.
        $text = str_replace(["\u{2215}", "\u{2044}", "\u{29F8}", "\u{2571}", "\u{27CB}", "\u{1735}"], '/', $text);
        $text = strtr($text, self::LOOK_ALIKES);
        $text = preg_replace('/\s*(?:\[\s*(?:\.|dot)\s*\]|\(\s*(?:\.|dot)\s*\)|\{\s*(?:\.|dot)\s*\})\s*|\s+dot\s+/iu', '.', $text) ?? $text;
        // A dot with a space before it ("ipob . org", "ipob .org"), or after it before a small letter ("ipob. org"), joins
        // the address; a full stop before a capital ("IPOB. Org") is a sentence break and stays one.
        $text = preg_replace('/(?<=[\p{L}\p{N}])(?:\s+\.\s*|\.\s+(?=\p{Ll}))(?=[\p{L}\p{N}])/u', '.', $text) ?? $text;
        // A slash written with spaces inside an address ("facebook.com / ipob / posts / 2") joins it (F5).
        $text = preg_replace('~(?<=[\p{L}\p{N}])(?:\s+/\s*|\s*/\s+)(?=[\p{L}\p{N}])~u', '/', $text) ?? $text;

        return $text;
    }

    /**
     * The first of $domains whose address a text names, or null (review round 1, findings 2, 3, 9 and 14; round 2,
     * finding 2): any subdomain ("news.ipob.org"), after HTML entities are decoded ("ipob&#46;org"), Markdown backslash
     * escapes removed ("ipob\.org"), invisible characters and combining marks removed ("ip&#x34F;ob.org", "ipób.org"),
     * the ideographic and small full stops read as dots ("ipob。org") and defanged forms read as dots ("ipob[.]org",
     * "ipob(.)org", "ipob{.}org", "ipob dot org"), and a dot written with spaces ("ipob . org", "ipob .org", "ipob. org",
     * but not the sentence break "IPOB. Org"). $alsoInWord adds characters an address may not be followed by (ReaderText
     * passes "_" for pages: "watch?v=abc_2" is not "watch?v=abc"). With $page, a dot followed by such a character also
     * continues the term, as in a path ("facebook.com/ipob.usa" is not "facebook.com/ipob"; seventh review of PR 64, F7),
     * while a full stop after it still ends it. A regex failure counts as naming the address, so text never passes
     * unchecked.
     *
     * @param  list<string>  $domains
     */
    public static function namedAddress(string $text, array $domains, string $alsoInWord = '', bool $page = false): ?string
    {
        $text = self::readableText($text);
        $word = '[\p{L}\p{N}'.preg_quote($alsoInWord, '/').'-]';
        $after = $page ? '(?!'.$word.'|\.'.$word.')' : '(?!'.$word.')';
        foreach ($domains as $domain) {
            if (trim($domain) === '') {
                continue;
            }
            if (preg_match('/(?<![\p{L}\p{N}-])(?:[\p{L}\p{N}-]+\.)*'.preg_quote($domain, '/').$after.'/iu', $text) !== 0) {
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

    /**
     * The regex (no delimiters, for /iu) of a mention of the movement: one of its names (acronyms case-sensitive), a
     * demonym with a group word, and, after a sentence that named it, a back-reference (in a headline also "group",
     * "movement" without "the").
     */
    private static function mention(string $movement, bool $referent, bool $headline = false): string
    {
        $aliases = self::aliases($movement);
        $alternatives = [implode('|', array_map(self::phrase(...), self::byLength($aliases['names'])))];
        if ($aliases['demonyms'] !== []) {
            $alternatives[] = '(?:'.implode('|', array_map(self::phrase(...), self::byLength($aliases['demonyms']))).')\s+'.self::GROUP_WORDS;
        }
        if ($referent) {
            $alternatives[] = self::BACK_REFERENCE;
            if ($headline) {
                $alternatives[] = '(?:(?:separatist|proscribed)\s+)?(?:group|movement|separatists)';
            }
        }

        return '(?<![\p{L}\p{N}\'’-])(?:'.implode('|', $alternatives).')(?![\p{L}\p{N}])';
    }

    /** A name as a regex: spaces match any space; all-capital acronyms match case-sensitively. */
    private static function phrase(string $name): string
    {
        $quoted = str_replace(' ', '\s+', preg_quote(trim($name), '/'));

        return preg_match('/^[\p{Lu}\p{N}]{2,}$/u', trim($name)) === 1 ? '(?-i:'.$quoted.')' : $quoted;
    }

    /**
     * @param  list<string>  $names
     * @return list<string> longest first, so the full name wins over its first word
     */
    private static function byLength(array $names): array
    {
        usort($names, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));

        return $names;
    }

    /**
     * Whether $pattern matches with the movement as the speaker: no negation or opposing role near the mention (group
     * `m`) or in the aside; with $clause, the mention opens a clause (opensClause()); with $verbFirst, the verb (group
     * `v`) comes at the start or after punctuation; with $according, "according to" is not after a mid-sentence "and".
     */
    private static function matchesSpeaker(string $pattern, string $text, bool $clause, bool $verbFirst = false, bool $according = false): bool
    {
        if (preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) < 1) {
            return false;
        }
        foreach ($matches as $match) {
            $at = (int) $match['m'][1];
            $before = substr($text, 0, $at);
            if (self::hasNegation(self::sinceBoundary($before)) || (isset($match['aside']) && $match['aside'][1] >= 0 && self::badAside((string) $match['aside'][0]))) {
                continue;
            }
            if ($clause && ! self::opensClause($before)) {
                continue;
            }
            if ($verbFirst || $according) {
                $lead = rtrim(substr($text, 0, (int) $match['v'][1]));
                if ($verbFirst && $lead !== '' && preg_match('/[,;:"“”(\[–—-]$/u', $lead) !== 1) {
                    continue;
                }
                if ($according && preg_match('/(?<![\p{L}\p{N}])(?:and|but|or|nor|not)$/iu', $lead) === 1) {
                    continue;
                }
            }

            return true;
        }

        return false;
    }

    /** Whether the text before a mention lets it be the speaker of its clause (the class comment's rule). */
    private static function opensClause(string $before): bool
    {
        $before = rtrim($before);
        while (true) {
            // A describer, "spokesman for", or a hyphenated adjective ("Iran-backed", "SPLM-North-affiliated"; never "anti-").
            if (preg_match('/(?:^|\s)'.self::DESCRIBERS.'$/iu', $before, $m) === 1 || preg_match('/(?:^|\s)'.self::ROLES.'\s+(?:for|of)$/iu', $before, $m) === 1
                || (preg_match('/(?:^|\s)[\p{L}\p{N}]+(?:-[\p{L}\p{N}]+)*-\p{L}+ed$/u', $before, $m) === 1 && ! self::hasNegation($m[0]))) {
                $before = rtrim(substr($before, 0, strlen($before) - strlen(ltrim($m[0]))));

                continue;
            }
            break;
        }
        if ($before === '' || preg_match('/(?:[,;:(\[“”"‘–—]|\s-)$/u', $before) === 1) {
            return true;
        }
        if (preg_match('/([\p{L}\p{N}\'’]+)$/u', $before, $w) !== 1) {
            return false;
        }
        $word = mb_strtolower($w[1]);
        if (trim(substr($before, 0, strlen($before) - strlen($w[1]))) === '' && in_array($word, ['and', 'but', 'yet', 'so', 'still'], true)) {
            return true;
        }
        // "IANS reported that BRG claimed ...", "The Rio Times said Hespress reported ...": after a reporting verb (and
        // "that") a reported clause opens, whose speaker the movement is; a relative "that" ("the video that IPOB posted
        // shows ...") does not, nor does a verb whose object the name is ("accused IPOB", "told IPOB").
        if (preg_match('/(?<![\p{L}\p{N}])'.self::REPORTING.'(?:\s+that)?$/iu', $before) === 1) {
            return true;
        }

        return ! in_array($word, self::NOT_A_SPEAKER, true) && ! in_array($word, self::NEGATION, true)
            && preg_match(self::ATTRIBUTION, $word) !== 1 && ! (str_ends_with($word, 'ed') && mb_strlen($word) > 4);
    }

    /** The last three words before a mention since the last comma, colon, semicolon or bracket. */
    private static function sinceBoundary(string $before): string
    {
        $parts = preg_split('/[,;:(\[]/u', $before) ?: [$before];
        $words = preg_split('/\s+/u', trim((string) end($parts))) ?: [];

        return implode(' ', array_slice($words, -3));
    }

    private static function hasNegation(string $text): bool
    {
        return preg_match('/(?<![\p{L}\p{N}])(?:'.implode('|', self::NEGATION).')(?![\p{L}\p{N}])/iu', $text) === 1;
    }

    /** An aside between the speaker and the verb that says who else spoke, or opposes the movement, or is too long. */
    private static function badAside(string $aside): bool
    {
        return self::hasNegation($aside) || preg_match(self::ATTRIBUTION, $aside) === 1 || count(preg_split('/\s+/u', trim($aside)) ?: []) > 15;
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
