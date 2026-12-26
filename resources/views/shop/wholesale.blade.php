@extends('layouts.public')
@section('title', 'For companies | '.config('app.name'))
@section('robots', 'noindex,nofollow')
@section('content')
<section class="member-form member-single returns" aria-labelledby="wholesale-title">
    <h1 id="wholesale-title">For companies</h1>
    @include('shop.return-errors')
    @if($company?->isOpen())
        <p><strong translate="no">{{ $company->name }}</strong></p>
        @if($company->answer)<p class="preserve">{{ $company->answer }}</p>@endif
        @if($company->manager)<p>Your contact here: <span translate="no">{{ $company->manager->name }}</span></p>@endif
        <p class="member-actions"><a class="member-join" href="{{ route('shop.wholesale.start') }}">{{ $person->may_order ? 'Order, or ask for a price' : 'See prices, or ask for one' }}</a></p>
        @if($quotes->isNotEmpty())
        <h2>Offers</h2>
        <ul class="wholesale-list">@foreach($quotes as $q)<li><a href="{{ route('shop.wholesale.quote', $q->uuid) }}" translate="no">{{ $q->number() }}</a> <span>{{ $q->created_at->format('j F Y') }}</span> <span>{{ $q->said() }}</span></li>@endforeach</ul>
        @endif
        <h2>Orders of your company</h2>
        @if($orders->isEmpty())<p>No orders yet.</p>@else
        <ul class="wholesale-list">@foreach($orders as $o)<li>
            @if($o->person_id === $person->id)<a href="{{ route('shop.order', $o->order->uuid) }}" translate="no">{{ $o->order->number() }}</a>@else<span translate="no">{{ $o->order->number() }}</span>@endif
            <span>{{ $o->order->created_at->format('j F Y') }}</span> <span translate="no">{{ $o->order->total() }}</span> <span>{{ $o->order->statusLabel() }}</span>
            @if($o->po_number)<span>Your number: <span translate="no">{{ $o->po_number }}</span></span>@endif
            @if($person->may_order)<a href="{{ route('shop.wholesale.start', ['again' => $o->order_id]) }}">Order this again</a>@endif
        </li>@endforeach</ul>
        <p><a href="{{ route('shop.wholesale.statement') }}">Download all paid orders for your books (CSV)</a></p>
        @endif
        <h2>People of your company</h2>
        <ul class="wholesale-list">@foreach($people as $p)<li><strong translate="no">{{ $p->name }}</strong> @if($person->is_main)<span translate="no">{{ $p->email }}</span>@endif <span>{{ $p->is_main ? 'Looks after this page' : ($p->may_order ? 'May order' : 'May look and ask for prices') }}</span>
            @if($person->is_main && ! $p->is_main)<form method="post" action="{{ route('shop.wholesale.person', $p->id) }}">@csrf @method('PUT')<input type="hidden" name="may_order" value="{{ $p->may_order ? 0 : 1 }}"><button class="plain">{{ $p->may_order ? 'Stop ordering' : 'Let this person order' }}</button></form>@endif
            @if(! $p->is_main && ($person->is_main || $p->id === $person->id))<form method="post" action="{{ route('shop.wholesale.person.leave', $p->id) }}">@csrf @method('DELETE')<button class="plain">{{ $p->id === $person->id ? 'Leave this company' : 'Take out' }}</button></form>@endif
        </li>@endforeach</ul>
        @if($person->is_main && $people->count() < \App\Services\Shop\Wholesale\Companies::PEOPLE)
        <details @if($errors->hasAny(['name', 'email'])) open @endif><summary>Add a colleague</summary>
        <form method="post" action="{{ route('shop.wholesale.people') }}">@csrf
            <label for="wp-name">Name</label><input id="wp-name" name="name" required maxlength="120" autocomplete="off" value="{{ old('name') }}">
            <label for="wp-email">Email address they sign in with</label><input id="wp-email" name="email" type="email" required maxlength="255" autocomplete="off" value="{{ old('email') }}">
            <button>Add</button>
        </form></details>
        @endif
    @else
        <p class="preserve">{{ $words }}</p>
        @if(! $signedIn)
            <p><a class="member-join" href="{{ route('reader') }}">Sign in to ask for a company account</a></p>
        @elseif($company !== null && $company->status !== \App\Models\ShopCompany::REFUSED)
            <h2 translate="no">{{ $company->name }}</h2>
            <p>{{ $company->status === \App\Models\ShopCompany::CLOSED ? 'Your company account is closed.' : 'We have your request. We look at it and write to you.' }}</p>
            @if($company->answer)<p class="preserve">{{ $company->answer }}</p>@endif
        @else
            @if($company !== null)<p>We cannot give you a company account.</p>@if($company->answer)<p class="preserve">{{ $company->answer }}</p>@endif <p>If something changed, you can ask again.</p>@endif
            <h2>Ask for a company account</h2>
            <form method="post" action="{{ route('shop.wholesale.ask') }}" data-once>@csrf
                @foreach(['company' => ['Company', 'organization', true], 'registration_number' => ['Registration number (optional)', 'off', false], 'tax_number' => ['Tax number, like a VAT ID or TIN (optional)', 'off', false], 'street' => ['Street address', 'street-address', true], 'city' => ['Town or city', 'address-level2', true], 'region' => ['State or region (optional)', 'address-level1', false], 'postcode' => ['Postcode (optional)', 'postal-code', false]] as $field => [$label, $fill, $needed])
                <label for="ws-{{ $field }}">{{ $label }}</label><input id="ws-{{ $field }}" name="{{ $field }}" maxlength="{{ ['registration_number' => 40, 'tax_number' => 30][$field] ?? 120 }}" autocomplete="{{ $fill }}" value="{{ old($field) }}" @required($needed)>
                @endforeach
                <label for="ws-country">Country</label><select id="ws-country" name="country" required autocomplete="country"><option value="">Choose</option>@foreach($countries as $code => $country)<option value="{{ $code }}" @selected(old('country') === $code)>{{ $country }}</option>@endforeach</select>
                <label for="ws-name">Your name</label><input id="ws-name" name="name" required maxlength="120" autocomplete="name" value="{{ old('name') }}">
                <label for="ws-email">Email address you signed in with</label><input id="ws-email" name="email" type="email" required maxlength="255" autocomplete="email" value="{{ old('email') }}">
                <label for="ws-phone">Phone number</label><input id="ws-phone" name="phone" type="tel" required maxlength="120" autocomplete="tel" value="{{ old('phone') }}">
                <label for="ws-words">What do you want to buy, and how many pieces? (optional)</label><textarea id="ws-words" name="words" rows="5" maxlength="2000">{{ old('words') }}</textarea>
                <button>Send</button>
                <p class="muted">We use this only to answer you and for your orders. <a href="{{ route('privacy') }}#shop">Privacy</a></p>
            </form>
        @endif
    @endif
</section>
@endsection
