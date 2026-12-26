<?php

namespace App\Services\Shop;

use App\Models\Product;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Media\MalwareScanner;
use App\Services\Shop\Files\Versions;
use Illuminate\Http\File;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** The files buyers download: checked for viruses and kept on the private disk, never at a public address. */
final class ProductFiles
{
    public const TYPES = ['mp3', 'm4a', 'wav', 'flac', 'zip', 'pdf', 'epub', 'mp4', 'jpg', 'png'];

    public const SOUND = ['mp3', 'm4a'];

    /** What everyone may open before buying: some pages or a picture. */
    public const PREVIEW = ['pdf', 'jpg', 'png'];

    public const MAX_PREVIEW_BYTES = 10 * 1048576;

    public const MAX_SAMPLE_BYTES = 2 * 1048576;

    private const DIRECTORY = 'shop-files';

    public function __construct(private readonly MalwareScanner $scanner, private readonly AuditLogger $audit) {}

    public static function maxBytes(): int
    {
        return (int) config('media.max_audio_kb') * 1024;
    }

    /** Keeps an uploaded file and returns the code the product form sends back with it. */
    public function accept(string $path, string $originalName, User $uploader): string
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (! in_array($extension, self::TYPES, true)) {
            throw self::fail('Choose one of these kinds of file: '.implode(', ', self::TYPES).'. For several files, put them in one zip.');
        }
        $scan = $this->scanner->scan($path);
        if ($scan['status'] === 'infected') {
            $this->audit->record('shop.file_rejected_malware', 'Upload by user #'.$uploader->id, ['detail' => $scan['detail']]);
            throw self::fail('The virus check refused this file. It was not saved.');
        }
        if ($scan['status'] !== 'clean' && ! ($scan['status'] === 'unavailable' && config('media.allow_unscanned'))) {
            throw self::fail('The file could not be checked for viruses right now, so it was not saved. Try again in a few minutes.');
        }
        $token = (string) Str::uuid();
        $name = trim((string) preg_replace('/[^\pL\pN._ ()-]+/u', '', pathinfo($originalName, PATHINFO_FILENAME)));
        $size = (int) filesize($path);
        $stored = Storage::disk('local')->putFileAs(self::DIRECTORY.'/'.$token, new File($path), 'file.'.$extension);
        if ($stored === false) {
            throw self::fail('The file could not be saved on the server. Try again.');
        }
        Cache::put(self::key($uploader, $token), ['file_path' => $stored, 'file_name' => (mb_substr($name, 0, 150) ?: 'download').'.'.$extension, 'file_size' => $size], now()->addDay());

        return $token;
    }

    /** @return array{file_path: string, file_name: string, file_size: int}|null */
    public function uploaded(User $uploader, string $token): ?array
    {
        return Cache::get(self::key($uploader, $token));
    }

    /** The same content: somebody chose the song itself as its sample. */
    public function same(string $path, ?string $other): bool
    {
        $disk = Storage::disk('local');

        return $other !== null && $disk->exists($path) && $disk->exists($other) && $disk->size($path) === $disk->size($other) && hash_file('sha256', $disk->path($path)) === hash_file('sha256', $disk->path($other));
    }

    /** Unless a product still uses it: the same upload can be saved twice by a form that was sent again. */
    public function delete(?string $path): void
    {
        if ($path !== null && ! Product::query()->where('file_path', $path)->orWhere('sample_path', $path)->exists() && ! Versions::uses($path) && str_starts_with($path, self::DIRECTORY.'/')) {
            Storage::disk('local')->deleteDirectory(dirname($path));
        }
    }

    /** Files uploaded into a form that was never saved. */
    public function prune(): void
    {
        $disk = Storage::disk('local');
        $used = Product::query()->toBase()->get(['file_path', 'sample_path'])->flatMap(fn (object $p) => [$p->file_path, $p->sample_path])->merge(Versions::paths())->filter()->flip();
        foreach ($disk->allFiles(self::DIRECTORY) as $file) {
            if (! $used->has($file) && $disk->lastModified($file) < now()->subDays(2)->getTimestamp()) {
                $this->delete($file);
            }
        }
    }

    private static function key(User $uploader, string $token): string
    {
        return 'shop-file:'.$uploader->id.':'.$token;
    }

    private static function fail(string $message): ValidationException
    {
        return ValidationException::withMessages(['file' => $message]);
    }
}
