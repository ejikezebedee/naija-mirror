<?php

namespace App\Http\Controllers\Admin;

use App\Services\Media\AudioIngestor;
use App\Services\Media\ChunkedUpload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Receives podcast audio in parts (config media.audio_chunk_kb, 4 MB by default) from the article form, through
 * App\Services\Media\ChunkedUpload; the last part reassembles the file and passes it through AudioIngestor (MIME
 * sniffing, format check, duplicate reuse, malware scan) exactly like a direct upload.
 */
class PodcastAudioController
{
    public function __construct(private readonly AudioIngestor $ingestor, private readonly ChunkedUpload $upload) {}

    public function chunk(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->canAccess('media.upload'), 403);

        try {
            $part = $this->upload->receive($request, 'podcast-uploads', AudioIngestor::maxBytes(), (int) config('media.audio_chunk_kb'), 'audio file',
                'The audio file is too large: the limit is '.AudioIngestor::maxLabel().'. Export it at a lower quality (for example MP3 at 128 kbps) and try again.', 'audio_file');
        } catch (ValidationException $e) {
            if (! array_key_exists('audio_file', $e->errors())) {
                throw $e;
            }

            return $this->refuse((string) collect($e->errors())->flatten()->first());
        }
        if (! $part['complete']) {
            return response()->json(['received' => $part['received'], 'total' => $part['total']]);
        }

        try {
            $audio = $this->ingestor->ingest($part['path'], $part['name'], $user);
        } catch (ValidationException $e) {
            return $this->refuse((string) collect($e->errors())->flatten()->first());
        } finally {
            @unlink($part['path']);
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
}
