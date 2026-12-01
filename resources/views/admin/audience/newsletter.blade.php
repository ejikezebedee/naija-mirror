@extends('layouts.admin')
@section('title', 'Newsletter')
@section('content')
<div class="admin-heading"><div><div class="kicker">Audience / Newsletter</div><h1>Newsletter subscribers</h1><p>Double opt-in. Only confirmed subscribers may be mailed. Unsubscribes are honoured immediately.</p></div>
<a href="{{ route('admin.newsletter.export') }}">Export confirmed (CSV)</a></div>
<div class="metrics">
    @foreach(['pending' => 'Awaiting confirmation', 'confirmed' => 'Confirmed', 'unsubscribed' => 'Unsubscribed'] as $key => $label)
        <div class="panel metric"><small>{{ $label }}</small><strong>{{ number_format($counts[$key] ?? 0) }}</strong></div>
    @endforeach
</div>
<div class="panel">
    <p>Mail transport in this environment: <strong>{{ $mailer }}</strong>@if($mailer === 'log') — messages are written to the application log, not sent. Choosing and activating an email provider needs owner approval.@endif</p>
    <p class="muted">Write and send issues under <a href="{{ route('admin.newsletter.campaigns') }}">Newsletter issues</a>. Every issue carries a one-click unsubscribe link and List-Unsubscribe headers.</p>
</div>
<div class="panel table-scroll">
    <h2>Latest sign-ups</h2>
    <table>
        <thead><tr><th scope="col">Email</th><th scope="col">Status</th><th scope="col">Signed up (UTC)</th><th scope="col">Confirmed</th></tr></thead>
        <tbody>
        @forelse($recent as $s)
            <tr><td>{{ $s->email }}</td><td>{{ $s->status }}</td><td>{{ $s->created_at->format('Y-m-d H:i') }}</td><td>{{ $s->confirmed_at?->format('Y-m-d H:i') ?? '—' }}</td></tr>
        @empty
            <tr><td colspan="4">No subscribers yet.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@endsection
