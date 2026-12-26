{{-- What a signed-in reader and buyer can see and change. App\Http\Controllers\Public\CustomerController. --}}
@php($me = session('reader_hash'))
@php($kept = app(\App\Services\Shop\Customers::class)->addresses($me))
@if(\App\Support\Shop::enabled() || $kept->isNotEmpty())
    <h2 id="addresses">My addresses</h2>
    <p class="muted">The usual one is filled in for you at the checkout. We keep addresses encrypted, until you delete them.</p>
    <ul class="account-list">
    @foreach($kept as $a)
        <li>
            <address translate="no">{{ implode(', ', $a->lines()) }}</address>
            @if($a->is_default)<b>Usual address</b>@else<form method="post" action="{{ route('reader.address.default', $a) }}">@csrf @method('PUT')<button class="plain">Make this the usual one<span class="sr-only">: {{ $a->address['street'] }}</span></button></form>@endif
            <form method="post" action="{{ route('reader.address.delete', $a) }}">@csrf @method('DELETE')<button class="plain">Delete<span class="sr-only"> {{ $a->address['street'] }}</span></button></form>
            <details @if(old('editing') === (string) $a->id && $errors->account->any()) open @endif><summary>Change<span class="sr-only"> {{ $a->address['street'] }}</span></summary>@include('partials.address-form')</details>
        </li>
    @endforeach
    </ul>
    @if($kept->count() < \App\Models\CustomerAddress::MOST)
    <details @if($errors->account->hasAny(\App\Services\Shop\Customers::FIELDS) && ! old('editing')) open @endif>
        <summary>Add an address</summary>
        @include('partials.address-form', ['a' => null])
    </details>
    @endif
@endif
<h2 id="details">My details</h2>
<form method="post" action="{{ route('reader.name') }}">
    @csrf @method('PUT')
    <label for="my-name">The name shown with your comments</label>
    <input id="my-name" name="display_name" required maxlength="{{ config('comments.name_max') }}" autocomplete="nickname" value="{{ old('display_name', session('reader_name')) }}">
    <button type="submit">Save name</button>
</form>
<p><a href="{{ route('reader.data') }}" download>Download a copy of my data</a> <span class="muted">Your profile, addresses, orders{{ \App\Services\Shop\Finance\Documents::ready() ? ' with their receipts and invoices' : '' }}, membership and public comments.</span></p>
@include('partials.reader-devices')
<h2 id="leave">Leave</h2>
<details @if($errors->account->has('sure')) open @endif>
    <summary>Delete my account</summary>
    <form method="post" action="{{ route('reader.delete') }}">
        @csrf @method('DELETE')
        <p>This deletes your name and your saved addresses, and signs you out everywhere. We keep records of payments, because accounting rules ask for it.@if(\App\Services\Shop\Returns\Returns::ready()) It also deletes what you wrote and the photos you sent us about returns. Which order they were for stays with the payment.@endif @if(\App\Services\Shop\Care\Tickets::ready())Your messages to the shop are deleted too.@endif Your comments stay. To have those removed too, use the <a href="{{ route('contact', ['category' => 'privacy']) }}">privacy request form</a>.</p>
        <label class="check"><input type="checkbox" name="sure" value="1" required> Yes, delete my account</label>
        <button type="submit">Delete my account</button>
    </form>
</details>
