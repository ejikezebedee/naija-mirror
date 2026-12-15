<?php

namespace App\Http\Controllers\Advertiser;

use App\Models\AdCreative;
use App\Models\Media;
use App\Services\AuditLogger;
use App\Services\Media\MediaIngestor;
use App\Services\Media\MediaPublisher;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * An advertiser uploads an advert image. It goes through the site's one upload pipeline (MediaIngestor: content-
 * sniffed type, pixel limit, malware scan, re-encoding that strips EXIF/GPS and anything appended to the file) into
 * private staging. Nothing is public until commercial staff approve the advert; the image is then published with it.
 */
class CreativeController
{
    use PortalScope;

    public const LICENCE = 'Supplied by the advertiser for advertising on The Naija Mirror';

    public function __construct(private readonly AuditLogger $audit) {}

    public function store(Request $request, int $campaign, MediaIngestor $ingestor): RedirectResponse
    {
        $advertiser = $this->advertiser($request);
        $campaign = $this->ownCampaign($request, $campaign);
        if (in_array($campaign->status, ['ended'], true)) {
            throw ValidationException::withMessages(['file' => 'This campaign has ended. Book a new campaign for new adverts.']);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'size' => ['required', Rule::in(array_keys(AdCreative::SIZES))],
            'file' => ['required', 'file', 'max:'.min(5120, (int) config('media.max_upload_kb')), 'mimetypes:image/jpeg,image/png,image/webp'],
            'alt' => ['required', 'string', 'max:300'],
            'click_url' => ['required', 'url:https', 'max:2048'],
        ], [
            'alt.required' => 'Describe the advert in words for readers who cannot see images (for example "Example Bank: 5% savings account").',
            'click_url.url' => 'The advert must link to a full https:// address.',
            'file.max' => 'The image must be 5 MB or smaller.',
        ]);

        // Shape and size are checked before anything is stored.
        $info = @getimagesize((string) $request->file('file')->getRealPath());
        if ($info !== false && ($problem = AdCreative::imageProblem(new Media(['width' => $info[0], 'height' => $info[1]]), $data['size']))) {
            throw ValidationException::withMessages(['file' => $problem]);
        }

        // The same image uploaded again by this advertiser (another size of campaign, say) is reused. Only the company's
        // own uploads are compared, so an upload never reveals whether the same image is in the newsroom library: a
        // match elsewhere simply becomes a fresh, separately reviewed copy.
        $members = DB::table('advertiser_users')->where('advertiser_id', $advertiser->id)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $media = $ingestor->existingCopy($request->file('file'), $members);
        if ($media === null) {
            $media = $ingestor->ingest($request->file('file'), $request->user(), [
                'alt' => $data['alt'], 'credit' => $advertiser->name, 'license' => self::LICENCE,
            ], $members);
            if ($problem = AdCreative::imageProblem($media, $data['size'])) {
                app(MediaPublisher::class)->reject($media, $request->user(), 'Wrong shape for the advert size');
                throw ValidationException::withMessages(['file' => $problem]);
            }
        }

        $creative = $campaign->creatives()->create([
            'name' => $data['name'], 'size' => $data['size'], 'media_id' => $media->id, 'click_url' => $data['click_url'],
            'created_by' => $request->user()->id,
        ]);
        $this->audit->record('ads.creative_created', $creative, ['size' => $creative->size, 'source' => 'portal'], $request->user());

        return back()->with('message', 'Advert uploaded. We check it before it can appear on the site.');
    }

    /** An advert that has not been approved yet can be removed (an approved one stays on record: end the campaign). */
    public function destroy(Request $request, int $creative): RedirectResponse
    {
        $advertiser = $this->advertiser($request);
        $creative = AdCreative::query()->whereKey($creative)
            ->whereHas('campaign', fn ($q) => $q->where('advertiser_id', $advertiser->id))->firstOrFail();
        if ($creative->status === 'approved') {
            throw ValidationException::withMessages(['creative' => 'An approved advert stays on record. Pause or end the campaign instead.']);
        }
        $media = $creative->media;
        $creative->delete();
        if ($media->status === Media::STAGING && ! AdCreative::query()->where('media_id', $media->id)->exists()) {
            app(MediaPublisher::class)->reject($media, $request->user(), 'Advert removed by the advertiser');
        }
        $this->audit->record('ads.creative_removed', $creative, ['source' => 'portal'], $request->user());

        return back()->with('message', 'Advert removed.');
    }
}
