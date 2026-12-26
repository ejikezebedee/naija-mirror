<?php

namespace App\Services\Shop\Care;

use App\Models\ShopCareFile;
use App\Services\AuditLogger;
use App\Services\Media\MalwareScanner;
use App\Services\Media\MediaIngestor;
use App\Services\Studio\Studio;
use App\Support\Tables;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Photos of returns and questions: checked for viruses, drawn anew without the place and camera in them, and kept privately. */
final class CareFiles
{
    public const MOST = 4;

    public const MAX_KB = 10240;

    private const TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    private const DIRECTORY = 'shop-care';

    public function __construct(private readonly MalwareScanner $scanner, private readonly AuditLogger $audit) {}

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return ['photos' => ['nullable', 'array', 'max:'.self::MOST], 'photos.*' => ['file', 'max:'.self::MAX_KB]];
    }

    /** @return array<string, string> */
    public static function words(): array
    {
        return ['photos.max' => 'Choose '.self::MOST.' photos at most.', 'photos.*' => 'A photo can have '.intdiv(self::MAX_KB, 1024).' MB at most.'];
    }

    /**
     * Photos that are on the disk, but not in the database yet: the caller saves them, or discards them when it stops.
     *
     * @param  array<int, UploadedFile>  $uploads
     * @return list<ShopCareFile>
     */
    public function take(array $uploads): array
    {
        $kept = [];
        try {
            foreach ($uploads as $upload) {
                $kept[] = $this->photo($upload);
            }
        } catch (ValidationException $no) {
            $this->discard($kept);
            throw $no;
        }

        return $kept;
    }

    /**
     * Writes them down. Each time as new rows: when the database makes the caller try again, the first ones are gone.
     *
     * @param  iterable<ShopCareFile>  $files
     * @param  array{return_id?: int, message_id?: int}  $owner
     */
    public function keep(iterable $files, array $owner): void
    {
        foreach ($files as $file) {
            $file->replicate()->fill($owner)->save();
        }
    }

    /**
     * One that cannot be deleted now is reported and never stops the rest; sweep() takes it later.
     *
     * @param  iterable<ShopCareFile>  $files
     */
    public function discard(iterable $files): void
    {
        foreach ($files as $file) {
            if (str_starts_with($file->path, self::DIRECTORY.'/')) {
                rescue(fn () => Storage::disk('local')->deleteDirectory(dirname($file->path)));
            }
        }
    }

    /** Every night: photos on the disk that belong to nothing. Those of today may still be on their way into the database. */
    public function sweep(): void
    {
        if (! Tables::ready('shop_return_events')) {
            return;
        }
        $disk = Storage::disk('local');
        foreach (array_chunk($disk->allFiles(self::DIRECTORY), 500) as $paths) {
            $known = ShopCareFile::query()->whereIn('path', $paths)->pluck('path')->all();
            foreach (array_diff($paths, $known) as $path) {
                // Only this one file: another one beside it may belong to somebody.
                rescue(fn () => $disk->lastModified($path) < now()->subDay()->getTimestamp() && $disk->delete($path)
                    && dirname($path) !== self::DIRECTORY && $disk->allFiles(dirname($path)) === [] && $disk->deleteDirectory(dirname($path)));
            }
        }
    }

    /** @param  Collection<int, ShopCareFile>  $files */
    public function delete(Collection $files): void
    {
        $this->discard($files);
        ShopCareFile::query()->whereKey($files->pluck('id')->all())->delete();
    }

    public function show(?ShopCareFile $file): BinaryFileResponse
    {
        abort_if($file === null || ! Storage::disk('local')->exists($file->path), 404);

        return response()->file(Storage::disk('local')->path($file->path), ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function photo(UploadedFile $upload): ShopCareFile
    {
        $path = (string) $upload->getRealPath();
        $type = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: '';
        $size = in_array($type, self::TYPES, true) ? @getimagesize($path) : false;
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw self::refuse('Choose JPEG, PNG or WebP photos.');
        }
        if ($size[0] * $size[1] > Studio::MOST_PIXELS) {
            throw self::refuse('A photo is too large. It can have '.(Studio::MOST_PIXELS / 1_000_000).' million dots at most.');
        }
        $free = @disk_free_space(Storage::disk('local')->path(''));
        if ($free !== false && $free < (int) config('shop.studio_free_bytes')) {
            throw self::refuse('We cannot take photos right now. Send your words without them.');
        }
        $scan = $this->scanner->scan($path);
        if ($scan['status'] === 'infected') {
            $this->audit->record('shop.file_rejected_malware', 'Photo for the shop', ['detail' => $scan['detail']]);
            throw self::refuse('The virus check refused a photo. Nothing was sent.');
        }
        if ($scan['status'] !== 'clean' && ! ($scan['status'] === 'unavailable' && config('media.allow_unscanned'))) {
            throw self::refuse('The photos could not be checked for viruses right now. Try again in a few minutes, or send your words without them.');
        }
        try {
            $image = MediaIngestor::decode($path, $type);
        } catch (ValidationException) {
            throw self::refuse('A photo could not be read. Choose another one.');
        }
        if (max(imagesx($image), imagesy($image)) > 1600) {
            $image = imagescale($image, max(1, (int) round(imagesx($image) * 1600 / max(imagesx($image), imagesy($image))))) ?: $image;
        }
        $disk = Storage::disk('local');
        $kept = self::DIRECTORY.'/'.Str::uuid().'/photo.jpg';
        $disk->makeDirectory(dirname($kept));
        if (! imagejpeg($image, $disk->path($kept), 85)) {
            $disk->deleteDirectory(dirname($kept));
            throw self::refuse('A photo could not be saved. Try again.');
        }

        return new ShopCareFile(['uuid' => (string) Str::uuid(), 'path' => $kept, 'size' => (int) $disk->size($kept)]);
    }

    private static function refuse(string $message): ValidationException
    {
        return ValidationException::withMessages(['photos' => $message]);
    }
}
