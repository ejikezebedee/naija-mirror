<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Short, readable article web addresses (thenaijamirror.com/news/<slug>). An automatic slug keeps the
 * first meaningful words of the headline, about 60 characters at most; editors may type their own.
 * Every earlier slug of an article is kept in article_slug_history, so old links forward (301) to the
 * current address and are never handed to a different article.
 */
class ArticleSlug
{
    public const MAX_LENGTH = 80;

    public const AUTO_LENGTH = 60;

    /** Small words that make an address longer without saying more. */
    private const FILLER = ['a', 'an', 'the', 'to', 'of', 'in', 'on', 'for', 'and', 'or', 'at', 'by', 'with', 'from', 'as'];

    public const PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    /** The automatic slug for a headline, before uniqueness is checked. */
    public static function fromTitle(?string $title): string
    {
        $words = array_values(array_filter(explode('-', Str::slug((string) $title)), fn ($w) => $w !== ''));
        $kept = array_values(array_filter($words, fn ($w) => ! in_array($w, self::FILLER, true)));
        if (count($kept) < 3) {
            $kept = $words;
        }

        $slug = '';
        foreach ($kept as $word) {
            $next = $slug === '' ? $word : $slug.'-'.$word;
            if (strlen($next) > self::AUTO_LENGTH) {
                break;
            }
            $slug = $next;
        }
        if ($slug === '' && $kept !== []) {
            $slug = substr($kept[0], 0, self::AUTO_LENGTH);
        }

        return $slug !== '' ? $slug : 'story';
    }

    /** Normalise what an editor typed ("My Story!" -> "my-story"); empty when nothing usable remains. */
    public static function normalise(?string $typed): string
    {
        $slug = Str::slug(Str::of((string) $typed)->replaceMatches('#^.*/news/#', '')->toString());

        return trim(substr($slug, 0, self::MAX_LENGTH), '-');
    }

    /** True when no other article uses (or used) this slug. */
    public static function isFree(string $slug, ?int $articleId = null): bool
    {
        $current = DB::table('articles')->where('slug', $slug)->when($articleId, fn ($q) => $q->where('id', '!=', $articleId))->exists();
        $earlier = DB::table('article_slug_history')->where('slug', $slug)->when($articleId, fn ($q) => $q->where('article_id', '!=', $articleId))->exists();

        return ! $current && ! $earlier;
    }

    /** The article that used this slug before it changed, if any. */
    public static function articleIdForOldSlug(string $slug): ?int
    {
        $id = DB::table('article_slug_history')->where('slug', $slug)->value('article_id');

        return $id ? (int) $id : null;
    }

    /** A free automatic slug: the headline words, then -2, -3 … and finally a short random tail. */
    public static function uniqueFor(?string $title, ?int $articleId = null): string
    {
        $base = self::fromTitle($title);
        if (self::isFree($base, $articleId)) {
            return $base;
        }
        for ($n = 2; $n <= 9; $n++) {
            if (self::isFree($base.'-'.$n, $articleId)) {
                return $base.'-'.$n;
            }
        }
        do {
            $candidate = $base.'-'.Str::lower(Str::random(4));
        } while (! self::isFree($candidate, $articleId));

        return $candidate;
    }
}
