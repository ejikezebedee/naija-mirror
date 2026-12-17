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
 *   www.tiktok.com/oembed); any failure gives empty values, which the person then types;
 * - TikTok's oEmbed answer may leave out the caption, account name and thumbnail (seen 2026-12-17). Then, and only then,
 *   the video's own page on www.tiktok.com is read once (at most PAGE_BYTES, same time limit) and only the one JSON
 *   block TikTok puts in it (`__UNIVERSAL_DATA_FOR_REHYDRATION__`) is used: it must describe the same video id, every
 *   field is type-checked, the thumbnail must be on TikTok's image hosts. Anything unusable gives the empty values;
 * - the thumbnail becomes the story's lead photo only through MediaIngestor (MIME sniffing, size and pixel limits,
 *   malware scan, re-encoding that removes metadata, derivatives), downloaded from i.ytimg.com or TikTok's image hosts
 *   only. Any failure leaves the story without a photo; the player then shows no poster.
 *
 * Known limit: a TikTok link without the account name (m.tiktok.com/v/<id>.html, /embed/<id>, /player/v1/<id>) is kept
 * as TikTok's player address; there is no video page to read, so while TikTok's oEmbed answer stays bare such a link
 * gives no headline, caption or picture and the person types the headline.
 *
 * Nothing here runs when a reader opens a page: these lookups happen only when a staff member saves or looks up a link.
 */
class VideoLinks
{
    /** Seconds for one whole lookup (every redirect hop together, or one oEmbed answer, or one image). */
    public const TIMEOUT = 6.0;

    public const MAX_HOPS = 3;

    private const OEMBED_BYTES = 200_000;

    /** The most of a TikTok video page that is read (the page is about 400 KB today). */
    public const PAGE_BYTES = 1_500_000;

    /**
     * A web address without https:// ("shop.example/l/guide", "site.co.uk/x"): dotted parts ending in a domain ending of
     * letters, then "/". Prices, ratings and episodes ("₦1.2k/litre", "4.5/5", "Ep.1/2") are not addresses. A match
     * never starts inside a word, a dotted name or a run of hyphens, and nothing is given back once taken (possessive
     * runs and group: no backtracking, no deep matcher stack), so the work stays in proportion to the text's length.
     */
    public const BARE_LINK = '~(?<![\p{L}\p{N}_@.-])(?:[\p{L}\p{N}-]++\.)++\p{L}{2,}+/\S*~u';

    /** The deepest nesting accepted in the page's JSON block. */
    private const JSON_DEPTH = 128;

    /** The longest headline (the article title rule of the editor and of "Post a video"). */
    public const HEADLINE_MAX = 200;

    /** The longest short text "Post a video" accepts. */
    public const TEXT_MAX = 5000;

    /**
     * The most of a caption that the headline and short-text rules look at (characters). Real captions are at most a
     * few thousand characters; the cut keeps every pattern's work small whatever a page or oEmbed answer contains.
     */
    private const CAPTION_READ = 2 * self::TEXT_MAX;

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
     * The video's title (a headline), channel or account name, thumbnail addresses (best first) and caption (TikTok:
     * the text the owner wrote, for the story's short text). oEmbed values come first; for TikTok, what oEmbed leaves
     * out is taken from the video's page when that can be read safely. Empty strings (and an empty list) for anything
     * that cannot be had.
     *
     * @return array{title: string, author: string, thumbnails: list<string>, text: string}
     */
    public function details(VideoLink $video): array
    {
        $data = $this->oEmbed($video);
        $caption = is_string($data['title'] ?? null) ? $data['title'] : '';
        $thumbnail = $data['thumbnail_url'] ?? null;
        $details = [
            // A TikTok "title" is the whole caption: the headline is made from its words.
            'title' => $video->isTikTok() ? self::headline($caption) : self::plain($caption, self::HEADLINE_MAX),
            'author' => self::plain($data['author_name'] ?? null, 120),
            'thumbnails' => is_string($thumbnail) && $this->thumbnailDomain($video, $thumbnail) !== null ? [$thumbnail] : [],
            'text' => $video->isTikTok() ? self::caption($caption) : '',
        ];

        if ($video->isTikTok() && ($details['title'] === '' || $details['author'] === '' || $details['thumbnails'] === [])) {
            $page = $this->tikTokPage($video);
            if ($page !== null) {
                foreach ($page as $key => $value) {
                    if ($details[$key] === '' || $details[$key] === []) {
                        $details[$key] = $value;
                    }
                }
            }
        }

        return $details;
    }

    /**
     * The platform's oEmbed answer as an array (empty when it does not answer or answers something unusable).
     *
     * @return array<mixed>
     */
    private function oEmbed(VideoLink $video): array
    {
        [$endpoint, $host] = $video->isYouTube()
            ? ['https://www.youtube.com/oembed?'.http_build_query(['url' => $video->url, 'format' => 'json']), 'www.youtube.com']
            : ['https://www.tiktok.com/oembed?'.http_build_query(['url' => $video->url]), 'www.tiktok.com'];

        try {
            $answer = $this->fetcher->get($endpoint, self::OEMBED_BYTES, $host, ['application/json', 'text/json'], self::TIMEOUT);
        } catch (FetchException) {
            return [];
        }
        $data = json_decode($answer->body, true, 16);

        return is_array($data) ? $data : [];
    }

    /**
     * What the TikTok video page says about the video, or null when the page cannot be read or does not describe this
     * very video. Only www.tiktok.com is asked (redirects stay on it), at most PAGE_BYTES, HTML only.
     *
     * @return array{title: string, author: string, thumbnails: list<string>, text: string}|null
     */
    private function tikTokPage(VideoLink $video): ?array
    {
        // Only the address form that is the video's page (the embed form is another page).
        if (preg_match('#^https://www\.tiktok\.com/@[^/?\#]+/video/(\d+)$#', $video->url, $m) !== 1 || $m[1] !== $video->id) {
            return null;
        }
        try {
            $page = $this->fetcher->get($video->url, self::PAGE_BYTES, 'www.tiktok.com', SafeFetcher::HTML_TYPES, self::TIMEOUT);
        } catch (FetchException) {
            return null;
        }
        $item = self::rehydratedItem($page->body);
        if ($item === null) {
            return null;
        }

        // The block must describe the video that was linked, not another one (a redirect, a "you may also like" page).
        $id = $item['id'] ?? null;
        if (! (is_string($id) && $id === $video->id) && ! (is_int($id) && (string) $id === $video->id)) {
            return null;
        }

        $desc = is_string($item['desc'] ?? null) ? $item['desc'] : '';
        $author = is_array($item['author'] ?? null) ? $item['author'] : [];
        $name = self::plain($author['nickname'] ?? null, 120);
        $handle = $author['uniqueId'] ?? null;
        if ($name === '' && is_string($handle) && preg_match('/^[A-Za-z0-9._]{2,64}$/', $handle) === 1) {
            $name = '@'.$handle;
        }

        // "cover" is the full-size still (the code review of 2026-12-17 measured 1080x1920 against 540x960 for "originCover"):
        // both are offered, the larger first, so a picture that cannot be had (an expired signature) has a fallback.
        $thumbnails = [];
        $media = is_array($item['video'] ?? null) ? $item['video'] : [];
        foreach (['cover', 'originCover'] as $key) {
            $address = $media[$key] ?? null;
            if (is_string($address) && strlen($address) <= 2048 && $this->thumbnailDomain($video, $address) !== null
                && ! in_array($address, $thumbnails, true)) {
                $thumbnails[] = $address;
            }
        }

        return [
            'title' => self::headline($desc),
            'author' => $name,
            'thumbnails' => $thumbnails,
            'text' => self::caption($desc),
        ];
    }

    /**
     * The video item in a TikTok page's `__UNIVERSAL_DATA_FOR_REHYDRATION__` JSON block
     * (`__DEFAULT_SCOPE__["webapp.video-detail"].itemInfo.itemStruct`), or null.
     *
     * @return array<mixed>|null
     */
    private static function rehydratedItem(string $html): ?array
    {
        // The opening tag only, with bounded attribute runs; the block ends at the first "</script>" (JSON in a script
        // element cannot contain one: TikTok writes it as \u003c/script>).
        $open = '/<script\b[^>]{0,300}?\bid\s*=\s*["\']__UNIVERSAL_DATA_FOR_REHYDRATION__["\'][^>]{0,300}>/i';
        if (preg_match($open, $html, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $start = $m[0][1] + strlen($m[0][0]);
        $end = strpos($html, '</script>', $start);
        if ($end === false) {
            return null;
        }

        try {
            $data = json_decode(substr($html, $start, $end - $start), true, self::JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        $item = $data;
        foreach (['__DEFAULT_SCOPE__', 'webapp.video-detail', 'itemInfo', 'itemStruct'] as $key) {
            if (! is_array($item) || ! array_key_exists($key, $item)) {
                return null;
            }
            $item = $item[$key];
        }

        return is_array($item) ? $item : null;
    }

    /**
     * A headline made from a caption: without links, hashtags, @mentions, emoji or extra spaces; the first sentence of
     * the first line that has words left (a sentence of at least three words); cut on a word boundary to HEADLINE_MAX
     * characters. Empty when no words are left.
     */
    public static function headline(string $caption): string
    {
        if (! mb_check_encoding($caption, 'UTF-8')) {
            return '';
        }
        $caption = mb_substr($caption, 0, self::CAPTION_READ);
        $text = (string) preg_replace(['/\R/u', '/[^\P{Cc}\n]+/u', '/\p{Cf}+/u'], ["\n", ' ', ''], $caption);
        $text = (string) preg_replace([
            '~[0-9#*]\x{FE0F}?\x{20E3}~u',                                                    // keycap emoji (1️⃣), whole
            '~(?:https?://|www\.)\S+~iu',                                                  // links
            self::BARE_LINK,                                                               // links without https:// (site.com/page)
            '~(?<![\p{L}\p{N}_&])#[\p{L}\p{N}_]+~u',                                         // hashtags
            '~(?<![\p{L}\p{N}_.])@[\p{L}\p{N}_](?:[\p{L}\p{N}_.]*[\p{L}\p{N}_])?~u',         // @mentions
            // Emoji, but not the signs © ® ™ ‼ ⁉ that Unicode also counts as pictographs (their emoji selector goes).
            '~(?![\x{00A9}\x{00AE}\x{2122}\x{203C}\x{2049}])[\p{Extended_Pictographic}\x{1F1E6}-\x{1F1FF}\x{1F3FB}-\x{1F3FF}\x{FE00}-\x{FE0F}\x{20E3}]~u',
        ], ' ', $text);

        $line = '';
        foreach (explode("\n", $text) as $candidate) {
            // One space between words, none left before punctuation where a removed word was ("Hi @ada, look").
            $candidate = (string) preg_replace(['/[ \t\p{Zs}]+/u', '/ (?=[,.;:!?…])/u'], [' ', ''], $candidate);
            $candidate = self::trimSeparators($candidate);
            if (preg_match('/[\p{L}\p{N}]/u', $candidate) === 1) {
                $line = $candidate;
                break;
            }
        }
        if ($line === '') {
            return '';
        }

        // The first sentence that has at least three words ("Mr. Obi speaks." is not cut after "Mr.").
        $headline = $line;
        if (preg_match_all('/[.!?…]+(?=\s|$)/u', $line, $ends, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($ends[0] as [$mark, $offset]) {
                $sentence = substr($line, 0, $offset + strlen($mark));
                if (preg_match_all('/[\p{L}\p{N}]+/u', $sentence) >= 3) {
                    $headline = $sentence;
                    break;
                }
            }
        }
        // A headline does not end with a full stop (but keeps "?" "!" and "…").
        if (str_ends_with($headline, '.') && ! str_ends_with($headline, '..')) {
            $headline = substr($headline, 0, -1);
        }
        $headline = self::trimSeparators($headline);

        if (mb_strlen($headline) > self::HEADLINE_MAX) {
            $cut = mb_substr($headline, 0, self::HEADLINE_MAX - 1);
            // Not between a letter and its accent (Yoruba "ọ" written as o + a combining dot): that letter goes whole.
            if (preg_match('/^\p{M}/u', mb_substr($headline, self::HEADLINE_MAX - 1, 1)) === 1) {
                $cut = (string) preg_replace('/\X$/u', '', $cut);
            }
            $space = mb_strrpos($cut, ' ');
            if ($space !== false && $space >= (int) (self::HEADLINE_MAX / 2)) {
                $cut = mb_substr($cut, 0, $space);
            }
            $headline = (string) preg_replace('/[\s\-–—:|•·,;.]+$/u', '', $cut).'…';
        }

        return $headline;
    }

    /** Spaces and separators ("-", "—", ":", "|", "•", ",", ";") removed from both ends (character-safe, not byte-wise). */
    private static function trimSeparators(string $text): string
    {
        return (string) preg_replace('/^[\s\-–—:|•·,;]+|[\s\-–—:|•·,;]+$/u', '', $text);
    }

    /**
     * A caption as the story's short text: the owner's words as written (emoji, hashtags and links kept), with line
     * breaks kept, control and text-direction override characters removed, at most TEXT_MAX characters.
     */
    public static function caption(string $caption): string
    {
        if (! mb_check_encoding($caption, 'UTF-8')) {
            return '';
        }
        $caption = mb_substr($caption, 0, self::CAPTION_READ);
        $text = (string) preg_replace(
            ['/\r\n?/u', '/[^\P{Cc}\n\t]+/u', '/[\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', '/\n{3,}/u'],
            ["\n", '', '', "\n\n"],
            $caption,
        );

        return mb_substr(trim($text), 0, self::TEXT_MAX);
    }

    /**
     * The video's thumbnail as a library image (for the story's lead photo), or null when it cannot be had safely.
     * Approved at once when $uploader may approve media and the image passed every check.
     *
     * @param  list<string>  $thumbnails  the addresses details() found, best first (TikTok: each is tried in turn)
     */
    public function importThumbnail(VideoLink $video, array $thumbnails, User $uploader, string $alt, string $credit): ?Media
    {
        if (! $uploader->canAccess('media.upload')) {
            return null;
        }
        $candidates = $video->isYouTube()
            // The widest still YouTube makes, then the one every video has.
            ? ['https://i.ytimg.com/vi/'.$video->id.'/maxresdefault.jpg', 'https://i.ytimg.com/vi/'.$video->id.'/hqdefault.jpg']
            : array_slice(array_values(array_filter($thumbnails, fn (string $address): bool => $address !== '')), 0, 2);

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
