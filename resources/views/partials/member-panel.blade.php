{{-- The invitation to join, on the front page and About. Not shown to members, nor while joining is not open. --}}
@if(\App\Support\Members::open() && ! \App\Support\Members::current())
@php($memberPlans = \App\Support\Members::plans())
<section class="member-panel" aria-labelledby="member-title" data-area="Membership">
    <div class="member-words">
        <h2 id="member-title">{{ \App\Support\Members::headline() }}</h2>
        <p>{{ \App\Support\Members::intro() }}</p>
        <ul class="member-benefits">@foreach(\App\Support\Members::benefits() as $benefit)<li>{{ $benefit }}</li>@endforeach</ul>
        <p class="member-actions">
            <a class="member-join" href="{{ route('membership') }}">Become a member</a>
            <a class="member-gift" href="{{ route('membership.gift') }}">Give it to a friend</a>
        </p>
        <p class="member-price">{{ implode(' or ', $memberPlans) }}. Stop at any time.</p>
    </div>
    @include('partials.member-photo', ['lazy' => true])
</section>
@endif
