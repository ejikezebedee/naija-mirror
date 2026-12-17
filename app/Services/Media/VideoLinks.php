<?php

namespace App\Services\Media;

use App\Models\Media;
use App\Models\User;
use App\Services\Newsroom\Fetch\FetchException;
use App\Services\Newsroom\Fetch\SafeFetcher;
use App\Support\TikTok;
use App\Support\VideoLink;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Turning a pasted YouTube or TikTok link into a story's featured video ("Post a video", and the editor's video field).
 *
 * Every request goes through SafeFetcher (https only, public addresses, pinned connection, size and time limits) and
 * only to fixed hosts:
 * - TikTok short links (vm.tiktok.com, vt.tiktok.com, tiktok.com/t/...) are opened by following at most MAX_HOPS
 *   redirects, each one a single request restricted to tiktok.com, without reading the page they lead to;
 * - the title, channel name and thumbnail come from the platforms' public oEmbed endpoints (www.youtube.com/oembed and
 *   www.tiktok.com/oembed) only; any failure gives empty values, which the person then types;
 * - the thumbnail becomes the story's lead photo only through MediaIngestor (MIME sniffing, size and pixel limits,
 *   malware scan, re-encoding that removes metadata, derivatives), downloaded from i.ytimg.com or TikTok's image hosts
 *   only. Any failure leaves the story without a photo; the player then shows no poster.
 *
 * Nothing here runs when a reader opens a page: these lookups happen only when a staff member saves or looks up a link.
 */
class VideoLinks
{
    /** Seconds for one whole lookup (every redirect hop together, or one oEmbed answer, or one image). */
    public const TIMEOUT = 6.0;

    public const MAX_HOPS = 3;

    private const OEMBED_BYTES = 200_000;

    private const IMAGE_BYTES = 5_000_000;

    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /** Hosts a thumbnail may be downloaded from (the host itself or a subdomain of it). */
    private const THUMBNAIL_DOMAINS = [
        VideoLink::YOUTUBE => ['ytimg.com'],
        VideoLink::TIKTOK => ['tiktokcdn.com', 'tiktokcdn-us.com', 'tiktokcdn-eu.com'],
    ];

    public function __construct(
        private readonly SafeFetcher $fetcher,
        private readonly MediaIngestor $ingestor,
        private readonly MediaPublisher $publisher,
    ) {}

    /**
     * The video a pasted link points to. TikTok short links are opened on the server; anything else that is not a
     * genuine YouTube or TikTok video address is refused with a plain message on $field.
     *
     * @throws ValidationException
     */
    public function resolve(string $url, string $field = 'video_url'): VideoLink
    {
        $url = self::linkIn($url);
        if (($video = VideoLink::fromUrl($url)) !== null) {
            return $video;
        }
        if (TikTok::isShortLink($url)) {
            $full = $this->openShortLink($url);
            $video = $full !== null ? VideoLink::fromUrl($full) : null;
            if ($video !== null && $video->isTikTok()) {
                return $video;
            }

            throw ValidationException::withMessages([$field => 'We could not open this TikTok short link. Open the video in your browser and copy the full link from the address bar instead (it looks like https://www.tiktok.com/@name/video/1234567890123456789).']);
        }

        throw ValidationException::withMessages([$field => 'Enter a YouTube or TikTok video link (youtube.com/watch?v=…, youtu.be/…, a Shorts link, or tiktok.com/@name/video/…).']);
    }

    /**
     * The video's title, channel or account name, and thumbnail address, from the platform's oEmbed endpoint. Empty
     * strings (and a null thumbnail) when the platform does not answer or answers something unusable.
     *
     * @return array{title: string, author: string, thumbnail: ?string}
     */
    public function details(VideoLink $video): array
    {
        $empty = ['title' => '', 'author' => '', 'thumbnail' => null];
        [$endpoint, $host] = $video->isYouTube()
            ? ['https://www.youtube.com/oembed?'.http_build_query(['url' => $video->url, 'format' => 'json']), 'www.youtube.com']
            : ['https://www.tiktok.com/oembed?'.http_build_query(['url' => $video->url]), 'www.tiktok.com'];

        try {
            $answer = $this->fetcher->get($endpoint, self::OEMBED_BYTES, $host, ['application/json', 'text/json'], self::TIMEOUT);
        } catch (FetchException) {
            return $empty;
        }
        $data = json_decode($answer->body, true);
        if (! is_array($data)) {
            return $empty;
        }

        $title = self::plain($data['title'] ?? null, 200);
        if ($video->isTikTok()) {
            // A TikTok caption usually ends with a row of hashtags; the headline keeps the words before them.
            $words = trim((string) preg_replace('/(?:\s*#[\p{L}\p{N}_]+)+\s*$/u', '', $title));
            $title = $words !== '' ? $words : $title;
        }
        $thumbnail = $data['thumbnail_url'] ?? null;

        return [
            'title' => $title,
            'author' => self::plain($data['author_name'] ?? null, 120),
            'thumbnail' => is_string($thumbnail) && $this->thumbnailDomain($video, $thumbnail) !== null ? $thumbnail : null,
        ];
    }

    /**
     * The video's thumbnail as a library image (for the story's lead photo), or null when it cannot be had safely.
     * Approved at once when $uploader may approve media and the image passed every check.
     */
    public function importThumbnail(VideoLink $video, ?string $thumbnail, User $uploader, string $alt, string $credit): ?Media
    {
        if (! $uploader->canAccess('media.upload')) {
            return null;
        }
        $candidates = $video->isYouTube()
            // The widest still YouTube makes, then the one every video has.
            ? ['https://i.ytimg.com/vi/'.$video->id.'/maxresdefault.jpg', 'https://i.ytimg.com/vi/'.$video->id.'/hqdefault.jpg']
            : ($thumbnail !== null && $thumbnail !== '' ? [$thumbnail] : []);

        foreach ($candidates as $address) {
            $domain = $this->thumbnailDomain($video, $address);
            if ($domain === null) {
                continue;
            }
            try {
                $file = $this->fetcher->get($address, self::IMAGE_BYTES, $domain, self::IMAGE_TYPES, self::TIMEOUT);
            } catch (FetchException) {
                continue;
            }
            $media = $this->store($file->body, $file->contentType, $video, $uploader, [
                'alt' => Str::limit(trim($alt) !== '' ? trim($alt) : 'Video still', 297),
                'credit' => Str::limit($credit, 197),
                'license' => 'Thumbnail of the embedded '.$video->platformName().' video',
                'source_url' => $video->url,
            ]);
            if ($media !== null) {
                return $media;
            }
        }

        return null;
    }

    /**
     * The link in what was pasted. The apps' "Share" button often copies words with the link ("Check out this video!
     * https://vm.tiktok.com/ZM.../"): when the text has spaces, the first word that is a YouTube or TikTok video address
     * or a TikTok short link is used (it is then checked like any link). Otherwise the text itself, trimmed.
     */
    private static function linkIn(string $pasted): string
    {
        $pasted = trim($pasted);
        if (! preg_match('/\s/u', $pasted)) {
            return $pasted;
        }
        foreach (preg_split('/\s+/u', $pasted) ?: [] as $word) {
            // Share texts sometimes wrap the link in brackets or end it with a full stop.
            $word = trim($word, "()[]<>\"'.,;!");
            if ($word !== '' && (VideoLink::fromUrl($word) !== null || TikTok::isShortLink($word))) {
                return $word;
            }
        }

        return $pasted;
    }

    /** Follows a TikTok short link to the full video address, one checked hop at a time; null when it cannot. */
    private function openShortLink(string $url): ?string
    {
        $next = preg_match('#^https?://#i', $url) ? (string) preg_replace('#^http://#i', 'https://', $url) : 'https://'.$url;
        $deadline = microtime(true) + self::TIMEOUT;

        for ($hop = 0; $hop < self::MAX_HOPS; $hop++) {
            $left = $deadline - microtime(true);
            if ($left < 0.5) {
                return null;
            }
            try {
                $target = $this->fetcher->redirectTarget($next, 'tiktok.com', $left);
            } catch (FetchException) {
                return null;
            }
            if ($target === null) {
                return null;
            }
            if (TikTok::parse($target) !== null) {
                return $target;
            }
            $next = $target;
        }

        return null;
    }

    /** The allowed domain a thumbnail address is on (for SafeFetcher's host rule), or null when it is not allowed. */
    private function thumbnailDomain(VideoLink $video, string $address): ?string
    {
        $parts = parse_url($address);
        if ($parts === false || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || isset($parts['user']) || isset($parts['port'])) {
            return null;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        foreach (self::THUMBNAIL_DOMAINS[$video->platform] as $domain) {
            if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                return $domain;
            }
        }

        return null;
    }

    /** @param array{alt: string, credit: string, license: string, source_url: string} $meta */
    private function store(string $bytes, string $mime, VideoLink $video, User $uploader, array $meta): ?Media
    {
        $path = tempnam(sys_get_temp_dir(), 'nm-video-thumb-');
        if ($path === false || file_put_contents($path, $bytes) === false) {
            return null;
        }
        try {
            $extension = ['image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? 'jpg';
            $file = new UploadedFile($path, $video->platform.'-'.$video->id.'.'.$extension, $mime, null, true);
            // The same still is already in the library (the video was posted before): use it when this person may
            // choose it as a cover in the editor (the editor's rule: approved, or staged and their own or they may
            // approve media). existingCopy() never returns a rejected image.
            $existing = $this->ingestor->existingCopy($file);
            if ($existing !== null && ! self::mayUseAsCover($existing, $uploader)) {
                return null;
            }
            $media = $existing ?? $this->ingestor->ingest($file, $uploader, $meta);
        } catch (ValidationException) {
            return null;
        } finally {
            @unlink($path);
        }
        if ($uploader->canAccess('media.approve') && $media->canBeApproved()) {
            $media = $this->publisher->approve($media, $uploader);
        }

        return $media;
    }

    /** Admin\ArticleController's cover rule: an image this person may choose as a story's cover. */
    private static function mayUseAsCover(Media $media, User $user): bool
    {
        return $media->status === Media::APPROVED
            || ($media->status === Media::STAGING
                && ($user->canAccess('media.approve') || (int) $media->uploaded_by === (int) $user->id));
    }

    /** One line of plain text: no control characters or markup-like spacing, at most $max characters. */
    private static function plain(mixed $value, int $max): string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            return '';
        }
        $value = (string) preg_replace(['/\p{Cc}+/u', '/\p{Cf}+/u'], [' ', ''], $value);
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));

        return Str::limit($value, $max - 3);
    }
}
