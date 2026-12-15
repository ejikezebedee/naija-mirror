<?php

namespace App\Http\Controllers\Advertiser;

use App\Models\AdCampaign;
use App\Models\AdCreative;
use App\Models\AdPlacement;
use App\Models\Category;
use App\Services\Ads\CampaignReport;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\NewsroomNotifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Advertisers book their own campaigns: name, dates, places on the site, sections, budget and a daily ceiling.
 * The price (rate), weight and frequency caps are set by commercial staff, who approve every campaign and advert
 * before anything is shown. A booked campaign changes only while it is a draft or rejected; once approved, the
 * advertiser may pause it, resume their own pause, or end it.
 */
class CampaignController
{
    use PortalScope;

    public function __construct(private readonly AuditLogger $audit, private readonly ContentCache $cache) {}

    public function create(Request $request): View
    {
        $this->advertiser($request);

        return view('advertiser.campaign-form', $this->formData(new AdCampaign));
    }

    public function store(Request $request): RedirectResponse
    {
        $advertiser = $this->advertiser($request);
        $campaign = new AdCampaign($this->validated($request) + ['advertiser_id' => $advertiser->id, 'created_by' => $request->user()->id,
            'weight' => 1, 'pricing' => 'cpm', 'rate_kobo' => 0]);
        $campaign->forceFill(['status' => 'draft', 'source' => 'portal', 'updated_by' => $request->user()->id])->save();
        $this->audit->record('ads.campaign_created', $campaign, ['source' => 'portal'], $request->user());

        return redirect()->route('advertiser.campaigns.show', $campaign->id)
            ->with('message', 'Campaign saved as a draft. Upload its adverts, then send it to us for approval.');
    }

    public function show(Request $request, int $campaign): View
    {
        $campaign = $this->ownCampaign($request, $campaign)->load(['creatives.media']);

        return view('advertiser.campaign', $this->formData($campaign) + ['report' => CampaignReport::for($campaign)]);
    }

    public function update(Request $request, int $campaign): RedirectResponse
    {
        $campaign = $this->ownCampaign($request, $campaign);
        if (! in_array($campaign->status, ['draft', 'rejected'], true)) {
            throw ValidationException::withMessages(['campaign' => 'Only a draft or a rejected campaign can be changed. Withdraw it from approval first, or ask our advertising team.']);
        }
        $campaign->fill($this->validated($request));
        $campaign->updated_by = $request->user()->id;
        $campaign->save();
        $this->audit->record('ads.campaign_updated', $campaign, ['source' => 'portal'], $request->user());

        return back()->with('message', 'Campaign saved.');
    }

    /** submit | withdraw | pause | resume | end */
    public function transition(Request $request, int $campaign, string $action): RedirectResponse
    {
        $campaign = $this->ownCampaign($request, $campaign);
        $user = $request->user();
        $allowed = match ($action) {
            'submit' => ['draft', 'rejected'],
            'withdraw' => ['pending'],
            'pause' => ['approved'],
            'resume' => ['paused'],
            'end' => ['draft', 'pending', 'approved', 'paused', 'rejected'],
            default => abort(404),
        };
        if (! in_array($campaign->status, $allowed, true)) {
            throw ValidationException::withMessages(['campaign' => 'This step is not possible while the campaign is "'.$campaign->statusLabel().'".']);
        }
        if ($action === 'submit' && ! $campaign->creatives()->where('status', '!=', 'rejected')->exists()) {
            throw ValidationException::withMessages(['campaign' => 'Upload at least one advert before sending the campaign for approval.']);
        }
        // A pause by our staff (for example after a complaint) is lifted only by our staff.
        if ($action === 'resume' && ! DB::table('advertiser_users')->where('advertiser_id', $campaign->advertiser_id)->where('user_id', $campaign->paused_by)->exists()) {
            throw ValidationException::withMessages(['campaign' => 'Our advertising team paused this campaign. Contact them to resume it.']);
        }

        $campaign->status = match ($action) {
            'submit' => 'pending',
            'withdraw' => 'draft',
            'pause' => 'paused',
            'resume' => 'approved',
            default => 'ended',
        };
        $campaign->paused_by = $action === 'pause' ? $user->id : ($action === 'resume' ? null : $campaign->paused_by);
        $campaign->save();
        $this->audit->record('ads.campaign_'.$action, $campaign, ['status' => $campaign->status, 'source' => 'portal'], $user);
        $this->cache->bump();

        if ($action === 'submit') {
            app(NewsroomNotifier::class)->toAbility('ads.approve', 'ads', 'Campaign waiting for approval: '.$campaign->name,
                route('admin.ads.campaign', $campaign));
        }

        return back()->with('message', match ($action) {
            'submit' => 'Sent for approval. We check every campaign and advert before it appears; you will see the result here.',
            'withdraw' => 'Withdrawn from approval. You can change it and send it again.',
            'pause' => 'Paused. Your adverts are not shown until you resume.',
            'resume' => 'Resumed.',
            default => 'Campaign ended.',
        });
    }

    public function export(Request $request, int $campaign): StreamedResponse
    {
        $campaign = $this->ownCampaign($request, $campaign);
        $this->audit->record('ads.report_exported', $campaign, ['source' => 'portal'], $request->user());

        return response()->streamDownload(CampaignReport::csv($campaign), 'campaign-'.$campaign->id.'-report.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function formData(AdCampaign $campaign): array
    {
        return [
            'campaign' => $campaign,
            'places' => AdPlacement::KEYS,
            'sizes' => AdCreative::SIZES,
            'slotSizes' => AdCreative::SLOT_SIZES,
            'sections' => Category::query()->with('parent')->orderBy('position')->get(),
            'editable' => ! $campaign->exists || in_array($campaign->status, ['draft', 'rejected'], true),
        ];
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'starts_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'ends_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'placements' => ['nullable', 'array'],
            'placements.*' => [Rule::in(array_keys(AdCreative::SLOT_SIZES))],
            'section_ids' => ['nullable', 'array', 'max:50'],
            'section_ids.*' => ['integer', 'exists:categories,id'],
            'budget_naira' => ['required', 'numeric', 'min:1', 'max:9999999999'],
            'daily_cap' => ['nullable', 'integer', 'min:1', 'max:99999999'],
            'advertiser_notes' => ['nullable', 'string', 'max:3000'],
        ], [
            'name.required' => 'Give the campaign a name.',
            'budget_naira.required' => 'Enter the most you want to spend on this campaign, in naira. Adverts stop when it is reached.',
        ]);

        $starts = filled($data['starts_at'] ?? null) ? Carbon::createFromFormat('Y-m-d\TH:i', $data['starts_at'], 'UTC') : null;
        $ends = filled($data['ends_at'] ?? null) ? Carbon::createFromFormat('Y-m-d\TH:i', $data['ends_at'], 'UTC') : null;
        if ($starts && $ends && $ends->lte($starts)) {
            throw ValidationException::withMessages(['ends_at' => 'The end must be after the start.']);
        }

        return [
            'name' => $data['name'], 'starts_at' => $starts, 'ends_at' => $ends,
            'placements' => array_values($data['placements'] ?? []) ?: null,
            'section_ids' => array_map('intval', $data['section_ids'] ?? []) ?: null,
            'budget_kobo' => (int) round(((float) $data['budget_naira']) * 100),
            'daily_cap' => $data['daily_cap'] ?? null,
            // Their own notes only; staff's internal `notes` are never shown here or written from the portal.
            'advertiser_notes' => $data['advertiser_notes'] ?? null,
        ];
    }
}
