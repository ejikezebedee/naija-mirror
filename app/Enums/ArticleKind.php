<?php

namespace App\Enums;

/**
 * Content types are labelled on every page so readers can distinguish reported
 * fact, interpretation and opinion.
 */
enum ArticleKind: string
{
    case News = 'news';
    case Analysis = 'analysis';
    case Opinion = 'opinion';
    case Explainer = 'explainer';
    case FactCheck = 'fact-check';
    case Live = 'live';
    case Sponsored = 'sponsored';
    case Podcast = 'podcast';

    public function label(): string
    {
        return match ($this) {
            self::News => 'News',
            self::Analysis => 'Analysis',
            self::Opinion => 'Opinion',
            self::Explainer => 'Explainer',
            self::FactCheck => 'Fact check',
            self::Live => 'Live',
            self::Sponsored => 'Sponsored',
            self::Podcast => 'Podcast episode',
        };
    }

    public function readerNote(): string
    {
        return match ($this) {
            self::News => 'News: reporting of verified facts and attributed statements.',
            self::Analysis => 'Analysis: interpretation by our journalists, grounded in the reporting and sources cited.',
            self::Opinion => 'Opinion: the views of the author, not those of The Naija Mirror.',
            self::Explainer => 'Explainer: background and context on a subject in the news.',
            self::FactCheck => 'Fact check: an assessment of a specific public claim against the available evidence.',
            self::Live => 'Live coverage: timestamped updates on a developing story. Details may change as events unfold.',
            self::Sponsored => 'Sponsored: paid content published for a sponsor. It is not independent journalism by The Naija Mirror and is kept separate from our editorial decisions.',
            self::Podcast => 'Podcast: an audio episode from The Naija Mirror. The show notes summarise what is discussed; guests speak for themselves.',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $kind) => $kind->value, self::cases());
    }
}
