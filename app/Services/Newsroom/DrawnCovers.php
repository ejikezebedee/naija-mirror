<?php

namespace App\Services\Newsroom;

use App\Models\AuditLog;
use App\Models\Media;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Media\MalwareScanner;
use App\Services\Media\MediaIngestor;
use App\Services\Media\MediaPublisher;
use App\Services\Media\NewsOnly;
use App\Support\ShareCard;
use App\Support\StoryCover;
use Illuminate\Http\UploadedFile;

/**
 * POST /media/cover: a cover drawn by this server (StoryCover) for a story without a free photo. The caller sends only
 * the headline and the desk, never a picture. The drawing goes through the normal image pipeline (scan, re-encoding,
 * approval). The same headline and desk give the same picture, which is stored once; one an editor rejected is not
 * offered again.
 *
 * POST /media/graphic (take()): a picture our own news engine drew from the facts of a football story. It goes the same
 * way, is told by its licence word (GRAPHIC), and the gates accept it only in Transfer Mirror.
 */
class DrawnCovers
{
    /** How the licence of a graphic of our news engine begins in the media library. */
    public const GRAPHIC = 'Own graphic of The Naija Mirror';

    private const CREDIT = 'The Naija Mirror';

    public function __construct(
        private readonly MediaIngestor $ingestor,
        private readonly MediaPublisher $publisher,
        private readonly MalwareScanner $scanner,
        private readonly AuditLogger $audit,
        private readonly NewsOnly $newsOnly,
    ) {}

    /**
     * @return array{media: Media, created: bool}
     *
     * @throws NewsroomRefusal
     */
    public function make(string $headline, string $desk, User $system): array
    {
        if (($problem = TextChecks::plainTextProblem($headline)) !== null) {
            throw new NewsroomRefusal('The headline is shown as plain text, but '.$problem.'.', 'text_refused');
        }
        if (! StoryCover::drawable($headline)) {
            throw new NewsroomRefusal('This headline has letters the cover cannot show.', 'not_drawable');
        }

        $detail = ['desk' => $desk, 'headline' => self::headlineMark($headline)];
        $made = $this->store(StoryCover::png($headline, $desk), 'cover-'.$desk.'.png', 'image/png',
            ['alt' => StoryCover::alt($desk), 'caption' => null, 'credit' => self::CREDIT, 'license' => StoryCover::LICENCE, 'source_url' => null], 'newsroom.cover_drawn', $detail, $system);
        // Stored before, but not known for this headline: drawn before the log kept it, or for another one that looks the same.
        if (! $made['created'] && ! self::wasDrawn($made['media'], $detail)) {
            $this->audit->record('newsroom.cover_drawn', $made['media'], $detail, $system);
        }

        return $made;
    }

    /**
     * A finished graphic for a football story. Only a PNG or JPEG in the shape of a cover is taken, and readers get the
     * site's own copies of it. A photo in it is named by its number in the library, where POST /media put it with the
     * credit and the licence that Commons gives; nothing is believed about it that the caller says.
     *
     * @return array{media: Media, created: bool}
     *
     * @throws NewsroomRefusal
     */
    public function take(string $bytes, string $alt, ?int $photoId, User $system): array
    {
        if (($problem = CommonsImporter::textProblem($alt, null)) !== null) {
            throw new NewsroomRefusal($problem, 'text_refused');
        }
        $limits = (array) config('newsroom_api.media.graphic');
        if (strlen($bytes) > (int) $limits['max_bytes']) {
            throw new NewsroomRefusal('The picture is larger than '.intdiv((int) $limits['max_bytes'], 1_000_000).' MB.', 'too_big');
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $size = in_array($mime, ['image/png', 'image/jpeg'], true) ? @getimagesizefromstring($bytes) : false;
        if ($size === false) {
            throw new NewsroomRefusal('This is not a PNG or JPEG picture.', 'not_an_image');
        }
        [$width, $height] = $size;
        if ($width < (int) $limits['min_width'] || $width > 2 * $height || 2 * $width < 3 * $height || $width * $height > (int) $limits['max_pixels']) {
            throw new NewsroomRefusal('A cover is at least '.$limits['min_width'].' pixels wide, one and a half to two times as wide as high (such as 1600x900), and holds at most '
                .intdiv((int) $limits['max_pixels'], 1_000_000).' million pixels; this one is '.$width.'x'.$height.'.', 'wrong_size');
        }
        $photo = $photoId === null ? null : Media::query()->find($photoId);
        if ($photoId !== null && ($photo === null || (int) $photo->uploaded_by !== (int) $system->id || $photo->status !== Media::APPROVED
            || ! LicencePolicy::accepts($photo->license) || blank($photo->credit) || blank($photo->source_url))) {
            throw new NewsroomRefusal('The photo in the graphic must be an approved picture that this desk brought in through POST /media, with its credit, licence and source.', 'photo_refused');
        }

        // What holds for the photo holds for the graphic: its licence, and whether it is for news only. Stored before it is approved.
        $facts = $photo === null || ! Media::ready() ? [] : ['made_from_id' => $photo->id, 'licence_url' => $photo->licence_url, 'news_only' => $photo->isNewsOnly() ? true : null];
        $made = $this->store($bytes, 'graphic-'.substr(hash('sha256', $bytes), 0, 12).($mime === 'image/png' ? '.png' : '.jpg'), $mime, [
            'alt' => $alt,
            'caption' => $photo === null ? null : 'Graphic: The Naija Mirror, made with the photo credited here.',
            'credit' => $photo === null ? 'The Naija Mirror' : $photo->credit,
            'license' => mb_substr(self::GRAPHIC.($photo === null ? '' : ', with a photo under '.$photo->license), 0, 200),
            'source_url' => $photo?->source_url,
        ], 'newsroom.graphic_taken', ['photo' => $photo === null ? 'none' : 'media #'.$photo->id], $system, $facts);
        if (! $made['created'] && $facts !== []) {
            $made['media']->forceFill(array_filter($facts, fn (string $fact) => $fact !== 'news_only' && $made['media']->getAttribute($fact) === null, ARRAY_FILTER_USE_KEY))->save();
            if ($facts['news_only'] === true && $made['media']->news_only !== true) {
                $this->newsOnly->mark($made['media'], $system);
            }
        }

        return $made;
    }

    /**
     * The picture in the library, scanned, encoded again and approved: made once for the same bytes.
     *
     * @param  array{alt: string, caption: ?string, credit: ?string, license: string, source_url: ?string}  $meta
     * @param  array<string, mixed>  $detail
     * @param  array<string, string|int|bool|null>  $facts  Media::PHOTO_FACTS of a new picture
     * @return array{media: Media, created: bool}
     *
     * @throws NewsroomRefusal
     */
    private function store(string $bytes, string $name, string $mime, array $meta, string $event, array $detail, User $system, array $facts = []): array
    {
        $same = Media::query()->where('sha256', hash('sha256', $bytes))->where('uploaded_by', $system->id)->oldest('id')->get();
        if ($same->contains('status', Media::REJECTED)) {
            throw new NewsroomRefusal('An editor rejected this cover before; it is not offered again.', 'previously_rejected', 409);
        }
        $media = $same->first();
        if ($media !== null && $meta['license'] !== StoryCover::LICENCE && array_filter($meta, fn (?string $text, string $field) => $media->getAttribute($field) !== $text, ARRAY_FILTER_USE_BOTH) !== []) {
            throw new NewsroomRefusal('This picture is already in the library (media #'.$media->id.') with another alt text or another photo. Send the same, or another picture.', 'image_in_use', 409);
        }

        $path = tempnam(sys_get_temp_dir(), 'nm-cover-');
        if ($path === false || file_put_contents($path, $bytes) === false) {
            throw new \RuntimeException('Could not write a temporary file for the cover.');
        }
        try {
            $created = $media === null;
            if ($created) {
                $media = $this->ingestor->ingest(new UploadedFile($path, $name, $mime, null, true), $system, $meta + $facts);
                $this->audit->record($event, $media, $detail, $system);
            } elseif ($media->status === Media::STAGING && $media->scan_status !== 'clean') {
                $scan = $this->scanner->scan($path);
                $media->forceFill(['scan_status' => $scan['status'], 'scan_detail' => $scan['detail']])->save();
            }
        } finally {
            @unlink($path);
        }
        if ($media->status === Media::STAGING && $media->canBeApproved()) {
            $media = $this->publisher->approve($media, $system);
        }

        return ['media' => $media, 'created' => $created];
    }

    /**
     * Whether this picture is the cover this site drew of exactly this headline for this desk, with the words it was stored
     * with. The server wrote both into the audit log when it drew the cover. Drawing it again and comparing the files would
     * depend on the versions of GD and of the font in the container; the licence word alone can be changed in the library.
     */
    public static function isCoverOf(Media $media, string $headline, string $desk): bool
    {
        return self::isOurs($media) && $media->alt === StoryCover::alt($desk) && blank($media->caption) && $media->credit === self::CREDIT
            && self::wasDrawn($media, ['desk' => $desk, 'headline' => self::headlineMark($headline)]);
    }

    /** @param array{desk: string, headline: string} $detail */
    private static function wasDrawn(Media $media, array $detail): bool
    {
        return AuditLog::query()->where('event', 'newsroom.cover_drawn')->where('subject_type', class_basename($media))->where('subject_id', $media->id)
            ->where('context->desk', $detail['desk'])->where('context->headline', $detail['headline'])->exists();
    }

    /** The headline as the cover shows it, as a mark. */
    private static function headlineMark(string $headline): string
    {
        return hash('sha256', ShareCard::clean($headline));
    }

    /** Whether this picture is a graphic our news engine drew (take()). */
    public static function isGraphic(Media $media): bool
    {
        return str_starts_with((string) $media->license, self::GRAPHIC);
    }

    /** Whether this picture is one of our own drawings (the gates accept its licence only then). */
    public static function isOurs(Media $media): bool
    {
        return $media->license === StoryCover::LICENCE && blank($media->source_url) && $media->mime === 'image/png';
    }
}
