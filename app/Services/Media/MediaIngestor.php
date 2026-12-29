<?php

namespace App\Services\Media;

use App\Enums\Role;
use App\Models\Media;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\PhotoFocus;
use App\Support\ShareCard;
use App\Support\ShareImage;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Upload pipeline (all on the private disk until approval):
 *  1. content-sniffed MIME (finfo) must be an accepted raster type, independent of the file name;
 *  2. dimensions read from the header and checked against a pixel budget BEFORE decoding;
 *  3. malware scan of the original bytes;
 *  4. decode with GD, apply EXIF orientation, then re-encode. Re-encoding discards all
 *     metadata (EXIF/GPS/XMP/ICC comments) and any non-image payload appended to the file;
 *  5. derivatives at configured widths in AVIF/WebP/JPEG (as supported), never upscaled.
 */
class MediaIngestor
{
    public function __construct(private readonly MalwareScanner $scanner, private readonly AuditLogger $audit) {}

    /**
     * @param  list<int>|null  $duplicatesAmong  When given, only images uploaded by these accounts count as duplicates
     *                                           (advertisers: their own company's uploads), so an upload never reveals
     *                                           whether the same image sits in the newsroom library.
     */
    public function ingest(UploadedFile $file, User $uploader, array $meta = [], ?array $duplicatesAmong = null): Media
    {
        $path = $file->getRealPath();
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: '';
        $accepted = config('media.accepted_mimes');
        if (! array_key_exists($mime, $accepted)) {
            throw ValidationException::withMessages(['file' => 'Only JPEG, PNG and WebP images are accepted.']);
        }

        $info = @getimagesize($path);
        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            throw ValidationException::withMessages(['file' => 'The file could not be read as an image.']);
        }
        [$width, $height] = $info;
        if ($width * $height > config('media.max_pixels')) {
            throw ValidationException::withMessages(['file' => 'The image is too large (over '.number_format(config('media.max_pixels') / 1_000_000).' megapixels).']);
        }
        if ($width < config('media.min_width')) {
            throw ValidationException::withMessages(['file' => 'The image must be at least '.config('media.min_width').' pixels wide.']);
        }

        $existing = $this->existingCopy($file, $duplicatesAmong);
        if ($existing) {
            throw ValidationException::withMessages(['file' => 'This image is already in the library (media #'.$existing->id.').']);
        }

        $sha = hash_file('sha256', $path);
        $scan = $this->scanner->scan($path);
        if ($scan['status'] === 'infected') {
            $this->audit->record('media.rejected_malware', 'Upload by user #'.$uploader->id, ['detail' => $scan['detail']]);
            throw ValidationException::withMessages(['file' => 'The file was rejected by the malware scanner.']);
        }

        $uuid = (string) Str::uuid();
        $disk = Storage::disk('local');
        $disk->putFileAs('media-staging/'.$uuid, $file, 'original.'.$accepted[$mime]);

        $image = self::decode($path, $mime);
        $variants = $this->derivatives($image, 'media-staging/'.$uuid);
        $facts = Media::ready() ? array_intersect_key($meta, array_flip(Media::PHOTO_FACTS)) : [];
        if (Media::ready() && Media::query()->where('sha256', $sha)->where('news_only', true)->exists()) {
            $facts['news_only'] = true;
        }
        if (($point = PhotoFocus::read($facts['focus'] ?? null)) !== null) {
            $variants[] = $this->sharePicture($image, $point, 'media-staging/'.$uuid);
        }
        [$finalWidth, $finalHeight] = [imagesx($image), imagesy($image)];
        unset($image);

        $media = Media::create([
            'uuid' => $uuid,
            'status' => Media::STAGING,
            'original_name' => mb_substr(preg_replace('/[^\pL\pN._ -]+/u', '', $file->getClientOriginalName()) ?: 'image', 0, 200),
            'mime' => $mime,
            'size' => $file->getSize(),
            'width' => $finalWidth,
            'height' => $finalHeight,
            'sha256' => $sha,
            'alt' => $meta['alt'] ?? null,
            'caption' => $meta['caption'] ?? null,
            'credit' => $meta['credit'] ?? null,
            'license' => $meta['license'] ?? null,
            'source_url' => $meta['source_url'] ?? null,
            'scan_status' => $scan['status'],
            'scan_detail' => $scan['detail'],
            'variants' => $variants,
            'uploaded_by' => $uploader->id,
        ] + $facts);

        $this->audit->record('media.uploaded', $media, ['scan' => $scan['status']], $uploader);

        return $media;
    }

    /**
     * The library image (staged or approved) with exactly the same bytes as this upload, if any; with $uploaders, only
     * one uploaded by those accounts. Without $uploaders (the newsroom's own lookup), images uploaded by advertiser
     * accounts never count: their artwork is reviewed apart and must not stand in for, or block, a newsroom copy.
     *
     * @param  list<int>|null  $uploaders
     */
    public function existingCopy(UploadedFile $file, ?array $uploaders = null): ?Media
    {
        $sha = hash_file('sha256', (string) $file->getRealPath());

        return $sha === false ? null : Media::query()->where('sha256', $sha)
            ->whereIn('status', [Media::STAGING, Media::APPROVED])
            ->when($uploaders !== null, fn ($q) => $q->whereIn('uploaded_by', $uploaders))
            ->when($uploaders === null, fn ($q) => $q->whereNotIn('uploaded_by', User::query()->where('role', Role::Advertiser)->select('id')))
            ->oldest('id')->first();
    }

    /** Gives a picture that has none the point that stays in view, and with it the cut-out for link previews. */
    public function focus(Media $media, string $path, string $focus): void
    {
        $point = PhotoFocus::read($focus);
        if ($point === null || ! Media::ready() || filled($media->focus)) {
            return;
        }
        $variant = $this->sharePicture(self::decode($path, $media->mime), $point, $media->stagingPath());
        if ($media->status === Media::APPROVED) {
            $target = 'media/'.$media->uuid.'/'.basename($variant['path']);
            Storage::disk('public')->put($target, (string) Storage::disk('local')->get($variant['path']), 'public');
            $variant['path'] = $target;
        }
        $media->forceFill(['focus' => $focus, 'variants' => [...($media->variants ?? []), $variant]])->save();
    }

    /**
     * The picture a link preview shows, 1200 by 630 (never scaled up): a wide photo around the point, an upright one whole on
     * midnight blue, because the platforms cut from the middle, which takes the head off. Light enough for a chat app (ShareImage::MAX_BYTES).
     *
     * @param  array{0: float, 1: float}  $point
     * @return array{format: string, width: int, height: int, path: string}
     */
    private function sharePicture(GdImage $image, array $point, string $directory): array
    {
        [$wide, $high] = [imagesx($image), imagesy($image)];
        $whole = PhotoFocus::isUpright($wide, $high);
        $part = $whole ? ['x' => 0, 'y' => 0, 'width' => $wide, 'height' => $high] : PhotoFocus::cut($point, $wide, $high, ShareCard::WIDTH, ShareCard::HEIGHT);
        $height = $whole ? min(ShareCard::HEIGHT, $high) : (int) round(min(ShareCard::WIDTH, $part['width']) * $part['height'] / $part['width']);
        $width = $whole ? (int) round($height * ShareCard::WIDTH / ShareCard::HEIGHT) : min(ShareCard::WIDTH, $part['width']);
        $shown = $whole ? (int) round($height * $wide / $high) : $width;
        $cut = imagecreatetruecolor($width, $height);
        imagefill($cut, 0, 0, (int) ($whole ? imagecolorallocate($cut, ...PhotoFocus::MIDNIGHT) : imagecolorallocate($cut, 255, 255, 255)));
        imagecopyresampled($cut, $image, intdiv($width - $shown, 2), 0, $part['x'], $part['y'], $shown, $height, $part['width'], $part['height']);
        foreach ([82, 70, 55] as $quality) {
            ob_start();
            imageinterlace($cut, true);
            imagejpeg($cut, null, $quality);
            $bytes = (string) ob_get_clean();
            if (strlen($bytes) <= ShareImage::MAX_BYTES) {
                break;
            }
        }
        Storage::disk('local')->put($directory.'/share.jpg', $bytes);

        return ['format' => Media::SHARE, 'width' => $width, 'height' => $height, 'path' => $directory.'/share.jpg'];
    }

    /** The picture alone, the right way up, without anything else the file holds. */
    public static function decode(string $path, string $mime): GdImage
    {
        $image = @imagecreatefromstring((string) file_get_contents($path));
        if (! $image instanceof GdImage) {
            throw ValidationException::withMessages(['file' => 'The image data is corrupt or unsupported.']);
        }

        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $orientation = (int) (@exif_read_data($path)['Orientation'] ?? 1);
            $rotated = match ($orientation) {
                3 => imagerotate($image, 180, 0),
                6 => imagerotate($image, -90, 0),
                8 => imagerotate($image, 90, 0),
                default => null,
            };
            if ($rotated instanceof GdImage) {
                unset($image);
                $image = $rotated;
            }
        }

        imagepalettetotruecolor($image);
        imagealphablending($image, true);
        imagesavealpha($image, true);

        return $image;
    }

    /** @return list<array{format:string,width:int,height:int,path:string}> */
    private function derivatives(GdImage $image, string $directory): array
    {
        $disk = Storage::disk('local');
        $sourceWidth = imagesx($image);
        $sourceHeight = imagesy($image);
        $widths = array_values(array_unique(array_filter(config('media.widths'), fn (int $w) => $w <= $sourceWidth)));
        if ($widths === []) {
            $widths = [$sourceWidth];
        }

        $variants = [];
        foreach ($widths as $width) {
            $height = (int) round($width * $sourceHeight / $sourceWidth);
            $resized = imagescale($image, $width, $height, IMG_BICUBIC);
            if (! $resized instanceof GdImage) {
                continue;
            }

            foreach (config('media.formats') as $format) {
                $bytes = $this->encode($resized, $format);
                if ($bytes === null) {
                    continue;
                }
                $file = $directory.'/'.$width.'.'.($format === 'jpeg' ? 'jpg' : $format);
                $disk->put($file, $bytes);
                $variants[] = ['format' => $format, 'width' => $width, 'height' => $height, 'path' => $file];
            }
            unset($resized);
        }

        return $variants;
    }

    private function encode(GdImage $image, string $format): ?string
    {
        $quality = config('media.quality.'.$format);
        ob_start();
        $ok = match ($format) {
            'avif' => function_exists('imageavif') && @imageavif($image, null, $quality, 6),
            'webp' => function_exists('imagewebp') && @imagewebp($image, null, $quality),
            'jpeg' => $this->jpeg($image, $quality),
            default => false,
        };
        $bytes = ob_get_clean();

        return $ok && $bytes !== '' && $bytes !== false ? $bytes : null;
    }

    /** JPEG has no alpha: flatten onto white first. */
    private function jpeg(GdImage $image, int $quality): bool
    {
        $flat = imagecreatetruecolor(imagesx($image), imagesy($image));
        imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
        imagecopy($flat, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
        imageinterlace($flat, true);
        $ok = imagejpeg($flat, null, $quality);
        unset($flat);

        return $ok;
    }
}
