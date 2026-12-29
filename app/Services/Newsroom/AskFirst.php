<?php

namespace App\Services\Newsroom;

use App\Models\Setting;

/**
 * The site's own record of "Ask me before every football story". The football engine keeps one too, but the promise on the
 * page must not rest on the engine alone: while this is on, the site takes nothing readers see from football's keys without
 * the owner's yes to exactly that text (TransferProof). It is on until the owner switches it off on the page of the engine;
 * a missing or damaged record counts as on, and it is read from the database every time.
 */
final class AskFirst
{
    public const SETTING = 'news_engine.football_ask_all';

    /** What the engine reads when nothing but his yes is missing (docs/newsroom/ARCHITECTURE.md). */
    public const CODE = 'owner_yes';

    public static function on(): bool
    {
        return Setting::uncached(self::SETTING) !== false;
    }

    public static function keep(bool $on, ?int $userId = null): void
    {
        Setting::put(self::SETTING, $on, $userId);
    }
}
