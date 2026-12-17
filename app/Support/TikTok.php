<?php

namespace App\Support;

use Illuminate\Support\HtmlString;

/**
 * TikTok videos without tracking before the reader asks for them (the same rules as App\Support\YouTube).
 *
 * - Only genuine TikTok video addresses are accepted; they are reduced to the numeric video id (and the account name
 *   when the address has one, for the "Watch on TikTok" link). Lookalike hosts (tiktok.com.evil.example) and photo
 *   posts are refused.
 * - Short links (vm.tiktok.com, vt.tiktok.com, www.tiktok.com/t/...) carry no id: id() refuses them; isShortLink()
 *   recognises them so App\Services\Media\VideoLinks can open them safely on the server.
 * - Pages render a "click to load" placeholder: no request reaches TikTok until the reader presses Play
 *   (public/assets/site.js then inserts TikTok's official player, https://www.tiktok.com/player/v1/<id>, sized 9:16).
 * - Without JavaScript the placeholder is a plain "Watch on TikTok" link.
 */
final class TikTok
{
    private const HOSTS = ['tiktok.com', 'www.tiktok.com', 'm.tiktok.com'];

    private const SHORT_HOSTS = ['vm.tiktok.com', 'vt.tiktok.com'];

    /** TikTok video ids are long numbers (19 digits today). */
    public const ID = '/^[0-9]{10,25}$/';

    /** Account names: letters, digits, underscores and full stops. */
    private const USER = '/^[A-Za-z0-9_.]{1,40}$/';

    /**
     * The video id and account name of a full TikTok video address, or null.
     *
     * @return array{id: string, user: ?string}|null
     */
    public static function parse(?string $url): ?array
    {
        $parts = self::parts($url);
        if ($parts === null || ! in_array($parts['host'], self::HOSTS, true)) {
            return null;
        }
        $segments = $parts['segments'];

        $found = match (true) {
            // www.tiktok.com/@user/video/<id>
            count($segments) === 3 && str_starts_with($segments[0], '@') && $segments[1] === 'video' => ['id' => $segments[2], 'user' => substr($segments[0], 1)],
            // m.tiktok.com/v/<id>.html (older mobile links)
            count($segments) === 2 && $segments[0] === 'v' => ['id' => (string) preg_replace('/\.html$/', '', $segments[1]), 'user' => null],
            // www.tiktok.com/embed/v2/<id>, /embed/<id>, /player/v1/<id>
            count($segments) === 3 && $segments[0] === 'embed' && $segments[1] === 'v2' => ['id' => $segments[2], 'user' => null],
            count($segments) === 2 && $segments[0] === 'embed' => ['id' => $segments[1], 'user' => null],
            count($segments) === 3 && $segments[0] === 'player' && $segments[1] === 'v1' => ['id' => $segments[2], 'user' => null],
            default => null,
        };
        if ($found === null || ! preg_match(self::ID, $found['id'])) {
            return null;
        }
        if ($found['user'] !== null && ! preg_match(self::USER, $found['user'])) {
            return null;
        }

        return $found;
    }

    public static function id(?string $url): ?string
    {
        return self::parse($url)['id'] ?? null;
    }

    /** A TikTok short link (vm.tiktok.com/<code>, vt.tiktok.com/<code>, www.tiktok.com/t/<code>), which hides the id. */
    public static function isShortLink(?string $url): bool
    {
        $parts = self::parts($url);
        if ($parts === null) {
            return false;
        }
        $segments = $parts['segments'];
        $code = '/^[A-Za-z0-9_-]{4,40}$/';

        if (in_array($parts['host'], self::SHORT_HOSTS, true)) {
            return count($segments) === 1 && (bool) preg_match($code, $segments[0]);
        }

        return in_array($parts['host'], self::HOSTS, true) && count($segments) === 2 && $segments[0] === 't' && (bool) preg_match($code, $segments[1]);
    }

    /** The address readers are sent to: the video's own page when the account is known, else TikTok's player page. */
    public static function canonical(string $id, ?string $user = null): string
    {
        abort_unless((bool) preg_match(self::ID, $id), 500);

        return $user !== null && preg_match(self::USER, $user)
            ? 'https://www.tiktok.com/@'.$user.'/video/'.$id
            : 'https://www.tiktok.com/embed/v2/'.$id;
    }

    /** TikTok's official embedded player, inserted by site.js only after the reader presses Play. */
    public static function playerUrl(string $id): string
    {
        abort_unless((bool) preg_match(self::ID, $id), 500);

        return 'https://www.tiktok.com/player/v1/'.$id;
    }

    /**
     * When TikTok made the video: the first 32 bits of a TikTok id are its Unix time. Null when that time is not
     * plausible (before TikTok existed, or in the future).
     */
    public static function createdAt(string $id): ?\DateTimeImmutable
    {
        if (! preg_match(self::ID, $id) || strlen($id) > 19 || (strlen($id) === 19 && strcmp($id, (string) PHP_INT_MAX) > 0)) {
            return null;
        }
        $seconds = ((int) $id) >> 32;
        if ($seconds < 1_470_000_000 || $seconds > time() + 86_400) {
            return null;
        }

        return (new \DateTimeImmutable('@'.$seconds))->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * Placeholder markup. $poster is optional trusted HTML (e.g. the article's lead <picture>). $url is the canonical
     * address readers can open without JavaScript.
     */
    public static function placeholder(string $id, string $title, ?string $poster = null, ?string $url = null): HtmlString
    {
        abort_unless((bool) preg_match(self::ID, $id), 500);
        $t = e($title !== '' ? $title : 'Video');
        $href = $url !== null && self::id($url) === $id ? $url : self::canonical($id);

        return new HtmlString(
            '<figure class="video-embed video-embed--vertical" data-tiktok="'.$id.'" data-title="'.$t.'">'
            .($poster ? '<div class="video-poster" aria-hidden="true">'.$poster.'</div>' : '')
            .'<button type="button" class="video-play" data-tiktok-play hidden aria-label="Play video: '.$t.' (loads TikTok)">'
            .'<span class="video-play-icon" aria-hidden="true"></span>'
            .'<span class="video-play-text">Play video</span>'
            .'<span class="video-play-note">Loads TikTok</span>'
            .'</button>'
            .'<figcaption><a href="'.e($href).'" rel="noopener" target="_blank">Watch “'.$t.'” on TikTok</a></figcaption>'
            .'</figure>'
        );
    }

    /**
     * The lower-case host and the path segments of an http(s) address, or null.
     *
     * @return array{host: string, segments: list<string>}|null
     */
    private static function parts(?string $url): ?array
    {
        $url = trim((string) $url);
        if ($url === '' || mb_strlen($url) > 500 || preg_match('/[\x00-\x20\x7f\\\\"\'<>]/', $url)) {
            return null;
        }
        if (! preg_match('#^https?://#i', $url)) {
            $url = 'https://'.$url;
        }
        $parts = parse_url($url);
        if ($parts === false || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
            || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return null;
        }
        $segments = array_values(array_filter(explode('/', (string) ($parts['path'] ?? '')), fn (string $s) => $s !== ''));

        return ['host' => strtolower((string) ($parts['host'] ?? '')), 'segments' => $segments];
    }
}
