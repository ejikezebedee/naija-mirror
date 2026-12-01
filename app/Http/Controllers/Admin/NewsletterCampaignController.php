<?php

namespace App\Http\Controllers\Admin;

use App\Jobs\SendNewsletterCampaign;
use App\Mail\NewsletterIssue;
use App\Models\Article;
use App\Models\NewsletterCampaign;
use App\Models\NewsletterSubscriber;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

/** Newsletter campaigns (Master plan module 17): compose, preview, test, send to confirmed subscribers. */
class NewsletterCampaignController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): View
    {
        Gate::authorize('newsletter.send');

        return view('admin.newsletter.campaigns', [
            'campaigns' => NewsletterCampaign::query()->with('sender')->latest('id')->limit(100)->get(),
            'confirmed' => NewsletterSubscriber::query()->where('status', 'confirmed')->count(),
        ]);
    }

    public function create(): View
    {
        Gate::authorize('newsletter.send');

        return view('admin.newsletter.compose', $this->formData(new NewsletterCampaign));
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('newsletter.send');
        $campaign = NewsletterCampaign::create($this->validated($request) + ['created_by' => $request->user()->id]);
        $campaign->forceFill(['updated_by' => $request->user()->id])->save();
        $this->audit->record('newsletter.campaign_created', $campaign, [], $request->user());

        return redirect()->route('admin.newsletter.campaign', $campaign)->with('message', 'Draft saved. Preview it, send yourself a test, then send it.');
    }

    public function edit(NewsletterCampaign $campaign): View
    {
        Gate::authorize('newsletter.send');

        return view('admin.newsletter.compose', $this->formData($campaign));
    }

    public function update(Request $request, NewsletterCampaign $campaign): RedirectResponse
    {
        Gate::authorize('newsletter.send');
        abort_unless($campaign->status === 'draft', 409);
        $campaign->fill($this->validated($request));
        if ($campaign->isDirty()) {
            $campaign->updated_by = $request->user()->id;
        }
        $campaign->save();
        $this->audit->record('newsletter.campaign_updated', $campaign, [], $request->user());

        return back()->with('message', 'Draft saved.');
    }

    /** The email as subscribers will see it (the unsubscribe link is a sample). */
    public function preview(NewsletterCampaign $campaign): Response
    {
        Gate::authorize('newsletter.send');
        $html = (new NewsletterIssue($campaign))->render();

        return response($html)->header('Content-Security-Policy', "default-src 'none'; img-src 'self' https: data:; style-src 'unsafe-inline'")
            ->header('X-Frame-Options', 'DENY');
    }

    public function test(Request $request, NewsletterCampaign $campaign): RedirectResponse
    {
        Gate::authorize('newsletter.send');
        try {
            Mail::to($request->user()->email)->send(new NewsletterIssue($campaign));
        } catch (Throwable $e) {
            report($e);
            throw ValidationException::withMessages(['test' => 'The test email could not be sent: the mail server refused it. Nothing was sent to subscribers.']);
        }
        $this->audit->record('newsletter.test_sent', $campaign, [], $request->user());

        return back()->with('message', 'A test copy was sent to your own address.');
    }

    public function send(Request $request, NewsletterCampaign $campaign): RedirectResponse
    {
        Gate::authorize('newsletter.send');
        $request->validate(['confirm' => ['accepted']], ['confirm.accepted' => 'Tick the box to confirm you want to send this to every subscriber.']);
        if ($campaign->status !== 'draft') {
            throw ValidationException::withMessages(['send' => 'This issue has already been sent or is sending.']);
        }
        // Mailing every subscriber cannot be undone: with independent approval on, another editor sends it.
        if (config('newsroom.independent_approval') && in_array((int) $request->user()->id, [(int) $campaign->created_by, (int) $campaign->updated_by], true)) {
            throw ValidationException::withMessages(['send' => 'Another editor must send an issue you wrote or last changed.']);
        }
        if ($campaign->stories()->isEmpty() && blank($campaign->intro)) {
            throw ValidationException::withMessages(['send' => 'Add an introduction or at least one story before sending.']);
        }
        // Claim the draft atomically so a double click cannot start two sends.
        if (NewsletterCampaign::query()->whereKey($campaign->id)->where('status', 'draft')
            ->update(['status' => 'sending', 'started_at' => now(), 'sent_by' => $request->user()->id]) !== 1) {
            throw ValidationException::withMessages(['send' => 'This issue has already been sent or is sending.']);
        }
        $this->audit->record('newsletter.campaign_sent', $campaign, ['subscribers' => NewsletterSubscriber::query()->where('status', 'confirmed')->count()], $request->user());
        SendNewsletterCampaign::dispatch($campaign->id);

        return redirect()->route('admin.newsletter.campaigns')->with('message', 'Sending has started. Emails go out in batches of '.NewsletterCampaign::PER_MINUTE.' a minute.');
    }

    public function cancel(Request $request, NewsletterCampaign $campaign): RedirectResponse
    {
        Gate::authorize('newsletter.send');
        // A draft can be discarded; a sending issue stops (emails already sent stay sent).
        abort_unless(in_array($campaign->status, ['draft', 'sending'], true), 409);
        $campaign->forceFill(['status' => 'cancelled', 'finished_at' => now()])->save();
        $this->audit->record('newsletter.campaign_cancelled', $campaign, ['sent' => $campaign->sent_count], $request->user());

        return back()->with('message', 'Issue cancelled.'.($campaign->sent_count ? ' '.$campaign->sent_count.' emails had already gone out.' : ''));
    }

    private function formData(NewsletterCampaign $campaign): array
    {
        return [
            'campaign' => $campaign,
            'recent' => Article::query()->visible()->latest('publish_at')->limit(40)->get(['id', 'title', 'publish_at']),
            'confirmed' => NewsletterSubscriber::query()->where('status', 'confirmed')->count(),
        ];
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:150'],
            'preheader' => ['nullable', 'string', 'max:200'],
            'intro' => ['nullable', 'string', 'max:5000'],
            'stories' => ['nullable', 'array'],
            'stories.*' => ['nullable', 'integer', 'min:0', 'max:99'],
            'sponsor_name' => ['nullable', 'required_with:sponsor_text', 'string', 'max:120'],
            'sponsor_text' => ['nullable', 'required_with:sponsor_name', 'string', 'max:400'],
            'sponsor_url' => ['nullable', 'url:https', 'max:2048'],
        ], ['subject.required' => 'Write the email subject line.', 'sponsor_url.url' => 'The sponsor link must start with https://.']);

        $visible = Article::query()->visible()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $order = collect($data['stories'] ?? [])->filter(fn ($pos) => $pos !== null && (int) $pos > 0)->map(fn ($pos) => (int) $pos)->sort()->keys()
            ->map(fn ($id) => (int) $id)->filter(fn ($id) => in_array($id, $visible, true))->take(NewsletterCampaign::MAX_STORIES)->values()->all();

        return [
            'subject' => $data['subject'], 'preheader' => $data['preheader'] ?? null, 'intro' => $data['intro'] ?? null, 'article_ids' => $order,
            'sponsor_name' => $data['sponsor_name'] ?? null, 'sponsor_text' => $data['sponsor_text'] ?? null, 'sponsor_url' => $data['sponsor_url'] ?? null,
        ];
    }
}
