<?php

namespace App\Services\Media;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Receives a large file in parts from the newsroom forms (podcast audio, video).
 *
 * Why parts: an episode or video can be hundreds of MB. Sent in one request it would need very large PHP/nginx body
 * limits for every route, and the Traefik proxy in front of the site ends any request that takes longer than
 * 60 seconds to arrive. Each part is a small, quick request; the last one returns the reassembled file for the
 * caller to check and store.
 *
 * Parts are appended in order to a private file per user and upload id; a part that was already received (a retry
 * after a network hiccup) is accepted without being appended twice. Unfinished uploads older than a day are removed
 * when a new upload starts. Errors are ValidationExceptions under $field, worded for a non-technical editor.
 */
class ChunkedUpload
{
    /**
     * @param  string  $area  storage directory under the local disk (e.g. "podcast-uploads")
     * @param  string  $noun  what is being uploaded, for messages ("audio file", "video")
     * @param  string  $tooLarge  the message for a file over $maxBytes
     * @return array{complete: false, received: int, total: int}|array{complete: true, path: string, name: string}
     */
    public function receive(Request $request, string $area, int $maxBytes, int $chunkKb, string $noun, string $tooLarge, string $field): array
    {
        $chunkBytes = $chunkKb * 1024;
        $maxChunks = (int) ceil($maxBytes / $chunkBytes) + 1;
        $lost = 'Part of the '.$noun.' did not arrive. Check your connection and try again.';
        // Malformed requests fail with errors under each field's own name (Laravel's normal validation response).
        $data = $request->validate([
            'upload_id' => ['required', 'uuid'],
            'index' => ['required', 'integer', 'min:0', 'max:'.$maxChunks],
            'total' => ['required', 'integer', 'min:1', 'max:'.$maxChunks],
            'size' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:255'],
            'chunk' => ['required', 'file', 'max:'.($chunkKb + 64)],
        ], ['chunk.required' => $lost, 'chunk.file' => $lost, 'chunk.uploaded' => $lost]);

        $size = (int) $data['size'];
        $index = (int) $data['index'];
        $total = (int) $data['total'];
        $interrupted = 'The upload was interrupted. Choose the '.$noun.' again.';
        if ($size > $maxBytes) {
            $this->fail($tooLarge, $field);
        }
        if ($total !== (int) ceil($size / $chunkBytes) || $index >= $total) {
            $this->fail($interrupted, $field);
        }

        $disk = Storage::disk('local');
        $directory = $area.'/'.$request->user()->id;
        $part = $directory.'/'.strtolower($data['upload_id']).'.part';
        $absolute = $disk->path($part);

        if ($index === 0) {
            $this->pruneStale($area);
            $this->limitOpen($directory);
            $disk->makeDirectory($directory);
            file_put_contents($absolute, '');
        } elseif (! is_file($absolute)) {
            $this->fail($interrupted, $field);
        }

        $offset = $index * $chunkBytes;
        $expected = $index < $total - 1 ? $chunkBytes : $size - $offset;
        $chunk = $request->file('chunk');
        if ((int) $chunk->getSize() !== $expected) {
            $this->fail('Part of the '.$noun.' arrived incomplete. Check your connection and try again.', $field);
        }

        clearstatcache(true, $absolute);
        $current = (int) filesize($absolute);
        if ($current === $offset) {
            $in = fopen((string) $chunk->getRealPath(), 'rb');
            $out = fopen($absolute, 'ab');
            if ($in === false || $out === false) {
                $this->fail('The '.$noun.' could not be saved on the server. Please try again.', $field);
            }
            stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);
        } elseif ($current !== $offset + $expected) {
            // Not a retry of the last part either: parts arrived out of order. Start again.
            @unlink($absolute);
            $this->fail($interrupted, $field);
        }

        if ($index < $total - 1) {
            return ['complete' => false, 'received' => $index + 1, 'total' => $total];
        }

        return ['complete' => true, 'path' => $absolute, 'name' => (string) $data['name']];
    }

    /** One person keeps at most two unfinished uploads per area: starting another removes the oldest. */
    private function limitOpen(string $directory): void
    {
        $disk = Storage::disk('local');
        $open = collect($disk->files($directory))->filter(fn ($f) => str_ends_with($f, '.part'))
            ->sortByDesc(fn ($f) => $disk->lastModified($f))->values();
        foreach ($open->slice(1) as $file) {
            $disk->delete($file);
        }
    }

    /** Unfinished uploads (anyone's) that are more than a day old. Paths are built only from the user id and a validated UUID. */
    private function pruneStale(string $area): void
    {
        $disk = Storage::disk('local');
        foreach ($disk->allFiles($area) as $file) {
            if (str_ends_with($file, '.part') && $disk->lastModified($file) < now()->subDay()->getTimestamp()) {
                $disk->delete($file);
            }
        }
    }

    private function fail(string $message, string $field): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
