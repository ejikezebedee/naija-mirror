{{-- What a signed-in reader and buyer can see and change. App\Http\Controllers\Public\CustomerController. --}}
@php($me = session('reader_hash'))
@php($kept = app(\App\Services\Shop\Customers::class)->addresses($me))
@if(\App\Support\Shop::enabled() || $kept->isNotEmpty())
    <h2>My addresses</h2>
    <p class="muted">The usual one is filled in for you at the checkout. We keep addresses encrypted, until you delete them.</p>
    <ul class="account-list">
    @foreach($kept as $a)
        <li>
            <address>{{ implode(', ', $a->lines()) }}</address>
            @if($a->is_default)<strong>Usual address</strong>@else<form method="post" action="{{ route('reader.address.default', $a) }}">@csrf @method('PUT')<button class="plain">Make this the usual one<span class="sr-only">: {{ $a->address['street'] }}</span></button></form>@endif
            <form method="post" action="{{ route('reader.address.delete', $a) }}">@csrf @method('DELETE')<button class="plain">Delete<span class="sr-only"> {{ $a->address['street'] }}</span></button></form>
        </li>
    @endforeach
    </ul>
    @if($kept->count() < \App\Models\CustomerAddress::MOST)
    <details @if($errors->account->hasAny(\App\Services\Shop\Customers::FIELDS)) open @endif>
        <summary>Add an address</summary>
        <form method="post" action="{{ route('reader.addresses') }}">
            @csrf
            @foreach(['name' => ['Full name', 'name', true], 'country' => ['Country', 'country', true], 'street' => ['Street address', 'street-address', true], 'city' => ['Town or city', 'address-level2', true], 'region' => ['State or region (optional)', 'address-level1', false], 'postcode' => ['Postcode (optional)', 'postal-code', false], 'phone' => ['Phone, so the courier can reach you', 'tel', true]] as $field => [$label, $fill, $needed])
            @php($wrong = $errors->account->first($field))
            <label for="ad-{{ $field }}">{{ $label }}</label>
            @if($field === 'country')<select id="ad-country" name="country" required autocomplete="country" @if($wrong) aria-invalid="true" aria-describedby="ad-country-wrong" @endif><option value="">Choose</option>@foreach(\App\Support\Shop::countries() as $code => $country)<option value="{{ $code }}" @selected(old('country') === $code)>{{ $country }}</option>@endforeach</select>
            @else<input id="ad-{{ $field }}" name="{{ $field }}" type="{{ $field === 'phone' ? 'tel' : 'text' }}" maxlength="120" autocomplete="{{ $fill }}" value="{{ old($field) }}" @required($needed) @if($wrong) aria-invalid="true" aria-describedby="ad-{{ $field }}-wrong" @endif>@endif
            @if($wrong)<p class="error" id="ad-{{ $field }}-wrong">{{ $wrong }}</p>@endif
            @endforeach
            <label class="check"><input type="checkbox" name="default" value="1" @checked(old('default'))> Make this my usual address</label>
            <button type="submit">Save address</button>
        </form>
    </details>
    @endif
@endif
<h2>My details</h2>
<form method="post" action="{{ route('reader.name') }}">
    @csrf @method('PUT')
    <label for="my-name">The name shown with your comments</label>
    <input id="my-name" name="display_name" required maxlength="{{ config('comments.name_max') }}" autocomplete="nickname" value="{{ old('display_name', session('reader_name')) }}">
    <button type="submit">Save name</button>
</form>
<p><a href="{{ route('reader.data') }}" download>Download a copy of my data</a> <span class="muted">Your profile, addresses, orders{{ \App\Services\Shop\Finance\Documents::ready() ? ' with their receipts and invoices' : '' }}, membership and public comments.</span></p>
<form method="post" action="{{ route('reader.everywhere') }}">@csrf<button class="plain">Sign out on all my other devices</button></form>
<details @if($errors->account->has('sure')) open @endif>
    <summary>Delete my account</summary>
    <form method="post" action="{{ route('reader.delete') }}">
        @csrf @method('DELETE')
        <p>This deletes your name and your saved addresses, and signs you out everywhere. We keep records of payments, because accounting rules ask for it.@if(\App\Services\Shop\Returns\Returns::ready()) It also deletes what you wrote and the photos you sent us about returns. Which order they were for stays with the payment.@endif @if(\App\Services\Shop\Care\Tickets::ready())Your messages to the shop are deleted too.@endif Your comments stay. To have those removed too, use the <a href="{{ route('contact', ['category' => 'privacy']) }}">privacy request form</a>.</p>
        <label class="check"><input type="checkbox" name="sure" value="1" required> Yes, delete my account</label>
        <button type="submit">Delete my account</button>
    </form>
</details>
