<?php

namespace App\Support;

use Illuminate\Support\HtmlString;

/**
 * YouTube embeds without tracking before the reader asks for the video.
 *
 * - Only genuine YouTube URLs are accepted; they are reduced to the 11-character video id.
 * - Pages render a "click to load" placeholder: no request reaches YouTube or Google until the
 *   reader presses Play (public/assets/site.js then inserts a youtube-nocookie.com iframe).
 * - Without JavaScript the placeholder is a plain "Watch on YouTube" link.
 */
final class YouTube
{
    private const HOSTS = ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'music.youtube.com', 'youtu.be', 'www.youtube-nocookie.com', 'youtube-nocookie.com'];

    private const ID = '/^[A-Za-z0-9_-]{11}$/';

    public static function id(?string $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '' || mb_strlen($url) > 255) {
            return null;
        }
        if (! preg_match('#^https?://#i', $url)) {
            $url = 'https://'.$url;
        }
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (! in_array($host, self::HOSTS, true) || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return null;
        }
        $path = trim((string) ($parts['path'] ?? ''), '/');
        parse_str((string) ($parts['query'] ?? ''), $query);

        $candidate = match (true) {
            $host === 'youtu.be' => explode('/', $path)[0],
            $path === 'watch' => is_string($query['v'] ?? null) ? $query['v'] : null,
            (bool) preg_match('#^(embed|shorts|live|v)/([^/]+)#', $path, $m) => $m[2],
            default => null,
        };

        return is_string($candidate) && preg_match(self::ID, $candidate) ? $candidate : null;
    }

    public static function canonical(string $id): string
    {
        return 'https://www.youtube.com/watch?v='.$id;
    }

    /**
     * Placeholder markup. $poster is optional trusted HTML (e.g. the article's lead <picture>).
     */
    public static function placeholder(string $id, string $title, ?string $poster = null): HtmlString
    {
        abort_unless((bool) preg_match(self::ID, $id), 500);
        $t = e($title !== '' ? $title : 'Video');

        return new HtmlString(
            '<figure class="video-embed" data-youtube="'.$id.'" data-title="'.$t.'">'
            .($poster ? '<div class="video-poster" aria-hidden="true">'.$poster.'</div>' : '')
            .'<button type="button" class="video-play" data-youtube-play hidden aria-label="Play video: '.$t.' (loads YouTube)">'
            .'<span class="video-play-icon" aria-hidden="true"></span>'
            .'<span class="video-play-text">Play video</span>'
            .'<span class="video-play-note">Loads YouTube (privacy-enhanced mode)</span>'
            .'</button>'
            .'<figcaption><a href="'.e(self::canonical($id)).'" rel="noopener" target="_blank">Watch “'.$t.'” on YouTube</a></figcaption>'
            .'</figure>'
        );
    }
}
