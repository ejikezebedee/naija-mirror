<?php

namespace App\Http\Controllers\Admin;

use App\Models\Media;
use App\Services\AuditLogger;
use App\Services\Media\MediaIngestor;
use App\Services\Media\MediaPublisher;
use App\Services\Media\NewsOnly;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MediaController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): View
    {
        Gate::authorize('media.upload');
        $data = $request->validate(['status' => ['nullable', 'in:staging,approved,rejected']]);

        return view('admin.media.index', [
            'media' => Media::query()->with('uploader')
                ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
                ->latest()->paginate(24)->withQueryString(),
            'status' => $data['status'] ?? null,
        ]);
    }

    public function store(Request $request, MediaIngestor $ingestor): RedirectResponse
    {
        Gate::authorize('media.upload');
        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.config('media.max_upload_kb'), 'mimetypes:image/jpeg,image/png,image/webp'],
            'alt' => ['nullable', 'string', 'max:300'],
            'caption' => ['nullable', 'string', 'max:500'],
            'credit' => ['nullable', 'string', 'max:200'],
            'license' => ['nullable', 'string', 'max:200'],
            'source_url' => ['nullable', 'url:https,http', 'max:2048'],
        ]);

        $media = $ingestor->ingest($request->file('file'), $request->user(), $data);

        if (MediaPublisher::singleEditorApproves($request->user()) && $media->canBeApproved()) {
            app(MediaPublisher::class)->approve($media, $request->user());

            return redirect()->route('admin.media.edit', $media)->with('message', 'Image uploaded and approved. You can use it in articles now.');
        }

        return redirect()->route('admin.media.edit', $media)->with('message', MediaPublisher::singleEditorApproves($request->user())
            ? 'Image uploaded. Add alt text, credit and licence and save: it is approved as soon as the details are complete.'
            : 'Image uploaded to private staging. Complete alt text, credit and licence, then an editor can approve it.');
    }

    public function edit(Media $media): View
    {
        Gate::authorize('media.upload');

        return view('admin.media.edit', ['media' => $media->load(['uploader', 'approver']), 'left_out' => $media->isNewsOnly() ? app(NewsOnly::class)->uses($media) : []]);
    }

    /** Staff-only view of a staged derivative (staging files are never publicly addressable). */
    public function stagingPreview(Media $media): StreamedResponse
    {
        Gate::authorize('media.upload');
        $variant = collect($media->variants ?? [])->sortBy('width')->first(fn ($v) => in_array($v['format'], ['webp', 'jpeg'], true));
        abort_if($variant === null || $media->status !== Media::STAGING, 404);

        return Storage::disk('local')->response($variant['path'], null, [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => $variant['format'] === 'webp' ? 'image/webp' : 'image/jpeg',
        ]);
    }

    public function update(Request $request, Media $media): RedirectResponse
    {
        Gate::authorize('media.upload');
        abort_if($media->status === Media::REJECTED, 409);
        // Captions and credits on published images are public text: only approvers may change them.
        // Staged images may be described by their uploader or an approver.
        $user = $request->user();
        $mayEdit = $user->canAccess('media.approve')
            || ($media->status === Media::STAGING && (int) $media->uploaded_by === (int) $user->id);
        abort_unless($mayEdit, 403);
        $data = $request->validate([
            'alt' => ['required', 'string', 'max:300'],
            'caption' => ['nullable', 'string', 'max:500'],
            'credit' => ['required', 'string', 'max:200'],
            'license' => ['required', 'string', 'max:200'],
            'source_url' => ['nullable', 'url:https,http', 'max:2048'],
        ]);
        // Another licence has another page.
        $media->update($data + ($media->license !== $data['license'] && filled($media->licence_url) ? ['licence_url' => null] : []));
        $this->audit->record('media.updated', $media);
        if ($media->status === Media::APPROVED) {
            app(\App\Services\ContentCache::class)->bump();
        }

        if (MediaPublisher::singleEditorApproves($user) && $media->canBeApproved()) {
            app(MediaPublisher::class)->approve($media, $user);

            return back()->with('message', 'Image details saved and the image is approved. You can use it in articles now.');
        }

        return back()->with('message', 'Image details saved.');
    }

    public function approve(Request $request, Media $media, MediaPublisher $publisher): RedirectResponse
    {
        Gate::authorize('media.approve');
        $publisher->approve($media, $request->user());

        return back()->with('message', 'Image approved and published to the media library.');
    }

    public function reject(Request $request, Media $media, MediaPublisher $publisher): RedirectResponse
    {
        Gate::authorize('media.approve');
        abort_unless($media->status === Media::STAGING, 409);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $publisher->reject($media, $request->user(), $data['reason']);

        return redirect()->route('admin.media')->with('message', 'Image rejected and staged files removed.');
    }

    /** JSON for the editor's image picker: approved images only. */
    public function picker(Request $request): JsonResponse
    {
        Gate::authorize('media.upload');
        $data = $request->validate(['q' => ['nullable', 'string', 'max:80']]);

        $items = Media::query()->where('status', Media::APPROVED)
            ->when(filled($data['q'] ?? null), fn ($q) => $q->where(fn ($w) => $w->where('alt', 'like', '%'.ArticleController::escapeLike($data['q']).'%')->orWhere('caption', 'like', '%'.ArticleController::escapeLike($data['q']).'%')))
            ->latest('approved_at')->limit(40)->get()
            ->map(fn (Media $m) => ['id' => $m->id, 'alt' => $m->alt, 'caption' => $m->caption, 'thumb' => $m->url(480)]);

        return response()->json(['items' => $items]);
    }
}
