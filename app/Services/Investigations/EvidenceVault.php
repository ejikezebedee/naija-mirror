<?php

namespace App\Services\Investigations;

use App\Models\InvestigationEvidence;
use App\Services\Media\MalwareScanner;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Evidence files: type checked by content (not by name), scanned for malware, then stored encrypted with the
 * application key on the private disk. They are only ever read back through the application by a team member.
 */
class EvidenceVault
{
    /** 15 MB: inside the production PHP limits (upload_max_filesize 16M, post_max_size 20M, see Dockerfile). */
    public const MAX_BYTES = 15 * 1024 * 1024;

    /** Accepted types, detected from the file content. */
    public const TYPES = [
        'application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'text/plain' => 'txt', 'text/csv' => 'csv',
        'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/x-m4a' => 'm4a', 'video/mp4' => 'mp4',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    ];

    public function __construct(private readonly MalwareScanner $scanner) {}

    /** Fills the file fields of $evidence (not saved). */
    public function store(UploadedFile $file, InvestigationEvidence $evidence): void
    {
        $path = (string) $file->getRealPath();
        $size = (int) filesize($path);
        if ($size <= 0 || $size > self::MAX_BYTES) {
            throw ValidationException::withMessages(['file' => 'The file must be smaller than 15 MB.']);
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (! array_key_exists($mime, self::TYPES)) {
            throw ValidationException::withMessages(['file' => 'This kind of file is not accepted ('.$mime.'). Use PDF, Word, Excel, CSV, text, an image, audio or MP4.']);
        }
        $scan = $this->scanner->scan($path);
        if ($scan['status'] === 'infected') {
            throw ValidationException::withMessages(['file' => 'The malware scanner rejected this file. It was not saved.']);
        }
        if ($scan['status'] !== 'clean' && ! ($scan['status'] === 'unavailable' && config('media.allow_unscanned'))) {
            throw ValidationException::withMessages(['file' => 'The file could not be checked for malware right now, so it was not saved. Try again in a few minutes.']);
        }

        $contents = (string) file_get_contents($path);
        $target = 'investigations/'.$evidence->investigation_id.'/'.Str::uuid().'.bin';
        Storage::disk('local')->put($target, Crypt::encryptString($contents));

        $evidence->file_path = $target;
        $evidence->file_name = mb_substr(preg_replace('/[^\pL\pN._ ()-]+/u', '', $file->getClientOriginalName()) ?: 'evidence.'.self::TYPES[$mime], 0, 200);
        $evidence->mime = $mime;
        $evidence->size = $size;
        $evidence->sha256 = hash('sha256', $contents);
    }

    /** The decrypted file contents. */
    public function read(InvestigationEvidence $evidence): string
    {
        abort_if($evidence->file_path === null || ! Storage::disk('local')->exists($evidence->file_path), 404);

        return Crypt::decryptString((string) Storage::disk('local')->get($evidence->file_path));
    }

    /** Remove a stored file whose evidence record could not be saved. */
    public function discard(InvestigationEvidence $evidence): void
    {
        if ($evidence->file_path !== null) {
            Storage::disk('local')->delete($evidence->file_path);
        }
    }
}
