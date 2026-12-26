{{-- A signed-in customer's points, their link for friends, and the way to the partners' page. --}}
@php([$me, $points, $partners] = [session('reader_hash'), \App\Services\Shop\Loyalty::class, \App\Services\Shop\Partners::class])
@if($points::open())
    @php($book = $points::book($me))
    <h2 id="points">My points</h2>
    <p>You have {{ number_format($points::balance($me)) }} points. {{ $points::earningText() }}. {{ $points::worthText() ? $points::worthText().', when you buy again.' : '' }} @if($points::least() > 1)You can pay with {{ number_format($points::least()) }} points or more. @endif @if($points::rules()['months'])Points end after {{ $points::rules()['months'] }} months without any change.@endif</p>
    @if($book->isNotEmpty())<details><summary>Where they come from</summary><ul class="account-list">@foreach($book as $line)<li><span>{{ $line->points > 0 ? '+' : '−' }}{{ number_format(abs($line->points)) }}, {{ \Illuminate\Support\Carbon::parse($line->created_at)->format('j F Y') }}. {{ $points::KINDS[$line->kind] ?? '' }}{{ $line->note ? ': '.$line->note : '' }}</span></li>@endforeach</ul></details>@endif
@endif
@if($partners::open('friend'))
    @php($invite = \App\Models\ShopPartner::query()->where('email_hash', $me)->where('kind', 'friend')->first())
    <h2 id="invite">Invite a friend</h2>
    @php($gift = $partners::friends()['discount'] ? \App\Models\ShopDiscount::query()->find($partners::friends()['discount']) : null)
    <p>@if($gift?->runs())Your friend pays less on their first order. @endif @if($partners::reward() > 0)You get {{ number_format($partners::reward()) }} points when their first order is paid{{ $partners::affiliate()['days'] > 0 ? ' and '.$partners::affiliate()['days'].' days have passed without a refund' : '' }}.@endif</p>
    @if($invite)<p>Your link: <a href="{{ $invite->link() }}">{{ $invite->link() }}</a>@if($gift)<br>Your code: <strong>{{ $invite->code }}</strong>@endif</p>
    @else<form method="post" action="{{ route('reader.invite') }}">@csrf<button type="submit">Get my link</button></form>@endif
@endif
@if($partners::open('affiliate'))<p><a href="{{ route('shop.partners') }}">Our partners’ page</a></p>@endif
