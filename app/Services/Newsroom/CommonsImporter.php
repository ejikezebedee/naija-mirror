<?php

namespace App\Services\Newsroom;

use App\Models\Media;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Media\MediaIngestor;
use App\Services\Media\MediaPublisher;
use App\Services\Newsroom\Fetch\FetchException;
use App\Services\Newsroom\Fetch\SafeFetcher;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * POST /media: an image for an automated-newsroom story, taken only from Wikimedia Commons (gate G5). The server reads
 * the licence and author itself from the Commons API (never trusting the caller), refuses anything but CC0, public
 * domain, CC BY and CC BY-SA, downloads the original through SafeFetcher (size cap), and runs the normal upload
 * pipeline (MediaIngestor: MIME sniffing, pixel budget, ClamAV, re-encoding that strips metadata). The image is
 * approved through MediaPublisher only when its licence passed and MediaIngestor's checks allow approval.
 * Idempotent by sha256: the same file again returns the existing image. An image an editor rejected (same Commons
 * title or same sha256) is refused with 409 previously_rejected. Stored text is cut to the column lengths.
 */
class CommonsImporter
{
    private const FILE_PAGE = '~^https://commons\.(?:m\.)?wikimedia\.org/wiki/(File:[^?#]+)$~';

    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        private readonly SafeFetcher $fetcher,
        private readonly MediaIngestor $ingestor,
        private readonly MediaPublisher $publisher,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{media: Media, created: bool}
     *
     * @throws NewsroomRefusal when the file is refused (message safe to return)
     */
    public function import(string $filePageUrl, string $alt, ?string $caption, User $desk): array
    {
        if (preg_match(self::FILE_PAGE, $filePageUrl, $m) !== 1) {
            throw $this->refuse('file_url must be a Wikimedia Commons file page (https://commons.wikimedia.org/wiki/File:...).');
        }
        $title = self::title($m[1]);
        if (preg_match('/[\x00-\x1f\x7f|#<>\[\]{}]/', $title) === 1 || mb_strlen($title) > 250) {
            throw $this->refuse('The Commons file name is not valid.');
        }
        // An image an editor rejected is not offered again: by Commons title here (before any network call), by
        // content (sha256) after the download. There is no way to delete library media, so rejection is the only
        // editor decision to respect.
        if ($this->rejectedTitle($title)) {
            throw $this->previouslyRejected($title, $desk);
        }

        $info = $this->imageInfo($title);
        $licence = $this->plain($info['extmetadata']['LicenseShortName']['value'] ?? '');
        $artist = $this->plain($info['extmetadata']['Artist']['value'] ?? '');
        if (! LicencePolicy::accepts($licence)) {
            $this->audit->record('newsroom.media_refused', 'Commons '.Str::limit($title, 120), ['reason' => 'licence', 'licence' => Str::limit($licence ?: 'unknown', 60)], $desk);
            throw $this->refuse('The image licence is not allowed ('.($licence ?: 'unknown').'). Only CC0, public domain, CC BY and CC BY-SA are accepted; NC and ND never.', 'licence');
        }
        if ($artist === '') {
            throw $this->refuse('Commons gives no author for this image, so it cannot be credited.');
        }
        $mime = strtolower((string) ($info['mime'] ?? ''));
        if (! in_array($mime, self::IMAGE_TYPES, true)) {
            throw $this->refuse('Only JPEG, PNG and WebP images are accepted.');
        }
        $maxBytes = (int) config('newsroom_api.media.max_bytes');
        if ((int) ($info['size'] ?? 0) > $maxBytes) {
            throw $this->refuse('The original file is larger than '.intdiv($maxBytes, 1_000_000).' MB.');
        }
        $fileUrl = (string) ($info['url'] ?? '');
        if (! str_starts_with($fileUrl, 'https://upload.wikimedia.org/')) {
            throw $this->refuse('Commons did not give a file address on upload.wikimedia.org.');
        }

        try {
            $bytes = $this->fetcher->get($fileUrl, $maxBytes, 'upload.wikimedia.org', self::IMAGE_TYPES)->body;
        } catch (FetchException $e) {
            throw $this->refuse('The image could not be downloaded from Commons: '.$e->getMessage(), 'commons_unavailable');
        }

        $sha = hash('sha256', $bytes);
        if (Media::query()->where('sha256', $sha)->where('status', Media::REJECTED)->exists()) {
            throw $this->previouslyRejected($title, $desk);
        }
        $existing = Media::query()->where('sha256', $sha)->whereIn('status', [Media::STAGING, Media::APPROVED])->oldest('id')->first();
        if ($existing !== null) {
            if ((int) $existing->uploaded_by !== (int) $desk->id) {
                throw $this->refuse('This image is already in the library (media #'.$existing->id.'), added by a person; ask an editor.', 'duplicate', 409);
            }

            return ['media' => $existing, 'created' => false];
        }

        $path = tempnam(sys_get_temp_dir(), 'nm-commons-');
        if ($path === false || file_put_contents($path, $bytes) === false) {
            throw new \RuntimeException('Could not write a temporary file for the Commons image.');
        }
        try {
            $name = Str::limit(preg_replace('/[^\pL\pN._ -]+/u', '', mb_substr($title, 5)) ?: 'commons-image', 180, '');
            $media = $this->ingestor->ingest(new UploadedFile($path, $name, $mime, null, true), $desk, [
                'alt' => self::fit($alt, 300),
                'caption' => $caption === null ? null : self::fit($caption, 500),
                'credit' => self::credit($artist, $licence),
                'license' => self::fit($licence, 200),
                'source_url' => self::fit($filePageUrl, 2048),
            ]);
        } finally {
            @unlink($path);
        }

        if ($media->canBeApproved() && LicencePolicy::accepts($media->license)) {
            $media = $this->publisher->approve($media, $desk);
        }
        $this->audit->record('newsroom.media_imported', $media, ['licence' => $licence, 'approved' => $media->status === Media::APPROVED ? 'yes' : 'no'], $desk);

        return ['media' => $media, 'created' => true];
    }

    /** @return array<string, mixed> the first imageinfo entry of the file */
    private function imageInfo(string $title): array
    {
        $url = config('newsroom_api.media.api').'?'.http_build_query([
            'action' => 'query', 'format' => 'json', 'formatversion' => 2, 'prop' => 'imageinfo', 'titles' => $title,
            'iiprop' => 'url|size|mime|extmetadata', 'iiextmetadatafilter' => 'LicenseShortName|Artist|ImageDescription',
        ], '', '&', PHP_QUERY_RFC3986);
        try {
            $page = $this->fetcher->get($url, 1_000_000, 'commons.wikimedia.org', ['application/json']);
        } catch (FetchException $e) {
            throw $this->refuse('The Wikimedia Commons API could not be read: '.$e->getMessage(), 'commons_unavailable');
        }
        $json = json_decode($page->body, true);
        $pageInfo = is_array($json) ? ($json['query']['pages'][0] ?? null) : null;
        if (! is_array($pageInfo)) {
            throw $this->refuse('The Wikimedia Commons API gave an answer that could not be read.', 'commons_unavailable');
        }
        if (! empty($pageInfo['missing']) || ! isset($pageInfo['imageinfo'][0]) || ! is_array($pageInfo['imageinfo'][0])) {
            throw $this->refuse('That file does not exist on Wikimedia Commons.');
        }

        return $pageInfo['imageinfo'][0];
    }

    /** Commons metadata values are HTML: keep the text only. */
    private function plain(mixed $value): string
    {
        $text = html_entity_decode(strip_tags((string) (is_scalar($value) ? $value : '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** A Commons file title as MediaWiki reads it: percent-decoded, underscores as spaces, first letter upper-case. */
    private static function title(string $raw): string
    {
        $title = trim(str_replace('_', ' ', rawurldecode($raw)));
        if (str_starts_with($title, 'File:') && mb_strlen($title) > 5) {
            $title = 'File:'.mb_strtoupper(mb_substr($title, 5, 1)).mb_substr($title, 6);
        }

        return $title;
    }

    /** Whether an editor rejected an image taken from this Commons file page (any spelling of its address). */
    private function rejectedTitle(string $title): bool
    {
        return Media::query()->where('status', Media::REJECTED)->where('source_url', 'like', '%wikimedia.org/wiki/File:%')->pluck('source_url')
            ->contains(fn ($url) => preg_match(self::FILE_PAGE, (string) $url, $m) === 1 && self::title($m[1]) === $title);
    }

    private function previouslyRejected(string $title, User $desk): NewsroomRefusal
    {
        $this->audit->record('newsroom.media_refused', 'Commons '.Str::limit($title, 120), ['reason' => 'previously_rejected'], $desk);

        return $this->refuse('An editor rejected this image before; it is not offered again.', 'previously_rejected', 409);
    }

    /** "Photo: author, licence, via Wikimedia Commons", within the 200-character column: the author is shortened first. */
    private static function credit(string $artist, string $licence): string
    {
        $tail = ', '.self::fit($licence, 60).', via Wikimedia Commons';

        return 'Photo: '.self::fit($artist, min(120, 200 - mb_strlen('Photo: '.$tail))).$tail;
    }

    /** At most $max characters (multibyte-safe, for the column length), with an ellipsis when cut. */
    private static function fit(string $text, int $max): string
    {
        $text = trim($text);

        return mb_strlen($text) <= $max ? $text : rtrim(mb_substr($text, 0, $max - 1)).'…';
    }

    private function refuse(string $message, string $reason = 'refused', int $status = 422): NewsroomRefusal
    {
        return new NewsroomRefusal($message, $reason, $reason === 'commons_unavailable' ? 502 : $status);
    }
}
