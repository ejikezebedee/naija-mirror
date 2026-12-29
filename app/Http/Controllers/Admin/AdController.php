<?php

namespace App\Http\Controllers\Admin;

use App\Models\AdCampaign;
use App\Models\AdCreative;
use App\Models\AdInvoice;
use App\Models\Advertiser;
use App\Models\Category;
use App\Models\Media;
use App\Models\Tag;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Media\MediaPublisher;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Advertising manager (Master plan module 14): advertisers, campaigns, creatives with approval, delivery
 * reports and invoice records. Commercial staff manage it; editorial staff do not (ads.manage).
 */
class AdController
{
    public function __construct(private readonly AuditLogger $audit, private readonly ContentCache $cache) {}

    // ---------------------------------------------------------------- overview, advertisers

    public function index(): View
    {
        Gate::authorize('ads.manage');
        $stats = DB::table('ad_stats_daily')->groupBy('campaign_id')
            ->selectRaw('campaign_id, SUM(impressions) AS impressions, SUM(clicks) AS clicks')->get()->keyBy('campaign_id');

        return view('admin.ads.index', [
            'campaigns' => AdCampaign::query()->with('advertiser')->withCount('creatives')->latest()->limit(200)->get(),
            'stats' => $stats,
            'advertisers' => Advertiser::query()->withCount('campaigns')->orderBy('name')->get(),
        ]);
    }

    public function storeAdvertiser(Request $request): RedirectResponse
    {
        Gate::authorize('ads.manage');
        $advertiser = Advertiser::create($this->validateAdvertiser($request));
        $this->audit->record('ads.advertiser_created', $advertiser, [], $request->user());

        return back()->with('message', 'Advertiser "'.$advertiser->name.'" added.');
    }

    public function updateAdvertiser(Request $request, Advertiser $advertiser): RedirectResponse
    {
        Gate::authorize('ads.manage');
        $advertiser->update($this->validateAdvertiser($request) + ['is_active' => $request->boolean('is_active')]);
        $this->audit->record('ads.advertiser_updated', $advertiser, [], $request->user());

        return back()->with('message', 'Advertiser saved.');
    }

    // ---------------------------------------------------------------- campaigns

    public function create(): View
    {
        Gate::authorize('ads.manage');

        return view('admin.ads.campaign', $this->formData(new AdCampaign(['weight' => 1, 'pricing' => 'cpm'])));
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('ads.manage');
        $campaign = new AdCampaign($this->validateCampaign($request) + ['created_by' => $request->user()->id]);
        $campaign->updated_by = $request->user()->id;
        $campaign->status = 'draft';
        $campaign->save();
        $this->audit->record('ads.campaign_created', $campaign, [], $request->user());

        return redirect()->route('admin.ads.campaign', $campaign)->with('message', 'Campaign created as a draft. Add its adverts, then send it for approval.');
    }

    public function edit(AdCampaign $campaign): View
    {
        Gate::authorize('ads.manage');

        return view('admin.ads.campaign', $this->formData($campaign->load(['advertiser', 'creatives.media', 'approver'])));
    }

    public function update(Request $request, AdCampaign $campaign): RedirectResponse
    {
        Gate::authorize('ads.manage');
        $campaign->fill($this->validateCampaign($request));
        // The terms: where, when, to whom, at what price. Whoever last changed them may not approve them;
        // editing only the name or notes does not change who may approve.
        $termsChanged = $campaign->isDirty(['starts_at', 'ends_at', 'placements', 'section_ids', 'tag_ids', 'advertiser_id',
            'pricing', 'rate_kobo', 'budget_kobo', 'impression_cap', 'daily_cap', 'frequency_cap', 'weight']);
        if ($termsChanged) {
            $campaign->updated_by = $request->user()->id;
        }
        // Changing an approved campaign's terms sends it back for approval.
        $reapprove = in_array($campaign->status, ['approved', 'paused'], true) && $termsChanged;
        if ($reapprove) {
            $campaign->status = 'pending';
            $campaign->approved_by = null;
            $campaign->approved_at = null;
        }
        $campaign->save();
        $this->audit->record('ads.campaign_updated', $campaign, ['reapproval' => $reapprove], $request->user());
        $this->cache->bump();

        return back()->with('message', 'Campaign saved.'.($reapprove ? ' Its dates or targeting changed, so it needs approval again.' : ''));
    }

    /** submit | approve | reject | pause | resume | end */
    public function transition(Request $request, AdCampaign $campaign, string $action): RedirectResponse
    {
        Gate::authorize($action === 'submit' ? 'ads.manage' : ($action === 'approve' || $action === 'reject' ? 'ads.approve' : 'ads.manage'));
        $user = $request->user();

        $to = match ($action) {
            'submit' => $this->require($campaign, ['draft', 'rejected'], 'pending'),
            'approve' => $this->require($campaign, ['pending'], 'approved'),
            'reject' => $this->require($campaign, ['pending', 'approved', 'paused'], 'rejected'),
            'pause' => $this->require($campaign, ['approved'], 'paused'),
            'resume' => $this->require($campaign, ['paused'], 'approved'),
            'end' => $this->require($campaign, ['approved', 'paused', 'pending', 'draft'], 'ended'),
            default => abort(404),
        };

        if ($action === 'submit' && ! $campaign->creatives()->exists()) {
            throw ValidationException::withMessages(['campaign' => 'Add at least one advert before sending the campaign for approval.']);
        }
        if ($action === 'approve') {
            if (config('newsroom.independent_approval') && in_array((int) $user->id, [(int) $campaign->created_by, (int) $campaign->updated_by], true)) {
                throw ValidationException::withMessages(['campaign' => 'Another colleague must approve a campaign you created or last changed.']);
            }
            if (! $campaign->creatives()->where('status', 'approved')->exists()) {
                throw ValidationException::withMessages(['campaign' => 'Approve at least one of its adverts first.']);
            }
            // The advertiser booked it without a price: the agreed price is set here before it can run.
            if ($campaign->fromPortal() && $campaign->rate_kobo === 0) {
                throw ValidationException::withMessages(['campaign' => 'The advertiser booked this campaign in the portal. Enter the agreed price (rate) and save before approving it.']);
            }
            $campaign->approved_by = $user->id;
            $campaign->approved_at = now();
            $campaign->rejection_reason = null;
        }
        if ($action === 'reject') {
            $campaign->rejection_reason = $request->validate(['reason' => ['required', 'string', 'max:500']], ['reason.required' => 'Say why the campaign is rejected.'])['reason'];
        }
        $campaign->status = $to;
        // Who paused it: an advertiser may resume only their own pause (Advertiser\CampaignController).
        $campaign->paused_by = $action === 'pause' ? $user->id : ($action === 'resume' ? null : $campaign->paused_by);
        $campaign->save();
        $this->audit->record('ads.campaign_'.$action, $campaign, ['status' => $to], $user);
        $this->cache->bump();

        return back()->with('message', 'Campaign is now: '.$campaign->statusLabel().'.');
    }

    // ---------------------------------------------------------------- creatives

    public function storeCreative(Request $request, AdCampaign $campaign): RedirectResponse
    {
        Gate::authorize('ads.manage');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'size' => ['required', Rule::in(array_keys(AdCreative::SIZES))],
            'media_id' => ['required', 'integer', Rule::exists('media', 'id')->where('status', Media::APPROVED)],
            'click_url' => ['required', 'url:https', 'max:2048'],
        ], [
            'media_id.exists' => 'Choose an approved image from the media library (upload it there first).',
            'click_url.url' => 'The advert must link to a full https:// address.',
        ]);
        $image = Media::query()->findOrFail($data['media_id']);
        if ($problem = $image->isNewsOnly() ? Media::NEWS_ONLY : AdCreative::imageProblem($image, $data['size'])) {
            throw ValidationException::withMessages(['media_id' => $problem]);
        }
        $creative = $campaign->creatives()->create($data + ['created_by' => $request->user()->id]);
        $this->audit->record('ads.creative_created', $creative, ['size' => $creative->size], $request->user());

        return back()->with('message', 'Advert added. It runs once it is approved.');
    }

    public function decideCreative(Request $request, AdCreative $creative, string $decision): RedirectResponse
    {
        Gate::authorize('ads.approve');
        abort_unless(in_array($decision, ['approve', 'reject'], true), 404);
        if ($decision === 'approve' && config('newsroom.independent_approval') && (int) $creative->created_by === (int) $request->user()->id) {
            throw ValidationException::withMessages(['creative' => 'Another colleague must approve an advert you added.']);
        }
        if ($decision === 'approve' && ! in_array($creative->media->status, [Media::STAGING, Media::APPROVED], true)) {
            throw ValidationException::withMessages(['creative' => 'This advert\'s image was deleted when it was rejected. New artwork has to be uploaded as a new advert.']);
        }
        if ($decision === 'approve' && ($problem = $creative->media->isNewsOnly() ? Media::NEWS_ONLY : AdCreative::imageProblem($creative->media, $creative->size))) {
            throw ValidationException::withMessages(['creative' => $problem]);
        }
        $reason = $decision === 'reject' ? $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'] : null;
        // An advert uploaded by the advertiser in the portal is still in private staging: approving the advert
        // publishes its image (only if it passed the malware scan); rejecting it deletes the staged files.
        if ($creative->media->status === Media::STAGING) {
            if ($decision === 'approve') {
                app(MediaPublisher::class)->approve($creative->media, $request->user());
            } elseif (! AdCreative::query()->where('media_id', $creative->media_id)->whereKeyNot($creative->id)->exists()) {
                app(MediaPublisher::class)->reject($creative->media, $request->user(), 'Advert rejected: '.$reason);
            }
        }
        $creative->forceFill($decision === 'approve'
            ? ['status' => 'approved', 'approved_by' => $request->user()->id, 'approved_at' => now(), 'rejection_reason' => null]
            : ['status' => 'rejected', 'rejection_reason' => $reason])->save();
        $this->audit->record('ads.creative_'.$decision.'d', $creative, [], $request->user());
        $this->cache->bump();

        return back()->with('message', $decision === 'approve' ? 'Advert approved.' : 'Advert rejected.');
    }

    /**
     * A private look at an advert's image while it is still in staging (uploaded by the advertiser in the portal), for
     * the staff who manage or approve adverts; MediaController's staging preview is for newsroom uploaders only.
     */
    public function previewCreative(AdCreative $creative): \Symfony\Component\HttpFoundation\Response
    {
        abort_unless(Gate::any(['ads.manage', 'ads.approve']), 403);
        $media = $creative->media;
        $variant = collect($media->variants ?? [])->sortBy('width')->first(fn ($v) => in_array($v['format'], ['webp', 'jpeg'], true));
        abort_if($variant === null || $media->status !== Media::STAGING, 404);

        return \Illuminate\Support\Facades\Storage::disk('local')->response($variant['path'], null, [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => $variant['format'] === 'webp' ? 'image/webp' : 'image/jpeg',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    // ---------------------------------------------------------------- reports

    public function export(AdCampaign $campaign): StreamedResponse
    {
        Gate::authorize('ads.manage');
        $this->audit->record('ads.report_exported', $campaign);

        return response()->streamDownload(function () use ($campaign) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['date_utc', 'advert', 'size', 'place', 'impressions_viewable', 'clicks', 'ctr_percent']);
            $rows = DB::table('ad_stats_daily')->join('ad_creatives', 'ad_creatives.id', '=', 'ad_stats_daily.creative_id')
                ->where('ad_stats_daily.campaign_id', $campaign->id)->orderBy('day')
                ->select('day', 'ad_creatives.name', 'ad_creatives.size', 'slot', 'impressions', 'clicks')->cursor();
            foreach ($rows as $r) {
                fputcsv($out, [$r->day, self::csvSafe($r->name), $r->size, $r->slot, $r->impressions, $r->clicks, $r->impressions ? round(100 * $r->clicks / $r->impressions, 2) : 0]);
            }
            fclose($out);
        }, 'campaign-'.$campaign->id.'-report.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    // ---------------------------------------------------------------- invoices

    public function invoices(): View
    {
        Gate::authorize('ads.invoices');

        return view('admin.ads.invoices', [
            'invoices' => AdInvoice::query()->with(['advertiser', 'campaign'])->latest('id')->paginate(40),
            'advertisers' => Advertiser::query()->orderBy('name')->get(),
            'campaigns' => AdCampaign::query()->with('advertiser')->latest()->limit(100)->get(),
        ]);
    }

    public function storeInvoice(Request $request): RedirectResponse
    {
        Gate::authorize('ads.invoices');
        $data = $request->validate([
            'advertiser_id' => ['required', 'integer', 'exists:advertisers,id'],
            'campaign_id' => ['nullable', 'integer', 'exists:ad_campaigns,id'],
            'description' => ['required', 'string', 'max:300'],
            'amount_naira' => ['required', 'numeric', 'min:0', 'max:999999999999'],
            'vat_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'period_from' => ['nullable', 'date'],
            'period_to' => ['nullable', 'date', 'after_or_equal:period_from'],
            'due_on' => ['nullable', 'date'],
        ], ['amount_naira.required' => 'Enter the amount (before VAT) in naira.']);
        if (! empty($data['campaign_id']) && (int) AdCampaign::query()->whereKey($data['campaign_id'])->value('advertiser_id') !== (int) $data['advertiser_id']) {
            throw ValidationException::withMessages(['campaign_id' => 'That campaign belongs to a different advertiser.']);
        }

        // The year's first invoice has no row to lock, so two at once could pick the same number: retry once.
        $create = fn () => DB::transaction(fn () => AdInvoice::create([
            'number' => AdInvoice::nextNumber(),
            'advertiser_id' => $data['advertiser_id'],
            'campaign_id' => $data['campaign_id'] ?? null,
            'description' => $data['description'],
            'amount_kobo' => (int) round(((float) $data['amount_naira']) * 100),
            'vat_percent' => $data['vat_percent'] ?? 0,
            'period_from' => $data['period_from'] ?? null,
            'period_to' => $data['period_to'] ?? null,
            'due_on' => $data['due_on'] ?? null,
            'created_by' => $request->user()->id,
        ]));
        try {
            $invoice = $create();
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            $invoice = $create();
        }
        $this->audit->record('ads.invoice_created', $invoice, ['number' => $invoice->number], $request->user());

        return redirect()->route('admin.ads.invoice', $invoice)->with('message', 'Invoice '.$invoice->number.' created as a draft.');
    }

    public function invoice(AdInvoice $invoice): View
    {
        Gate::authorize('ads.invoices');

        return view('admin.ads.invoice', ['invoice' => $invoice->load(['advertiser', 'campaign'])]);
    }

    /** issue | paid | void */
    public function invoiceStatus(Request $request, AdInvoice $invoice, string $action): RedirectResponse
    {
        Gate::authorize('ads.invoices');
        match ($action) {
            'issue' => $this->requireInvoice($invoice, ['draft'])->forceFill(['status' => 'issued', 'issued_on' => now()->toDateString()]),
            'paid' => $this->requireInvoice($invoice, ['issued'])->forceFill(['status' => 'paid', 'paid_on' => now()->toDateString(),
                'payment_reference' => $request->validate(['payment_reference' => ['required', 'string', 'max:120']], ['payment_reference.required' => 'Enter the bank or payment reference.'])['payment_reference']]),
            'void' => $this->requireInvoice($invoice, ['draft', 'issued'])->forceFill(['status' => 'void']),
            default => abort(404),
        };
        $invoice->save();
        $this->audit->record('ads.invoice_'.$action, $invoice, ['number' => $invoice->number], $request->user());

        return back()->with('message', 'Invoice '.$invoice->number.': '.AdInvoice::STATUSES[$invoice->status].'.');
    }

    // ---------------------------------------------------------------- helpers

    private function formData(AdCampaign $campaign): array
    {
        $stats = $campaign->exists ? DB::table('ad_stats_daily')->where('campaign_id', $campaign->id)
            ->groupBy('day')->selectRaw('day, SUM(impressions) AS impressions, SUM(clicks) AS clicks')->orderByDesc('day')->limit(90)->get() : collect();
        $byCreative = $campaign->exists ? DB::table('ad_stats_daily')->where('campaign_id', $campaign->id)
            ->groupBy('creative_id')->selectRaw('creative_id, SUM(impressions) AS impressions, SUM(clicks) AS clicks')->get()->keyBy('creative_id') : collect();
        $total = ['impressions' => (int) $stats->sum('impressions'), 'clicks' => (int) $stats->sum('clicks')];

        return [
            'campaign' => $campaign,
            'advertisers' => Advertiser::query()->where('is_active', true)->orWhere('id', $campaign->advertiser_id)->orderBy('name')->get(),
            'sections' => Category::query()->with('parent')->orderBy('position')->get(),
            'tags' => Tag::query()->orderBy('name')->limit(300)->get(),
            'media' => Media::query()->forSale()->where('status', Media::APPROVED)->latest('approved_at')->limit(80)->get(),
            'daily' => $stats,
            'byCreative' => $byCreative,
            'total' => $total,
            'earned' => $campaign->exists ? $campaign->earnedKobo($total['impressions'], $total['clicks']) : 0,
            'canApprove' => request()->user() instanceof User && request()->user()->canAccess('ads.approve'),
        ];
    }

    private function validateCampaign(Request $request): array
    {
        $data = $request->validate([
            'advertiser_id' => ['required', 'integer', 'exists:advertisers,id'],
            'name' => ['required', 'string', 'max:160'],
            'starts_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'ends_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'placements' => ['nullable', 'array'],
            'placements.*' => [Rule::in(array_keys(AdCreative::SLOT_SIZES))],
            'section_ids' => ['nullable', 'array'],
            'section_ids.*' => ['integer', 'exists:categories,id'],
            'tag_ids' => ['nullable', 'array'],
            'tag_ids.*' => ['integer', 'exists:tags,id'],
            'impression_cap' => ['nullable', 'integer', 'min:1', 'max:9999999999'],
            'daily_cap' => ['nullable', 'integer', 'min:1', 'max:99999999'],
            'frequency_cap' => ['nullable', 'integer', 'min:1', 'max:100'],
            'weight' => ['required', 'integer', 'min:1', 'max:100'],
            'pricing' => ['required', Rule::in(array_keys(AdCampaign::PRICING))],
            'rate_naira' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'budget_naira' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'notes' => ['nullable', 'string', 'max:3000'],
        ], ['name.required' => 'Give the campaign a name.', 'advertiser_id.required' => 'Choose the advertiser (add it first if it is new).']);

        $starts = filled($data['starts_at'] ?? null) ? Carbon::createFromFormat('Y-m-d\TH:i', $data['starts_at'], 'UTC') : null;
        $ends = filled($data['ends_at'] ?? null) ? Carbon::createFromFormat('Y-m-d\TH:i', $data['ends_at'], 'UTC') : null;
        if ($starts && $ends && $ends->lte($starts)) {
            throw ValidationException::withMessages(['ends_at' => 'The end must be after the start.']);
        }

        return [
            'advertiser_id' => (int) $data['advertiser_id'], 'name' => $data['name'], 'starts_at' => $starts, 'ends_at' => $ends,
            'placements' => array_values($data['placements'] ?? []) ?: null,
            'section_ids' => array_map('intval', $data['section_ids'] ?? []) ?: null,
            'tag_ids' => array_map('intval', $data['tag_ids'] ?? []) ?: null,
            'impression_cap' => $data['impression_cap'] ?? null, 'daily_cap' => $data['daily_cap'] ?? null, 'frequency_cap' => $data['frequency_cap'] ?? null,
            'weight' => (int) $data['weight'], 'pricing' => $data['pricing'],
            'rate_kobo' => (int) round(((float) $data['rate_naira']) * 100),
            'budget_kobo' => filled($data['budget_naira'] ?? null) ? (int) round(((float) $data['budget_naira']) * 100) : null,
            'notes' => $data['notes'] ?? null,
        ];
    }

    private function validateAdvertiser(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'contact_email' => ['nullable', 'email', 'max:190'],
            'contact_phone' => ['nullable', 'string', 'max:40'],
            'billing_address' => ['nullable', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], ['name.required' => 'Enter the advertiser\'s name.']);
    }

    private function require(AdCampaign $campaign, array $from, string $to): string
    {
        if (! in_array($campaign->status, $from, true)) {
            throw ValidationException::withMessages(['campaign' => 'This step is not possible while the campaign is "'.$campaign->statusLabel().'".']);
        }

        return $to;
    }

    private function requireInvoice(AdInvoice $invoice, array $from): AdInvoice
    {
        if (! in_array($invoice->status, $from, true)) {
            throw ValidationException::withMessages(['invoice' => 'Not possible for a '.strtolower(AdInvoice::STATUSES[$invoice->status]).' invoice.']);
        }

        return $invoice;
    }

    private static function csvSafe(?string $value): string
    {
        $value = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }
}
