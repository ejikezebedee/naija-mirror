<?php

namespace App\Services\Newsroom;

use App\Models\Article;
use App\Models\Media;
use App\Models\NewsroomCoverProposal;
use App\Models\NewsroomPackage;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Media\MalwareScanner;
use App\Services\Media\MediaIngestor;
use App\Services\Media\MediaPublisher;
use App\Services\Media\NewsOnly;
use App\Services\Newsroom\Fetch\FetchException;
use App\Services\Newsroom\Fetch\SafeFetcher;
use App\Support\PhotoCredit;
use App\Support\PhotoFocus;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * POST /media: an image for an automated-newsroom story, taken only from Wikimedia Commons (gate G5). The server reads
 * the licence and author itself from the Commons API (never trusting the caller), refuses anything but CC0, public
 * domain, CC BY and CC BY-SA, downloads the original through SafeFetcher (size cap), and runs the normal upload
 * pipeline (MediaIngestor: MIME sniffing, pixel budget, ClamAV, re-encoding that strips metadata). The image is
 * approved through MediaPublisher only when its licence passed and MediaIngestor's checks allow approval.
 * Idempotent by sha256: the same file again returns the existing image; if that image is still in staging because its
 * malware scan did not come back clean (scanner down), the downloaded bytes (same sha256) are scanned again and the
 * image is approved when the scan now allows. The same file with other alt text or caption takes the new text while no
 * story or open package uses the image and its text was set more than 24 hours ago, and comes back with the
 * words it has otherwise (retext(), texts_kept). An image an editor
 * rejected (same Commons title, before any network call and again with the canonical title Commons answers, or same
 * sha256) is refused with 409 previously_rejected. The alt text and caption are checked first (textProblem(), 422
 * text_refused). Stored text is cut to the column lengths.
 */
class CommonsImporter
{
    private const FILE_PAGE = '~^https://commons\.(?:m\.)?wikimedia\.org/wiki/(File:[^?#]+)$~';

    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /** How long an image keeps the text it was imported or last changed with, for a story still being prepared (retext()). */
    private const RETEXT_HOLD_HOURS = 24;

    public function __construct(
        private readonly SafeFetcher $fetcher,
        private readonly MediaIngestor $ingestor,
        private readonly MediaPublisher $publisher,
        private readonly AuditLogger $audit,
        private readonly MalwareScanner $scanner,
        private readonly ContentCache $cache,
        private readonly NewsOnly $newsOnly,
    ) {}

    /**
     * @param  array{0: int|float, 1: int|float}|null  $focus  the point that stays in view when the photo is cut (PhotoFocus)
     * @param  bool  $newsOnly  the caller knows that the photo is for news only; the page of the file can say so too
     * @return array{media: Media, created: bool, texts_kept: bool} texts_kept: the photo was here and keeps the words it has
     *
     * @throws NewsroomRefusal when the file is refused (message safe to return)
     */
    public function import(string $filePageUrl, string $alt, ?string $caption, User $desk, ?array $focus = null, bool $newsOnly = false): array
    {
        if (preg_match(self::FILE_PAGE, $filePageUrl, $m) !== 1) {
            throw $this->refuse('file_url must be a Wikimedia Commons file page (https://commons.wikimedia.org/wiki/File:...).');
        }
        if (($problem = self::textProblem($alt, $caption)) !== null) {
            throw $this->refuse($problem, 'text_refused');
        }
        $alt = self::fit($alt, 300);
        $caption = $caption === null || trim($caption) === '' ? null : self::fit($caption, 500);
        $title = self::title($m[1]);
        if (! mb_check_encoding($title, 'UTF-8') || mb_strlen($title) <= 5 || preg_match('/[\x00-\x1f\x7f|#<>\[\]{}]/', $title) === 1 || mb_strlen($title) > 250) {
            throw $this->refuse('The Commons file name is not valid.');
        }
        // An image an editor rejected is not offered again: by Commons title here (before any network call), by
        // content (sha256) after the download. There is no way to delete library media, so rejection is the only
        // editor decision to respect.
        if ($this->rejectedTitle($title)) {
            throw $this->previouslyRejected($title, $desk);
        }

        [$info, $canonical] = $this->imageInfo($title);
        // Commons resolves many spellings to one file page; its canonical title is checked against rejections as well.
        if ($canonical !== null && $canonical !== $title && $this->rejectedTitle($canonical)) {
            throw $this->previouslyRejected($canonical, $desk);
        }
        $licence = $this->plain($info['extmetadata']['LicenseShortName']['value'] ?? '');
        $artist = $this->plain($info['extmetadata']['Artist']['value'] ?? '');
        if (! LicencePolicy::accepts($licence)) {
            $this->audit->record('newsroom.media_refused', 'Commons '.Str::limit($title, 120), ['reason' => 'licence', 'licence' => Str::limit($licence ?: 'unknown', 60)], $desk);
            throw $this->refuse('The image licence is not allowed ('.($licence ?: 'unknown').'). Only CC0, public domain, CC BY and CC BY-SA are accepted; NC and ND never.', 'licence');
        }
        if ($artist === '') {
            throw $this->refuse('Commons gives no author for this image, so it cannot be credited.');
        }
        $facts = Media::ready() ? array_filter([
            'focus' => $focus === null ? null : PhotoFocus::store($focus),
            // A note about the rights of the person on it: true of a photo for news, not of one that sells something.
            'news_only' => $newsOnly || stripos($this->plain($info['extmetadata']['Restrictions']['value'] ?? ''), 'personality') !== false ? true : null,
            'licence_url' => PhotoCredit::licenceUrl($this->plain($info['extmetadata']['LicenseUrl']['value'] ?? '')),
            'taken_year' => self::year($this->plain($info['extmetadata']['DateTimeOriginal']['value'] ?? '')),
        ], fn (string|int|bool|null $fact) => $fact !== null) : [];
        $mime = strtolower((string) ($info['mime'] ?? ''));
        if (! in_array($mime, self::IMAGE_TYPES, true)) {
            throw $this->refuse('Only JPEG, PNG and WebP images are accepted.');
        }
        $maxBytes = (int) config('newsroom_api.media.max_bytes');
        [$scaled, $fileUrl, $fileHost] = self::fileAddress($info);
        if (! $scaled && (int) ($info['size'] ?? 0) > $maxBytes) {
            throw $this->refuse('The original file is larger than '.intdiv($maxBytes, 1_000_000).' MB.');
        }
        if ($fileUrl === null) {
            throw $this->refuse('Commons did not give a file address on '.$fileHost.'.');
        }

        try {
            $file = $this->fetcher->get($fileUrl, $maxBytes, $fileHost, self::IMAGE_TYPES);
        } catch (FetchException $e) {
            throw $this->refuse('The image could not be downloaded from Commons: '.$e->getMessage(), 'commons_unavailable');
        }
        $bytes = $file->body;
        if ($scaled) {
            $mime = $file->contentType;
        }

        $sha = hash('sha256', $bytes);
        if (Media::query()->where('sha256', $sha)->where('status', Media::REJECTED)->exists()) {
            throw $this->previouslyRejected($title, $desk);
        }
        $existing = Media::query()->where('sha256', $sha)->whereIn('status', [Media::STAGING, Media::APPROVED])->oldest('id')->first();
        if ($existing !== null) {
            if ((int) $existing->uploaded_by !== (int) $desk->id) {
                // What the page of the file says about it holds for this copy too, wherever it is used.
                if (($facts['news_only'] ?? false) === true && ! $existing->isNewsOnly()) {
                    $this->newsOnly->mark($existing, $desk);
                }
                throw $this->refuse('This image is already in the library (media #'.$existing->id.'), added by a person; ask an editor.', 'duplicate', 409);
            }
            $kept = false;
            if ((string) $existing->alt !== $alt || (filled($existing->caption) ? (string) $existing->caption : null) !== $caption) {
                [$existing, $kept] = $this->retext($existing, $alt, $caption, $desk);
            }
            // Staff may have written another licence since: then the address of this one is not its page.
            $this->complete($existing, $existing->license === self::fit($licence, 200) ? $facts : array_diff_key($facts, ['licence_url' => 1]), $bytes, $desk);
            if ($existing->status === Media::STAGING && $existing->scan_status !== 'clean') {
                $existing = $this->rescan($existing, $bytes, $desk);
            }

            return ['media' => $existing, 'created' => false, 'texts_kept' => $kept];
        }

        $path = tempnam(sys_get_temp_dir(), 'nm-commons-');
        if ($path === false || file_put_contents($path, $bytes) === false) {
            throw new \RuntimeException('Could not write a temporary file for the Commons image.');
        }
        try {
            $name = Str::limit(preg_replace('/[^\pL\pN._ -]+/u', '', mb_substr($title, 5)) ?: 'commons-image', 180, '');
            $media = $this->ingestor->ingest(new UploadedFile($path, $name, $mime, null, true), $desk, [
                'alt' => $alt,
                'caption' => $caption,
                'credit' => self::credit($artist, $licence, $this->plain($info['extmetadata']['Attribution']['value'] ?? '')),
                'license' => self::fit($licence, 200),
                'source_url' => self::fit($filePageUrl, 2048),
            ] + $facts);
        } finally {
            @unlink($path);
        }

        if ($media->canBeApproved() && LicencePolicy::accepts($media->license)) {
            $media = $this->publisher->approve($media, $desk);
        }
        $this->audit->record('newsroom.media_imported', $media, ['licence' => $licence, 'approved' => $media->status === Media::APPROVED ? 'yes' : 'no'], $desk);

        return ['media' => $media, 'created' => true, 'texts_kept' => false];
    }

    /**
     * Why the alt text or caption the desk sent is refused, or null (review R2-37). Both are shown to readers with the
     * photo, as plain text: no markup, web addresses or Markdown links (TextChecks::plainTextProblem) and no quotation.
     * The caption describes the photo (who or what it shows, where, the year it was taken), so it states no figure or
     * quantity other than that year (TextChecks::withoutPhotoYears). Checked before any network call. A refusal costs
     * the story its photo, never the story; the package's gates read both texts again against its sources (G4, G5, G7).
     */
    public static function textProblem(string $alt, ?string $caption): ?string
    {
        foreach (['alt text' => $alt, 'caption' => (string) $caption] as $label => $text) {
            if (($problem = TextChecks::plainTextProblem($text)) !== null) {
                return 'The '.$label.' is shown as plain text, but '.$problem.'.';
            }
            if (TextChecks::quotations($text) !== []) {
                return 'The '.$label.' may not quote anyone: it describes the photo.';
            }
        }
        if ($caption !== null && ($figure = TextChecks::unsupportedFigure(TextChecks::withoutPhotoYears($caption), [])) !== null) {
            return 'The caption describes the photo and may state no figure or quantity except the year the photo was taken ("'.mb_substr($figure, 0, 40).'").';
        }

        return null;
    }

    /**
     * The same desk image asked for again with other alt text or caption (another story wants it as its cover). The
     * image's text is what readers see under every story that shows it, so it is changed only while no story shows the
     * image (as cover or in its body), no open package (submitted, verified or held) has it as cover, and the image was
     * not imported or changed in the last RETEXT_HOLD_HOURS. Otherwise the photo comes back with the words it has, and the
     * answer says so (texts_kept): both describe the same photo, the package records the words readers will see, and the
     * gates read them against its sources. No story's caption changes under it (review R2-37). The hold covers the stories of a run still being prepared: the runner imports every story's photo
     * before it submits any of them, so an image another story of the same run took has no open package yet, and its
     * text would otherwise change under that story between its check and its submission.
     *
     * @return array{0: Media, 1: bool} the photo, and whether it kept its words
     */
    private function retext(Media $media, string $alt, ?string $caption, User $desk): array
    {
        // The image row is locked while it is checked and changed, and NewsroomCovers::attach locks it while it compares
        // the text with the checked cover and puts it on a story: the two never interleave.
        [$media, $kept] = DB::transaction(function () use ($media, $alt, $caption) {
            $media = Media::query()->lockForUpdate()->findOrFail($media->id);
            $story = Article::query()->where('lead_media_id', $media->id)->value('id')
                ?? Article::query()->where('body', 'like', '%media:'.$media->id.'%')->get(['id', 'body'])
                    ->first(fn (Article $a) => preg_match('/\bmedia:'.$media->id.'(?!\d)/', (string) $a->body) === 1)?->id;
            $package = $story === null ? NewsroomPackage::query()->whereIn('status', [NewsroomPackage::SUBMITTED, NewsroomPackage::VERIFIED, NewsroomPackage::HELD])
                ->get(['id', 'payload'])->first(fn (NewsroomPackage $p) => (int) ($p->payload['image_media_id'] ?? 0) === (int) $media->id) : null;
            // A cover proposed for a live story and not yet attached or refused holds the text it was checked with.
            $cover = NewsroomCoverProposal::query()->where('media_id', $media->id)->whereIn('status', NewsroomCoverProposal::OPEN)
                ->where('created_at', '>=', now()->subHours(NewsroomCoverProposal::EXPIRES_AFTER_HOURS))->value('id');
            $recent = $media->updated_at !== null && $media->updated_at->gt(now()->subHours(self::RETEXT_HOLD_HOURS));
            if ($story !== null || $package !== null || $cover !== null || $recent) {
                return [$media, true];
            }
            $media->forceFill(['alt' => $alt, 'caption' => $caption])->save();

            return [$media, false];
        });
        if (! $kept) {
            $this->audit->record('newsroom.media_retexted', $media, [], $desk);
        }

        return [$media, $kept];
    }

    /**
     * A photo we have learns what it did not know; what it has stays (its point cuts the pictures of other stories).
     *
     * @param  array<string, string|int|bool>  $facts
     */
    private function complete(Media $media, array $facts, string $bytes, User $desk): void
    {
        $new = array_filter($facts, fn (string $fact) => $media->getAttribute($fact) === null, ARRAY_FILTER_USE_KEY);
        unset($new['news_only']);
        if (($facts['news_only'] ?? false) === true && $media->news_only !== true) {
            $this->newsOnly->mark($media, $desk);
        }
        $focus = $new['focus'] ?? null;
        unset($new['focus']);
        if ($new !== []) {
            $media->forceFill($new)->save();
        }
        if (is_string($focus) && ($path = tempnam(sys_get_temp_dir(), 'nm-focus-')) !== false) {
            try {
                file_put_contents($path, $bytes);
                $this->ingestor->focus($media, $path, $focus);
            } finally {
                @unlink($path);
            }
        }
        if ($new !== [] || $focus !== null) {
            $this->cache->bump();
        }
    }

    /** The one year the page gives for the photo; null when it gives none, two, only about one, or one that has not come yet. */
    private static function year(string $date): ?int
    {
        preg_match_all('/(?<!\d)(1[89]\d\d|20\d\d)(?!\d)/', $date, $m);
        $years = array_unique($m[1]);

        return count($years) !== 1 || (int) $years[0] > (int) now()->year || preg_match('/\b(?:circa|ca|about|before|after|between|unknown|upload\w*|publi\w+)\b/i', $date) === 1 ? null : (int) $years[0];
    }

    /**
     * A desk image left in staging because its scan was not clean (the scanner was down or failed): scan the same bytes
     * (same sha256 as the stored original) again, record the result, and approve the image when the scan now allows.
     */
    private function rescan(Media $media, string $bytes, User $desk): Media
    {
        $path = tempnam(sys_get_temp_dir(), 'nm-rescan-');
        if ($path === false || file_put_contents($path, $bytes) === false) {
            throw new \RuntimeException('Could not write a temporary file for the Commons image.');
        }
        try {
            $scan = $this->scanner->scan($path);
        } finally {
            @unlink($path);
        }
        $media->forceFill(['scan_status' => $scan['status'], 'scan_detail' => $scan['detail']])->save();
        $this->audit->record('media.rescanned', $media, ['scan' => $scan['status']], $desk);
        if ($scan['status'] === 'infected') {
            throw $this->refuse('The image was rejected by the malware scanner.');
        }
        if ($media->canBeApproved() && LicencePolicy::accepts($media->license)) {
            $media = $this->publisher->approve($media, $desk);
        }

        return $media;
    }

    /**
     * Where to download the file from: [scaled, address or null when Commons gave none we accept, host it must be on].
     *
     * A photo wider than download_width is taken as the copy Commons scales for iiurlwidth (thumburl), so a large
     * original (over the library's pixel limit, seen in the local end-to-end trial) still gives a cover. Commons serves
     * real scaled copies from thumb.wikimedia.org, in a width bucket (asked 2400, it answers a 3840-pixel copy). It never
     * scales up: for an original no wider than that bucket (most camera and phone photos, 2448 to 3840 pixels) thumburl is
     * the original itself on upload.wikimedia.org ("thumbnail_unscaled", checked with the live API on 2026-12-12). Such a
     * photo is taken like any original (the original's address, on upload.wikimedia.org, under the byte limit); before
     * this, every one of them was refused with "Commons did not give a file address on thumb.wikimedia.org" (seven covers
     * lost on 2026-12-11 and 2026-12-12). The allowed host follows the address Commons gave, and only these two hosts.
     *
     * @param  array<string, mixed>  $info
     * @return array{0: bool, 1: string|null, 2: string}
     */
    private static function fileAddress(array $info): array
    {
        $original = is_string($info['url'] ?? null) ? $info['url'] : '';
        $thumb = is_string($info['thumburl'] ?? null) ? $info['thumburl'] : null;
        if ((int) ($info['width'] ?? 0) > self::downloadWidth() && $thumb !== null) {
            if (str_starts_with($thumb, 'https://thumb.wikimedia.org/')) {
                return [true, $thumb, 'thumb.wikimedia.org'];
            }
            if (! str_starts_with($thumb, 'https://upload.wikimedia.org/')) {
                return [true, null, 'thumb.wikimedia.org or upload.wikimedia.org'];
            }
            // Unscaled: Commons answered with the original; fall through to the original's address.
        }

        return [false, str_starts_with($original, 'https://upload.wikimedia.org/') ? $original : null, 'upload.wikimedia.org'];
    }

    /** Widest copy taken from Commons; wider originals are downloaded as Commons' scaled copy of this width. */
    private static function downloadWidth(): int
    {
        return max(800, (int) config('newsroom_api.media.download_width', 2400));
    }

    /** @return array{0: array<string, mixed>, 1: string|null} the first imageinfo entry of the file, and the canonical title Commons gives */
    private function imageInfo(string $title): array
    {
        $url = config('newsroom_api.media.api').'?'.http_build_query([
            'action' => 'query', 'format' => 'json', 'formatversion' => 2, 'prop' => 'imageinfo', 'titles' => $title,
            'iiprop' => 'url|size|mime|extmetadata', 'iiextmetadatafilter' => 'LicenseShortName|LicenseUrl|Artist|Attribution|Restrictions|DateTimeOriginal|ImageDescription',
            'iiurlwidth' => self::downloadWidth(),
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

        $canonical = is_string($pageInfo['title'] ?? null) ? self::title($pageInfo['title']) : null;

        return [$pageInfo['imageinfo'][0], $canonical];
    }

    /** Commons metadata values are HTML: keep the text only. */
    private function plain(mixed $value): string
    {
        $text = html_entity_decode(strip_tags((string) (is_scalar($value) ? $value : '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * A Commons file title as MediaWiki reads it: percent-decoded, Unicode NFC, every run of spaces, underscores, no-break
     * and other Unicode spaces as one space, no space at either end or after "File:", first letter upper-case.
     */
    private static function title(string $raw): string
    {
        $title = rawurldecode($raw);
        if (class_exists(\Normalizer::class)) {
            $title = \Normalizer::normalize($title, \Normalizer::FORM_C) ?: $title;
        }
        if (! mb_check_encoding($title, 'UTF-8')) {
            return $title; // refused by import()
        }
        $title = trim((string) preg_replace('/[ _\x{00A0}\x{1680}\x{180E}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+/u', ' ', $title));
        if (str_starts_with($title, 'File:')) {
            $name = ltrim(mb_substr($title, 5));
            $title = 'File:'.mb_strtoupper(mb_substr($name, 0, 1)).mb_substr($name, 1);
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

    /**
     * "Photo: author, licence, via Wikimedia Commons", within the 200-character column: the author is shortened first. An
     * author who asks for a wording (the field Attribution of the page) gets it whole, or the name when it is too long for a
     * line or names nobody (only the licence and Wikimedia Commons); what the wording says itself is not said again.
     */
    private static function credit(string $artist, string $licence, string $asked): string
    {
        $asked = trim((string) preg_replace('/^(?:photo(?: by|:)|foto:|©)\s*/iu', '', $asked));
        $tail = ', '.self::fit($licence, 60).', via Wikimedia Commons';
        if (self::namesSomebody($asked) && mb_strlen($asked) <= 120) {
            return 'Photo: '.$asked.(str_contains($asked, self::fit($licence, 60)) ? '' : ', '.self::fit($licence, 60)).(str_contains($asked, 'Wikimedia Commons') ? '' : ', via Wikimedia Commons');
        }

        return 'Photo: '.self::fit($artist, min(120, 200 - mb_strlen('Photo: '.$tail))).$tail;
    }

    /** Whether a wording says more than the licence, its address and where the file lies. */
    private static function namesSomebody(string $asked): bool
    {
        $rest = preg_replace(['~https?://\S+~iu', '~\bcreative\s+commons\b|\bwikimedia(?:\s+commons)?\b|\bCC(?=[\s-]*(?:BY|0|zero|SA)\b)|\bpublic\s+domain\b~iu',
            '~\b(?:BY|SA|zero|attribution|share\s*alike|licen[cs]ed?|international|unported|generic|deed|under|the|via|from|on|by|photo|image|file|source|own\s+work|commons|this|work|is|see|above|below|required|GFDL|GNU\s+Free\s+Documentation)\b|\d+(?:\.\d+)*~iu'], ' ', $asked);

        return preg_match('/\p{L}/u', (string) $rest) === 1;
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
