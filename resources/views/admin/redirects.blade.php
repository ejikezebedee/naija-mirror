@extends('layouts.admin')
@section('title', 'Redirects')
@section('content')
<div class="admin-heading"><div><div class="kicker">Search / Redirects</div><h1>Redirects and removals</h1><p>Used only when a path would otherwise be “not found”. Loops are refused; chains are flagged in the SEO audit.</p></div></div>
<div class="editor-grid">
    <div class="panel table-scroll">
        <table>
            <thead><tr><th scope="col">From</th><th scope="col">To</th><th scope="col">Type</th><th scope="col">Hits</th><th scope="col"><span class="sr">Remove</span></th></tr></thead>
            <tbody>
            @forelse($redirects as $r)
                <tr>
                    <td><code>{{ $r->source_path }}</code></td>
                    <td>{{ $r->target ?? '—' }}</td>
                    <td>{{ $r->status_code === 410 ? '410 Gone' : $r->status_code }}</td>
                    <td>{{ number_format($r->hits) }}@if($r->last_hit_at)<br><small>{{ $r->last_hit_at->format('Y-m-d') }}</small>@endif</td>
                    <td><form method="post" action="{{ route('admin.redirects.destroy', $r) }}">@csrf @method('DELETE')<button class="link-button">Remove</button></form></td>
                </tr>
            @empty
                <tr><td colspan="5">No redirects.</td></tr>
            @endforelse
            </tbody>
        </table>
        {{ $redirects->links() }}
    </div>
    <form class="panel" method="post" action="{{ route('admin.redirects.store') }}">
        @csrf
        <h2>Add or update</h2>
        <label>From path<input name="source_path" required maxlength="500" placeholder="/old-path"></label>
        <label>To (path or full https:// URL)<input name="target" maxlength="2048" placeholder="/news/new-address"></label>
        <label>Type<select name="status_code"><option value="301">301 Moved permanently</option><option value="302">302 Temporary</option><option value="410">410 Gone (removed on purpose)</option></select></label>
        <button class="primary">Save</button>
    </form>
</div>
@endsection
