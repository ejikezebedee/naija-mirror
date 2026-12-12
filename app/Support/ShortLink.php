<?php

namespace App\Support;

use App\Models\Article;

/**
 * Short share links: thenaijamirror.com/s/<code>, where the code is the story's number written in base 36
 * (digits and lower-case letters). The link forwards (301) to the story's normal /news/ address, which stays the
 * one address search engines index; the short link is only for pasting into chats, posts and emails.
 * Every code has exactly one spelling (no leading zeros), so one story never gets two short links.
 */
final class ShortLink
{
    /** Route pattern; the controller still checks the exact spelling. 8 characters reach story 2.8 trillion. */
    public const PATTERN = '[0-9a-z]{1,8}';

    public static function code(int $id): string
    {
        return base_convert((string) $id, 10, 36);
    }

    /** The story number for a code, or null when the code is not the one spelling of a positive number. */
    public static function id(string $code): ?int
    {
        if (preg_match('/^[1-9a-z][0-9a-z]{0,7}$/', $code) !== 1) {
            return null;
        }
        $id = (int) base_convert($code, 36, 10);

        return $id > 0 && self::code($id) === $code ? $id : null;
    }

    public static function url(Article $article): string
    {
        return route('short', self::code((int) $article->id));
    }

    /** The address to share: the short link for a published story, else its normal address (previews). */
    public static function forSharing(Article $article): string
    {
        return $article->exists && $article->isVisible() ? self::url($article) : $article->url();
    }

    /** The short link without "https://", for showing on the page. */
    public static function display(string $url): string
    {
        return (string) preg_replace('#^https?://#', '', $url);
    }
}
