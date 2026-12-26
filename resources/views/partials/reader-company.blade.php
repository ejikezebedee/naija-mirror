{{-- The way to the company pages, only when the owner opened them. --}}
@if(\App\Services\Shop\Wholesale\Companies::isOpen())
@php($mine = \App\Services\Shop\Wholesale\Companies::person(session('reader_hash')))
    <h2>For companies</h2>
    <p>@if($mine)<a href="{{ route('shop.wholesale') }}">Your company account</a>@else<a href="{{ route('shop.wholesale') }}">Do you buy many pieces for a company? Ask for a company account</a>@endif</p>
@endif
