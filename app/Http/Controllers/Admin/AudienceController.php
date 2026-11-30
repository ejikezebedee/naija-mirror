<?php

namespace App\Http\Controllers\Admin;

use App\Models\AdPlacement;
use App\Models\Comment;
use App\Models\Media;
use App\Models\NewsletterSubscriber;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AudienceController
{
    public function __construct(private readonly AuditLogger $audit, private readonly ContentCache $cache) {}

    public function newsletter(): View
    {
        Gate::authorize('audience.manage');

        return view('admin.audience.newsletter', [
            'counts' => NewsletterSubscriber::query()->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status'),
            'recent' => NewsletterSubscriber::query()->latest()->limit(25)->get(['id', 'email', 'status', 'created_at', 'confirmed_at', 'unsubscribed_at']),
            'mailer' => config('mail.default'),
        ]);
    }

    /** Confirmed subscribers only. Contains personal data: audited, never cached. */
    public function exportSubscribers(): StreamedResponse
    {
        Gate::authorize('audience.manage');
        $this->audit->record('newsletter.exported', 'Newsletter subscribers');

        return response()->streamDownload(function () {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['email', 'confirmed_at_utc', 'source']);
            foreach (NewsletterSubscriber::query()->where('status', 'confirmed')->orderBy('id')->cursor() as $s) {
                fputcsv($out, [$s->email, $s->confirmed_at?->format('Y-m-d H:i:s'), $s->source]);
            }
            fclose($out);
        }, 'newsletter-confirmed-'.now()->format('Ymd').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    public function comments(Request $request): View
    {
        Gate::authorize('audience.manage');
        $status = $request->validate(['status' => ['nullable', 'in:pending,approved,rejected']])['status'] ?? 'pending';

        return view('admin.audience.comments', [
            'comments' => Comment::query()->with('article')->where('status', $status)->latest()->paginate(30)->withQueryString(),
            'status' => $status,
        ]);
    }

    public function moderate(Request $request, Comment $comment): RedirectResponse
    {
        Gate::authorize('audience.manage');
        $data = $request->validate(['decision' => ['required', 'in:approved,rejected']]);
        $comment->update(['status' => $data['decision'], 'moderated_by' => $request->user()->id, 'moderated_at' => now()]);
        $this->audit->record('comment.'.$data['decision'], $comment);
        $this->cache->bump();

        return back()->with('message', 'Comment '.$data['decision'].'.');
    }

    public function placements(): View
    {
        Gate::authorize('audience.manage');
        $existing = AdPlacement::query()->get()->keyBy('key');

        return view('admin.audience.placements', [
            'placements' => collect(AdPlacement::KEYS)->map(fn ($label, $key) => $existing[$key] ?? new AdPlacement(['key' => $key, 'label' => $label, 'enabled' => false])),
            'media' => Media::query()->where('status', Media::APPROVED)->latest()->limit(60)->get(),
        ]);
    }

    public function updatePlacement(Request $request, string $key): RedirectResponse
    {
        Gate::authorize('audience.manage');
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'media_id' => ['nullable', 'required_if:enabled,1', 'integer', Rule::exists('media', 'id')->where('status', Media::APPROVED)],
            'link_url' => ['nullable', 'required_if:enabled,1', 'url:https', 'max:2048'],
            'sponsor' => ['nullable', 'required_if:enabled,1', 'string', 'max:160'],
        ]);

        $placement = AdPlacement::query()->updateOrCreate(['key' => $key], $data + ['label' => AdPlacement::KEYS[$key]]);
        $this->audit->record('ads.placement_updated', $placement, ['enabled' => (bool) $data['enabled']]);
        $this->cache->bump();

        return back()->with('message', 'Placement saved.');
    }
}
