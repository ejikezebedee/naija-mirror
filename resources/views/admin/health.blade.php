@extends('layouts.admin')
@section('title', 'How the site runs')
@section('content')
@php($kinds = \App\Mail\SiteTrouble::KINDS)
<div class="admin-heading"><div><h1>How the site runs</h1><p>Numbers only. No names, no addresses and nothing anybody wrote.</p></div></div>
@forelse($troubles as $kind => $lines)
<div class="notice"><strong>{{ $kinds[$kind][0] }}.</strong> {{ implode(' ', $lines) }} {{ $kinds[$kind][1] }}</div>
@empty
<div class="panel"><p><strong>Everything looks fine.</strong> Nothing below needs you now.</p></div>
@endforelse
<div class="panel">
    <h2>Emails about it</h2>
    @if(! $emails)<p>These emails are switched off on the Shop page.</p>
    @elseif(! $address)<p>Nobody is told, because there is no email address for notices of the shop.</p>
    @else<p>The address for notices of the shop gets at most one email an hour for each kind of trouble.</p>@endif
    @if($told !== [])<ul>@foreach($told as $kind => $at)@isset($kinds[$kind])<li>{{ $kinds[$kind][0] }}: last email {{ $at->format('j F Y, H:i') }} UTC</li>@endisset @endforeach</ul>@endif
</div>
<div class="panel table-scroll">
    <h2>Jobs that wait</h2>
    <table><thead><tr><th scope="col">What</th><th scope="col">Waiting</th><th scope="col">The first one waits</th></tr></thead><tbody>
    @foreach($waiting as $queue)<tr><td>{{ $queue['label'] }}</td><td>{{ $queue['waiting'] ?? 'No answer' }}</td><td>{{ $queue['minutes'] === null ? '' : $queue['minutes'].' minutes' }}</td></tr>@endforeach
    </tbody></table>
</div>
<div class="panel table-scroll">
    <h2>Jobs that failed in the last 24 hours</h2>
    <table><thead><tr><th scope="col">Job</th><th scope="col">Kind of fault</th><th scope="col">How often</th><th scope="col">Last</th></tr></thead><tbody>
    @forelse($failed as $one)<tr><td>{{ $one['job'] }}</td><td>{{ $one['fault'] }}</td><td>{{ $one['times'] }}</td><td>{{ $one['last']->format('j M, H:i') }} UTC</td></tr>
    @empty<tr><td colspan="4">None.</td></tr>@endforelse
    </tbody></table>
    <p class="muted">{{ $failedAll }} failed in all. They are kept for 30 days, so somebody can start them again.</p>
</div>
<div class="panel">
    <h2>Sign-ins to the office that failed</h2>
    <ul>@foreach($signIns as $when => $one)<li>In {{ $when }}: {{ $one['times'] }}{{ \App\Services\Health\SiteHealth::places($one['from']) }}</li>@endforeach</ul>
    @can('audit.view')<p><a href="{{ route('admin.audit', ['event' => 'auth.']) }}">Look at them in the audit log</a></p>@endcan
</div>
<div class="panel table-scroll">
    <h2>Faults in the log in the last 24 hours</h2>
    <table><thead><tr><th scope="col">Fault</th><th scope="col">Where</th><th scope="col">Last hour</th><th scope="col">24 hours</th></tr></thead><tbody>
    @forelse($faults as $one)<tr><td>{{ $one['what'] }}</td><td>{{ $one['where'] }}</td><td>{{ $hour[$one['what'].'|'.$one['where']] ?? 0 }}</td><td>{{ $one['times'] }}</td></tr>
    @empty<tr><td colspan="4">None.</td></tr>@endforelse
    </tbody></table>
    <p class="muted">The names are for the person who looks after the site. What a fault said stands only in the log, because it can repeat what a visitor typed.</p>
</div>
@if(Gate::check('shop.settings') && Route::has('admin.shop.rules'))<p><a href="{{ route('admin.shop.rules') }}">When the regular jobs of the shop last ran</a></p>@endif
@endsection
