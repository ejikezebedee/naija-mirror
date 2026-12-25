<?php

namespace App\Services\Shop\Suppliers;

use App\Models\Supplier;
use App\Models\SupplierFile;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Media\MalwareScanner;
use App\Services\Media\MediaIngestor;
use App\Services\Studio\Studio;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Suppliers' papers and photos of quality checks: checked for viruses and kept on the private disk. */
final class SupplierFiles
{
    public const MAX_KB = 10240;

    public const MOST_PHOTOS = 6;

    private const PAPERS = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    private const PHOTOS = ['image/jpeg', 'image/png', 'image/webp'];

    private const DIRECTORY = 'supplier-files';

    public function __construct(private readonly MalwareScanner $scanner, private readonly AuditLogger $audit) {}

    public function paper(Supplier $supplier, UploadedFile $upload, string $kind, ?string $until, User $user): SupplierFile
    {
        $path = (string) $upload->getRealPath();
        $type = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: '';
        if (! isset(self::PAPERS[$type])) {
            throw self::refuse('file', 'Choose a PDF, a JPEG or a PNG.');
        }
        $this->scan($path, 'file', $user);
        $name = mb_substr(trim((string) preg_replace('/[^\pL\pN._ ()-]+/u', '', pathinfo($upload->getClientOriginalName(), PATHINFO_FILENAME))), 0, 150) ?: 'Paper';
        $kept = self::DIRECTORY.'/'.Str::uuid().'/file.'.self::PAPERS[$type];
        if (! Storage::disk('local')->put($kept, (string) file_get_contents($path))) {
            throw self::refuse('file', 'The file could not be saved on the server. Try again.');
        }
        $file = $supplier->files()->create(['kind' => $kind, 'name' => $name.'.'.self::PAPERS[$type], 'path' => $kept, 'type' => $type, 'size' => (int) filesize($path), 'sha256' => (string) hash_file('sha256', $path), 'valid_until' => $until, 'user_id' => $user->id]);
        $this->audit->record('shop.supplier_file_added', $supplier, ['kind' => $kind]);

        return $file;
    }

    /** Drawn anew and made smaller: the place and the camera a phone writes into a photo are not kept. The caller saves the row. */
    public function photo(UploadedFile $upload, User $user): SupplierFile
    {
        $path = (string) $upload->getRealPath();
        $type = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: '';
        $size = in_array($type, self::PHOTOS, true) ? @getimagesize($path) : false;
        if ($size === false) {
            throw self::refuse('photos', 'Choose JPEG, PNG or WebP photos.');
        }
        if ($size[0] * $size[1] > Studio::MOST_PIXELS) {
            throw self::refuse('photos', 'A photo is too large. It can have '.(Studio::MOST_PIXELS / 1_000_000).' million dots at most.');
        }
        $this->scan($path, 'photos', $user);
        $image = MediaIngestor::decode($path, $type);
        if (max(imagesx($image), imagesy($image)) > 1600) {
            $image = imagescale($image, max(1, (int) round(imagesx($image) * 1600 / max(imagesx($image), imagesy($image))))) ?: $image;
        }
        $disk = Storage::disk('local');
        $kept = self::DIRECTORY.'/'.Str::uuid().'/photo.jpg';
        $disk->makeDirectory(dirname($kept));
        if (! imagejpeg($image, $disk->path($kept), 85)) {
            $disk->deleteDirectory(dirname($kept));
            throw self::refuse('photos', 'A photo could not be saved. Try again.');
        }

        return new SupplierFile(['kind' => 'photo', 'name' => 'photo.jpg', 'path' => $kept, 'type' => 'image/jpeg', 'size' => (int) $disk->size($kept), 'sha256' => (string) hash_file('sha256', $disk->path($kept)), 'user_id' => $user->id]);
    }

    public function delete(SupplierFile $file): void
    {
        $file->delete();
        $this->discard($file);
    }

    public function discard(SupplierFile $file): void
    {
        if (str_starts_with($file->path, self::DIRECTORY.'/')) {
            Storage::disk('local')->deleteDirectory(dirname($file->path));
        }
    }

    private function scan(string $path, string $field, User $user): void
    {
        $scan = $this->scanner->scan($path);
        if ($scan['status'] === 'infected') {
            $this->audit->record('shop.file_rejected_malware', 'Upload by user #'.$user->id, ['detail' => $scan['detail']]);
            throw self::refuse($field, 'The virus check refused this file. It was not saved.');
        }
        if ($scan['status'] !== 'clean' && ! ($scan['status'] === 'unavailable' && config('media.allow_unscanned'))) {
            throw self::refuse($field, 'The file could not be checked for viruses right now, so it was not saved. Try again in a few minutes.');
        }
    }

    private static function refuse(string $field, string $message): ValidationException
    {
        return ValidationException::withMessages([$field => $message]);
    }
}
