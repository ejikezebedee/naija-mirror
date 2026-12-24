@extends('layouts.admin')
@section('title', 'Membership')
@section('content')
@php($price = fn (\App\Enums\MembershipPlan $plan, string $currency) => ($p = \App\Support\Members::price($plan, $currency)) === null ? '' : number_format($p / 100, 2, '.', ''))
<div class="admin-heading"><div><div class="kicker">Commercial / Membership</div><h1>Membership</h1><p>Members today: {{ $activeCount }}.</p></div>@if(\App\Support\Members::enabled())<a href="{{ route('membership') }}">See the page</a>@endif</div>
@if(! \App\Support\Members::enabled())<div class="notice">Membership is switched off. Readers do not see it, and stories marked for members are open to everyone.</div>
@elseif(\App\Support\Members::isPractice())<div class="notice">Practice payments: no money moves. This works on a private copy only, never on the live site.</div>
@elseif(\App\Support\Members::gateway() === null)<div class="notice">No payment company is connected, so nobody can join yet. The page says “Opening soon”, and stories marked for members are open to everyone.</div>
@elseif(\App\Support\Members::gateway()->key() === 'paystack' && ! app()->environment('production'))<div class="notice">Paystack test payments: no money moves.</div>
@elseif(\App\Support\Members::plans() === [])<div class="notice">Set a price to let people join.</div>@endif
<form class="panel" method="post" enctype="multipart/form-data" action="{{ route('admin.membership.save') }}">
    @csrf @method('PUT')
    <h2>Price and benefits</h2>
    <label class="check"><input type="checkbox" name="enabled" value="1" @checked(old('_token') ? old('enabled') : \App\Models\Setting::get('features.membership', true))> Membership is on</label>
    <p class="muted">Switching it off does not stop members’ renewals. To stop one, end that membership below.</p>
    @foreach(\App\Support\Money::WORLD as $code => $name)
    <div class="field-pair">
        @foreach(\App\Enums\MembershipPlan::cases() as $plan)<label>{{ $name }} ({{ \App\Support\Money::CURRENCIES[$code] }}), {{ $plan->per() }}<input type="text" inputmode="decimal" name="prices[{{ $code }}][{{ $plan->value }}]" maxlength="20" autocomplete="off" value="{{ old('prices.'.$code.'.'.$plan->value, $price($plan, $code)) }}"></label>@endforeach
    </div>
    @endforeach
    <p class="muted">Readers choose their currency. Leave a currency empty to not offer it. A new price is for new orders only.</p>
    <label class="check"><input type="checkbox" name="charge_usd" value="1" @checked(old('_token') ? old('charge_usd') : \App\Support\Members::chargesDollars())> My Paystack account can take US dollars</label>
    <p class="muted">Paystack has no euro. Buyers who choose euros pay your dollar price, and the page tells them. Without dollars at Paystack, dollar and euro buyers pay your naira price.</p>
    <label>Headline<input name="headline" maxlength="80" value="{{ old('headline', \App\Support\Members::headline()) }}"></label>
    <label>Sentence under it<input name="intro" maxlength="240" value="{{ old('intro', \App\Support\Members::intro()) }}"></label>
    <label>Benefits (one per line, up to 8)<textarea name="benefits" rows="5" maxlength="1200">{{ old('benefits', implode("\n", \App\Support\Members::benefits())) }}</textarea></label>
    <p class="muted">The site itself takes adverts away for members, and opens stories you mark “Members only” in the story editor. Promise only what you will do.</p>
    @if($photo = \App\Support\Members::photo())<figure class="cover-preview"><img src="{{ $photo->url(480) }}" width="200" alt="Current picture: {{ $photo->alt }}"></figure>@endif
    <div class="field-pair">
        <label>New picture (JPEG, PNG or WebP; empty = keep this one)<input type="file" name="picture" accept="image/jpeg,image/png,image/webp"></label>
        <label>Who or what is in the new picture<input name="picture_alt" maxlength="200" value="{{ old('picture_alt') }}"></label>
    </div>
    <button class="primary">Save</button>
</form>
<form class="panel" method="post" action="{{ route('admin.membership.grant') }}">
    @csrf
    <h2>Give a membership yourself</h2>
    <div class="field-pair">
        <label>Email address<input type="email" name="email" maxlength="255" required></label>
        <label>How long<select name="plan">@foreach(\App\Enums\MembershipPlan::cases() as $plan)<option value="{{ $plan->value }}">{{ $plan->label() }}</option>@endforeach</select></label>
    </div>
    <button>Give it, free</button>
</form>
<div class="panel table-scroll">
    <h2>Members</h2>
    <table>
        <thead><tr><th scope="col">Email</th><th scope="col">How</th><th scope="col">Plan</th><th scope="col">Until</th><th scope="col">Renews</th><th scope="col">Change</th></tr></thead>
        <tbody>
        @forelse($members as $m)
            <tr><td>{{ $m->email }}</td><td>{{ $m->sourceLabel() }}</td><td>{{ $m->plan->label() }}</td><td>{{ $m->ends_at->format('j M Y') }}{{ $m->isActive() ? '' : ' (ended)' }}</td><td>{{ $m->renews ? 'Yes' : 'No' }}</td>
                <td>@if($m->isActive() || $m->renews)<details><summary>End now</summary><form method="post" action="{{ route('admin.membership.end', $m) }}">@csrf<p>They lose the member benefits at once.</p><button>End this membership</button></form></details>@endif</td></tr>
        @empty
            <tr><td colspan="6">No members yet.</td></tr>
        @endforelse
        </tbody>
    </table>
    {{ $members->links() }}
</div>
<div class="panel table-scroll">
    <h2>Gifts</h2>
    <table>
        <thead><tr><th scope="col">For</th><th scope="col">From</th><th scope="col">Plan</th><th scope="col">Status</th><th scope="col">Change</th></tr></thead>
        <tbody>
        @forelse($gifts as $g)
            <tr><td>{{ $g->recipient_email }}</td><td>{{ $g->order->gift['from'] ?? '' }}</td><td>{{ $g->plan->label() }}</td>
                <td>{{ $g->redeemed_at ? 'Started '.$g->redeemed_at->format('j M Y') : ($g->canBeOpened() ? ($g->sent_at ? 'Sent, not started' : 'Not sent') : 'Ran out') }}</td>
                <td>@if($g->canBeOpened())<form method="post" action="{{ route('admin.membership.resend', $g) }}">@csrf<button>Send again</button></form>@endif</td></tr>
        @empty
            <tr><td colspan="5">No gifts yet.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
<div class="panel table-scroll">
    <h2>Payments</h2>
    <table>
        <thead><tr><th scope="col">When</th><th scope="col">Email</th><th scope="col">For</th><th scope="col">Paid</th><th scope="col">Through</th></tr></thead>
        <tbody>
        @forelse($orders as $o)
            <tr><td>{{ $o->paid_at?->format('j M Y, H:i') }}</td><td>{{ $o->email }}</td><td>{{ $o->isGift() ? $o->quantity.' × gift' : 'Membership' }}, {{ mb_strtolower($o->plan->label()) }}</td><td>{{ $o->total() }}</td><td>{{ $o->provider === 'practice' ? 'Practice, no money' : ucfirst($o->provider) }}</td></tr>
        @empty
            <tr><td colspan="5">No payments yet.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@endsection
