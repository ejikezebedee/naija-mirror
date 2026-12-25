<?php

namespace App\Http\Controllers\Admin;

use App\Models\AffiliateCommission;
use App\Models\AffiliatePayout;
use App\Models\Setting;
use App\Models\ShopDiscount;
use App\Models\ShopPartner;
use App\Services\AuditLogger;
use App\Services\Comments\CommentGuard;
use App\Services\Shop\Loyalty;
use App\Services\Shop\Partners;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Points, invitations and partners. Every number is the owner's; without them all of it is closed. The site never pays anyone. */
final class ShopRewardsController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function points(): View
    {
        $this->allow();
        $sums = DB::table('loyalty_entries')->selectRaw('COUNT(DISTINCT email_hash) AS customers, COALESCE(SUM(points), 0) AS points')->first();

        return view('admin.shop.points', ['rules' => Loyalty::rules(), 'friends' => Partners::friends(), 'discounts' => $this->discounts(true), 'customers' => (int) ($sums->customers ?? 0), 'left' => (int) ($sums->points ?? 0)]);
    }

    public function savePoints(Request $request): RedirectResponse
    {
        $this->allow();
        $request->merge(['every' => Money::typedAll((array) $request->input('every', [])), 'worth' => Money::typedAll((array) $request->input('worth', []))]);
        $data = $request->validate($this->money('every') + $this->money('worth') + ['least' => ['nullable', 'integer', 'min:1', 'max:1000000'], 'months' => ['nullable', 'integer', 'min:1', 'max:120'],
            'friend_points' => ['nullable', 'integer', 'min:1', 'max:1000000'], 'friend_discount' => ['nullable', 'integer', Rule::in($this->discounts(true)->keys())]],
            ['*.*.numeric' => 'Write the amount like 5.00.', '*.*.decimal' => 'Write the amount like 5.00.']);
        [$every, $worth] = [CheckoutSettingsController::money($data['every'] ?? []), CheckoutSettingsController::money($data['worth'] ?? [])];
        foreach ($worth as $code => $minor) {
            if (isset($every[$code]) && $minor > $every[$code]) {
                throw ValidationException::withMessages(['worth' => 'In '.$code.' a point would pay more than what is spent to get it. Check the two numbers.']);
            }
        }
        // Orders paid before the first day give no points afterwards.
        $since = $every === [] ? null : (Loyalty::rules()['every'] === [] ? now()->toDateTimeString() : Loyalty::rules()['since']);
        DB::transaction(function () use ($data, $every, $worth, $since, $request): void {
            Setting::put('shop.loyalty', ['every' => $every, 'worth' => $worth, 'least' => isset($data['least']) ? (int) $data['least'] : null, 'months' => isset($data['months']) ? (int) $data['months'] : null, 'since' => $since], $request->user()->id);
            Setting::put('shop.friends', ['points' => isset($data['friend_points']) ? (int) $data['friend_points'] : null, 'discount' => isset($data['friend_discount']) ? (int) $data['friend_discount'] : null], $request->user()->id);
            $this->audit->record('shop.points_rules', null, ['every' => $every, 'worth' => $worth, 'friend_points' => $data['friend_points'] ?? null, 'friend_discount' => $data['friend_discount'] ?? null]);
        });

        return redirect()->route('admin.shop.points')->with('message', $every === [] ? 'Saved. Points are closed, because no amount is written.' : 'Saved.');
    }

    /** One customer's points, by hand and with a reason the customer can read. */
    public function changePoints(Request $request, CommentGuard $guard): RedirectResponse
    {
        $this->allow();
        $data = $request->validate(['email' => ['required', 'email:rfc', 'max:255'], 'points' => ['required', 'integer', 'not_in:0', 'between:-1000000,1000000'], 'note' => ['required', 'string', 'max:200']]);
        $customer = $guard->emailHash($data['email']);
        DB::transaction(function () use ($customer, $data, $request): void {
            if (DB::table('reader_profiles')->where('email_hash', $customer)->lockForUpdate()->first() === null) {
                throw ValidationException::withMessages(['email' => 'Nobody has an account with this address.']);
            }
            if ((int) $data['points'] + Loyalty::balance($customer) < 0) {
                throw ValidationException::withMessages(['points' => 'This customer has only '.Loyalty::balance($customer).' points.']);
            }
            Loyalty::write($customer, 'changed', (int) $data['points'], note: $data['note'], user: $request->user()->id);
            $this->audit->record('shop.points_changed', null, ['customer' => substr($customer, 0, 12), 'points' => (int) $data['points'], 'reason' => $data['note']]);
        });

        return redirect()->route('admin.shop.points')->with('message', 'Done. The customer has '.Loyalty::balance($customer).' points now.');
    }

    public function partners(): View
    {
        $this->allow();

        return view('admin.shop.partners', ['rules' => Partners::affiliate(), 'open' => Partners::open(ShopPartner::AFFILIATE), 'discounts' => $this->discounts(false),
            'partners' => ShopPartner::query()->where('kind', ShopPartner::AFFILIATE)->withCount('commissions')->with('payouts')->orderByRaw("CASE status WHEN 'asked' THEN 0 WHEN 'active' THEN 1 ELSE 2 END")->orderBy('id')->get(),
            'commissions' => AffiliateCommission::query()->with(['partner', 'order'])->orderByRaw("CASE status WHEN 'waiting' THEN 0 ELSE 1 END")->orderByDesc('id')->paginate(50)]);
    }

    public function savePartners(Request $request): RedirectResponse
    {
        $this->allow();
        $request->merge(['least' => Money::typedAll((array) $request->input('least', []))]);
        $data = $request->validate(['rate' => ['nullable', 'numeric', 'decimal:0,2', 'min:0.01', 'max:90'], 'days' => ['nullable', 'required_with:rate', 'integer', 'min:0', 'max:365'], 'terms' => ['nullable', 'string', 'max:5000'],
            'discount' => ['nullable', 'integer', Rule::in($this->discounts(false)->keys())]] + $this->money('least'), ['days.required_with' => 'Write how many days a commission waits, for example as long as buyers can send things back. 0 is possible.']);
        $rules = ['rate' => isset($data['rate']) ? (int) round((float) $data['rate'] * 100) : null, 'days' => (int) ($data['days'] ?? 0), 'least' => CheckoutSettingsController::money($data['least'] ?? []), 'discount' => isset($data['discount']) ? (int) $data['discount'] : null, 'terms' => $data['terms'] ?? null];
        Setting::put('shop.affiliate', $rules, $request->user()->id);
        $this->audit->record('shop.partner_rules', null, ['rate' => $rules['rate'], 'days' => $rules['days'], 'least' => $rules['least']]);

        return redirect()->route('admin.shop.partners')->with('message', $rules['rate'] === null ? 'Saved. The programme is closed, because no commission is written.' : 'Saved.');
    }

    public function decidePartner(Request $request, ShopPartner $partner): RedirectResponse
    {
        $this->allow();
        abort_unless($partner->kind === ShopPartner::AFFILIATE && $partner->email !== null, 404);
        $partner->update(['status' => $request->validate(['do' => ['required', Rule::in([ShopPartner::ACTIVE, ShopPartner::REFUSED, ShopPartner::STOPPED])]])['do']]);
        $this->audit->record('shop.partner_'.$partner->status, $partner, ['code' => $partner->code]);

        return redirect()->route('admin.shop.partners')->with('message', 'Saved. Tell '.$partner->name.' yourself; the site sends no email about it.');
    }

    public function decideCommission(Request $request, AffiliateCommission $commission): RedirectResponse
    {
        $this->allow();
        $approve = $request->validate(['do' => ['required', Rule::in(['approve', 'refuse'])]])['do'] === 'approve';
        DB::transaction(function () use ($commission, $approve, $request): void {
            $locked = AffiliateCommission::query()->whereKey($commission->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== AffiliateCommission::WAITING) {
                throw ValidationException::withMessages(['do' => 'This one is decided already.']);
            }
            if ($approve && ! $locked->isDue()) {
                throw ValidationException::withMessages(['do' => 'This one waits until '.$locked->due_at->format('j F Y').', in case the buyer gets a refund.']);
            }
            $locked->update(['status' => $approve ? AffiliateCommission::APPROVED : AffiliateCommission::REFUSED, 'decided_by' => $request->user()->id]);
            $this->audit->record($approve ? 'shop.commission_approved' : 'shop.commission_refused', $locked, ['amount_minor' => $locked->amount_minor, 'currency' => $locked->currency]);
        });

        return redirect()->route('admin.shop.partners')->with('message', $approve ? 'Approved. It is on the list of what you owe.' : 'Refused.');
    }

    /** The owner paid a partner himself, outside the site. Here it is only written down. */
    public function paid(Request $request, ShopPartner $partner): RedirectResponse
    {
        $this->allow();
        $data = $request->validate(['currency' => ['required', Rule::in(array_keys(Money::WORLD))], 'amount' => ['required', 'integer'], 'paid_on' => ['required', 'date', 'before_or_equal:tomorrow'], 'note' => ['nullable', 'string', 'max:200'], 'sure' => ['accepted']], ['sure.*' => 'Tick that you paid it. The site does not send money.', 'amount.*' => 'Open the page again, so that you see what you owe now.']);
        DB::transaction(function () use ($partner, $data, $request): void {
            ShopPartner::query()->whereKey($partner->id)->lockForUpdate()->firstOrFail();
            // Exactly these lines are paid; one that is approved or refunded meanwhile is not among them.
            $lines = $partner->commissions()->where('currency', $data['currency'])->whereIn('status', [AffiliateCommission::APPROVED, AffiliateCommission::OWED])->orderBy('id')->lockForUpdate()->get();
            $owed = ShopPartner::sum($lines);
            $least = Partners::affiliate()['least'][$data['currency']] ?? 0;
            if ($owed <= 0 || $owed < $least) {
                throw ValidationException::withMessages(['currency' => $owed <= 0 ? 'You owe this partner nothing in this currency.' : 'That is less than your smallest payment, '.Money::label($least, $data['currency']).'.']);
            }
            if ($owed !== (int) $data['amount']) {
                throw ValidationException::withMessages(['amount' => 'What you owe has changed since you opened the page: now it is '.Money::label($owed, $data['currency']).'. Nothing was written down. Compare it with what you paid.']);
            }
            $payout = AffiliatePayout::query()->create(['partner_id' => $partner->id, 'currency' => $data['currency'], 'amount_minor' => $owed, 'paid_on' => $data['paid_on'], 'note' => $data['note'] ?? null, 'user_id' => $request->user()->id]);
            foreach ([AffiliateCommission::APPROVED => AffiliateCommission::PAID, AffiliateCommission::OWED => AffiliateCommission::SETTLED] as $from => $to) {
                AffiliateCommission::query()->whereKey($lines->where('status', $from)->modelKeys())->update(['status' => $to] + ($to === AffiliateCommission::PAID ? ['payout_id' => $payout->id] : []));
            }
            $this->audit->record('shop.partner_paid', $payout, ['code' => $partner->code, 'amount_minor' => $owed, 'currency' => $data['currency']]);
        });

        return redirect()->route('admin.shop.partners')->with('message', 'Written down.');
    }

    /**
     * Discounts that can be given to people who come with a code: only those that need one, or everybody would get them.
     *
     * @return Collection<int, string>
     */
    private function discounts(bool $first): Collection
    {
        return ShopDiscount::hasMore() ? ShopDiscount::query()->whereNotNull('code')->when($first, fn ($q) => $q->where('first_order', true))->orderBy('name')->get()->mapWithKeys(fn (ShopDiscount $d) => [$d->id => $d->name.' ('.$d->takesOff().')'.($d->runs() ? '' : ', not running now')]) : collect();
    }

    /** @return array<string, list<string>> */
    private function money(string $field): array
    {
        return [$field => ['nullable', 'array:'.implode(',', array_keys(Money::WORLD))], $field.'.*' => ['nullable', 'numeric', 'decimal:0,2', 'min:0.01', 'max:100000000']];
    }

    private function allow(): void
    {
        abort_unless(Loyalty::ready(), 404);
        Gate::authorize('shop.settings');
    }
}
