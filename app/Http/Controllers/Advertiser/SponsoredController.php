<?php

namespace App\Http\Controllers\Advertiser;

use App\Models\AdCampaign;
use App\Models\SponsoredRequest;
use App\Services\AuditLogger;
use App\Services\NewsroomNotifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Requests for sponsored articles. The advertiser proposes a title, text and a link; nothing is published from here.
 * Editors decide: they decline it, or turn it into a draft labelled "Sponsored" through ArticleWorkflow, which then
 * goes through review, approval and publication like every other story.
 */
class SponsoredController
{
    use PortalScope;

    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): View
    {
        $advertiser = $this->advertiser($request);

        return view('advertiser.sponsored', [
            'requests' => SponsoredRequest::query()->where('advertiser_id', $advertiser->id)->with(['article', 'campaign'])->latest('id')->paginate(30),
            'campaigns' => AdCampaign::query()->where('advertiser_id', $advertiser->id)->whereNotIn('status', ['ended', 'rejected'])->latest()->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $advertiser = $this->advertiser($request);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'min:200', 'max:30000'],
            'link_url' => ['nullable', 'url:https', 'max:2048'],
            'campaign_id' => ['nullable', 'integer', Rule::exists('ad_campaigns', 'id')->where('advertiser_id', $advertiser->id)],
            'notes' => ['nullable', 'string', 'max:3000'],
        ], [
            'body.min' => 'Write at least a few paragraphs (200 characters or more) for the editors to work with.',
            'link_url.url' => 'The link must be a full https:// address.',
        ]);
        $open = SponsoredRequest::query()->where('advertiser_id', $advertiser->id)->where('status', 'submitted')->count();
        if ($open >= 10) {
            throw ValidationException::withMessages(['title' => 'You have 10 requests waiting for the editors. Wait for a decision before sending more.']);
        }
        $item = SponsoredRequest::create($data + ['advertiser_id' => $advertiser->id, 'submitted_by' => $request->user()->id]);
        $this->audit->record('ads.sponsored_requested', $item, [], $request->user());
        app(NewsroomNotifier::class)->toAbility('ads.sponsored', 'ads', 'Sponsored article requested by '.$advertiser->name, route('admin.ads.sponsored'));

        return back()->with('message', 'Request sent. An editor reviews it; anything published is labelled "Sponsored" and names your company.');
    }

    public function withdraw(Request $request, int $sponsored): RedirectResponse
    {
        $advertiser = $this->advertiser($request);
        $item = SponsoredRequest::query()->whereKey($sponsored)->where('advertiser_id', $advertiser->id)->firstOrFail();
        // Conditional update: an editor may draft or decline it between the read and this write; only one wins.
        $changed = SponsoredRequest::query()->whereKey($item->id)->where('status', 'submitted')->update(['status' => 'withdrawn']);
        if ($changed !== 1) {
            throw ValidationException::withMessages(['request' => 'Only a request the editors have not taken up can be withdrawn. Contact the advertising team.']);
        }
        $item->refresh();
        $this->audit->record('ads.sponsored_withdrawn', $item, [], $request->user());

        return back()->with('message', 'Request withdrawn.');
    }
}
