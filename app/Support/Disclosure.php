<?php

namespace App\Support;

use App\Enums\ArticleKind;
use App\Models\Article;

/**
 * The one reader label of a story (audit brief 2026-12-13, P0 item 2), worked out from the stored record each time it
 * is shown, so nothing about a past story is rewritten. At most one notice per story:
 *
 *   paid      sponsored content (the sponsor named)
 *   agency    copy from a news agency or partner (named)
 *   edited    a story by The Naija Mirror Newsroom that our staff later edited
 *   opinion   an opinion piece (no notice: the content-type note under the byline already says so)
 *   staff     our own reporting, or a newsroom story (no notice)
 *
 * There is no AI label: owner decision of 2026-12-13 ("remove that publish by AI"). The editorial policy describes how
 * The Naija Mirror Newsroom works; the byline stays "The Naija Mirror Newsroom".
 */
final class Disclosure
{
    public const PAID = 'paid';

    public const AGENCY = 'agency';

    public const EDITED = 'edited';

    public const OPINION = 'opinion';

    public const STAFF = 'staff';

    private function __construct(
        public readonly string $type,
        /** Plain text of the notice, or null when the byline and content-type note already say everything. */
        public readonly ?string $text,
    ) {}

    public static function for(Article $article): self
    {
        if ($article->kind === ArticleKind::Sponsored) {
            return new self(self::PAID, ($article->sponsor ? 'Sponsored content, paid for by '.$article->sponsor.'.' : 'Sponsored content.')
                .' Our journalists were not involved in producing it.');
        }

        if (! $article->ai_generated && $article->provenance === Article::PROVENANCE_AGENCY) {
            $source = trim((string) $article->provenance_source);

            return new self(self::AGENCY, 'This report is copy from '.($source !== '' ? $source : 'a news agency or partner').', published by The Naija Mirror.');
        }

        if ($article->ai_generated && $article->editedByStaff()) {
            return new self(self::EDITED, 'This story was later edited by our staff.');
        }

        return new self($article->kind === ArticleKind::Opinion ? self::OPINION : self::STAFF, null);
    }
}
