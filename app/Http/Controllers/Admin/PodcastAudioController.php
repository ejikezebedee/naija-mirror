<?php

namespace App\Http\Controllers\Admin;

use App\Services\Media\AudioIngestor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Receives podcast audio in parts (config media.audio_chunk_kb, 4 MB by default) from the article form.
 *
 * Why parts: an episode can be hundreds of MB. Sent in one request it would need very large PHP/nginx body limits
 * for every route, and the Traefik proxy in front of the site ends any request that takes longer than 60 seconds
 * to arrive. Each part is a small, quick request; the last one reassembles the file and passes it through
 * AudioIngestor (MIME sniffing, format check, duplicate reuse, malware scan) exactly like a direct upload.
 *
 * Parts are appended in order to a private file per user and upload id; a part that was already received (a retry
 * after a network hiccup) is accepted without being appended twice. Unfinished uploads older than a day are removed
 * when the same user starts a new one.
 */
class PodcastAudioController
{
    public function __construct(private readonly AudioIngestor $ingestor) {}

    public function chunk(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->canAccess('media.upload'), 403);

        $chunkBytes = (int) config('media.audio_chunk_kb') * 1024;
        $maxChunks = (int) ceil(AudioIngestor::maxBytes() / $chunkBytes) + 1;
        $data = $request->validate([
            'upload_id' => ['required', 'uuid'],
            'index' => ['required', 'integer', 'min:0', 'max:'.$maxChunks],
            'total' => ['required', 'integer', 'min:1', 'max:'.$maxChunks],
            'size' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:255'],
            'chunk' => ['required', 'file', 'max:'.((int) config('media.audio_chunk_kb') + 64)],
        ], [
            'chunk.required' => 'Part of the audio file did not arrive. Check your connection and try again.',
            'chunk.file' => 'Part of the audio file did not arrive. Check your connection and try again.',
            'chunk.uploaded' => 'Part of the audio file did not arrive. Check your connection and try again.',
        ]);

        $size = (int) $data['size'];
        $index = (int) $data['index'];
        $total = (int) $data['total'];
        if ($size > AudioIngestor::maxBytes()) {
            return $this->refuse('The audio file is too large: the limit is '.AudioIngestor::maxLabel().'. Export it at a lower quality (for example MP3 at 128 kbps) and try again.');
        }
        if ($total !== (int) ceil($size / $chunkBytes) || $index >= $total) {
            return $this->refuse('The upload was interrupted. Choose the audio file again.');
        }

        $disk = Storage::disk('local');
        $directory = 'podcast-uploads/'.$user->id;
        $part = $directory.'/'.strtolower($data['upload_id']).'.part';
        $absolute = $disk->path($part);

        if ($index === 0) {
            $this->pruneStale();
            $disk->makeDirectory($directory);
            file_put_contents($absolute, '');
        } elseif (! is_file($absolute)) {
            return $this->refuse('The upload was interrupted. Choose the audio file again.');
        }

        $offset = $index * $chunkBytes;
        $expected = $index < $total - 1 ? $chunkBytes : $size - $offset;
        $chunk = $request->file('chunk');
        if ((int) $chunk->getSize() !== $expected) {
            return $this->refuse('Part of the audio file arrived incomplete. Check your connection and try again.');
        }

        clearstatcache(true, $absolute);
        $current = (int) filesize($absolute);
        if ($current === $offset) {
            $in = fopen((string) $chunk->getRealPath(), 'rb');
            $out = fopen($absolute, 'ab');
            if ($in === false || $out === false) {
                return $this->refuse('The audio file could not be saved on the server. Please try again.');
            }
            stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);
        } elseif ($current !== $offset + $expected) {
            // Not a retry of the last part either: parts arrived out of order. Start again.
            @unlink($absolute);

            return $this->refuse('The upload was interrupted. Choose the audio file again.');
        }

        if ($index < $total - 1) {
            return response()->json(['received' => $index + 1, 'total' => $total]);
        }

        try {
            $audio = $this->ingestor->ingest($absolute, $data['name'], $user);
        } catch (ValidationException $e) {
            return $this->refuse((string) collect($e->errors())->flatten()->first());
        } finally {
            @unlink($absolute);
        }

        return response()->json([
            'id' => $audio->id,
            'label' => '#'.$audio->id.' · '.$audio->original_name.' · '.$audio->durationLabel(),
            'duration' => $audio->durationLabel(),
            'reused' => ! $audio->wasRecentlyCreated,
            'message' => $audio->wasRecentlyCreated
                ? 'Audio uploaded ('.$audio->durationLabel().'). Saving the episode…'
                : 'This audio file was already uploaded, so the saved copy is used. Saving the episode…',
        ]);
    }

    private function refuse(string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => ['audio_file' => [$message]]], 422);
    }

    /** Unfinished uploads (anyone's) that are more than a day old. Paths are built only from the user id and a validated UUID. */
    private function pruneStale(): void
    {
        $disk = Storage::disk('local');
        foreach ($disk->allFiles('podcast-uploads') as $file) {
            if (str_ends_with($file, '.part') && $disk->lastModified($file) < now()->subDay()->getTimestamp()) {
                $disk->delete($file);
            }
        }
    }
}
