{{-- Plain-text part: not HTML, so values are printed without HTML escaping. --}}
{{ config('app.name') }} · {{ now()->format('j F Y') }}

@if($campaign->intro)
{!! $campaign->intro !!}

@endif
@foreach($stories as $story)
{!! $story->titleWithSign() !!}
{!! $story->excerpt !!}
{{ \App\Models\NewsletterCampaign::tracked($story->url()) }}

@if($loop->iteration === 2 && $campaign->hasSponsor())
SPONSORED · {!! $campaign->sponsor_name !!}: {!! $campaign->sponsor_text !!}@if($campaign->sponsor_url) {{ $campaign->sponsor_url }}@endif


@endif
@endforeach
@if($stories->count() < 2 && $campaign->hasSponsor())
SPONSORED · {!! $campaign->sponsor_name !!}: {!! $campaign->sponsor_text !!}@if($campaign->sponsor_url) {{ $campaign->sponsor_url }}@endif


@endif
--
You receive this because you subscribed to {{ config('app.name') }}'s newsletter and confirmed your address.
@if($unsubscribeUrl)Unsubscribe: {{ $unsubscribeUrl }}@else(Test copy.)@endif

Privacy notice: {{ route('privacy') }}
@if($address){!! $address !!}@endif
