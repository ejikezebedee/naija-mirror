{{-- Newsletter issue (HTML). Email clients need inline styles; every value is escaped. No tracking pixels. --}}
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>{{ $campaign->subject }}</title></head>
<body style="margin:0;padding:0;background:#faf8f2;color:#1c201d;font-family:Georgia,'Times New Roman',serif">
@if($campaign->preheader)<div style="display:none;max-height:0;overflow:hidden">{{ $campaign->preheader }}</div>@endif
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#faf8f2"><tr><td align="center" style="padding:24px 12px">
<table role="presentation" width="600" cellspacing="0" cellpadding="0" style="max-width:600px;width:100%;background:#fffdf8;border:1px solid #cfcabf">
    <tr><td style="padding:22px 24px 10px;border-bottom:2px solid #1c201d;text-align:center">
        <a href="{{ \App\Models\NewsletterCampaign::tracked(route('home')) }}" style="color:#1c201d;text-decoration:none;font-size:30px;font-weight:bold">{{ config('app.name') }}</a>
        <div style="font:12px Arial,sans-serif;color:#66665d;margin-top:6px">{{ now()->format('j F Y') }}</div>
    </td></tr>
    @if($campaign->intro)
    <tr><td style="padding:20px 24px 4px;font-size:17px;line-height:1.6">{!! nl2br(e($campaign->intro)) !!}</td></tr>
    @endif
    @foreach($stories as $story)
    <tr><td style="padding:16px 24px;border-bottom:1px solid #eeebe2">
        <div style="font:bold 11px Arial,sans-serif;letter-spacing:1px;text-transform:uppercase;color:#8b262c">{{ $story->category?->name }}</div>
        <a href="{{ \App\Models\NewsletterCampaign::tracked($story->url()) }}" style="display:block;color:#1c201d;font-size:21px;font-weight:bold;line-height:1.25;text-decoration:none;margin:4px 0">{{ $story->titleWithSign() }}</a>
        <div style="font-size:15px;line-height:1.5;color:#45453f">{{ $story->excerpt }}</div>
    </td></tr>
    @if($loop->iteration === 2 && $campaign->hasSponsor())
        @include('mail.partials.newsletter-sponsor')
    @endif
    @endforeach
    @if($stories->count() < 2 && $campaign->hasSponsor())
        @include('mail.partials.newsletter-sponsor')
    @endif
    <tr><td style="padding:18px 24px;font:12px/1.5 Arial,sans-serif;color:#66665d">
        You receive this because you subscribed to {{ config('app.name') }}'s newsletter and confirmed your address.
        @if($unsubscribeUrl)<a href="{{ $unsubscribeUrl }}" style="color:#8b262c">Unsubscribe</a> with one click.@else<em>(Test copy: subscribers get a one-click unsubscribe link here.)</em>@endif
        <a href="{{ route('privacy') }}" style="color:#66665d">Privacy notice</a>.
        @if($address)<br>{{ $address }}@endif
    </td></tr>
</table>
</td></tr></table>
</body>
</html>
