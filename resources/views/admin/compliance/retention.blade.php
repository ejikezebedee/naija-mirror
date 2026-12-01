@extends('layouts.admin')
@section('title', 'Data retention')
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Standards / Legal</div><h1>Data retention schedule</h1>
        <p>What personal data the site keeps and for how long, as enforced by the scheduled jobs. Use it to answer data-protection questions and keep the privacy notice accurate.</p></div>
    <a href="{{ route('admin.legal') }}">← Legal register</a>
</div>
<div class="table-scroll panel"><table>
    <thead><tr><th scope="col">Data</th><th scope="col">Rule</th><th scope="col">Enforced by</th></tr></thead>
    <tbody>@foreach($rules as [$data, $rule, $job])<tr><th scope="row">{{ $data }}</th><td>{{ $rule }}</td><td><code>{{ $job }}</code></td></tr>@endforeach</tbody>
</table></div>
@endsection
