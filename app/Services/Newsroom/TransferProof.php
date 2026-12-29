<?php

namespace App\Services\Newsroom;

use App\Models\Article;
use App\Models\AuditLog;
use App\Models\Media;
use App\Models\NewsroomPackage;
use App\Models\NewsroomToken;
use App\Services\NewsEngine\NewsEngine;
use App\Support\TransferMirror;
use Illuminate\Database\Eloquent\Builder;

/**
 * Whether a Transfer Mirror package may go out by itself (gate G3, at submission and again at publication). What is not
 * plainly a yes is refused, and waits for the owner: a wording nobody thought of waits too.
 *
 * - A story that is about a transfer (transfer()), or whose words we do not know as other football, carries a status.
 * - With an unfinished status, the headline and every sentence of the summary show that the move is not finished or say who
 *   reports it (isOpen(), a closed list), or are plainly about something else (isAside()). None may tell an end (told()).
 * - With a finished status PASSING is strict (loose()): there is at least one sentence for each end that is, from its first
 *   to its last word, one of HEADLINES, SEALED or COLLAPSED with the names of the deal in their places, and every other one
 *   is plainly about something else. So the proof is for the same people, clubs and direction as the words readers read.
 * - "deal" names the player, the club he goes to and the club he leaves (or says "free_agent": true).
 * - A claim that names the player and the club he goes to cites the proof: a website from the server's list
 *   (config/football.php) that belongs to one of the two clubs or to a league or federation; or two outlets that
 *   stand on that list with different owners and each say that the club, league or federation confirmed it.
 * - In each of them ONE whole sentence of the excerpt is one of SEALED (or COLLAPSED), word for word, with the names of the
 *   deal in their places. No other name, negation, condition or future word fits into such a sentence, so none is looked for.
 *
 * Only excerpts are read; G1 finds them on their pages, and that this one sentence stands there plainly (standsPlainly). Otherwise the
 * owner's yes to exactly this text is needed, which the site reads in its own audit log.
 */
final class TransferProof
{
    /** How long a yes lasts, in days: news older than that is refused anyway (G2). */
    private const YES_DAYS = 3;

    /**
     * The sentences that say a transfer is done, in small letters and without punctuation; more() may follow the English
     * ones. A language stands here only with sentences as exact as these.
     */
    private const SEALED = [
        '@to (?:have|has) (?:signed|completed the signing of) @player(?: from @from)?@more',
        '@player has (?:joined|signed for) @to(?: from @from)?@more',
        '@player has completed (?:his|her) (?:move|transfer) (?:to @to(?: from @from)?|from @from to @to)@more',
        '@player has left @from for @to@more',
        self::ANNOUNCED,
        '@to a (?:recruté|engagé) @player(?: en provenance de @from)?',
        '@to hat @player(?: von @from)? verpflichtet',
        '(?:el )?@to ha fichado a @player(?: del? @from)?',
        '(?:o )?@to contratou @player',
        '(?:il )?@to ha (?:acquistato|ingaggiato) @player(?: dal? @from)?',
    ];

    /** A report of the announcement itself. */
    private const ANNOUNCED = '@to (?:have|has) (?:confirmed|announced) the signing of @player(?: from @from)?@more';

    private const COLLAPSED = [
        '@player will not (?:join|sign for|move to) @to',
        '(?:the )?(?:move|transfer) of @player (?:to @to(?: from @from)?|from @from to @to) has (?:collapsed|fallen through|been called off)',
        '@player s (?:move|transfer) (?:to @to(?: from @from)?|from @from to @to) has (?:collapsed|fallen through|been called off)',
        '@to have (?:ended (?:talks|negotiations)|pulled out of talks)(?: with @from)? for @player',
    ];

    /** What our own headline or summary may say besides those sentences: end => sentences. Nothing may follow here. */
    private const HEADLINES = [
        'completed' => [
            '(?:deal sealed )?@player (?:joins|signs for) @to(?: from @from)?',
            '(?:deal sealed )?@to signs? @player(?: from @from)?',
            '(?:deal sealed )?@to confirms? the signing of @player',
        ],
        'collapsed' => [
            '(?:deal collapsed )?@player will not join @to',
            '(?:deal collapsed )?@player (?:s )?(?:move|transfer) to @to(?: from @from)? (?:collapses|falls through)',
            '(?:deal collapsed )?@to ends? talks for @player',
        ],
    ];

    /** The letters and marks of such a sentence: an emoji or another sign could say something the words do not. */
    private const LETTERS = '/^[\p{L}\p{M}\p{N}\s.,!:\'’£€$&-]+$/Du';

    /** What an outlet must add in the same sentence, unless it is ANNOUNCED. */
    private const CONFIRMED = ' (?:the club|the league|the federation|@to|@from) (?:have |has )?(?:confirmed|announced)(?: in a statement)?@date';

    /**
     * @param  array<string, mixed>  $p
     * @param  int|null  $submittedBy  the key (NewsroomToken) that handed the package in
     * @return list<string>
     */
    public static function problems(array $p, ?int $submittedBy = null, ?int $packageId = null): array
    {
        $ends = self::told($p);
        // The office tells the owner that his yes does not cover the picture, so it lifts nothing here.
        $picture = self::pictureProblems($p);
        // With two engines every story of Transfer Mirror is football's, whoever handed it in: a package can be older than the
        // setting that tells the keys apart. His yes still belongs to the football engine, so only its own key can use one.
        $own = self::isFootballs($submittedBy);
        $footballs = $own || (NewsEngine::apart() && ($p['section'] ?? null) === TransferMirror::SECTION);
        $waits = self::withoutYes($p, $footballs, $ends);
        if ($waits === []) {
            return $picture;
        }
        $yes = $footballs && ! $own ? null : self::yes($p, $submittedBy, $packageId);

        return match (true) {
            $yes === null => [...$picture, ...$waits],
            self::showed($yes, $p) => $picture,
            default => [...$picture, AskFirst::CODE.': the picture with this story is not one the owner saw with his yes'.self::YES],
        };
    }

    /**
     * Why this text does not go out without the owner's yes; empty when it does. A story of the football engine always waits
     * while he is asked before every story (AskFirst), and a transfer that is not finished waits always.
     *
     * @param  array<string, mixed>  $p
     * @param  list<string>  $ends
     * @return list<string>
     */
    private static function withoutYes(array $p, bool $footballs, array $ends): array
    {
        $why = self::transfer($p);
        $waits = $why === null ? [] : self::waits($p, $why, $ends);
        if ($footballs && AskFirst::on()) {
            $waits[] = AskFirst::CODE.': a story of the football engine goes out by itself only when the owner has switched off that he is asked before every one'.self::YES;
        } elseif ($footballs && $waits === [] && $why !== null && ! in_array($p['transfer_status'] ?? null, TransferMirror::FINISHED, true)) {
            $waits[] = AskFirst::CODE.': a transfer goes out by itself only when it is finished and proved'.self::YES;
        }

        return $waits;
    }

    /** Whether this key (NewsroomToken) is one of the football engine's. */
    private static function isFootballs(?int $key): bool
    {
        return $key !== null && NewsEngine::ofToken(NewsroomToken::query()->find($key)?->name)?->id === NewsEngine::FOOTBALL;
    }

    /**
     * Whether a note under a story on the site has to wait for the owner: the text that is live now, with this note as its
     * change, would. His yes to the note is the one the office asks for with that text, and it serves one note.
     */
    public static function noteWaits(Article $article, string $type, string $note, int $key): bool
    {
        if (! self::isFootballs($key)) {
            return false;
        }
        $live = NewsroomPackage::query()->where('article_id', $article->id)->where('status', NewsroomPackage::PUBLISHED)->latest('id')->first();
        // The picture stands on the site already; a note brings no other.
        $p = ['image_media_id' => null, 'change' => ['story' => $article->id, 'type' => $type, 'note' => $note]] + (array) $live?->payload;

        // A person may have moved the story here from another section.
        return $live === null || (self::withoutYes($here = ['section' => TransferMirror::SECTION] + $p, true, self::told($here)) !== []
            && ($article->corrections()->where('type', $type)->where('note', $note)->exists() || ! self::ownerSaidYes($p, $key, null)));
    }

    /**
     * Whether an older text ($p) has to wait: nobody can say yes to one, so a person brings it back in the office.
     *
     * @param  array<string, mixed>  $p
     */
    public static function olderTextWaits(array $p, int $key): bool
    {
        return self::isFootballs($key) && (AskFirst::on() || self::transfer($p) !== null);
    }

    /** Whether another picture, with its words, has to wait for a story on the site. */
    public static function pictureWaits(int $key): bool
    {
        return self::isFootballs($key) && AskFirst::on();
    }

    /** Every reason that his yes would lift ends with this. */
    public const YES = '; without that the owner must say yes to this text first';

    /**
     * Why this story about a transfer does not go out by itself; empty when it does.
     *
     * @param  array<string, mixed>  $p
     * @param  list<string>  $ends
     * @return list<string>
     */
    private static function waits(array $p, string $why, array $ends): array
    {
        $status = $p['transfer_status'] ?? null;
        if ($status === null) {
            return ['this story is about a transfer or may be about one ('.$why.'), so it needs a "transfer_status" (and with it a "format"): '.implode(', ', array_keys(TransferMirror::STATUSES))
                .'; a story about no transfer needs none when its headline and its summary say in plain words of football what it is about (a match, a goal, an injury, a trophy)'.self::YES];
        }
        if (! in_array($status, TransferMirror::FINISHED, true)) {
            if ($ends !== []) {
                return ['the transfer is told as '.implode(' and ', $ends).', but its status is "'.$status.'": say in the headline, the summary, the note and the facts of "deal" only what is reported, or send the status of the end with its proof'.self::YES];
            }
            if (($claim = self::toldByClaim($p)) !== null) {
                return ['the transfer status is "'.$status.'", but claim '.$claim.' tells its end: leave the claim out when it is about an earlier move, or send the status of the end with its proof'.self::YES];
            }
            $deal = (array) ($p['deal'] ?? []);
            $note = array_filter(self::sentences((string) ($p['change']['note'] ?? '')), fn (string $sentence) => self::namesPlayer($sentence, $deal) || count(self::sides($sentence)) > 1);
            foreach ([...self::ours($p), ...$note] as $sentence) {
                if (! self::isOpen($sentence, $deal) && ! self::isAside($sentence, $deal)) {
                    return ['the transfer status is "'.$status.'", so the headline, every sentence of the summary and every sentence of the note that names the player or two sides must show that the move is not finished, or say who reports it, in words the site knows ("want", "could", "in talks", "reports say"); this one does not: “'
                        .mb_strimwidth($sentence, 0, 160, '…').'”'.self::YES];
                }
            }

            return [];
        }
        $names = self::names($p);
        if ($names === null) {
            return ['the transfer is told as '.implode(' and ', $ends).', so "deal" must name the player, "to" and "from" (or say "free_agent": true), each a plain name of 1 to 5 words that start with a capital letter (the player at least two)'.self::YES];
        }
        $loose = self::loose($p, $names, $ends);
        if ($loose !== null) {
            return [$loose];
        }

        return array_values(array_filter(array_map(fn (string $told) => self::unproved($p, $names, $told), $ends)));
    }

    /**
     * What in the headline, the summary, the note or the facts says more than the proof can show; null when nothing does.
     *
     * @param  array<string, mixed>  $p
     * @param  array<string, string>  $names
     * @param  list<string>  $ends
     */
    private static function loose(array $p, array $names, array $ends): ?string
    {
        $said = [];
        $other = null;
        foreach (self::ours($p) as $sentence) {
            $end = self::end($sentence, $names);
            if ($end !== null) {
                $said[$end] = true;
            } elseif (! self::isAside($sentence, (array) $p['deal'], true)) {
                $other ??= $sentence;
            }
        }
        foreach (self::beside($p) as $text) {
            $other ??= self::ends($text) !== [] && self::namesAnother($text, (array) $p['deal']) ? $text : null;
        }
        if ($other === null && array_diff($ends, array_keys($said)) === []) {
            return null;
        }

        return 'the transfer is told as '.implode(' and ', $ends).', so the headline or the summary must say it in one of the fixed sentences with the names of "deal", such as "Dayo Testman joins Northgate Athletic from Harbour Rovers", and every other sentence must be plainly about something else than a move, and name nobody else'
            .($other === null ? '' : ' (this one is not: “'.mb_strimwidth($other, 0, 160, '…').'”)').self::YES;
    }

    /**
     * The end that this one sentence of ours tells in a fixed form with the names of the deal; null when it is no such sentence.
     *
     * @param  array<string, string>  $names
     */
    private static function end(string $sentence, array $names): ?string
    {
        if (! self::isPlain($sentence) || preg_match(self::LETTERS, $sentence) !== 1) {
            return null;
        }
        $text = self::marked($sentence, $names);
        foreach (['completed' => self::SEALED, 'collapsed' => self::COLLAPSED] as $end => $sentences) {
            if (preg_match(self::pattern(implode('|', [...self::HEADLINES[$end], ...$sentences])), $text) === 1) {
                return $end;
            }
        }

        return null;
    }

    private static function pattern(string $sentences): string
    {
        return '/^(?:'.strtr($sentences, ['@more' => self::more(), '@date' => '(?: '.self::DATE.')?']).')$/Du';
    }

    /**
     * What is missing for this end of the transfer ("completed" or "collapsed"); null when it is proved.
     *
     * @param  array<string, mixed>  $p
     * @param  array<string, string>  $names
     */
    private static function unproved(array $p, array $names, string $told): ?string
    {
        $byId = [];
        foreach ((array) ($p['sources'] ?? []) as $source) {
            $byId[$source['id']] ??= $source;
        }
        foreach ((array) ($p['claims'] ?? []) as $claim) {
            $text = self::marked((string) $claim['text'], $names);
            if (trim((string) ($claim['attributed_to'] ?? '')) !== '' || ! str_contains($text, '@player') || ! str_contains($text, '@to')) {
                continue;
            }
            $heard = [];
            foreach (array_intersect_key($byId, array_flip((array) $claim['source_ids'])) as $source) {
                if (self::proof($source, $names, $told) === null) {
                    continue;
                }
                if (self::isOfficial($source, $names) === true) {
                    return null;
                }
                $heard[] = $source;
            }
            if (self::independent($heard)) {
                return null;
            }
        }

        return 'the transfer is told as '.$told.', but the package does not show the official confirmation: a claim that names the player and the club he goes to must cite the website of one of the two clubs, a league or a federation '
            .'(config/football.php), or two outlets that stand there with different owners and say who confirmed it, each with one plain sentence such as "Northgate Athletic have signed Dayo Testman"'.self::YES;
    }

    /**
     * For G1: whether the sentence by which this source proves the end of the transfer stands on the page as a plain sentence
     * of the page's own: whole, no question, in no quotation, and not introduced by a colon: one earlier in its block, or at the
     * end of the block before it or before its list.
     * Every time it stands there counts. True when the source proves nothing. Quoted blocks and lists are told by the marks
     * of TextChecks::visibleBlocks().
     *
     * @param  array<string, mixed>  $p
     * @param  array<string, mixed>  $source
     */
    public static function standsPlainly(array $p, array $source, string $page): bool
    {
        $names = self::names($p);
        foreach ($names === null ? [] : self::told($p) as $told) {
            $sentence = self::proof($source, $names, $told);
            if ($sentence !== null && ! self::isPlainOn($page, $sentence)) {
                return false;
            }
        }

        return true;
    }

    private static function isPlainOn(string $page, string $sentence): bool
    {
        $found = false;
        $before = '';
        $introduced = false;  // the last block ended with a colon: somebody else may be speaking in the next one
        $lists = [];          // the open lists, each with whether it, or one around it, was introduced
        foreach (preg_split('/(['.TextChecks::LIST_OPENS.TextChecks::LIST_CLOSES.'])|\n\s*\n/u', $page, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $block) {
            if ($block === TextChecks::LIST_OPENS) {
                $lists[] = $introduced || end($lists);
            } elseif ($block === TextChecks::LIST_CLOSES) {
                array_pop($lists);
            }
            if (trim($block) === '' || in_array($block, [TextChecks::LIST_OPENS, TextChecks::LIST_CLOSES], true)) {
                continue;
            }
            $here = '';
            foreach (self::sentences($block) as $whole) {
                if (TextChecks::normalised($whole) === TextChecks::normalised($sentence)) {
                    if ($introduced || end($lists) || ! self::isPlain($whole) || self::introduces($here) || self::quotes($before.$here) || self::quotes($here) || preg_match(self::SINGLE, $here) === 1) {
                        return false;
                    }
                    $found = true;
                }
                $here .= ' '.$whole;
            }
            $before .= $here;
            $introduced = preg_match('/[:：][^\p{L}\p{N}]*$/u', $block) === 1;
        }

        return $found;
    }

    /** What a sentence may not hold: a question, quotation marks, or dots for words left out. */
    private const NOT_PLAIN = '/[?¿؟？"“”„‟«»‹›❝❞…]|\.\./u';

    /** A single quotation mark that opens. */
    private const SINGLE = "/[‘‚‛]|(?<![\p{L}\p{N}])'/u";

    private static function isPlain(string $sentence): bool
    {
        return preg_match(self::NOT_PLAIN, $sentence) !== 1 && preg_match(self::SINGLE, $sentence) !== 1;
    }

    /** Whether this text holds a colon, behind which somebody else may be speaking. One between two figures is a time or a score. */
    private static function introduces(string $text): bool
    {
        return preg_match('/(?<!\d)[:：]|[:：](?!\d)/u', $text) === 1;
    }

    /** Whether a quotation is still open at the end of this text. An odd number of marks is one, whatever its reason. */
    private static function quotes(string $text): bool
    {
        return substr_count($text, '"') % 2 === 1 || preg_match_all('/[“”„‟«»]/u', $text) % 2 === 1 || substr_count($text, '❝') > substr_count($text, '❞');
    }

    /**
     * The mark of the text a person read: every word and fact of a package that the office shows and readers get, however
     * it is stored. The address of a new story is one of them; a change keeps the address it has. The revision an update is
     * made on may move on, and the picture has a mark of its own (pictureSeen()).
     *
     * @param  array<string, mixed>  $p
     */
    public static function seen(array $p): string
    {
        $text = fn (mixed $value) => trim((string) (is_scalar($value) ? $value : ''));
        $rows = fn (string $list, array $keys) => array_map(
            fn (mixed $row) => array_map(fn (string $key) => is_array($row) ? $text($row[$key] ?? '') : '', $keys), array_values((array) ($p[$list] ?? [])));
        $deal = array_filter(array_map($text, (array) ($p['deal'] ?? [])), fn (string $value) => $value !== '');

        return NewsroomPackage::hashPayload([
            'texts' => array_map(fn (string $key) => $text($p[$key] ?? ''), ['headline', 'summary', 'body', 'kind', 'section', 'format', 'transfer_status']),
            'places' => [array_values(array_map($text, (array) ($p['also_in'] ?? []))), PackageRules::places($p)],
            'deal' => $deal,
            'claims' => $rows('claims', ['id', 'text', 'attributed_to']),
            'main' => array_map(fn (mixed $claim) => is_array($claim) && filter_var($claim['consequential'] ?? false, FILTER_VALIDATE_BOOLEAN), array_values((array) ($p['claims'] ?? []))),
            'quotes' => $rows('quotes', ['text', 'source_id', 'speaker']),
            'cites' => array_map(fn (mixed $claim) => is_array($claim) ? array_values((array) ($claim['source_ids'] ?? [])) : [], array_values((array) ($p['claims'] ?? []))),
            'sources' => $rows('sources', ['id', 'url', 'outlet', 'type', 'title', 'published_at', 'excerpt']),
            'english' => array_map(fn (mixed $source) => is_array($source) && filter_var($source['english'] ?? true, FILTER_VALIDATE_BOOLEAN), array_values((array) ($p['sources'] ?? []))),
            // An update is a yes to its story, its kind and its note; the revision may move on.
            'change' => is_array($p['change'] ?? null) ? array_map(fn (string $key) => $text($p['change'][$key] ?? ''), ['story', 'type', 'note']) : [],
        ] + (is_array($p['change'] ?? null) ? [] : ['address' => $text($p['slug'] ?? '')]));
    }

    /** The mark of the picture a person saw with the text: which one it is in the library, and its words as readers get them. */
    public static function pictureSeen(Media $media): string
    {
        return NewsroomPackage::hashPayload(['media' => (int) $media->id, 'words' => array_map(fn (string $field) => trim((string) $media->getAttribute($field)), ['alt', 'caption', 'credit'])]);
    }

    /**
     * Whether the owner's last word on a story of the engine, pressed in the office, was "Publish" for exactly this text.
     * The site believes its own audit log and nobody else. A yes serves the key of the engine on whose page it was given
     * (NewsEngine::ofToken), one package, for a few days. Two engines count their stories on their own, so a no takes back
     * only a yes of its own engine. An entry without a name is from the time when there was only the live newsroom's engine.
     * The picture must be one that goes with this yes (showed()).
     *
     * @param  array<string, mixed>  $p
     */
    public static function ownerSaidYes(array $p, ?int $submittedBy, ?int $packageId): bool
    {
        $yes = self::yes($p, $submittedBy, $packageId);

        return $yes !== null && self::showed($yes, $p);
    }

    /**
     * Whether the picture of this package may go out with this yes. When the page showed one, it is that one with the same
     * words, or none. When it showed none, only the site's own cover of exactly this headline may come with a story of the
     * football engine: a photo has a caption, and a graphic or a cover of another headline has words, that he has not read.
     * The live newsroom's yes says nothing about a picture.
     *
     * @param  array<string, mixed>  $yes  what the log keeps of it
     * @param  array<string, mixed>  $p
     */
    private static function showed(array $yes, array $p): bool
    {
        $media = ($p['image_media_id'] ?? null) === null ? null : Media::query()->find((int) $p['image_media_id']);

        return match (true) {
            $media === null => true,
            isset($yes['picture']) => $yes['picture'] === self::pictureSeen($media),
            default => ($yes['engine'] ?? null) !== NewsEngine::FOOTBALL || DrawnCovers::isCoverOf($media, (string) ($p['headline'] ?? ''), 'football'),
        };
    }

    /**
     * What the log keeps of his yes to this text, when there is one that is still good.
     *
     * @param  array<string, mixed>  $p
     * @return array<string, mixed>|null
     */
    private static function yes(array $p, ?int $submittedBy, ?int $packageId): ?array
    {
        $engine = $submittedBy === null ? null : NewsEngine::ofToken(NewsroomToken::query()->find($submittedBy)?->name);
        if ($engine === null) {
            return null;
        }
        $seen = self::seen($p);
        $wishes = AuditLog::query()->where('event', 'news_engine.wish')->where(fn (Builder $q) => $engine->id === NewsEngine::NEWS
            ? $q->whereNull('context->engine')->orWhere('context->engine', $engine->id)
            : $q->where('context->engine', $engine->id));
        $yes = (clone $wishes)->where('context->seen', $seen)->where('created_at', '>=', now()->subDays(self::YES_DAYS))->orderByDesc('id')->first();
        $context = $yes?->getAttribute('context');
        if ($yes === null || ! is_array($context) || ($context['what'] ?? null) !== 'send'
            || (clone $wishes)->where('context->story', (string) ($context['story'] ?? ''))->where('id', '>', $yes->id)->exists()) {
            return null;
        }
        // One yes serves one publication, also of a package that was handed in before it.
        $unused = NewsroomPackage::query()->whereIn('status', [NewsroomPackage::PUBLISHED, NewsroomPackage::REVIEW])->where('id', '!=', $packageId ?? 0)
            ->where(fn (Builder $q) => $q->where('created_at', '>=', $yes->created_at)->orWhere('published_at', '>=', $yes->created_at))->select(['id', 'payload'])->lazyById(20)->doesntContain(fn (NewsroomPackage $other) => self::seen($other->payload) === $seen);

        return $unused ? $context : null;
    }

    /**
     * Why this story is about a transfer, in words for the engine; null when it is plainly about something else. Asked in
     * this order: the status, the format, the facts, the words of the headline and the summary, and last the turned round
     * question: a headline or a summary that does not say in words of football what happened (isFootball()), or an outlet that tells the end in its title.
     *
     * @param  array<string, mixed>  $p
     */
    private static function transfer(array $p): ?string
    {
        if (($p['section'] ?? null) !== TransferMirror::SECTION) {
            return null;
        }
        if (isset($p['transfer_status'])) {
            return 'its status';
        }
        if (in_array($p['format'] ?? null, self::FORMATS, true)) {
            return 'its format is "'.$p['format'].'"';
        }
        foreach (['to', 'from', 'fee', 'contract', 'medical', 'free_agent'] as $fact) {
            if (isset($p['deal'][$fact])) {
                return '"deal" has "'.$fact.'"';
            }
        }
        foreach ([...self::ours($p), ...self::beside($p)] as $text) {
            if (self::ends($text) !== [] || preg_match(self::TRANSFER, TextChecks::normalised($text)) === 1) {
                return 'the words “'.mb_strimwidth($text, 0, 160, '…').'”';
            }
        }
        foreach (['headline', 'summary'] as $field) {
            $football = false;
            foreach (self::sentences((string) ($p[$field] ?? '')) as $sentence) {
                if (self::isFootball($sentence)) {
                    $football = true;
                } elseif (count(self::sides($sentence)) > 1) {
                    return 'the words “'.mb_strimwidth($sentence, 0, 160, '…').'” name two and do not say in words of play what happened';
                }
            }
            if (! $football) {
                return 'the '.$field.' has no word that says it is about something else';
            }
        }
        if (($claim = self::toldByClaim($p)) !== null) {
            return 'claim '.$claim.' tells the end of one';
        }
        foreach ((array) ($p['sources'] ?? []) as $source) {
            if (self::ends((string) ($source['title'] ?? '')) !== []) {
                return 'the title of source '.$source['id'].' tells the end of one';
            }
        }

        return null;
    }

    /** The formats that are about a transfer whatever the story says. */
    private const FORMATS = [TransferMirror::RADAR, TransferMirror::SEALED, 'behind-the-deal'];

    /** Words of a transfer. A story in Transfer Mirror that holds one of them needs a status, so a word too many here costs a yes and no more. */
    private const TRANSFER = '~\b(?:transfers?|signings?|signatures?|signs(?! of\b)|joining|(?<!afcon )(?<!cup )(?<!title )(?<!hosting )bids?|loan(?:s|ed)?|medicals?(?! (?:team|staff|coordinator|care|records?))|contracts?|fees?|clauses?|buy(?:s|ing|out)?|bought|sell(?:s|ing)?|sold(?! out)|deals?|wants?|wanted|talks'
        .'|would like|interest(?:ed)? in|keen on|monitor(?:s|ing|ed)?|rumours?|rumoured|admire[sd]?|(?:eyes?|eyeing)(?! (?:\w+ ){0,3}(?:wins?|titles?|cup|trophy|final|place|spot|record|points)\b)|link(?:s|ed)?|swap(?:s|ped)?|switch(?:es|ed)?|hijack\w*|suitors?|unsettled|free agents?|here we go|snap(?:s|ped)? up|pen(?:s|ned)?|recruit(?:s|ed)?|acquir\w+|captur\w+|raids?|pursu\w+|mov(?:e|es|ed|ing) (?:to|for|from|away|on)|(?:his|her|the|a|s) move|exit|depart\w*'
        .'|arriv(?:e|es|ed|al|als)|unveil\w*|welcom\w+|parade[sd]?|land(?:s|ed)?|agree(?:s|d|ment)?|negotiat\w+|(?<!prison )(?<!jail )terms|option to|offers?|leav(?:e|es|ing)(?! (?:\w+ ){1,4}(?:bottom|top|behind)\b)|(?<!title )race|(?:los(?:e|es|ing)|lost|miss(?:es|ed|ing)?) out on|battle (?:to (?:sign|land)|for (?!(?:the|a|top|first|second|third|survival|points|promotion|\w+ (?:title|cup|place|spot))\b))|heads? (?:to|for) (?!(?:the|a|head|penalties|extra)\b)|new home|now (?:at|with)|saga|is over|(?:los(?:e|es|ing)|lost) (?!(?:at|again|heavily|narrowly|away|late|by|on|in|out|final|game|match|derby|lead|\d+)\b)(?:\w+ ){1,3}to|release[sd]?|window|officially|stay(?:s|ing)? (?:at|with|put)'
        .'|(?:new|their|its) (?:signing|man|striker|forward|winger|midfielder|defender|goalkeeper|keeper|player|recruit|arrival|boy|number \w+)(?! in charge)|is (?:now |officially )?an? (?:\w+ ){1,4}(?:player|man)'
        .'|secur(?:e|es|ed)(?! (?:\w+ ){0,4}(?:wins?|victory|draw|points?|places?|spots?|title|qualification|promotion|trophy|cup|berth|progress))'
        .'|beat(?:s|en)? (?:\w+ ){1,4}to (?!(?:win|reach|go|top|lift|claim|retain|seal|book|secure|qualify|stay|move|advance|end|the|a|set|keep|close|\d+)\b)\w+)\b~u';

    /** What happens in football that is no transfer: a word of it says what a sentence is about, whoever is named. */
    private const PLAY = '~\b(?:wins?|won|winning|victor(?:y|ies)|beat(?:s|en)?|draws?|drew|los(?:e|es|t|ing)(?! out\b)|defeat(?:s|ed)?|goals?|goalless|scor(?:e|es|ed|ing|er|ers|eline)|brace|hat trick|injur(?:y|ies|ed)|surgery|trains|trained|penalt(?:y|ies)|red cards?|points'
        .'|(?:match|game|final|derby|tie) (?:between|against)|held (?:at home )?(?:by|to)|nominated|named head coach|part(?:s|ed)? company with coach|sack(?:s|ed)?|top(?:s|ped)? the table|stuns?|stunned|shocks?(?! move)|thrash(?:es|ed)?|edge[sd]?|sinks?|sank|rall(?:y|ies|ied)|equalis\w+|last (?:16|32|eight|four)|boo(?:s|ed)|jeer(?:s|ed)|protests?|ban|bans|banned|suspen(?:ded|sion)|sanction(?:s|ed)?|fined|relegated|promoted|qualif(?:y|ies|ied)|remember(?:s|ed|ing)?|dies|died|death|awards?|voted|captains|compared|appeal|hearing|verdict|convict\w*|charges|\d \d(?! (?:million|m|bn)\b))\b~u';

    /** Other words of football. They say it only of a sentence that names one side at most: "add Dayo Testman to squad" has one too. */
    private const FOOTBALL = '~\b(?:match(?:es|day|days)?|games?|winners?|finals?|finalists?|semi|quarter|cup|afcon|league|titles?|troph(?:y|ies)|champions?|championship|qualif\w+|knockout|group stage|play offs?|fixtures?|kick offs?|stadiums?|pitch|derby|rivalry|fitness|squad|line ?up'
        .'|coach(?:es)?|managers?|training|friendly|tournament|referees?|officiating|records?|relegat\w+|promotion|history|histor(?:ic|ical)|anniversar\w+|legends?|born|honours?|prize|rankings?|best|greatest|youngest|debuts?|captain|national team|fans?|supporters|young|teenagers?|wonderkids?'
        .'|academy|under \d\d|comparison|round ?up|court|elect(?:ed|ion)|federation|replay)\b~u';

    /** Where the main thought of a sentence ends: what follows says when or why, not what. */
    private const AFTER = '~\b(?:and(?! \p{Lu})|as|while|who|whose|which|after|but|then|once|when|where|because|so|before|ahead of|following|during|until|since)\b~u';

    /** Words with a capital letter at the beginning of a sentence that are no name. */
    private const FIRST = '~^(?:The|An?|He|She|They|It|We|His|Her|Their|Its|This|That|These|There|How|Why|What|Who|When|Where|In|On|At|For|From|After|As|Both|Late|One|Two|Three|Four|Five|Six|Seven|Eight|Nine|Ten)\b~u';

    /** Whether the main thought of this sentence says in words of football that it is about something else than a move. */
    private static function isFootball(string $sentence): bool
    {
        $parts = array_values(array_filter(preg_split(self::AFTER, $sentence) ?: [], fn (string $part) => TextChecks::normalised($part) !== ''));
        $main = TextChecks::normalised($parts[0] ?? '');
        if (count($parts) > 1 && count(self::sides($parts[0])) < 2 && preg_match(self::PLAY, TextChecks::normalised($sentence)) === 1) {
            return true; // "Dayo Testman shines as Northgate Athletic win": the main thought names one side, so nobody moves in it
        }

        return preg_match(self::PLAY, $main) === 1 || (preg_match(self::FOOTBALL, $main) === 1 && count(self::sides($sentence)) < 2);
    }

    /**
     * The people, clubs and countries a sentence names, in small letters: words with capital letters that stand together are
     * one. From the one that begins the sentence the words of FOOTBALL are taken away ("Captain Dayo Testman" is one side).
     *
     * @return list<string>
     */
    private static function sides(string $sentence): array
    {
        $rest = (string) preg_replace([self::NOBODY, self::FIRST], '|', trim($sentence));
        preg_match_all('~\p{Lu}[\p{L}\p{M}\'’.-]*(?: \p{Lu}[\p{L}\p{M}\'’.-]*)*~u', $rest, $found, PREG_OFFSET_CAPTURE);
        $sides = array_map(fn (array $name) => $name[1] > 0 ? TextChecks::normalised($name[0]) : trim((string) preg_replace(self::FOOTBALL, '', TextChecks::normalised($name[0]))), $found[0]);

        return array_values(array_filter($sides, fn (string $side) => $side !== ''));
    }

    /** What else a sentence beside a proved deal may be about: how he plays there, and the facts that gate G4 finds in the sources. */
    private const BESIDE = '~\b(?:shirt|season|number|year contract|contract until|contract|fees?|(?:million|m) (?:euros|pounds|dollars|naira)|million)\b~u';

    /**
     * The closed list of words that show a move is not finished, or say who reports it. Each stands for itself: a word that also
     * fits a finished move ("talks", "interest", "medical" alone) is here only in the company that makes it unfinished.
     */
    private const OPEN = '~\b(?:(?:could|might|would)(?! not\b)|may(?! (?:not|\d+)\b)|wants?|wanted|wanting|hopes?|hoping|hopeful|plan(?:s|ning)?|consider(?:s|ing)?|interested|(?<!end )(?<!ends )(?<!ended )(?<!no )(?<!lose )(?<!loses )(?<!lost )(?<!drop )(?<!drops )(?<!dropped )interest'
        .'|eyes?|eyeing|target(?:s|ing|ed)?|monitor(?:s|ing|ed)?|track(?:s|ing|ed)?|scout(?:s|ing|ed)?|keen|admires?|seek(?:s|ing)?|push(?:es|ing)? for|pursu(?:e|es|ing)|chas(?:e|es|ing)|close to(?! the\b)|clos(?:e|es|ing) in on|near(?:s|ing)?|set (?:to|for)|poised to|ready to|prepar(?:e|es|ing)'
        .'|(?:in|open|opens|opened|opening|hold|holds|holding|begin|begins|start|starts|resume|resumes|continue|continues) (?:\w+ )?talks|talks (?:\w+ ){0,6}(?:continue|ongoing|under way|underway|begin|planned)|negotiat(?:e|es|ing)|in negotiations|(?<!win )(?<!wins )(?<!won )bids? (?:for|to)'
        .'|(?:mak(?:e|es|ing)|made|prepar(?:e|es|ing)|submit(?:s|ted)?|reject(?:s|ed)?|turn(?:s|ed)? down) (?:\w+ ){0,4}(?:bids?|offers?)|approach(?:es|ed)?|enquir\w+|inquir\w+|linked|reports? (?:say|says|claim|claims|suggest|suggests)|reported(?:ly)?|according to|sources? (?:say|says|said)|(?:is|are) said to'
        .'|rumoured|expected|likely|possible|possibly|potential|(?:agree|agrees|agreed) (?:\w+ ){0,3}(?:terms|fee|in principle)|reach(?:es|ed)? (?:an )?agreement|agreement in principle|(?:has|have|having|undergo|undergoes|undergoing|faces?|due|for|before) (?:\w+ ){0,2}medical'
        .'|not for sale|no deal yet|in doubt|listen(?:s|ing)? to offers|at an early stage|den(?:y|ies) (?:reports?|rumours?|claims?|talks|contact)|(?:have|has) asked about|leads? (?:the )?race to sign|joins? (?:the )?race for)\b~u';

    /** Where a new thought begins inside a sentence. "And" before a capital letter joins two names. */
    private const CLAUSE = '~\b(?:and(?! \p{Lu})|as|while|who|whose|which|after|but|then|once|when|where|because|so)\b|[;:](?!\d)~u';

    /** Words that stand for the player. */
    private const HIM = '~\b(?:he|she|the (?:striker|winger|midfielder|defender|goalkeeper|forward|player))\b~u';

    /**
     * Whether this sentence shows by itself that the move is not finished: a word of OPEN in every part of it that names the
     * player or stands for him (HIM), and in every part when none has his name. So neither "wanted Dayo Testman; he is now theirs"
     * nor "the paperwork is finished and he could play on Sunday" is open.
     *
     * @param  array<string, mixed>  $deal
     */
    private static function isOpen(string $sentence, array $deal): bool
    {
        $parts = array_values(array_filter(preg_split(self::CLAUSE, $sentence) ?: [], fn (string $part) => TextChecks::normalised($part) !== ''));
        $open = array_filter($parts, fn (string $part) => preg_match(self::OPEN, TextChecks::normalised($part)) === 1);
        $named = array_filter($parts, fn (string $part) => self::namesPlayer($part, $deal));
        // HIM only adds parts to the named ones: where no part has his name, every part is asked.
        $asked = $named === [] ? $parts : $named + array_filter($parts, fn (string $part) => preg_match(self::HIM, TextChecks::normalised($part)) === 1);
        foreach ($asked as $n => $part) {
            if (! isset($open[$n]) && ! self::isAside($part, $deal)) {
                return false;
            }
        }

        return $open !== [];
    }

    /**
     * Whether this sentence of a story about a transfer is plainly about something else than the move: words of football, no
     * word of a transfer, and not the player and one of the clubs together. When "deal" does not name both, it names one side
     * at most. Beside a proved deal it may also be about its facts and his shirt, and it names nobody but the names of the deal.
     *
     * @param  array<string, mixed>  $deal
     */
    private static function isAside(string $sentence, array $deal, bool $proved = false): bool
    {
        $club = trim(implode(' ', array_filter([$deal['to'] ?? null, $deal['from'] ?? null], is_string(...))));
        $together = isset($deal['player']) && $club !== ''
            ? self::namesPlayer($sentence, $deal) && preg_match('~\b(?:'.implode('|', array_map(fn (string $word) => preg_quote($word, '~'), explode(' ', $club))).')\b~u', $sentence) === 1
            : count(self::sides($sentence)) > 1;
        if ($together || self::ends($sentence) !== [] || ($proved && self::namesAnother($sentence, $deal))) {
            return false;
        }
        $words = TextChecks::normalised($sentence);
        $rest = $proved ? (string) preg_replace(self::BESIDE, '|', $words) : $words;

        return ($rest !== $words || self::isFootball($sentence)) && preg_match(self::TRANSFER, $rest) !== 1;
    }

    /** Capital letters that are no side of a move: competitions, national teams one by one (a club may be called Stars too), the bodies of football, days and months, and a place at the end. */
    private const NOBODY = '~\b(?:\p{Lu}[\p{L}\'’-]* )*(?:Cup|League|Liga|Ligue|Championship)(?: of \p{Lu}\p{L}+)?\b|\b(?:Super (?:Eagles|Falcons)|Flying Eagles|Golden Eaglets|Carthage Eagles|(?:Black|Harambee|Taifa|Leone|Lone) Stars?|Black (?:Queens|Satellites|Starlets)|Bafana Bafana|Banyana Banyana|(?:Indomitable|Atlas|Teranga) Lions|Desert Foxes)\b|\bThe (?=\p{Lu})|\b(?:FIFA|CAF|UEFA|NFF|NPFL|NWFL|EPL|FA|VAR|AFCON|African?|European?|Nigerian?|Ghana(?:ian)?|World|Christmas|Easter'
        .'|January|February|March|April|May|June|July|August|September|October|November|December|(?:Mon|Tues|Wednes|Thurs|Fri|Satur|Sun)day)\b|(?<!bring )(?<!brings )(?<!brought )(?<!bringing )\bin (?:the )?\p{Lu}[\p{L}-]+(?=$|[,.:])~u';

    /**
     * Whether this text names somebody or some club that is not in the deal: two words side by side with capital letters.
     *
     * @param  array<string, mixed>  $deal
     */
    private static function namesAnother(string $text, array $deal): bool
    {
        $names = array_filter([$deal['player'] ?? null, $deal['to'] ?? null, $deal['from'] ?? null], is_string(...));
        $rest = (string) preg_replace(self::NOBODY, '|', str_replace($names, '|', $text));

        return preg_match('~\p{Lu}[\p{L}\'’-]+ \p{Lu}[\p{L}\'’-]+~u', $rest) === 1;
    }

    /** Whether a text holds the last word of the player's name. @param  array<string, mixed>  $deal */
    private static function namesPlayer(string $text, array $deal): bool
    {
        $words = explode(' ', TextChecks::normalised((string) ($deal['player'] ?? '')));
        $last = (string) end($words);

        return $last !== '' && in_array($last, explode(' ', TextChecks::normalised($text)), true);
    }

    /**
     * The first claim that tells the end of this transfer in the desk's own voice, whatever the headline says: it tells an end,
     * has no "attributed_to", and names two of those that "deal" (player, to, from) and the headline name. So an older
     * transfer of a scorer beside a match report is not asked about, as long as the headline does not name both.
     *
     * @param  array<string, mixed>  $p
     */
    private static function toldByClaim(array $p): ?string
    {
        $known = [];
        foreach ([...array_map(TextChecks::normalised(...), array_values(array_filter([$p['deal']['player'] ?? null, $p['deal']['to'] ?? null, $p['deal']['from'] ?? null], is_string(...)))), ...self::sides((string) ($p['headline'] ?? ''))] as $side) {
            $words = array_values(array_filter(explode(' ', $side), fn (string $word) => mb_strlen($word) > 2));
            if ($words !== [] && array_filter($known, fn (array $other) => array_intersect($words, $other) !== []) === []) {
                $known[] = $words;
            }
        }
        foreach ((array) ($p['claims'] ?? []) as $claim) {
            $text = (string) ($claim['text'] ?? '');
            $words = explode(' ', TextChecks::normalised($text));
            if (blank($claim['attributed_to'] ?? null) && self::ends($text) !== [] && count(array_filter($known, fn (array $side) => array_intersect($side, $words) !== [])) > 1) {
                return (string) ($claim['id'] ?? '?');
            }
        }

        return null;
    }

    /** The headline and the sentences of the summary. @param  array<string, mixed>  $p @return list<string> */
    private static function ours(array $p): array
    {
        return [...self::sentences((string) ($p['headline'] ?? '')), ...self::sentences((string) ($p['summary'] ?? ''))];
    }

    /** What readers see beside them: the note of a change and the facts of the deal. @param  array<string, mixed>  $p @return list<string> */
    private static function beside(array $p): array
    {
        return array_values(array_filter([$p['change']['note'] ?? null, ...array_values((array) ($p['deal'] ?? []))], is_string(...)));
    }

    /**
     * The words with the picture tell an end only when the story tells the same one, about the same people. Asked too when a
     * story on the site gets another picture (EditorialGates::coverReport).
     *
     * @param  array<string, mixed>  $p
     * @return list<string>
     */
    public static function pictureProblems(array $p): array
    {
        $reasons = [];
        $proved = in_array($p['transfer_status'] ?? null, TransferMirror::FINISHED, true) ? self::told($p) : [];
        foreach (($p['section'] ?? null) === TransferMirror::SECTION ? ['caption' => 'caption', 'alt' => 'alt text'] : [] as $field => $label) {
            $text = (string) ($p['cover'][$field] ?? '');
            $told = self::ends($text);
            if ($told !== [] && (array_diff($told, $proved) !== [] || self::namesAnother($text, (array) ($p['deal'] ?? [])))) {
                $reasons[] = 'the '.$label.' of the picture tells the end of a transfer that the story does not prove (“'.mb_strimwidth($text, 0, 160, '…').'”): say who the photo shows and when it was taken; the owner\'s yes does not cover the picture';
            }
        }

        return $reasons;
    }

    /**
     * An uncertain word directly before a verb, in the form it takes there ("could join", "want to sign", "might be unveiled").
     * It excuses this one verb and nothing else. "Race to sign", "deal to sign" and "can confirm" are not uncertain.
     */
    private const UNCERTAIN = '~\b(?:leads? (?:the )?race to sign|joins? (?:the )?race for|(?:could|may|might|would|(?:wants?|wanted|hopes?|hoping|close|set|linked|expected|likely|unlikely|keen|trying|tr(?:y|ies)|plans?|in talks|bid) to)'
        .' (?:sign|join|seal|complete|leave|confirm|announce|unveil|collapse|fall|break|pull|end|call|buy|snap up|pen|fail|be (?:signed|sealed|completed|confirmed|announced|unveiled|called|broken|bought|loaned|snapped up)))\b~u';

    /** The clear ones among the words of a transfer: a story without a status that holds one shows "Report" (speaksOfOne). */
    private const SPEAKS = '~\b(?:transfers?|signings?|joining|wants?|wanted|bids?|talks|linked|loan|medical|contract|mov(?:e|es|ed|ing) (?:to|for|from))\b~u';

    /** Words in small letters without punctuation. A few in each language of the sentences above; an unsure one waits for the owner. */
    private const TELLS_COLLAPSED = '~\b(?:will not (?:be )?(?:join|joining|sign|signing|move|moving)|won t (?:join|sign|move)|collaps(?:e|es|ed)|(?:falls?|fell|fallen) through|call(?:s|ed)? off|(?:breaks?|broke|broken) down|pull(?:s|ed)? out'
        .'|end(?:s|ed)? (?:\w+ ){0,3}(?:talks|negotiations)|(?:talks|negotiations|move|transfer|switch|deal) (?:\w+ ){0,6}(?:is|are|has|have) (?:now )?(?:off|over|dead|ended)|not (?:be )?joining|fail(?:s|ed)? (?:\w+ ){0,2}medical|échoue|échoué|capoté?|geplatzt|platzt|scheitert|gescheitert|fracasa|fracasó|fracasado|fracassa|fracassou|salta|saltato|sfumat[oa])\b~u';

    private const TELLS_COMPLETED = '~\b(?:(?:deals? (?:is |are )?)?(?:sealed|seals?)|done deals?|deals? (?:is |are )?done|signs?(?! (?:of|that)\b)|signed|joins?|joined|unveil(?:s|ed)?|complet(?:e|es|ed) (?:\w+ ){0,6}?(?:move|transfer|switch|signing|deal)'
        .'|(?:confirm|announce)(?:s|ed|d)? (?:\w+ ){0,6}?(?:signing|transfer|move|arrival|deal)|(?:leaves?|left) (?:\w+ ){1,5}?for'
        .'|buys?|bought|snap(?:s|ped)? up|pen(?:s|ned)? (?:\w+ ){0,4}(?:contract|deal|terms)|loaned (?:out )?to'
        .'|recrute|recruté|engagé|signe|signé|rejoint|verpflichtet|unterschreibt|unterschrieben|wechselt|ficha|fichado|firma|firmó|firmado|contrata|contratou|assina|assinou|acquista|acquistato|ingaggia|ingaggiato|firmato)\b~u';

    /**
     * Which ends of the transfer this story tells: "completed", "collapsed", both or none. The status and the format say it,
     * and in Transfer Mirror so do the words of the headline, the summary, the note and the facts, whatever the fields say.
     *
     * @param  array<string, mixed>  $p
     * @return list<string>
     */
    private static function told(array $p): array
    {
        $status = $p['transfer_status'] ?? null;
        $completed = in_array(TransferMirror::SEALED, [$status, $p['format'] ?? null], true);
        $collapsed = $status === 'deal-collapsed';
        $found = [];
        if (($p['section'] ?? null) === TransferMirror::SECTION) {
            foreach ([(string) ($p['headline'] ?? ''), (string) ($p['summary'] ?? ''), ...self::ours($p), ...self::beside($p)] as $text) {
                array_push($found, ...self::ends($text));
            }
        }

        return [...($completed || in_array('completed', $found, true) ? ['completed'] : []), ...($collapsed || in_array('collapsed', $found, true) ? ['collapsed'] : [])];
    }

    /** @return list<string> the ends that the words of this text tell */
    private static function ends(string $text): array
    {
        $words = (string) preg_replace(self::UNCERTAIN, '|', TextChecks::normalised($text));
        $rest = (string) preg_replace(self::TELLS_COLLAPSED, '|', $words);

        return [...(preg_match(self::TELLS_COMPLETED, $rest) === 1 ? ['completed'] : []), ...($rest !== $words ? ['collapsed'] : [])];
    }

    /** Whether this text speaks of a transfer at all, certain or not: without a status, such a story shows "Report". */
    public static function speaksOfOne(string $text): bool
    {
        $words = TextChecks::normalised($text);

        return preg_match(self::SPEAKS, $words) === 1 || preg_match(self::TELLS_COMPLETED, $words) === 1 || preg_match(self::TELLS_COLLAPSED, $words) === 1;
    }

    /** Words that no name holds here, besides every word of the sentences above. A real name with one of them waits for the owner. */
    private const NO_NAME = ['the', 'an', 'and', 'or', 'but', 'not', 'no', 'nobody', 'none', 'never', 'neither', 'nor', 'without', 'with', 'at', 'by', 'as', 'if', 'who', 'that', 'this', 'is', 'are', 'was', 'were', 'be', 'been',
        'could', 'would', 'should', 'may', 'might', 'must', 'can', 'yet', 'almost', 'nearly', 'trial', 'trials', 'trialist', 'training', 'medical', 'target', 'interest', 'rumour', 'rumours', 'report', 'reports', 'reportedly',
        'fake', 'hoax', 'fan', 'fans', 'former', 'ex', 'agent', 'deal', 'bid', 'offer', 'under', 'over', 'after', 'before', 'until', 'about', 'says', 'said'];

    /**
     * The names of the deal, the longest first, each with its mark; null when one is missing or is no plain name, because
     * the names come from the package and stand in the sentences above.
     *
     * @param  array<string, mixed>  $p
     * @return array<string, string>|null
     */
    private static function names(array $p): ?array
    {
        $deal = (array) ($p['deal'] ?? []);
        $names = [];
        foreach (['@player' => 'player', '@to' => 'to', '@from' => 'from'] as $mark => $key) {
            if ($key === 'from' && ! isset($deal['from']) && ($deal['free_agent'] ?? null) === true) {
                continue;
            }
            $name = $deal[$key] ?? null;
            if (! is_string($name) || ! self::isName($name, $key !== 'player') || self::plain($name) === '') {
                return null;
            }
            $names[$mark] = self::plain($name);
        }
        if (count(array_unique($names)) !== count($names)) {
            return null;
        }
        uasort($names, fn (string $a, string $b) => strlen($b) <=> strlen($a));

        return array_flip($names);
    }

    /**
     * One to five words that start with a capital letter (or a figure, for a club), none of them a word that says something.
     * A player has two or more: one word ("Silva") may be somebody else, so it waits for the owner.
     */
    private static function isName(string $name, bool $club): bool
    {
        static $words = null;
        $words ??= array_flip([...self::NO_NAME, ...(preg_match_all('/\p{L}{2,}/u', (string) preg_replace('/@\w+|\\\\[a-z]/i', ' ', implode(' ', [...array_merge(...array_values(self::HEADLINES)), ...self::SEALED, ...self::COLLAPSED, self::CONFIRMED, self::more()])), $m) > 0 ? $m[0] : [])]);
        $first = $club ? '[\p{Lu}\p{N}]' : '\p{Lu}';
        $rest = $club ? "[\p{L}\p{M}\p{N}.'’-]*" : "[\p{L}\p{M}.'’-]*";
        if (preg_match('/^'.$first.$rest.'(?: '.$first.$rest.'){'.($club ? 0 : 1).',4}$/Du', trim($name)) !== 1) {
            return false;
        }

        return array_filter(preg_split("/[ .'’-]+/u", mb_strtolower($name)) ?: [], fn (string $word) => isset($words[$word])) === [];
    }

    /** Small letters, no punctuation, and no "FC", which pages write or leave out. */
    private static function plain(string $text): string
    {
        return trim((string) preg_replace(['/(?<![\p{L}\p{N}])(?:fc|afc|cf|sc)(?![\p{L}\p{N}])/u', '/ {2,}/'], ['', ' '], TextChecks::normalised($text)));
    }

    /** @param  array<string, string>  $names */
    private static function marked(string $text, array $names): string
    {
        $words = self::plain($text);
        foreach ($names as $name => $mark) {
            $words = (string) preg_replace('/(?<![\p{L}\p{N}@])'.preg_quote((string) $name, '/').'(?![\p{L}\p{N}])/u', $mark, $words);
        }

        return $words;
    }

    /** @return list<string> */
    private static function sentences(string $text): array
    {
        return preg_split('/(?<=[.!?])\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * The one sentence by which a source proves it, or null. The gate and the check of the page (standsPlainly) both ask here,
     * so they speak of the same sentence.
     *
     * @param  array<string, mixed>  $source
     * @param  array<string, string>  $names
     */
    private static function proof(array $source, array $names, string $told): ?string
    {
        $official = self::isOfficial($source, $names);
        if ($official === null) {
            return null;
        }
        $outlet = ! $official;
        $shapes = implode('|', $told === 'completed' ? self::SEALED : self::COLLAPSED);
        $pattern = self::pattern($outlet ? ($told === 'completed' ? self::ANNOUNCED.'|' : '').'(?:'.$shapes.')'.self::CONFIRMED : $shapes);
        $before = '';
        foreach (self::sentences((string) $source['excerpt']) as $sentence) {
            if (self::introduces($before)) {
                return null;
            }
            $before .= ' '.$sentence;
            if (self::isPlain($sentence) && preg_match($pattern, self::marked($sentence, $names)) === 1) {
                return $sentence;
            }
        }

        return null;
    }

    private const MONTH = '(?:january|february|march|april|may|june|july|august|september|october|november|december)';

    private const DATE = '(?:today|on (?:monday|tuesday|wednesday|thursday|friday|saturday|sunday)|on \d{1,2} '.self::MONTH.'|on '.self::MONTH.' \d{1,2})';

    /** What may follow in an English sentence: a fee, a loan, the length of the contract, a date. */
    private static function more(): string
    {
        $until = 'until (?:the end of the season|(?:'.self::MONTH.' )?20\d\d)';

        return '(?: (?:for (?:an undisclosed fee|(?:a fee of )?(?:\d+(?: \d+)? ?(?:million|m|bn)|\d{1,3}(?: \d{3})+)(?: (?:euros|pounds|dollars|naira))?)|on (?:loan|a free transfer|a permanent (?:deal|transfer))'
            .'|on a (?:one|two|three|four|five|six|\d) year (?:deal|contract)|on a (?:deal|contract) '.$until.'|'.$until.'|'.self::DATE.'))*';
    }

    /**
     * True for a website on the server's list that is one of the two clubs', a league's or a federation's; null for a listed
     * club that is not in the deal, which is no outlet either; false for every other website.
     *
     * @param  array<string, mixed>  $source
     * @param  array<string, string>  $names
     */
    private static function isOfficial(array $source, array $names): ?bool
    {
        $domain = strtolower((string) RegistrableDomain::ofUrl($source['url']));
        if (isset(config('football.bodies', [])[$domain])) {
            return true;
        }
        $club = config('football.clubs', [])[$domain] ?? null;
        if ($club === null) {
            return in_array($source['type'] ?? 'media', ['media', 'official'], true) ? false : null;
        }

        return array_filter((array) $club, fn (string $name) => in_array($names[self::plain($name)] ?? '', ['@to', '@from'], true)) !== [] ? true : null;
    }

    /**
     * Whether two of these reports stand on their own: both websites are on the server's list with different owners, neither
     * names the other as where it has it from, and they are not the same words. A website whose owner we do not know proves nothing.
     *
     * @param  list<array<string, mixed>>  $reports
     */
    private static function independent(array $reports): bool
    {
        $owner = function (array $source): ?string {
            $domain = strtolower((string) RegistrableDomain::ofUrl($source['url']));
            foreach ((array) config('football.owners', []) as $name => $domains) {
                if (in_array($domain, (array) $domains, true)) {
                    return (string) $name;
                }
            }

            return null;
        };
        $runs = function (string $text): array {
            $words = explode(' ', TextChecks::normalised($text));

            return array_map(fn (int $i) => implode(' ', array_slice($words, $i, 7)), count($words) >= 7 ? range(0, count($words) - 7) : []);
        };
        $reports = array_values(array_filter($reports, fn (array $source) => $owner($source) !== null));
        foreach ($reports as $n => $a) {
            foreach (array_slice($reports, $n + 1) as $b) {
                $shared = count(array_intersect($runs($a['excerpt']), $runs($b['excerpt'])));
                if ($owner($a) !== $owner($b) && ! TextChecks::containsWords($a['excerpt'], $b['outlet']) && ! TextChecks::containsWords($b['excerpt'], $a['outlet'])
                    && $shared <= 0.3 * max(1, min(count($runs($a['excerpt'])), count($runs($b['excerpt']))))) {
                    return true;
                }
            }
        }

        return false;
    }
}
