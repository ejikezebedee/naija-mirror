<?php

namespace App\Support;

use App\Models\Article;
use App\Models\Category;
use App\Models\Setting;
use App\Services\ContentCache;
use App\Services\Newsroom\TransferProof;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Transfer Mirror, the football pages at /football: the one place that knows its formats, the states of a transfer, the
 * facts of a deal, its switch, and whether anything is there to read. What a story may say about itself is decided by
 * problems(), for the automated newsroom's package and again in ArticleWorkflow for every other way a story is written.
 */
final class TransferMirror
{
    public const NAME = 'Transfer Mirror';

    public const SECTION = 'transfer-mirror';

    public const PARENT = 'sports';

    public const SWITCH = 'features.football';

    public const INTRODUCTION = 'Who is moving, who is staying and what it costs: football from every continent, with African players at the centre.';

    public const RADAR = 'transfer-radar';

    public const SEALED = 'deal-sealed';

    /** format => [name, what the page holds], in the order of the front page. The addresses are /football/<format>. */
    public const FORMATS = [
        'breaking-news' => ['Breaking News', 'What has just happened in football, checked before it is published.'],
        'deal-sealed' => ['Deal Sealed', 'Transfers that a club, a league or a federation has officially confirmed.'],
        'transfer-radar' => ['Transfer Radar', 'Reports about moves that may happen. None of them is a confirmed deal.'],
        'african-spotlight' => ['African Spotlight', 'African players, coaches and teams, at home and abroad.'],
        'wonderkids' => ['Wonderkids', 'Young players whose football is already worth watching.'],
        'matchday' => ['Matchday', 'Results, and what they change.'],
        'behind-the-deal' => ['Behind the Deal', 'Fees, contracts and clauses, explained.'],
        'football-history' => ['Football History', 'The matches, moves and people that made the game.'],
        'player-comparison' => ['Player Comparison', 'Two players side by side, on the same measures.'],
        'daily-roundup' => ['Daily Roundup', 'The football day in one read.'],
    ];

    /** transfer status => [word, what it means]. Each also has a shape (partials/transfer-shape) and a colour. */
    public const STATUSES = [
        self::REPORT => ['Report', 'A report about a move that may happen, not a confirmed deal.'],
        'interest' => ['Interest', 'A credible report says that a club is interested.'],
        'negotiations' => ['Negotiations', 'Talks are reported to be under way.'],
        'agreement' => ['Agreement', 'An agreement has been reliably reported.'],
        'medical' => ['Medical', 'A medical has been reliably reported.'],
        'deal-sealed' => ['Deal sealed', 'The completed transfer is officially confirmed.'],
        'deal-collapsed' => ['Deal collapsed', 'It is reliably confirmed that the talks ended.'],
    ];

    /** The status of a report that says no more than that; its sign also stands on a report without a status. */
    public const REPORT = 'report';

    /** Every sign a headline can carry (sign()), in the order of the key. */
    public const SIGNS = self::STATUSES;

    /** The signs of a transfer that has come to its end. Every other one may still change, so its headline never stands without its sign. */
    public const FINISHED = [self::SEALED, 'deal-collapsed'];

    /** fact of a deal => [label, most characters; null is a whole number] */
    public const DEAL = [
        'player' => ['Player', 120], 'from' => ['From', 120], 'to' => ['To', 120], 'fee' => ['Fee', 120], 'contract' => ['Contract', 160],
        'shirt_number' => ['Shirt number', null], 'nationality' => ['Nationality', 80], 'age' => ['Age', null], 'medical' => ['Medical', 160],
    ];

    /** The three columns of a story, as the workflow and the content hash name them. */
    public const FIELDS = ['football_format', 'transfer_status', 'transfer_deal'];

    private static bool $ready = false;

    /** The sign of a story: its status, or what its format alone says; null when it tells of no transfer. */
    public static function sign(?string $format, ?string $status): ?string
    {
        return isset(self::STATUSES[$status ?? '']) ? $status : match ($format) {
            self::RADAR => self::REPORT,
            self::SEALED => self::SEALED,
            default => null,
        };
    }

    /** Whether a story speaks of a transfer: its facts name a club he goes to or leaves, or its words do. @param  array<string, string|int>  $deal */
    public static function speaksOfTransfer(string $text, array $deal): bool
    {
        return isset($deal['to']) || isset($deal['from']) || TransferProof::speaksOfOne($text);
    }

    /** A release starts the new image before it migrates, so the columns are asked for first. */
    public static function ready(): bool
    {
        return self::$ready = self::$ready || Schema::hasColumns('articles', self::FIELDS);
    }

    /** The section's switch in Publisher settings; on unless it was switched off. */
    public static function enabled(): bool
    {
        return rescue(fn () => (bool) Setting::get(self::SWITCH, true) && self::ready(), false);
    }

    public static function covers(?Category $category): bool
    {
        return $category !== null && $category->slug === self::SECTION && $category->parent_id !== null;
    }

    /** Whether menus and other pages lead here: only when it is on and there is a story to read. */
    public static function open(): bool
    {
        return self::enabled() && self::formats() !== null;
    }

    /**
     * The formats that have a story to read, in their order; null when the section has no story at all.
     *
     * @return list<string>|null
     */
    public static function formats(): ?array
    {
        $kept = app(ContentCache::class)->remember('football-formats', function (): array {
            $found = self::stories()->toBase()->distinct()->pluck('football_format')->all();

            return ['any' => $found !== [], 'formats' => array_values(array_intersect(array_keys(self::FORMATS), $found))];
        });

        return $kept['any'] ? $kept['formats'] : null;
    }

    /** @return Builder<Article> the section's public stories, in no order yet */
    public static function stories(): Builder
    {
        return Article::query()->visible()->whereIn('category_id', self::sectionIds());
    }

    /**
     * Switched off, the section's stories leave the lists other pages make. Their own addresses keep working.
     *
     * @param  Builder<Article>  $query
     * @return Builder<Article>
     */
    public static function hideWhenOff(Builder $query): Builder
    {
        return (bool) Setting::get(self::SWITCH, true) ? $query : $query->whereNotIn('articles.category_id', self::sectionIds());
    }

    /** @return Builder<Category> */
    private static function sectionIds(): Builder
    {
        return Category::query()->select('id')->where('slug', self::SECTION);
    }

    /**
     * What is wrong with the football fields of a story, in plain words; empty when all is well.
     *
     * @param  array<string, mixed>|null  $deal
     * @return array<string, string> field of the package => reason
     */
    public static function problems(?string $section, ?string $format, ?string $status, ?array $deal): array
    {
        $known = fn (array $list) => implode(', ', array_keys($list));

        return array_filter([
            'format' => match (true) {
                $format === null => null,
                $section !== self::SECTION => 'only stories in the section "'.self::SECTION.'" have a format: leave it out, or file the story there',
                ! isset(self::FORMATS[$format]) => 'the format is not known; it is one of: '.$known(self::FORMATS),
                $format === self::SEALED && $status !== null && $status !== self::SEALED => 'the format "deal-sealed" is only for a transfer that is officially confirmed, and this story says "'.$status.'"',
                $format === self::RADAR && $status === self::SEALED => 'the format "transfer-radar" holds reports only: a confirmed transfer does not belong there',
                default => null,
            },
            'transfer_status' => match (true) {
                $status === null => null,
                $format === null => 'a transfer status needs a format',
                ! isset(self::STATUSES[$status]) => 'the transfer status is not known; it is one of: '.$known(self::STATUSES),
                default => null,
            },
            'deal' => $deal === null || $deal === [] ? null : ($format === null ? 'the facts of a deal need a format' : self::dealProblem($deal)),
        ]);
    }

    /** @param  array<string, mixed>  $deal */
    private static function dealProblem(array $deal): ?string
    {
        if (isset($deal['free_agent'])) {
            if ($deal['free_agent'] !== true || isset($deal['from'])) {
                return 'free_agent is true or left out, and never together with "from"';
            }
            unset($deal['free_agent']);
        }
        foreach ($deal as $field => $value) {
            if (! isset(self::DEAL[$field])) {
                return 'the fact "'.mb_substr((string) $field, 0, 40).'" is not known; a deal has only: '.implode(', ', array_keys(self::DEAL)).', free_agent';
            }
            $most = self::DEAL[$field][1];
            if ($most === null ? ! is_int($value) || $value < 1 || $value > 99 : ! is_string($value) || trim($value) === '' || mb_strlen($value) > $most) {
                return $field.' must be '.($most === null ? 'a whole number from 1 to 99' : 'a text of 1 to '.$most.' characters');
            }
        }

        return null;
    }

    /** The facts of a package that readers see. "free_agent" is only a word to the gate (TransferProof). @return array<string, mixed> */
    public static function facts(mixed $deal): array
    {
        return array_intersect_key((array) $deal, self::DEAL);
    }

    /** The deal as it is stored: always the same letters for the same facts, so the content hash can cover it. @param  array<string, mixed>|null  $deal */
    public static function encode(?array $deal): ?string
    {
        $kept = [];
        foreach (array_keys(self::DEAL) as $field) {
            if (isset($deal[$field])) {
                $kept[$field] = is_string($deal[$field]) ? trim($deal[$field]) : $deal[$field];
            }
        }

        return $kept === [] ? null : json_encode($kept, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string, string|int> */
    public static function decode(?string $deal): array
    {
        $found = $deal === null || $deal === '' ? null : json_decode($deal, true);

        return is_array($found) ? array_intersect_key(array_filter($found, fn ($v) => is_string($v) || is_int($v)), self::DEAL) : [];
    }
}
