<?php

namespace App\Http\Controllers\Admin;

use App\Enums\MembershipPlan;
use App\Models\Media;
use App\Models\Membership;
use App\Models\MembershipGift;
use App\Models\MembershipOrder;
use App\Models\Setting;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Media\MediaIngestor;
use App\Services\Media\MediaPublisher;
use App\Services\Membership\MembershipService;
use App\Support\Members;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

/** Membership in one screen: the switch, prices and benefits, the members, the gifts and the orders. */
class MembershipController
{
    public function __construct(private readonly AuditLogger $audit, private readonly MembershipService $service) {}

    public function index(): View
    {
        Gate::authorize('membership.manage');

        return view('admin.membership.index', [
            'members' => Membership::query()->orderByDesc('ends_at')->orderByDesc('id')->paginate(50),
            'activeCount' => Membership::query()->active()->count(),
            'gifts' => MembershipGift::query()->with('order')->latest('id')->limit(50)->get(),
            'orders' => MembershipOrder::query()->where('status', MembershipOrder::PAID)->latest('paid_at')->limit(50)->get(),
        ]);
    }

    public function save(Request $request, ContentCache $cache, MediaIngestor $ingestor): RedirectResponse
    {
        Gate::authorize('membership.manage');
        $request->merge(['prices' => Money::typedAll((array) $request->input('prices', []))]);
        $data = $request->validate([
            'enabled' => ['nullable', 'boolean'],
            'prices' => ['required', 'array:'.implode(',', array_keys(Money::WORLD))],
            'prices.*' => ['array:month,year'],
            'prices.*.*' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:10000000'],
            'charge_usd' => ['nullable', 'boolean'],
            'headline' => ['nullable', 'string', 'max:80'],
            'intro' => ['nullable', 'string', 'max:240'],
            'benefits' => ['nullable', 'string', 'max:1200'],
            'picture' => ['nullable', 'file', 'max:'.config('media.max_upload_kb'), 'mimetypes:image/jpeg,image/png,image/webp'],
            'picture_alt' => ['required_with:picture', 'nullable', 'string', 'max:200'],
        ], ['prices.*.*.numeric' => 'Write the price like 39.99.', 'prices.*.*.decimal' => 'Write the price like 39.99.', 'picture_alt.required_with' => 'Say who or what is in the picture.']);
        $values = [
            'features.membership' => $request->boolean('enabled'),
            'membership.charge_usd' => $request->boolean('charge_usd'),
        ] + $this->prices($data['prices'], $request->boolean('charge_usd'));
        foreach (['headline', 'intro', 'benefits'] as $text) {
            $values['membership.'.$text] = trim(str_replace("\r\n", "\n", (string) ($data[$text] ?? ''))) ?: null;
        }
        $note = '';
        if ($request->hasFile('picture')) {
            $media = $ingestor->ingest($request->file('picture'), $request->user(), ['alt' => $data['picture_alt'], 'credit' => (string) config('app.name'), 'license' => 'Own picture']);
            if ($media->status === Media::STAGING && MediaPublisher::singleEditorApproves($request->user()) && $media->canBeApproved()) {
                $media = app(MediaPublisher::class)->approve($media, $request->user());
            }
            $values['membership.photo_media_id'] = $media->id;
            $note = $media->isPublic() ? '' : ' The picture appears after it is approved in the media library.';
        }
        $changed = array_filter($values, fn ($value, $key) => Setting::get($key) !== $value, ARRAY_FILTER_USE_BOTH);
        foreach ($changed as $key => $value) {
            Setting::put($key, $value, $request->user()->id);
        }
        if ($changed !== []) {
            $this->audit->record('membership.settings_changed', null, ['settings' => array_keys($changed)]);
            $cache->bump();
        }

        return redirect()->route('admin.membership')->with('message', 'Saved.'.$note);
    }

    /**
     * @param  array<string, array<string, string|null>>  $given
     * @return array<string, int>
     */
    private function prices(array $given, bool $dollars): array
    {
        $prices = $sets = [];
        foreach (array_keys(Money::WORLD) as $currency) {
            foreach (MembershipPlan::cases() as $plan) {
                $minor = Money::minor($given[$currency][$plan->value] ?? 0);
                $prices[Members::priceKey($plan, $currency)] = $minor;
                if ($minor > 0) {
                    $sets[$currency][] = $plan->value;
                }
            }
        }
        if (count(array_unique(array_map(fn (array $plans) => implode(',', $plans), $sets))) > 1) {
            throw ValidationException::withMessages(['prices' => 'Fill in the same boxes for each currency you use: a month, a year, or both.']);
        }
        if ($sets !== [] && ! isset($sets['NGN']) && ! ($dollars && isset($sets['USD']))) {
            throw ValidationException::withMessages(['prices' => $dollars ? 'Add a price in dollars or naira: buyers cannot be charged in euros.' : 'Add a price in naira: without dollars at the payment company, everyone is charged in naira.']);
        }

        return $prices;
    }

    public function grant(Request $request): RedirectResponse
    {
        Gate::authorize('membership.manage');
        $data = $request->validate(['email' => ['required', 'string', 'max:255', 'email:rfc'], 'plan' => ['required', Rule::enum(MembershipPlan::class)]]);
        $membership = $this->service->grant($data['email'], MembershipPlan::from($data['plan']));
        $this->audit->record('membership.granted', $membership, ['plan' => $data['plan']]);

        return redirect()->route('admin.membership')->with('message', 'Given. They sign in with that email address; tell them, no email was sent.');
    }

    public function end(Membership $membership): RedirectResponse
    {
        Gate::authorize('membership.manage');
        try {
            $this->service->end($membership);
        } catch (Throwable $e) {
            report($e);

            return redirect()->route('admin.membership')->withErrors(['membership' => 'The payment company did not confirm the stop, so the membership was not ended.']);
        }
        $this->audit->record('membership.ended', $membership);

        return redirect()->route('admin.membership')->with('message', 'The membership has ended. Refunds are made at the payment company.');
    }

    public function resend(MembershipGift $gift): RedirectResponse
    {
        Gate::authorize('membership.manage');
        $sent = $this->service->resendGift($gift);
        $this->audit->record('membership.gift_resent', $gift, ['sent' => $sent]);

        return $sent ? redirect()->route('admin.membership')->with('message', 'Sent again with a new link. The earlier link no longer works.')
            : redirect()->route('admin.membership')->withErrors(['gift' => 'The gift could not be sent. It may be used already, or email is not working.']);
    }
}
