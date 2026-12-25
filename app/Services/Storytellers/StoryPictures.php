<?php

namespace App\Services\Storytellers;

use App\Models\Media;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Media\MalwareScanner;
use App\Services\Media\MediaIngestor;
use App\Services\Media\MediaPublisher;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

/**
 * Pictures of the Storytellers room. A picture is checked, scanned and drawn anew, and waits on the private disk. It
 * is a public picture (the newsroom's own media pipeline) only while readers can open its page: withdraw() takes the
 * public files away and the private original waits again. It always gets its own copy in the library, so taking it away
 * never takes another picture away.
 *
 * Files are never deleted straight away. Inside the database transaction letGo() writes down what must go; finish()
 * deletes it afterwards and forgets a line only when the files are really gone, so an error of the disk can neither keep
 * a story on the site nor leave a file that nobody knows of. New files are written down the same way before they are
 * made (expect), and the line goes with the change that uses them (settle). After a crash the clean-up finds them there.
 */
class StoryPictures
{
    public const DIRECTORY = 'storytellers';

    /** Every phone's usual photo fits (5712 x 4284). Decoded it takes 4 bytes a dot, about 100 of the 256 MB a page may use. */
    public const MOST_PIXELS = 25_000_000;

    private const MOST_SIDE = 2000;

    /** Nobody works this long on one picture. What is not in use by then was left behind. */
    private const MAKING_MINUTES = 60;

    private const LICENSE = 'Given for the Storytellers room only';

    public function __construct(private readonly MalwareScanner $scanner, private readonly MediaIngestor $ingestor, private readonly MediaPublisher $publisher, private readonly AuditLogger $audit) {}

    /** @return string where it waits on the private disk */
    public function keep(UploadedFile $upload, string $field): string
    {
        $refuse = fn (string $why) => ValidationException::withMessages([$field => $why]);
        $free = disk_free_space(Storage::disk('local')->path(''));
        if ($free !== false && $free < config('shop.studio_free_bytes')) {
            Log::error('The Storytellers room takes no more pictures: the disk is almost full.', ['free' => $free]);
            throw $refuse('Pictures cannot be saved right now. Send your story without one, or try again later.');
        }
        $path = (string) $upload->getRealPath();
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: '';
        $size = isset(config('media.accepted_mimes')[$mime]) ? @getimagesize($path) : false;
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw $refuse('Choose a JPEG, PNG or WebP picture.');
        }
        if ($size[0] * $size[1] > self::MOST_PIXELS) {
            throw $refuse('This picture is too large. It can have '.(self::MOST_PIXELS / 1_000_000).' megapixels at most. Choose a smaller size in your camera, or send your story without it.');
        }
        if (min($size[0], $size[1]) < config('media.min_width')) {
            throw $refuse('This picture is too small. It needs at least '.config('media.min_width').' dots on each side.');
        }
        $turned = $mime === 'image/jpeg' && function_exists('exif_read_data') ? (int) (@exif_read_data($path)['Orientation'] ?? 1) : 1;
        [$width, $height] = in_array($turned, [6, 8], true) ? [$size[1], $size[0]] : [$size[0], $size[1]];
        if ($width * min(1, self::MOST_SIDE / $height) < config('media.min_width')) {
            throw $refuse('This picture is too long and narrow. Cut it shorter and try again.');
        }
        $scan = $this->scanner->scan($path);
        if ($scan['status'] === 'infected') {
            $this->audit->record('storytellers.picture_rejected_malware', 'Upload for a story', ['detail' => $scan['detail']], null, false);
            throw $refuse('The virus check refused this picture. Nothing was saved.');
        }
        if ($scan['status'] !== 'clean' && ! ($scan['status'] === 'unavailable' && config('media.allow_unscanned'))) {
            throw $refuse('The picture could not be checked for viruses right now. Try again in a few minutes.');
        }

        try {
            return Cache::lock('storytellers:picture', 60)->block(10, fn (): string => $this->draw($path, $turned, $field));
        } catch (LockTimeoutException) {
            throw $refuse('Many pictures are arriving right now. Try again in a moment.');
        }
    }

    /**
     * Only what is seen stays: no place, no camera, nothing hidden behind the picture. It is made small first and turned
     * the right way up afterwards, because turning a large one takes twice the memory (MediaIngestor::decode).
     */
    private function draw(string $path, int $turned, string $field): string
    {
        $image = @imagecreatefromstring((string) file_get_contents($path));
        if ($image === false) {
            throw ValidationException::withMessages([$field => 'This picture could not be read. Choose another one.']);
        }
        $scale = min(1, self::MOST_SIDE / max(imagesx($image), imagesy($image)));
        [$width, $height] = [max(1, (int) round(imagesx($image) * $scale)), max(1, (int) round(imagesy($image) * $scale))];
        $flat = imagecreatetruecolor($width, $height);
        imagefill($flat, 0, 0, (int) imagecolorallocate($flat, 255, 255, 255));
        imagecopyresampled($flat, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));
        unset($image);
        $flat = match ($turned) {
            3 => imagerotate($flat, 180, 0),
            6 => imagerotate($flat, -90, 0),
            8 => imagerotate($flat, 90, 0),
            default => $flat,
        };
        $kept = self::DIRECTORY.'/'.Str::uuid().'.jpg';
        $disk = Storage::disk('local');
        $disk->makeDirectory(self::DIRECTORY);
        $this->expect('local', $kept);
        if ($flat === false || ! imagejpeg($flat, $disk->path($kept), 90)) {
            $this->discard([$kept]);
            throw ValidationException::withMessages([$field => 'The picture could not be saved. Try again.']);
        }

        return $kept;
    }

    /**
     * Makes the library copy of a waiting picture, with every size of it; nobody sees it before link(). This is the slow
     * part, so it belongs outside a transaction. A picture that was on the site before is only copied.
     */
    public function prepare(string $path, User $user, string $alt, string $credit): Media
    {
        $uuid = (string) Str::uuid();
        $this->expect('local', 'media-staging/'.$uuid);
        $this->expect('public', 'media/'.$uuid);
        try {
            return $this->copied($path, $uuid, $user, ['alt' => $alt, 'credit' => $credit, 'license' => self::LICENSE])
                ?? $this->drawn($path, $uuid, $user, ['alt' => $alt, 'credit' => $credit, 'license' => self::LICENSE]);
        } catch (\Throwable $e) {
            rescue(fn () => $this->discard(self::places($uuid)));
            throw $e;
        }
    }

    /** @param  array<string, string>  $about */
    private function drawn(string $path, string $uuid, User $user, array $about): Media
    {
        $file = new UploadedFile(Storage::disk('local')->path($path), 'story-picture.jpg', 'image/jpeg', null, true);
        Str::createUuidsUsing(fn () => Uuid::fromString($uuid)); // the library must use the name written down before
        try {
            return $this->ingestor->ingest($file, $user, $about, []);
        } finally {
            Str::createUuidsNormally();
        }
    }

    /**
     * The same files under a new name, so nothing that still deletes the earlier copy can reach this one.
     *
     * @param  array<string, string>  $about
     * @return Media|null nothing when it was never drawn or the library does not know it any more
     */
    private function copied(string $path, string $uuid, User $user, array $about): ?Media
    {
        $old = preg_match('~^media-staging/([0-9a-f-]{36})/original\.jpg$~D', $path, $match) === 1 ? Media::query()->where('uuid', $match[1])->first() : null;
        $disk = Storage::disk('local');
        $files = $old === null ? [] : $disk->files(dirname($path));
        $variants = [];
        foreach ($files as $file) {
            if (preg_match('~^(\d+)\.(avif|webp|jpg)$~D', basename($file), $size) === 1) {
                $variants[] = ['format' => $size[2] === 'jpg' ? 'jpeg' : $size[2], 'width' => (int) $size[1], 'height' => $old->heightFor((int) $size[1]), 'path' => 'media-staging/'.$uuid.'/'.basename($file)];
            }
        }
        if ($variants === []) {
            return null;
        }
        $order = array_flip(config('media.formats')); // as the library lists them
        usort($variants, fn (array $a, array $b) => [$a['width'], $order[$a['format']] ?? 9] <=> [$b['width'], $order[$b['format']] ?? 9]);
        foreach ($files as $file) {
            $disk->copy($file, 'media-staging/'.$uuid.'/'.basename($file));
        }
        $media = Media::query()->create($old->only(['mime', 'size', 'width', 'height', 'scan_status', 'scan_detail']) + $about + ['uuid' => $uuid, 'status' => Media::STAGING,
            'original_name' => 'story-picture.jpg', 'sha256' => hash_file('sha256', $disk->path($path)), 'variants' => $variants, 'uploaded_by' => $user->id]);
        $this->audit->record('media.uploaded', $media, ['copy_of' => $old->id], $user);

        return $media;
    }

    /** Part of the change that shows it. With $waits it stops in the media library until somebody else approves it. */
    public function link(Media $media, User $user, bool $waits): void
    {
        $this->settle(...self::places($media->uuid));
        if (! $waits) {
            $this->publisher->approve($media, $user);
        }
    }

    /** @return list<string> where the files of a library picture are */
    public static function places(string $uuid): array
    {
        return ['media-staging/'.$uuid, 'media/'.$uuid];
    }

    /**
     * Takes a public picture (or one that waits in the library) back to the private disk.
     *
     * @return string|null where it waits now; nothing when it was refused in the library or its file is lost
     */
    public function withdraw(Media $media): ?string
    {
        $original = 'media-staging/'.$media->uuid.'/original.jpg';
        $kept = $media->status !== Media::REJECTED && Storage::disk('local')->exists($original);
        $this->empty($media, 'Taken off the site with the page it belonged to');
        $this->letGo('public', 'media/'.$media->uuid);
        if (! $kept) {
            $this->letGo('local', 'media-staging/'.$media->uuid);
        }

        return $kept ? $original : null;
    }

    /** The picture goes for good, wherever it was used. */
    public function erase(?Media $media): void
    {
        if ($media !== null) {
            $this->empty($media, 'Removed with the story it belonged to');
            $this->letGo('public', 'media/'.$media->uuid);
            $this->letGo('local', 'media-staging/'.$media->uuid);
        }
    }

    /** Its line in the library stays and says why it is empty. */
    private function empty(Media $media, string $why): void
    {
        $media->forceFill(['status' => Media::REJECTED, 'variants' => [], 'original_name' => 'removed', 'sha256' => hash('sha256', $media->uuid), 'alt' => null, 'caption' => null,
            'credit' => null, 'source_url' => null, 'rejection_reason' => $why])->save();
    }

    /** A waiting picture that is not needed any more. */
    public function forget(?string $path): void
    {
        if ($path !== null) {
            $this->letGo('local', str_starts_with($path, 'media-staging/') ? dirname($path) : $path);
        }
    }

    public function letGo(string $disk, string $path): void
    {
        DB::table('storyteller_leftovers')->insert(['disk' => $disk, 'path' => $path, 'created_at' => now()]);
    }

    /** Written down before the file is made, and never inside the change that will use it. */
    private function expect(string $disk, string $path): void
    {
        DB::table('storyteller_leftovers')->insert(['disk' => $disk, 'path' => $path, 'created_at' => now(), 'making_until' => now()->addMinutes(self::MAKING_MINUTES)]);
    }

    /** The files are in use now. Belongs into the same transaction as the row that names them. */
    public function settle(string ...$paths): void
    {
        DB::table('storyteller_leftovers')->whereIn('path', $paths)->whereNotNull('making_until')->delete();
    }

    /**
     * After every change, done or failed: what was made for it and is not in use goes. A file in use has no line any more.
     *
     * @param  list<string>  $paths
     */
    public function discard(array $paths): void
    {
        DB::table('storyteller_leftovers')->whereIn('path', $paths)->whereNotNull('making_until')->update(['making_until' => null]);
        $this->finish();
    }

    /** Deletes what must go. It never fails: what cannot be deleted now is tried again by the next change and every day. */
    public function finish(): void
    {
        rescue(function (): void {
            foreach (self::due()->orderBy('id')->limit(500)->get() as $line) {
                if (rescue(fn () => self::isGone((string) $line->disk, (string) $line->path), false)) {
                    DB::table('storyteller_leftovers')->delete($line->id);
                }
            }
        });
    }

    /** How many deletions are not finished. */
    public static function leftovers(): int
    {
        return self::due()->count();
    }

    private static function due(): Builder
    {
        return DB::table('storyteller_leftovers')->where(fn (Builder $q) => $q->whereNull('making_until')->orWhere('making_until', '<', now()));
    }

    private static function isGone(string $disk, string $path): bool
    {
        if ($disk === 'card') {
            File::delete(File::glob(StoryDesk::cards().'/'.(int) $path.'-*.jpg'));

            return File::glob(StoryDesk::cards().'/'.(int) $path.'-*.jpg') === [];
        }
        if (preg_match('~^(?:media|media-staging)/[0-9a-f-]{36}$|^'.self::DIRECTORY.'/[0-9a-f-]{36}\.jpg$~D', $path) !== 1) {
            return false; // never a folder of somebody else
        }
        // A library picture that no change took into use: a withdrawn one is marked as rejected.
        Media::query()->where('uuid', basename($path))->where('status', '!=', Media::REJECTED)->delete();
        $files = Storage::disk($disk);
        str_ends_with($path, '.jpg') ? $files->delete($path) : $files->deleteDirectory($path);

        return ! $files->exists($path);
    }
}
