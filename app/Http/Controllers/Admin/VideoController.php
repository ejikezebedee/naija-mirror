<?php

namespace App\Http\Controllers\Admin;

use App\Jobs\TranscodeVideo;
use App\Models\User;
use App\Models\Video;
use App\Models\VideoCaption;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Media\CaptionConverter;
use App\Services\Media\ChunkedUpload;
use App\Services\Media\VideoIngestor;
use App\Services\Media\VideoRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Video studio (plan module 11). Anyone who may upload media uploads videos and adds captions to their own;
 * editors who may approve media approve videos for stories, change approved videos and delete them.
 */
class VideoController
{
    public function __construct(private readonly AuditLogger $audit, private readonly ContentCache $cache) {}

    public function index(): View
    {
        Gate::authorize('media.upload');

        return view('admin.videos.index', ['videos' => Video::query()->with(['captions', 'uploader'])->latest('id')->limit(200)->get()]);
    }

    /**
     * Receives the video in parts; the last part checks the type, keeps the file and queues the checks and the
     * conversion (so it answers well inside the proxy's 60-second limit). Parts of one upload are handled one at a
     * time, and a repeated last part (the browser retrying after a dropped connection) gets the same answer
     * instead of creating a second video.
     */
    public function chunk(Request $request, ChunkedUpload $upload, VideoIngestor $ingestor): JsonResponse
    {
        Gate::authorize('media.upload');
        $user = $request->user();
        $title = (string) ($request->validate(['title' => ['nullable', 'string', 'max:200']])['title'] ?? '');
        $uploadId = strtolower((string) $request->input('upload_id'));
        $doneKey = 'video-upload-done:'.$user->id.':'.$uploadId;
        if (Str::isUuid($uploadId) && ($done = Video::query()->find(Cache::get($doneKey))) !== null) {
            return $this->accepted($done);
        }
        $lock = Cache::lock('video-upload:'.$user->id.':'.$uploadId, 300);
        if (! $lock->get()) {
            return response()->json(['message' => 'The previous part is still being received.'], 409);
        }
        try {
            $part = $upload->receive($request, 'video-uploads', VideoIngestor::maxBytes(), (int) config('media.video_chunk_kb'), 'video',
                'The video is too large: the limit is '.VideoIngestor::maxLabel().'. Export it at 720p or shorten it, and try again.', 'video_file');
            if (! $part['complete']) {
                return response()->json(['received' => $part['received'], 'total' => $part['total']]);
            }
            try {
                $video = $ingestor->accept($part['path'], $part['name'], $title, $user);
            } finally {
                @unlink($part['path']);
            }
            Cache::put($doneKey, $video->id, now()->addHours(6));

            return $this->accepted($video);
        } catch (ValidationException $e) {
            if (! array_key_exists('video_file', $e->errors())) {
                throw $e;
            }
            $message = (string) collect($e->errors())->flatten()->first();

            return response()->json(['message' => $message, 'errors' => ['video_file' => [$message]]], 422);
        } finally {
            $lock->release();
        }
    }

    private function accepted(Video $video): JsonResponse
    {
        return response()->json(['id' => $video->id, 'url' => route('admin.videos.show', $video),
            'message' => 'Video uploaded. It is being checked and converted for the web; this takes a few minutes.']);
    }

    /** Run the conversion again after it was interrupted or failed (the original was kept). */
    public function retry(Request $request, Video $video): RedirectResponse
    {
        Gate::authorize('media.approve');
        $updated = Video::query()->whereKey($video->id)->where('status', 'failed')->whereNotNull('source_path')
            ->update(['status' => 'processing', 'processed_at' => null, 'error' => null]);
        if ($updated === 0) {
            throw ValidationException::withMessages(['retry' => 'This video cannot be converted again. Upload it again instead.']);
        }
        TranscodeVideo::dispatch($video->id)->onConnection((string) config('media.video_queue'))->onQueue('video');
        $this->audit->record('video.retried', $video, [], $request->user());

        return back()->with('message', 'Converting again. Reload this page in a few minutes.');
    }

    public function show(Video $video, VideoRenderer $renderer): View
    {
        Gate::authorize('media.upload');

        return view('admin.videos.show', [
            'video' => $video->load(['captions', 'uploader']),
            'preview' => $renderer->render($video),
            'canEdit' => $this->canEdit(request()->user(), $video),
            'canApprove' => request()->user()->canAccess('media.approve'),
        ]);
    }

    public function update(Request $request, Video $video): RedirectResponse
    {
        $this->authorizeEdit($request, $video);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'caption' => ['nullable', 'string', 'max:500'],
            'credit' => ['nullable', 'string', 'max:200'],
            'no_speech' => ['nullable', 'boolean'],
        ]);
        $video->fill(['title' => $data['title'], 'caption' => $data['caption'] ?? null, 'credit' => $data['credit'] ?? null]);
        $video->no_speech = (bool) ($data['no_speech'] ?? false);
        $video->save();
        $this->changed($request, $video, 'video.updated', ['no_speech' => $video->no_speech]);

        return back()->with('message', 'Video details saved.');
    }

    public function approve(Request $request, Video $video): RedirectResponse
    {
        Gate::authorize('media.approve');
        $user = $request->user();
        if (! $video->isReady()) {
            throw ValidationException::withMessages(['approve' => 'The video can be approved once it has been converted.']);
        }
        if (! $video->load('captions')->hasAccessibleAudio()) {
            throw ValidationException::withMessages(['approve' => 'Add captions first (or tick "This video has no speech"), so readers who cannot hear it can follow it.']);
        }
        if (config('newsroom.independent_approval') && (int) $video->uploaded_by === (int) $user->id) {
            throw ValidationException::withMessages(['approve' => 'Someone other than the person who uploaded it must approve this video.']);
        }
        $video->forceFill(['approved_at' => now(), 'approved_by' => $user->id])->save();
        $this->changed($request, $video, 'video.approved');

        return back()->with('message', 'Approved. Stories can now show this video with '.$video->embedCode().'.');
    }

    public function withdraw(Request $request, Video $video): RedirectResponse
    {
        Gate::authorize('media.approve');
        $video->forceFill(['approved_at' => null, 'approved_by' => null])->save();
        // Addresses already published in story pages stop working: the files move to a new random address.
        $this->moveToNewAddress($video);
        $this->changed($request, $video, 'video.withdrawn');

        return back()->with('message', 'Approval withdrawn. Stories no longer show this video, and its old web address no longer works.');
    }

    public function storeCaption(Request $request, Video $video, CaptionConverter $converter): RedirectResponse
    {
        $this->authorizeEdit($request, $video);
        $data = $request->validate([
            'language' => ['required', Rule::in(array_keys(Video::LANGUAGES))],
            'captions' => ['required', 'file', 'max:'.(CaptionConverter::MAX_BYTES / 1024)],
        ], ['captions.required' => 'Choose the caption file (.vtt or .srt).']);
        $vtt = $converter->toVtt((string) file_get_contents((string) $request->file('captions')->getRealPath()));

        $path = 'video-captions/'.$video->uuid.'/'.$data['language'].'.vtt';
        Storage::disk('local')->put($path, $vtt);
        VideoCaption::query()->updateOrCreate(['video_id' => $video->id, 'language' => $data['language']], ['path' => $path, 'created_by' => $request->user()->id]);
        $this->changed($request, $video, 'video.captions_added', ['language' => $data['language']]);

        return back()->with('message', Video::LANGUAGES[$data['language']].' captions saved.');
    }

    public function destroyCaption(Request $request, Video $video, VideoCaption $caption): RedirectResponse
    {
        $this->authorizeEdit($request, $video);
        abort_unless((int) $caption->video_id === (int) $video->id, 404);
        Storage::disk('local')->delete($caption->path);
        $caption->delete();
        $this->changed($request, $video, 'video.captions_removed', ['language' => $caption->language]);

        return back()->with('message', 'Captions removed.'.($video->isApproved() && ! $video->load('captions')->hasAccessibleAudio() ? ' Stories no longer show this video until it has captions again.' : ''));
    }

    public function destroy(Request $request, Video $video): RedirectResponse
    {
        Gate::authorize('media.approve');
        if ($video->status === 'processing' && $video->processed_at !== null && $video->processed_at->gt(now()->subHour())) {
            throw ValidationException::withMessages(['delete' => 'The video is being converted. Delete it when the conversion has finished.']);
        }
        Storage::disk('public')->deleteDirectory('videos/'.$video->uuid);
        Storage::disk('local')->deleteDirectory('video-captions/'.$video->uuid);
        if ($video->source_path !== null) {
            Storage::disk('local')->delete($video->source_path);
        }
        $this->audit->record('video.deleted', $video, ['title' => $video->title], $request->user());
        $video->delete();
        $this->cache->bump();

        return redirect()->route('admin.videos')->with('message', 'Video deleted. Stories that embedded it no longer show it.');
    }

    private function moveToNewAddress(Video $video): void
    {
        $old = $video->uuid;
        $new = (string) Str::uuid();
        $public = Storage::disk('public');
        $local = Storage::disk('local');
        foreach ($public->files('videos/'.$old) as $file) {
            $public->move($file, 'videos/'.$new.'/'.basename($file));
        }
        $public->deleteDirectory('videos/'.$old);
        foreach ($video->captions as $caption) {
            $target = 'video-captions/'.$new.'/'.$caption->language.'.vtt';
            $local->move($caption->path, $target);
            $caption->forceFill(['path' => $target])->save();
        }
        $local->deleteDirectory('video-captions/'.$old);
        $video->forceFill(['uuid' => $new,
            'path' => $video->path !== null ? 'videos/'.$new.'/'.basename($video->path) : null,
            'poster_path' => $video->poster_path !== null ? 'videos/'.$new.'/'.basename($video->poster_path) : null])->save();
    }

    /** The uploader may edit their own video until it is approved; editors who approve media may edit any. */
    private function canEdit(User $user, Video $video): bool
    {
        return $user->canAccess('media.approve') || ($user->canAccess('media.upload') && (int) $video->uploaded_by === (int) $user->id && ! $video->isApproved());
    }

    private function authorizeEdit(Request $request, Video $video): void
    {
        abort_unless($this->canEdit($request->user(), $video), 403);
    }

    /** @param array<string, mixed> $context */
    private function changed(Request $request, Video $video, string $event, array $context = []): void
    {
        $this->audit->record($event, $video, $context, $request->user());
        $this->cache->bump();
    }
}
